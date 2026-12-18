<?php

declare(strict_types=1);

/*
 * cancel(): when dry-ecommerce's ledger abandons an attempt — restart(), a
 * second supplement, abandon() itself — the Mollie payment is canceled, or
 * the payment link archived, where Mollie allows it. What Mollie reports
 * after is what the ledger applies: paid meanwhile lands as paid.
 */

use Mollie\Api\Exceptions\ServiceUnavailableException;
use Mollie\Api\Fake\MockMollieClient;
use Mollie\Api\Fake\MockResponse;
use Mollie\Api\Fake\SequenceMockResponse;
use Mollie\Api\Http\PendingRequest;
use Mollie\Api\Http\Requests\CancelPaymentRequest;
use Mollie\Api\Http\Requests\CreatePaymentLinkRequest;
use Mollie\Api\Http\Requests\CreatePaymentRequest;
use Mollie\Api\Http\Requests\GetPaginatedPaymentLinkPaymentsRequest;
use Mollie\Api\Http\Requests\GetPaymentLinkRequest;
use Mollie\Api\Http\Requests\GetPaymentRequest;
use Mollie\Api\Http\Requests\UpdatePaymentLinkRequest;
use Oak\Dispatcher\Dispatcher;
use Tests\Support\InMemoryPaymentLedger;
use Tnt\Ecommerce\NoBalanceDue;
use Tnt\Ecommerce\Payment\EntryKind;
use Tnt\Ecommerce\Payment\Movement;
use Tnt\Ecommerce\Payment\PaymentRedirect;
use Tnt\Ecommerce\Payment\PaymentReport;
use Tnt\Ecommerce\Payment\PaymentStatus;

/**
 * An open payment Mollie still lets be canceled.
 *
 * @param string $id
 * @return array<string, mixed>
 */
function cancelablePaymentBody(string $id): array
{
    return molliePaymentBody($id, 'open', ['isCancelable' => true]);
}

/**
 * What the link update sent Mollie, as plain arrays; null when none went.
 *
 * @param MockMollieClient $client
 * @return array<mixed>|null
 */
function sentLinkUpdate(MockMollieClient $client): ?array
{
    $sent = null;

    try {
        $client->assertSent(function (PendingRequest $request) use (
            &$sent
        ): bool {
            if (!$request->getRequest() instanceof UpdatePaymentLinkRequest) {
                return false;
            }

            $payload = $request->payload()?->all();
            $sent = json_decode((string) json_encode($payload), true);

            return true;
        });
    } catch (\PHPUnit\Framework\AssertionFailedError) {
        return null;
    }

    return is_array($sent) ? $sent : null;
}

it('cancels a payment Mollie still lets go', function (): void {
    $client = new MockMollieClient([
        GetPaymentRequest::class => MockResponse::ok(
            cancelablePaymentBody('tr_first')
        ),
        CancelPaymentRequest::class => MockResponse::ok(
            molliePaymentBody('tr_first', 'canceled')
        ),
    ]);

    expect(makeGateway($client)->cancel('tr_first'))->toEqual(
        new PaymentReport('tr_first', PaymentStatus::Canceled, [], 'ideal')
    );

    $client->assertSent(CancelPaymentRequest::class);
});

it('reports a payment Mollie will not cancel as it stands', function (
    array $body,
    PaymentStatus $expected,
    array $movements
): void {
    // No CancelPaymentRequest expected: sending one fails the test.
    $client = new MockMollieClient([
        GetPaymentRequest::class => MockResponse::ok($body),
    ]);

    $report = makeGateway($client)->cancel('tr_first');

    expect($report?->status)->toBe($expected);
    expect($report?->movements)->toEqual($movements);
})->with([
    'paid first' => [
        paidMolliePaymentBody('tr_first'),
        PaymentStatus::Paid,
        [new Movement(EntryKind::Captured, 'tr_first', 1250)],
    ],
    'expired' => [
        molliePaymentBody('tr_first', 'expired'),
        PaymentStatus::Expired,
        [],
    ],
    // The customer is paying at the bank: it may still pay.
    'no longer cancelable' => [
        molliePaymentBody('tr_first', 'open', ['isCancelable' => false]),
        PaymentStatus::Pending,
        [],
    ],
]);

it(
    'reports what a payment reached when Mollie refuses the cancel',
    function (): void {
        // Cancelable when asked, paid by the time the cancel arrived.
        $client = new MockMollieClient([
            GetPaymentRequest::class => new SequenceMockResponse(
                MockResponse::ok(cancelablePaymentBody('tr_first')),
                MockResponse::ok(paidMolliePaymentBody('tr_first'))
            ),
            CancelPaymentRequest::class => MockResponse::unprocessableEntity(
                'The payment cannot be canceled'
            ),
        ]);

        $report = makeGateway($client)->cancel('tr_first');

        expect($report?->status)->toBe(PaymentStatus::Paid);
        expect($report?->movements)->toEqual([
            new Movement(EntryKind::Captured, 'tr_first', 1250),
        ]);
    }
);

