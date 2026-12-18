<?php

declare(strict_types=1);

/*
 * The webhook half: reportOf() interrogates Mollie's API (never the webhook
 * body) and reports the payment's status and every money movement on it;
 * dry-ecommerce's PaymentWebhook hands that to the ledger, which writes what
 * is new and derives the order's status. The replay and late-arrival tests
 * run through the real ledger, because its dedupe on (provider, kind,
 * reference) is the whole idempotency story. Every webhook test goes
 * through handle()'s locked path: the report is applied inside the real
 * OrderLock::run(), to the order as read under the lock; only the lock's
 * statements are recorded instead of sent (see RecordingOrderLock).
 */

use Mollie\Api\Exceptions\ServiceUnavailableException;
use Mollie\Api\Fake\MockMollieClient;
use Mollie\Api\Fake\MockResponse;
use Mollie\Api\Fake\SequenceMockResponse;
use Mollie\Api\Http\PendingRequest;
use Mollie\Api\Http\Requests\GetPaymentRequest;
use Oak\Dispatcher\Dispatcher;
use Tests\Support\InMemoryOrder;
use Tests\Support\InMemoryPaymentLedger;
use Tests\Support\InMemoryPaymentWebhook;
use Tests\Support\RecordingOrderLock;
use Tnt\Ecommerce\Events\Order\Paid;
use Tnt\Ecommerce\Payment\EntryKind;
use Tnt\Ecommerce\Payment\Movement;
use Tnt\Ecommerce\Payment\PaymentReport;
use Tnt\Ecommerce\Payment\PaymentStatus;
use Tnt\Ecommerce\UnknownPayment;

/**
 * The report reportOf() gives for one mocked Mollie payment body.
 *
 * @param array<string, mixed> $body
 * @return PaymentReport
 */
function reportFor(array $body): PaymentReport
{
    $client = new MockMollieClient([
        GetPaymentRequest::class => MockResponse::ok($body),
    ]);

    return makeGateway($client)->reportOf('tr_first');
}

it('maps every Mollie status onto the package vocabulary', function (
    string $mollieStatus,
    PaymentStatus $expected
): void {
    $report = reportFor(molliePaymentBody('tr_first', $mollieStatus));

    expect($report->paymentId)->toBe('tr_first');
    expect($report->status)->toBe($expected);

    // No money moved on an unpaid payment.
    expect($report->movements)->toBe([]);
})->with([
    'open' => ['open', PaymentStatus::Pending],
    'pending' => ['pending', PaymentStatus::Pending],
    // Authorized is only a reservation: the capture can still fail or be
    // voided, so nothing is reported until Mollie says paid.
    'authorized' => ['authorized', PaymentStatus::Pending],
    'failed' => ['failed', PaymentStatus::Failed],
    'canceled' => ['canceled', PaymentStatus::Canceled],
    'expired' => ['expired', PaymentStatus::Expired],
]);

it('reports a paid payment with its capture', function (): void {
    expect(reportFor(paidMolliePaymentBody('tr_first')))->toEqual(
        new PaymentReport(
            'tr_first',
            PaymentStatus::Paid,
            [new Movement(EntryKind::Captured, 'tr_first', 1250)],
            method: 'ideal'
        )
    );
});

it('reports how the payment was paid', function (string $method): void {
    $report = reportFor(
        molliePaymentBody('tr_first', 'paid', [
            'paidAt' => '2026-09-01T10:05:00+00:00',
            'method' => $method,
        ])
    );

    expect($report->method)->toBe($method);
    expect($report->cardLabel)->toBeNull();
})->with([
    'bancontact' => ['bancontact'],
    'ideal' => ['ideal'],
    // A method the SDK has no case for still reads as Mollie's own word.
    'one the SDK does not know' => ['somethingnew'],
]);

it('reports the brand of a card', function (): void {
    $report = reportFor(
        molliePaymentBody('tr_first', 'paid', [
            'paidAt' => '2026-09-01T10:05:00+00:00',
            'method' => 'creditcard',
            'details' => [
                'cardHolder' => 'T. TEST',
                'cardNumber' => '6787',
                'cardLabel' => 'Mastercard',
                'cardFingerprint' => 'fp_test',
                'cardSecurity' => 'normal',
            ],
        ])
    );

    expect($report->method)->toBe('creditcard');
    expect($report->cardLabel)->toBe('Mastercard');
});

it('reports no method while the visitor has not picked one', function (): void {
    $report = reportFor(
        molliePaymentBody('tr_first', 'open', ['method' => null])
    );

    expect($report->method)->toBeNull();
    expect($report->cardLabel)->toBeNull();
});

it('asks for refunds and chargebacks in the same call', function (): void {
    $client = new MockMollieClient(
        [
            GetPaymentRequest::class => MockResponse::ok(
                paidMolliePaymentBody('tr_first')
            ),
        ],
        retainRequests: true
    );

    makeGateway($client)->reportOf('tr_first');

    $client->assertSent(
        fn(PendingRequest $request): bool => $request->query()->get('embed') ===
            'refunds,chargebacks'
    );
});

