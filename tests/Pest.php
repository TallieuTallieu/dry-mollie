<?php

use Mollie\Api\Fake\MockMollieClient;
use Mollie\Api\Fake\MockResponse;
use Mollie\Api\Http\PendingRequest;
use Mollie\Api\Http\Requests\CreatePaymentRequest;
use Mollie\Api\MollieApiClient;
use Oak\Config\Repository;
use Oak\Dispatcher\Dispatcher;
use PHPUnit\Framework\AssertionFailedError;
use Tests\Support\FixedMollieClientFactory;
use Tests\Support\InMemoryOrder;
use Tests\Support\InMemoryPaymentLedger;
use Tnt\Ecommerce\Events\Order\Paid;
use Tnt\Ecommerce\Order\OrderState;
use Tnt\Ecommerce\Payment\EntryKind;
use Tnt\Ecommerce\Payment\Movement;
use Tnt\Ecommerce\Payment\PaymentRedirect;
use Tnt\Ecommerce\Payment\PaymentReport;
use Tnt\Ecommerce\Payment\PaymentStatus;
use Tnt\Mollie\Contracts\MollieClientFactoryInterface;
use Tnt\Mollie\MolliePayment;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

uses(Tests\TestCase::class)->in('Feature', 'Unit');

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
*/

/**
 * The gateway under test, wired to a (mock) Mollie client. Config keys per
 * docs/gateway.md.
 *
 * A factory may be passed in place of a client, for the tests that need
 * the client's own construction to fail.
 *
 * @param MollieApiClient|MollieClientFactoryInterface $client
 * @param array<string, mixed> $mollie Config keys added to or replacing
 *     the defaults.
 * @return MolliePayment
 */
function makeGateway(
    MollieApiClient|MollieClientFactoryInterface $client,
    array $mollie = []
): MolliePayment {
    $config = new Repository([
        'mollie' => array_merge(
            [
                'api_key' => 'test_dummy',
                'redirect_url' => 'https://shop.example/checkout/return/',
                'webhook_url' => 'https://shop.example/mollie-webhook/',
            ],
            $mollie
        ),
    ]);

    $factory =
        $client instanceof MollieApiClient
            ? new FixedMollieClientFactory($client)
            : $client;

    return new MolliePayment($config, $factory);
}

/**
 * What the last $requestClass request sent Mollie, as plain arrays; null
 * when none went.
 *
 * @param MockMollieClient $client
 * @param class-string $requestClass
 * @return array<string, mixed>|null
 */
function sentPayload(MockMollieClient $client, string $requestClass): ?array
{
    $sent = null;

    try {
        $client->assertSent(function (PendingRequest $request) use (
            $requestClass,
            &$sent
        ): bool {
            if (!$request->getRequest() instanceof $requestClass) {
                return false;
            }

            $sent = $request->payload()?->all();

            return true;
        });
    } catch (AssertionFailedError) {
        return null;
    }

    // The SDK hands value objects through; compare plain arrays.
    $plain = json_decode((string) json_encode($sent), true);

    return is_array($plain) ? $plain : [];
}

/**
 * What pay() sent Mollie to create the payment, with these config keys on
 * top of makeGateway()'s.
 *
 * @param array<string, mixed> $mollie
 * @param InMemoryOrder|null $order Defaults to orderAwaitingPayment().
 * @return array<string, mixed>
 */
function createdPaymentPayload(
    array $mollie = [],
    ?InMemoryOrder $order = null
): array {
    $client = new MockMollieClient([
        CreatePaymentRequest::class => MockResponse::created(
            molliePaymentBody('tr_first', 'open')
        ),
    ]);

    makeGateway($client, $mollie)->pay($order ?? orderAwaitingPayment());

    return sentPayload($client, CreatePaymentRequest::class) ?? [];
}

/**
 * The billing address pay() sent Mollie for this order, or [] for none.
 *
 * @param InMemoryOrder $order
 * @return array<string, mixed>
 */
function sentBillingAddress(InMemoryOrder $order): array
{
    $address = createdPaymentPayload([], $order)['billingAddress'] ?? [];

    return is_array($address) ? $address : [];
}

