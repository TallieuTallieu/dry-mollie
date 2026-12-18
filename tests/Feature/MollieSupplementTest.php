<?php

declare(strict_types=1);

/*
 * supplement(): a price difference on a paid order is charged through a
 * Mollie payment link, beside the order's first payment. The ledger files
 * the attempt under the link's pl_ id; the payment made through it posts a
 * tr_ id of its own, which resolvePaymentId() leads back to the link.
 */

use Mollie\Api\Fake\MockMollieClient;
use Mollie\Api\Fake\MockResponse;
use Mollie\Api\Fake\SequenceMockResponse;
use Mollie\Api\Http\LinearRetryStrategy;
use Mollie\Api\Http\PendingRequest;
use Mollie\Api\Http\Requests\CreatePaymentLinkRequest;
use Mollie\Api\Http\Requests\GetPaginatedPaymentLinkPaymentsRequest;
use Mollie\Api\Http\Requests\GetPaymentRequest;
use Tests\Support\InMemoryPaymentWebhook;
use Tests\Support\NetworkFailure;
use Tnt\Ecommerce\Contracts\OrderInterface;
use Tnt\Ecommerce\Payment\PaymentRedirect;
use Tnt\Ecommerce\Payment\PaymentRefused;
use Tnt\Ecommerce\Payment\PaymentStatus;

/**
 * What supplement() sent Mollie to create the link, with these config keys
 * on top of makeGateway()'s, as plain arrays.
 *
 * @param array<string, mixed> $mollie
 * @return array<string, mixed>
 */
function createdLinkPayload(array $mollie = []): array
{
    $client = new MockMollieClient([
        CreatePaymentLinkRequest::class => MockResponse::created(
            molliePaymentLinkBody('pl_first')
        ),
    ]);

    makeGateway($client, $mollie)->supplement(orderAwaitingPayment(), 250);

    $sent = [];

    $client->assertSent(function (PendingRequest $request) use (&$sent): bool {
        $payload = $request->payload()?->all();
        $sent = is_array($payload) ? $payload : [];

        return true;
    });

    $plain = json_decode((string) json_encode($sent), true);

    return is_array($plain) ? $plain : [];
}

it('creates a payment link for the price difference', function (): void {
    $client = new MockMollieClient([
        CreatePaymentLinkRequest::class => MockResponse::created(
            molliePaymentLinkBody('pl_first')
        ),
    ]);

    expect(
        makeGateway($client)->supplement(orderAwaitingPayment(), 250)
    )->toEqual(
        new PaymentRedirect(
            'pl_first',
            'https://payment-links.mollie.example/pl_first'
        )
    );
});

it(
    'sends the link the difference, the reference and the urls',
    function (): void {
        $payload = createdLinkPayload();

        expect($payload['amount'] ?? null)->toBe([
            'currency' => 'EUR',
            'value' => '2.50',
        ]);
        expect($payload['description'] ?? null)->toBe('7-K4M7QX9RTB');
        expect($payload['redirectUrl'] ?? null)->toBe(
            'https://shop.example/checkout/return/?order=7'
        );
        expect($payload['webhookUrl'] ?? null)->toBe(
            'https://shop.example/mollie-webhook/'
        );

        // It lives until paid or withdrawn; a link takes no metadata; every
        // method the profile has is offered.
        expect($payload['expiresAt'] ?? null)->toBeNull();
        expect($payload)->not->toHaveKey('metadata');
        expect($payload['allowedMethods'] ?? null)->toBeNull();
    }
);

it('sends no webhook url when none is configured', function (): void {
    expect(
        createdLinkPayload(['webhook_url' => null])['webhookUrl'] ?? null
    )->toBeNull();
});

it('narrows the link to the configured methods, as a list', function (
    string|array $configured,
    array $expected
): void {
    expect(
        createdLinkPayload(['methods' => $configured])['allowedMethods'] ?? null
    )->toBe($expected);
})->with([
    // A link takes no single method: one is a list of one.
    'one' => ['bancontact', ['bancontact']],
    'a list' => [['bancontact', 'creditcard'], ['bancontact', 'creditcard']],
]);