it('archives a payment link still open', function (): void {
    $client = new MockMollieClient([
        GetPaymentLinkRequest::class => new SequenceMockResponse(
            MockResponse::ok(molliePaymentLinkBody('pl_first')),
            MockResponse::ok(
                molliePaymentLinkBody('pl_first', ['archived' => true])
            )
        ),
        UpdatePaymentLinkRequest::class => MockResponse::ok(
            molliePaymentLinkBody('pl_first', ['archived' => true])
        ),
        GetPaginatedPaymentLinkPaymentsRequest::class => MockResponse::ok(
            linkPaymentsBody()
        ),
    ]);

    expect(makeGateway($client)->cancel('pl_first'))->toEqual(
        new PaymentReport('pl_first', PaymentStatus::Canceled)
    );

    // Mollie's update asks the description again: the link's own.
    $update = sentLinkUpdate($client);

    expect($update['archived'] ?? null)->toBeTrue();
    expect($update['description'] ?? null)->toBe('7-K4M7QX9RTB');
});

it('reports a payment link that got somewhere first as it stands', function (
    array $link,
    array $payments,
    PaymentStatus $expected
): void {
    // No UpdatePaymentLinkRequest expected: sending one fails the test.
    $client = new MockMollieClient([
        GetPaymentLinkRequest::class => new SequenceMockResponse(
            MockResponse::ok(molliePaymentLinkBody('pl_first', $link)),
            MockResponse::ok(molliePaymentLinkBody('pl_first', $link))
        ),
        GetPaginatedPaymentLinkPaymentsRequest::class => MockResponse::ok(
            linkPaymentsBody($payments)
        ),
        GetPaymentRequest::class => MockResponse::ok(
            paidLinkPaymentBody('tr_link', 'pl_first')
        ),
    ]);

    expect(makeGateway($client)->cancel('pl_first')?->status)->toBe($expected);
    expect(sentLinkUpdate($client))->toBeNull();
})->with([
    'paid' => [
        ['paidAt' => '2026-09-05T10:05:00+00:00'],
        [paidLinkPaymentBody('tr_link', 'pl_first')],
        PaymentStatus::Paid,
    ],
    'already archived' => [['archived' => true], [], PaymentStatus::Canceled],
    'expired' => [
        ['expiresAt' => '2026-01-01T00:00:00+00:00'],
        [],
        PaymentStatus::Expired,
    ],
]);

it(
    'reports what a link reached when Mollie refuses to archive it',
    function (): void {
        $client = new MockMollieClient([
            GetPaymentLinkRequest::class => MockResponse::ok(
                molliePaymentLinkBody('pl_first')
            ),
            UpdatePaymentLinkRequest::class => MockResponse::unprocessableEntity(
                'The payment link cannot be updated'
            ),
            GetPaginatedPaymentLinkPaymentsRequest::class => MockResponse::ok(
                linkPaymentsBody([paidLinkPaymentBody('tr_link', 'pl_first')])
            ),
            GetPaymentRequest::class => MockResponse::ok(
                paidLinkPaymentBody('tr_link', 'pl_first')
            ),
        ]);

        $report = makeGateway($client)->cancel('pl_first');

        expect($report?->status)->toBe(PaymentStatus::Paid);
        expect($report?->movements)->toEqual([
            new Movement(EntryKind::Captured, 'tr_link', 250),
        ]);
    }
);

it('says nothing of an id Mollie does not know', function (
    string $paymentId,
    string $request
): void {
    $client = new MockMollieClient([$request => MockResponse::notFound()]);

    expect(makeGateway($client)->cancel($paymentId))->toBeNull();
})->with([
    'a payment' => ['tr_gone', GetPaymentRequest::class],
    'a link' => ['pl_gone', GetPaymentLinkRequest::class],
]);

it('lets a Mollie failure out of cancel', function (
    string $paymentId,
    string $request
): void {
    // The ledger writes nothing then; the attempt stays live.
    $client = new MockMollieClient([
        $request => MockResponse::error(
            503,
            'Service Unavailable',
            'The Mollie API is temporarily unavailable'
        ),
    ]);

    makeGateway($client)->cancel($paymentId);
})
    ->with([
        'a payment' => ['tr_first', GetPaymentRequest::class],
        'a link' => ['pl_first', GetPaymentLinkRequest::class],
    ])
    ->throws(ServiceUnavailableException::class);

it('asks Mollie nothing about a payment it never saw', function (
    string $paymentId
): void {
    // No expected responses: any API call would fail the test loudly.
    expect(
        makeGateway(new MockMollieClient([]))->cancel($paymentId)
    )->toBeNull();
})->with(['free_0123456789abcdef', 'cash_0123456789abcdef', 'ord_unknown']);