/**
 * dry-ecommerce's real ledger, writing to memory. Its events go to a
 * dispatcher with no listeners: what the order reads is the point here.
 *
 * @return InMemoryPaymentLedger
 */
function makeLedger(): InMemoryPaymentLedger
{
    return new InMemoryPaymentLedger(new Dispatcher());
}

/**
 * A placed order awaiting its payment: it owes its whole total, as
 * `Cart::place()` writes the balance before pay().
 *
 * @return InMemoryOrder
 */
function orderAwaitingPayment(): InMemoryOrder
{
    $order = new InMemoryOrder();
    $order->id = 7;
    $order->order_id = '7-K4M7QX9RTB';
    $order->state = OrderState::Placed->value;
    $order->total = 1250;
    $order->balance = 1250;
    $order->payment_status = PaymentStatus::Pending->value;

    return $order;
}

/**
 * An order whose Mollie payment was started, as `Cart::place()` records it —
 * what the webhook finds the order through.
 *
 * @param InMemoryPaymentLedger $ledger
 * @param string $paymentId
 * @return InMemoryOrder
 */
function orderPayingWith(
    InMemoryPaymentLedger $ledger,
    string $paymentId
): InMemoryOrder {
    $order = orderAwaitingPayment();

    $ledger->start(
        $order,
        'mollie',
        new PaymentRedirect(
            $paymentId,
            'https://pay.mollie.example/checkout/' . $paymentId
        )
    );

    return $order;
}

/**
 * An order paid in full on `tr_first`, its total then raised by €2.50, and
 * dry-ecommerce's real ledger over $gateway, so abandon() asks the gateway
 * to cancel. Paid events are counted into $paidHeard.
 *
 * @param MolliePayment $gateway
 * @param int $paidHeard
 * @return array{InMemoryOrder, InMemoryPaymentLedger}
 */
function orderWithABalanceDue(
    MolliePayment $gateway,
    int &$paidHeard = 0
): array {
    $dispatcher = new Dispatcher();
    $dispatcher->addListener(Paid::class, function () use (&$paidHeard): void {
        $paidHeard++;
    });

    $ledger = new InMemoryPaymentLedger($dispatcher, null, $gateway);
    $order = orderAwaitingPayment();

    $ledger->start(
        $order,
        'mollie',
        new PaymentRedirect(
            'tr_first',
            'https://pay.mollie.example/checkout/tr_first'
        )
    );
    $ledger->apply(
        $order,
        'mollie',
        new PaymentReport('tr_first', PaymentStatus::Paid, [
            new Movement(EntryKind::Captured, 'tr_first', 1250),
        ])
    );

    $order->total = 1500;
    $ledger->rebalance($order);

    return [$order, $ledger];
}

/**
 * A Mollie payment link resource body, as the mock client will serve it:
 * €2.50, open, no expiry.
 *
 * @param string $id
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function molliePaymentLinkBody(string $id, array $overrides = []): array
{
    return array_merge(
        [
            'resource' => 'payment-link',
            'id' => $id,
            'mode' => 'test',
            'description' => '7-K4M7QX9RTB',
            'amount' => ['value' => '2.50', 'currency' => 'EUR'],
            'archived' => false,
            'redirectUrl' => 'https://shop.example/checkout/return/?order=7',
            'webhookUrl' => 'https://shop.example/mollie-webhook/',
            'profileId' => 'pfl_test',
            'createdAt' => '2026-09-05T10:00:00+00:00',
            'paidAt' => null,
            'expiresAt' => null,
            '_links' => [
                'self' => [
                    'href' => 'https://api.mollie.com/v2/payment-links/' . $id,
                    'type' => 'application/hal+json',
                ],
                'paymentLink' => [
                    'href' => 'https://payment-links.mollie.example/' . $id,
                    'type' => 'text/html',
                ],
            ],
        ],
        $overrides
    );
}

/**
 * The page of payments made through a payment link, as Mollie lists them.
 *
 * @param array<array<string, mixed>> $payments From molliePaymentBody().
 * @return array<string, mixed>
 */