it('reports a refund once money moved, never as the status', function (
    string $refundStatus,
    ?EntryKind $expected
): void {
    $report = reportFor(
        paidMolliePaymentBody(
            'tr_first',
            refunds: [refund('re_1', $refundStatus, '1.00')]
        )
    );

    expect($report->status)->toBe(PaymentStatus::Paid);
    expect($report->movements)->toEqual(
        array_values(
            array_filter([
                new Movement(EntryKind::Captured, 'tr_first', 1250),
                $expected === null
                    ? null
                    : new Movement($expected, 're_1', 100),
            ])
        )
    );
})->with([
    // Still cancelable, or canceled: no money went back.
    'queued' => ['queued', null],
    'pending' => ['pending', null],
    'canceled' => ['canceled', null],
    'processing' => ['processing', EntryKind::Refunded],
    'refunded' => ['refunded', EntryKind::Refunded],
    // The ledger drops it unless the refund itself is already written.
    'failed' => ['failed', EntryKind::RefundReversed],
]);

it('reports every chargeback, and its reversal', function (): void {
    $report = reportFor(
        paidMolliePaymentBody(
            'tr_first',
            chargebacks: [
                chargeback('chb_1', '12.50'),
                chargeback('chb_2', '2.00', reversed: true),
            ]
        )
    );

    expect($report->movements)->toEqual([
        new Movement(EntryKind::Captured, 'tr_first', 1250),
        new Movement(EntryKind::Chargeback, 'chb_1', 1250),
        // Still reported once reversed: the reversal needs its counterpart.
        new Movement(EntryKind::Chargeback, 'chb_2', 200),
        new Movement(EntryKind::ChargebackReversed, 'chb_2', 200),
    ]);
});

it('lets a Mollie failure out of reportOf', function (): void {
    // The webhook needs it to answer non-2xx, so Mollie retries.
    $client = new MockMollieClient([
        GetPaymentRequest::class => MockResponse::error(
            503,
            'Service Unavailable',
            'The Mollie API is temporarily unavailable'
        ),
    ]);

    makeGateway($client)->reportOf('tr_first');
})->throws(ServiceUnavailableException::class);

it('moves the order through the package webhook and ledger', function (
    array $bodies,
    PaymentStatus $expected
): void {
    $client = new MockMollieClient([
        GetPaymentRequest::class => new SequenceMockResponse(
            ...array_map(fn(array $body) => MockResponse::ok($body), $bodies)
        ),
    ]);

    $ledger = makeLedger();
    $order = orderPayingWith($ledger, 'tr_first');
    $lock = new RecordingOrderLock($order);
    $webhook = new InMemoryPaymentWebhook(makeGateway($client), $ledger, $lock);

    foreach ($bodies as $_) {
        $webhook->handle('tr_first');
    }

    expect($order->getPaymentStatus())->toBe($expected);
    // One transaction of its own per webhook call.
    expect($lock->calls)->toBe(
        array_merge(
            ...array_fill(0, count($bodies), [
                'isolate',
                'begin',
                'lock 7',
                'commit',
            ])
        )
    );
})->with([
    'paid' => [[paidMolliePaymentBody('tr_first')], PaymentStatus::Paid],
    // A late expired is recorded, and the money outranks it.
    'paid, then a late expired' => [
        [
            paidMolliePaymentBody('tr_first'),
            molliePaymentBody('tr_first', 'expired'),
        ],
        PaymentStatus::Paid,
    ],
    'paid, then partially refunded' => [
        [
            paidMolliePaymentBody('tr_first'),
            paidMolliePaymentBody(
                'tr_first',
                refunds: [refund('re_1', 'processing', '1.00')]
            ),
        ],
        PaymentStatus::PartiallyRefunded,
    ],
    'paid, then fully refunded' => [
        [
            paidMolliePaymentBody('tr_first'),
            paidMolliePaymentBody(
                'tr_first',
                refunds: [refund('re_1', 'refunded', '12.50')]
            ),
        ],
        PaymentStatus::Refunded,
    ],
    'a queued refund is no refund yet' => [
        [
            paidMolliePaymentBody(
                'tr_first',
                refunds: [refund('re_1', 'queued', '12.50')]
            ),
        ],
        PaymentStatus::Paid,
    ],
    'a refund that failed after it was recorded' => [
        [
            paidMolliePaymentBody(
                'tr_first',
                refunds: [refund('re_1', 'processing', '12.50')]
            ),
            paidMolliePaymentBody(
                'tr_first',
                refunds: [refund('re_1', 'failed', '12.50')]
            ),
        ],
        PaymentStatus::Paid,
    ],
    'fully charged back' => [
        [
            paidMolliePaymentBody(
                'tr_first',
                chargebacks: [chargeback('chb_1', '12.50')]
            ),
        ],
        PaymentStatus::Refunded,
    ],
    'a charged-back payment whose chargeback was reversed' => [
        [
            paidMolliePaymentBody(
                'tr_first',
                chargebacks: [chargeback('chb_1', '12.50')]
            ),
            paidMolliePaymentBody(
                'tr_first',
                chargebacks: [chargeback('chb_1', '12.50', reversed: true)]
            ),
        ],
        PaymentStatus::Paid,
    ],
]);

