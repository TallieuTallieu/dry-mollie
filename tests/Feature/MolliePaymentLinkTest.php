<?php

declare(strict_types=1);

/*
 * A supplement's payment link at the webhook: reportOf() tells a link's
 * story through the payments made on it, filed under the link's pl_ id, and
 * resolvePaymentId() leads the tr_ id Mollie posts back to that link.
 */

use Mollie\Api\Exceptions\ServiceUnavailableException;
use Mollie\Api\Fake\MockMollieClient;
use Mollie\Api\Fake\MockResponse;
use Mollie\Api\Fake\SequenceMockResponse;
use Mollie\Api\Http\Requests\GetPaginatedPaymentLinkPaymentsRequest;
use Mollie\Api\Http\Requests\GetPaymentLinkRequest;
use Mollie\Api\Http\Requests\GetPaymentRequest;
use Tnt\Ecommerce\Payment\EntryKind;
use Tnt\Ecommerce\Payment\Movement;
use Tnt\Ecommerce\Payment\PaymentReport;
use Tnt\Ecommerce\Payment\PaymentStatus;

it('reports a link nobody paid as pending', function (): void {
    $client = new MockMollieClient([
        GetPaginatedPaymentLinkPaymentsRequest::class => MockResponse::ok(
            // A payment that failed on the link's page leaves it to pay with.
            linkPaymentsBody([molliePaymentBody('tr_failed', 'failed')])
        ),
        GetPaymentLinkRequest::class => MockResponse::ok(
            molliePaymentLinkBody('pl_first')
        ),
    ]);

    expect(makeGateway($client)->reportOf('pl_first'))->toEqual(
        new PaymentReport('pl_first', PaymentStatus::Pending)
    );
});

it('reports an unpaid link that ended as it ended', function (
    array $link,
    PaymentStatus $expected
): void {
    $client = new MockMollieClient([
        GetPaginatedPaymentLinkPaymentsRequest::class => MockResponse::ok(
            linkPaymentsBody()
        ),
        GetPaymentLinkRequest::class => MockResponse::ok(
            molliePaymentLinkBody('pl_first', $link)
        ),
    ]);

    expect(makeGateway($client)->reportOf('pl_first'))->toEqual(
        new PaymentReport('pl_first', $expected)
    );
})->with([
    'archived' => [['archived' => true], PaymentStatus::Canceled],
    'past its expiry' => [
        ['expiresAt' => '2026-01-01T00:00:00+00:00'],
        PaymentStatus::Expired,
    ],
    'not yet expired' => [
        ['expiresAt' => '2999-01-01T00:00:00+00:00'],
        PaymentStatus::Pending,
    ],
]);

it(
    'reports a paid link with the capture of the payment made on it',
    function (): void {
        $client = new MockMollieClient([
            GetPaginatedPaymentLinkPaymentsRequest::class => MockResponse::ok(
                linkPaymentsBody([paidLinkPaymentBody('tr_link', 'pl_first')])
            ),
            // Again on its own: the list carries no refunds.
            GetPaymentRequest::class => MockResponse::ok(
                array_merge(
                    paidLinkPaymentBody(
                        'tr_link',
                        'pl_first',
                        refunds: [refund('re_1', 'refunded', '1.00')]
                    ),
                    [
                        'method' => 'creditcard',
                        'details' => ['cardLabel' => 'Visa'],
                    ]
                )
            ),
        ]);

        expect(makeGateway($client)->reportOf('pl_first'))->toEqual(
            new PaymentReport(
                'pl_first',
                PaymentStatus::Paid,
                [
                    new Movement(EntryKind::Captured, 'tr_link', 250),
                    new Movement(EntryKind::Refunded, 're_1', 100),
                ],
                method: 'creditcard',
                cardLabel: 'Visa'
            )
        );
    }
);

it('reports both captures when a link was paid twice', function (): void {
    // The extra money reads as to give back on the order.
    $client = new MockMollieClient([
        GetPaginatedPaymentLinkPaymentsRequest::class => MockResponse::ok(
            linkPaymentsBody([
                paidLinkPaymentBody('tr_second', 'pl_first'),
                molliePaymentBody('tr_open', 'open'),
                paidLinkPaymentBody('tr_first', 'pl_first'),
            ])
        ),
        GetPaymentRequest::class => new SequenceMockResponse(
            MockResponse::ok(paidLinkPaymentBody('tr_second', 'pl_first')),
            MockResponse::ok(paidLinkPaymentBody('tr_first', 'pl_first'))
        ),
    ]);

    $report = makeGateway($client)->reportOf('pl_first');

    expect($report->status)->toBe(PaymentStatus::Paid);
    expect($report->movements)->toEqual([
        new Movement(EntryKind::Captured, 'tr_second', 250),
        new Movement(EntryKind::Captured, 'tr_first', 250),
    ]);
});

it('leads a payment made on a link back to the link', function (): void {
    $client = new MockMollieClient([
        GetPaymentRequest::class => MockResponse::ok(
            molliePaymentBody('tr_link', 'paid', [
                'paymentLinkId' => 'pl_first',
            ])
        ),
    ]);

    expect(makeGateway($client)->resolvePaymentId('tr_link'))->toBe('pl_first');
});

it('keeps the id of a payment made on no link', function (): void {
    $client = new MockMollieClient([
        GetPaymentRequest::class => MockResponse::ok(
            molliePaymentBody('tr_plain', 'paid')
        ),
    ]);

    expect(makeGateway($client)->resolvePaymentId('tr_plain'))->toBe(
        'tr_plain'
    );
});

it('keeps the id of a payment Mollie does not know', function (): void {
    // The webhook then records it as unknown.
    $client = new MockMollieClient([
        GetPaymentRequest::class => MockResponse::notFound(),
    ]);

    expect(makeGateway($client)->resolvePaymentId('tr_unknown'))->toBe(
        'tr_unknown'
    );
});

it('lets a Mollie failure out of resolvePaymentId', function (): void {
    // The webhook fails and Mollie retries.
    $client = new MockMollieClient([
        GetPaymentRequest::class => MockResponse::error(
            503,
            'Service Unavailable',
            'The Mollie API is temporarily unavailable'
        ),
    ]);

    makeGateway($client)->resolvePaymentId('tr_link');
})->throws(ServiceUnavailableException::class);

it('asks Mollie nothing about an id that is no payment', function (
    string $paymentId
): void {
    // No expected responses: any API call would fail the test loudly.
    expect(
        makeGateway(new MockMollieClient([]))->resolvePaymentId($paymentId)
    )->toBe($paymentId);
})->with(['pl_first', 'free_0123456789abcdef', 'cash_0123456789abcdef']);