function linkPaymentsBody(array $payments = []): array
{
    return [
        'count' => count($payments),
        '_embedded' => ['payments' => array_values($payments)],
        '_links' => [
            'self' => [
                'href' =>
                    'https://api.mollie.com/v2/payment-links/pl_x/payments',
                'type' => 'application/hal+json',
            ],
            'previous' => null,
            'next' => null,
        ],
    ];
}

/**
 * A payment made through a payment link and paid: €2.50, with the link's
 * id as Mollie names it, refunds and chargebacks optionally embedded.
 *
 * @param string $id
 * @param string $linkId
 * @param list<array<string, mixed>> $refunds From refund().
 * @return array<string, mixed>
 */
function paidLinkPaymentBody(
    string $id,
    string $linkId,
    array $refunds = []
): array {
    return array_merge(paidMolliePaymentBody($id, $refunds), [
        'amount' => ['value' => '2.50', 'currency' => 'EUR'],
        'paymentLinkId' => $linkId,
    ]);
}

/**
 * A Mollie payment resource body, as the mock client will serve it.
 *
 * @param string $id
 * @param string $status
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function molliePaymentBody(
    string $id,
    string $status,
    array $overrides = []
): array {
    return array_merge(
        [
            'resource' => 'payment',
            'id' => $id,
            'mode' => 'test',
            'createdAt' => '2026-09-01T10:00:00+00:00',
            'amount' => ['value' => '12.50', 'currency' => 'EUR'],
            'description' => '7-K4M7QX9RTB',
            'method' => 'ideal',
            'status' => $status,
            'profileId' => 'pfl_test',
            'sequenceType' => 'oneoff',
            'redirectUrl' => 'https://shop.example/checkout/return/?order=7',
            'webhookUrl' => 'https://shop.example/mollie-webhook/',
            '_links' => [
                'self' => [
                    'href' => 'https://api.mollie.com/v2/payments/' . $id,
                    'type' => 'application/hal+json',
                ],
                'checkout' => [
                    'href' => 'https://pay.mollie.example/checkout/' . $id,
                    'type' => 'text/html',
                ],
            ],
        ],
        $overrides
    );
}

/**
 * The same body once the money arrived — and optionally went back, with
 * the refunds and chargebacks embedded as `embed=refunds,chargebacks`
 * serves them.
 *
 * @param string $id
 * @param list<array<string, mixed>> $refunds From refund().
 * @param list<array<string, mixed>> $chargebacks From chargeback().
 * @return array<string, mixed>
 */
function paidMolliePaymentBody(
    string $id,
    array $refunds = [],
    array $chargebacks = []
): array {
    $overrides = [
        'paidAt' => '2026-09-01T10:05:00+00:00',
        '_links' => [
            'self' => [
                'href' => 'https://api.mollie.com/v2/payments/' . $id,
                'type' => 'application/hal+json',
            ],
        ],
    ];

    $embedded = array_filter([
        'refunds' => $refunds,
        'chargebacks' => $chargebacks,
    ]);

    if ($embedded !== []) {
        $overrides['_embedded'] = $embedded;
    }

    return molliePaymentBody($id, 'paid', $overrides);
}

/**
 * A Mollie refund resource body.
 *
 * @param string $id
 * @param string $status
 * @param string $amount
 * @return array<string, mixed>
 */
function refund(string $id, string $status, string $amount): array
{
    return [
        'resource' => 'refund',
        'id' => $id,
        'mode' => 'test',
        'amount' => ['value' => $amount, 'currency' => 'EUR'],
        'status' => $status,
        'createdAt' => '2026-09-02T10:00:00+00:00',
        'description' => 'Refund',
        'paymentId' => 'tr_first',
    ];
}

/**
 * A Mollie chargeback resource body.
 *
 * @param string $id
 * @param string $amount
 * @param bool $reversed
 * @return array<string, mixed>
 */
function chargeback(string $id, string $amount, bool $reversed = false): array
{
    return [
        'resource' => 'chargeback',
        'id' => $id,
        'amount' => ['value' => $amount, 'currency' => 'EUR'],
        'createdAt' => '2026-09-03T10:00:00+00:00',
        'reversedAt' => $reversed ? '2026-09-10T10:00:00+00:00' : null,
        'paymentId' => 'tr_first',
    ];
}