it('answers refused however the link fails', function (
    MockResponse|Closure $response
): void {
    $client = new MockMollieClient(
        [CreatePaymentLinkRequest::class => $response],
        retainRequests: true
    );

    $client->setRetryStrategy(new LinearRetryStrategy(maxRetries: 0));

    expect(
        makeGateway($client)->supplement(orderAwaitingPayment(), 250)
    )->toEqual(new PaymentRefused());
})->with([
    'Mollie refuses the link' => fn() => MockResponse::unprocessableEntity(
        'The amount is lower than the minimum'
    ),
    'Mollie is down' => fn() => MockResponse::error(
        503,
        'Service Unavailable',
        'The Mollie API is temporarily unavailable'
    ),
    'the connection never lands' => fn() => fn(
        PendingRequest $request
    ): MockResponse => throw new NetworkFailure('Connection refused'),
]);

it(
    'answers refused, with the id, when the link has no page',
    function (): void {
        $client = new MockMollieClient([
            CreatePaymentLinkRequest::class => MockResponse::created(
                molliePaymentLinkBody('pl_first', [
                    '_links' => [
                        'self' => [
                            'href' =>
                                'https://api.mollie.com/v2/payment-links/pl_first',
                            'type' => 'application/hal+json',
                        ],
                    ],
                ])
            ),
        ]);

        expect(
            makeGateway($client)->supplement(orderAwaitingPayment(), 250)
        )->toEqual(new PaymentRefused('pl_first'));
    }
);

it('refuses an order that is not the package model', function (): void {
    // No expected responses: any API call would fail the test loudly.
    // PHPStan does not see Pest's test case behind $this.
    $order = $this->createStub(OrderInterface::class); // @phpstan-ignore method.notFound

    expect(
        makeGateway(new MockMollieClient([]))->supplement($order, 250)
    )->toEqual(new PaymentRefused());
});

it(
    'starts the link through the ledger and keeps the order paid',
    function (): void {
        $client = new MockMollieClient([
            CreatePaymentLinkRequest::class => MockResponse::created(
                molliePaymentLinkBody('pl_first')
            ),
        ]);

        $gateway = makeGateway($client);
        $paidHeard = 0;
        [$order, $ledger] = orderOwingADifference($gateway, $paidHeard);

        $outcome = $ledger->startSupplement($order, $gateway);

        expect($outcome)->toBeInstanceOf(PaymentRedirect::class);
        expect($order->payment_id)->toBe('pl_first');
        expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
        expect($order->getBalance())->toBe(250);
        expect($ledger->written[count($ledger->written) - 1]->kind)->toBe(
            'attempt_started'
        );
        expect($ledger->written[count($ledger->written) - 1]->payment_id)->toBe(
            'pl_first'
        );
        expect($paidHeard)->toBe(1);

        $client->assertSent(function (PendingRequest $request): bool {
            $payload = $request->payload()?->all();
            $amount = is_array($payload) ? $payload['amount'] ?? null : null;

            return json_decode((string) json_encode($amount), true) === [
                'currency' => 'EUR',
                'value' => '2.50',
            ];
        });
    }
);

it('lands the payment made through the link on the order', function (): void {
    // Mollie posts the payment's tr_ id; the attempt is the link's.
    $client = new MockMollieClient([
        CreatePaymentLinkRequest::class => MockResponse::created(
            molliePaymentLinkBody('pl_first')
        ),
        GetPaymentRequest::class => new SequenceMockResponse(
            // Which link it was made through.
            MockResponse::ok(
                molliePaymentBody('tr_link', 'paid', [
                    'paymentLinkId' => 'pl_first',
                ])
            ),
            // The paid payment, with its refunds and chargebacks.
            MockResponse::ok(paidLinkPaymentBody('tr_link', 'pl_first'))
        ),
        GetPaginatedPaymentLinkPaymentsRequest::class => MockResponse::ok(
            linkPaymentsBody([paidLinkPaymentBody('tr_link', 'pl_first')])
        ),
    ]);

    $gateway = makeGateway($client);
    $paidHeard = 0;
    [$order, $ledger] = orderOwingADifference($gateway, $paidHeard);

    $ledger->startSupplement($order, $gateway);
    (new InMemoryPaymentWebhook($gateway, $ledger))->handle('tr_link');

    expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
    expect($order->getBalance())->toBe(0);
    expect($paidHeard)->toBe(1);

    $capture = array_values(
        array_filter(
            $ledger->written,
            fn($entry): bool => $entry->kind === 'captured' &&
                $entry->reference === 'tr_link'
        )
    );

    expect($capture)->toHaveCount(1);
    expect($capture[0]->payment_id)->toBe('pl_first');
    expect($capture[0]->amount)->toBe(250);
    expect($ledger->kinds())->not->toContain('unknown_payment');
});