it(
    'cancels the payment at Mollie when the ledger abandons it',
    function (): void {
        $client = new MockMollieClient([
            GetPaymentRequest::class => MockResponse::ok(
                cancelablePaymentBody('tr_first')
            ),
            CancelPaymentRequest::class => MockResponse::ok(
                molliePaymentBody('tr_first', 'canceled')
            ),
        ]);

        $gateway = makeGateway($client);
        $ledger = new InMemoryPaymentLedger(new Dispatcher(), null, $gateway);
        $order = orderPayingWith($ledger, 'tr_first');

        $ledger->abandon($order);

        $client->assertSent(CancelPaymentRequest::class);
        expect($order->getPaymentStatus())->toBe(PaymentStatus::Canceled);
        // Mollie's word, not the ledger's own: no abandoned entry.
        expect($ledger->kinds())->not->toContain('attempt_abandoned');
    }
);

it('cancels the old payment when the order is paid again', function (): void {
    $client = new MockMollieClient([
        GetPaymentRequest::class => MockResponse::ok(
            cancelablePaymentBody('tr_first')
        ),
        CancelPaymentRequest::class => MockResponse::ok(
            molliePaymentBody('tr_first', 'canceled')
        ),
        CreatePaymentRequest::class => MockResponse::created(
            molliePaymentBody('tr_second', 'open')
        ),
    ]);

    $gateway = makeGateway($client);
    $ledger = new InMemoryPaymentLedger(new Dispatcher(), null, $gateway);
    $order = orderPayingWith($ledger, 'tr_first');

    $outcome = $ledger->restart($order, $gateway);

    $client->assertSent(CancelPaymentRequest::class);
    expect($outcome)->toEqual(
        new PaymentRedirect(
            'tr_second',
            'https://pay.mollie.example/checkout/tr_second'
        )
    );
    expect($order->payment_id)->toBe('tr_second');
    expect($order->getPaymentStatus())->toBe(PaymentStatus::Pending);
});

it(
    'archives the first link when a second difference is asked',
    function (): void {
        $client = new MockMollieClient([
            CreatePaymentLinkRequest::class => new SequenceMockResponse(
                MockResponse::created(molliePaymentLinkBody('pl_first')),
                MockResponse::created(molliePaymentLinkBody('pl_second'))
            ),
            GetPaymentLinkRequest::class => new SequenceMockResponse(
                MockResponse::ok(molliePaymentLinkBody('pl_first')),
                MockResponse::ok(
                    molliePaymentLinkBody('pl_first', ['archived' => true])
                )
            ),
            UpdatePaymentLinkRequest::class => MockResponse::ok(
                molliePaymentLinkBody('pl_first', ['archived' => true])
            ),
            GetPaginatedPaymentLinkPaymentsRequest::class => MockResponse::ok(
                linkPaymentsBody()
            ),
        ]);

        $gateway = makeGateway($client);
        $paidHeard = 0;
        [$order, $ledger] = orderOwingADifference($gateway, $paidHeard);

        $ledger->startSupplement($order, $gateway);
        $ledger->startSupplement($order, $gateway);

        expect(sentLinkUpdate($client)['archived'] ?? null)->toBeTrue();
        expect($order->payment_id)->toBe('pl_second');
        expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
        expect($order->getBalance())->toBe(250);
        expect($paidHeard)->toBe(1);
    }
);

it(
    'lands a first link paid meanwhile instead of asking again',
    function (): void {
        $client = new MockMollieClient([
            CreatePaymentLinkRequest::class => MockResponse::created(
                molliePaymentLinkBody('pl_first')
            ),
            GetPaymentLinkRequest::class => MockResponse::ok(
                molliePaymentLinkBody('pl_first', [
                    'paidAt' => '2026-09-05T10:05:00+00:00',
                ])
            ),
            GetPaginatedPaymentLinkPaymentsRequest::class => MockResponse::ok(
                linkPaymentsBody([paidLinkPaymentBody('tr_link', 'pl_first')])
            ),
            GetPaymentRequest::class => MockResponse::ok(
                paidLinkPaymentBody('tr_link', 'pl_first')
            ),
        ]);

        $gateway = makeGateway($client);
        $paidHeard = 0;
        [$order, $ledger] = orderOwingADifference($gateway, $paidHeard);

        $ledger->startSupplement($order, $gateway);

        try {
            $ledger->startSupplement($order, $gateway);
        } finally {
            // The money landed: nothing is due any more.
            expect(sentLinkUpdate($client))->toBeNull();
            expect($order->payment_id)->toBe('pl_first');
            expect($order->getBalance())->toBe(0);
            expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
            expect($paidHeard)->toBe(1);
        }
    }
)->throws(NoBalanceDue::class);