it('keeps the method and card brand on the order it paid', function (): void {
    $client = new MockMollieClient([
        GetPaymentRequest::class => MockResponse::ok(
            molliePaymentBody('tr_first', 'paid', [
                'paidAt' => '2026-09-01T10:05:00+00:00',
                'method' => 'creditcard',
                'details' => ['cardLabel' => 'Visa'],
            ])
        ),
    ]);

    $ledger = makeLedger();
    $order = orderPayingWith($ledger, 'tr_first');

    (new InMemoryPaymentWebhook(
        makeGateway($client),
        $ledger,
        new RecordingOrderLock($order)
    ))->handle('tr_first');

    expect($order->getPaymentStatus())->toBe(PaymentStatus::Paid);
    expect($order->getPaymentMethod())->toBe('creditcard');
    expect($order->getPaymentCardLabel())->toBe('Visa');
});

it('writes nothing for a replayed report', function (): void {
    $body = paidMolliePaymentBody(
        'tr_first',
        refunds: [refund('re_1', 'processing', '1.00')]
    );

    $client = new MockMollieClient([
        GetPaymentRequest::class => new SequenceMockResponse(
            MockResponse::ok($body),
            MockResponse::ok($body)
        ),
    ]);

    $ledger = makeLedger();
    $order = orderPayingWith($ledger, 'tr_first');
    $webhook = new InMemoryPaymentWebhook(
        makeGateway($client),
        $ledger,
        new RecordingOrderLock($order)
    );

    $webhook->handle('tr_first');
    $afterFirst = $ledger->kinds();

    $webhook->handle('tr_first');

    expect($afterFirst)->toBe([
        'attempt_started',
        'captured',
        'refunded',
        'status_reported',
    ]);
    expect($ledger->kinds())->toBe($afterFirst);
});

it('refuses a payment id no order carries', function (): void {
    // One call only: whether it was made through a payment link. Mollie
    // does not know it, so it stays the posted id; the report is never
    // asked for — a second call here would fail the test loudly.
    $client = new MockMollieClient([
        GetPaymentRequest::class => MockResponse::notFound(),
    ]);

    $ledger = makeLedger();
    $lock = new RecordingOrderLock();
    $webhook = new InMemoryPaymentWebhook(makeGateway($client), $ledger, $lock);

    try {
        $webhook->handle('tr_never_issued');
    } finally {
        expect($ledger->kinds())->toBe(['unknown_payment']);
        expect($ledger->written[0]->payment_id)->toBe('tr_never_issued');
        expect($ledger->written[0]->order)->toBeNull();
        // No order to lock: no transaction was opened.
        expect($lock->calls)->toBe([]);
    }
})->throws(UnknownPayment::class, 'tr_never_issued');

it(
    'applies a paid webhook under the order lock, to the order read there',
    function (): void {
        $client = new MockMollieClient([
            GetPaymentRequest::class => MockResponse::ok(
                paidMolliePaymentBody('tr_first')
            ),
        ]);

        $paidHeard = 0;
        $dispatcher = new Dispatcher();
        $dispatcher->addListener(Paid::class, function () use (
            &$paidHeard
        ): void {
            $paidHeard++;
        });
        $ledger = new InMemoryPaymentLedger($dispatcher);
        $found = orderPayingWith($ledger, 'tr_first');

        // The row as the lock reads it: a copy of its own, not the order the
        // attempt's entry led findOrder() to.
        $row = clone $found;
        $lock = new RecordingOrderLock($row);

        (new InMemoryPaymentWebhook(
            makeGateway($client),
            $ledger,
            $lock
        ))->handle('tr_first');

        expect($lock->calls)->toBe(['isolate', 'begin', 'lock 7', 'commit']);
        // Read as the order's own class.
        expect($lock->classes)->toBe([InMemoryOrder::class]);

        $captures = array_values(
            array_filter(
                $ledger->written,
                fn($entry): bool => $entry->kind === 'captured'
            )
        );

        expect($captures)->toHaveCount(1);
        expect($captures[0]->reference)->toBe('tr_first');
        expect($captures[0]->amount)->toBe(1250);
        expect($captures[0]->order)->toBe($row);
        expect($row->getPaymentStatus())->toBe(PaymentStatus::Paid);
        expect($row->getBalance())->toBe(0);
        expect($paidHeard)->toBe(1);

        // The copy findOrder() returned was not written to.
        expect($found->getPaymentStatus())->toBe(PaymentStatus::Pending);
    }
);
