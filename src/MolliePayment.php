<?php

declare(strict_types=1);

namespace Tnt\Mollie;

use dry\Debug;
use dry\log\Log;
use Mollie\Api\Exceptions\MollieException;
use Mollie\Api\Http\Data\Money as MollieMoney;
use Mollie\Api\Resources\Chargeback;
use Mollie\Api\Resources\Payment;
use Mollie\Api\Resources\Refund;
use Mollie\Api\Types\PaymentMethod;
use Mollie\Api\Types\PaymentQuery;
use Oak\Contracts\Config\RepositoryInterface;
use Tnt\Ecommerce\Contracts\OrderInterface;
use Tnt\Ecommerce\Contracts\PaymentGatewayInterface;
use Tnt\Ecommerce\Contracts\TestModeInterface;
use Tnt\Ecommerce\Model\Order;
use Tnt\Ecommerce\Money;
use Tnt\Ecommerce\Payment\EntryKind;
use Tnt\Ecommerce\Payment\Movement;
use Tnt\Ecommerce\Payment\PaymentOutcome;
use Tnt\Ecommerce\Payment\PaymentRedirect;
use Tnt\Ecommerce\Payment\PaymentRefused;
use Tnt\Ecommerce\Payment\PaymentReport;
use Tnt\Ecommerce\Payment\PaymentSettled;
use Tnt\Ecommerce\Payment\PaymentStatus;
use Tnt\Mollie\Contracts\MollieClientFactoryInterface;
use Tnt\Mollie\Contracts\PaysAtDeskInterface;

/**
 * The Mollie gateway on dry-ecommerce's payment ledger: pay() creates the
 * Mollie payment and says so, reportOf() tells what Mollie knows about it:
 * its status, its money and how it was paid. It reports and the package
 * writes — no `payment_id`, no `payment_status`, no events, no redirect.
 * isTestMode() says whether it runs on a Mollie test key.
 * See docs/gateway.md.
 */
class MolliePayment implements PaymentGatewayInterface, TestModeInterface
{
    /**
     * The name every ledger entry is filed under. Never change it: the
     * entries a shop already has would be orphaned.
     */
    private const PROVIDER = 'mollie';

    /**
     * The `mollie.return_order` value that names the order by its uuid in
     * return and cancel URLs, rather than by its guessable row id.
     */
    public const RETURN_ORDER_UUID = 'uuid';

    /**
     * The checkout languages Mollie accepts. A locale outside this list
     * would make Mollie refuse the payment, so it is never sent.
     *
     * @see https://docs.mollie.com/reference/create-payment
     */
    public const LOCALES = [
        'ca_ES',
        'cs_CZ',
        'da_DK',
        'de_AT',
        'de_CH',
        'de_DE',
        'de_LU',
        'el_GR',
        'en_BE',
        'en_GB',
        'en_NL',
        'en_US',
        'es_ES',
        'fi_FI',
        'fr_BE',
        'fr_FR',
        'fr_LU',
        'hu_HU',
        'is_IS',
        'it_IT',
        'lt_LT',
        'lv_LV',
        'nb_NO',
        'nl_BE',
        'nl_NL',
        'pl_PL',
        'pt_PT',
        'sk_SK',
        'sl_SI',
        'sv_SE',
        'tr_TR',
    ];

    /**
     * @param RepositoryInterface $config
     * @param MollieClientFactoryInterface $clients
     */
    public function __construct(
        private RepositoryInterface $config,
        private MollieClientFactoryInterface $clients
    ) {}

    /**
     * @return string
     */
    public function provider(): string
    {
        return self::PROVIDER;
    }

    /**
     * Whether payments run on Mollie's test environment: the configured key
     * is a `test_` one. Read from the key, never asked of Mollie — a shop
     * may ask on every placement. No key is not test mode: cash at the desk
     * still settles without one, and that money is real.
     *
     * @return bool
     */
    public function isTestMode(): bool
    {
        return str_starts_with(
            $this->configuredString('mollie.api_key'),
            'test_'
        );
    }

    /**
     * Create the Mollie payment for an order and answer where the visitor
     * must go. A zero total is settled on the spot, like NullPayment, and so
     * is cash at the desk; the desk's terminal gets a point-of-sale payment.
     *
     * @param OrderInterface $order
     * @return PaymentOutcome
     *
     * @throws \Random\RandomException If the system has no secure randomness.
     */
    public function pay(OrderInterface $order): PaymentOutcome
    {
        // Free beats cash: a €0 order at the desk files no method either.
        if ($order->getTotal() <= 0) {
            return $this->settleOnTheSpot('free', 0);
        }

        $desk =
            $order instanceof PaysAtDeskInterface
                ? $order->getDeskPayment()
                : null;

        // The money is in the till; Mollie never hears of it, so nothing
        // about it can be refunded through Mollie.
        if ($desk === DeskPayment::Cash) {
            return $this->settleOnTheSpot(
                'cash',
                $order->getTotal(),
                DeskPayment::Cash->value
            );
        }

        $atTerminal = $desk === DeskPayment::Terminal;

        // The return URL and description need the package's model; the
        // package only ever places those.
        if (!$order instanceof Order) {
            $this->debugLog('Payment refused: not the package order model', [
                'order_class' => $order::class,
            ]);

            return new PaymentRefused();
        }

        $terminalId = $atTerminal
            ? $this->configuredString('mollie.terminal_id')
            : '';

        if ($atTerminal && $terminalId === '') {
            $this->debugLog('Payment refused: no terminal configured', [
                'order_id' => (int) $order->id,
            ]);

            return new PaymentRefused();
        }

        try {
            // Built here, not injected, so a bad API key fails inside this try.
            $mollie = $this->clients->make();

            $payload = $atTerminal
                ? $this->terminalPayload($order, $terminalId)
                : $this->onlinePayload($order);

            $this->debugLog('Creating payment', [
                'order_id' => (int) $order->id,
                'payload' => $this->withoutPersonalData($payload),
            ]);

            $molliePayment = $mollie->payments->create($payload);
        } catch (MollieException $exception) {
            // The root of every Mollie failure; see docs/gateway.md.
            $this->debugLog('Payment refused by Mollie', [
                'order_id' => (int) $order->id,
                'exception' => $exception,
            ]);

            return new PaymentRefused();
        }

        if ($atTerminal) {
            // A terminal payment has no checkout: the cashier waits on the
            // shop's own return page while the customer pays on the device.
            $this->debugLog('Terminal payment created', [
                'order_id' => (int) $order->id,
                'payment_id' => $molliePayment->id,
            ]);

            return new PaymentRedirect(
                $molliePayment->id,
                $this->returnUrl($order)
            );
        }

        $checkoutUrl = $molliePayment->getCheckoutUrl();

        if ($checkoutUrl === null) {
            // Nowhere to send the visitor: as dead as a refused payment.
            $this->debugLog('Payment refused: no checkout url', [
                'order_id' => (int) $order->id,
                'payment_id' => $molliePayment->id,
                'status' => $this->mollieStatus($molliePayment),
            ]);

            return new PaymentRefused($molliePayment->id);
        }

        $this->debugLog('Payment created', [
            'order_id' => (int) $order->id,
            'payment_id' => $molliePayment->id,
            'checkout_url' => $checkoutUrl,
        ]);

        return new PaymentRedirect($molliePayment->id, $checkoutUrl);
    }

    /**
     * What Mollie's API says about a payment now — never the webhook body,
     * which carries only the id. The whole story every time: the ledger
     * writes only what it does not hold yet.
     *
     * Failures are deliberately not caught here: the webhook wants them, so
     * the host can answer non-2xx and Mollie retries for hours.
     *
     * @param string $paymentId
     * @return PaymentReport
     *
     * @throws MollieException When Mollie cannot be reached or does not know
     *                         the payment, or the API key is not usable.
     * @throws \Tnt\Ecommerce\NotAnAmount If Mollie's amounts are unreadable.
     */
    public function reportOf(string $paymentId): PaymentReport
    {
        // Refunds and chargebacks ride along in the one call. A list, not
        // Mollie's comma string: the SDK drops the string without a word.
        $payment = $this->clients->make()->payments->get($paymentId, [
            'embed' => [
                PaymentQuery::EMBED_REFUNDS,
                PaymentQuery::EMBED_CHARGEBACKS,
            ],
        ]);

        $report = new PaymentReport(
            $payment->id,
            $this->statusFor($payment),
            $this->movementsOf($payment),
            method: $this->methodOf($payment),
            cardLabel: $this->cardLabelOf($payment)
        );

        $this->debugLog('Payment reported', [
            'payment_id' => $report->paymentId,
            'mollie_status' => $this->mollieStatus($payment),
            'status' => $report->status->value,
            'method' => $report->method,
            'card_label' => $report->cardLabel,
            'movements' => array_map(
                fn(Movement $movement): array => [
                    'kind' => $movement->kind->value,
                    'reference' => $movement->reference,
                    'amount' => $movement->amount,
                ],
                $report->movements
            ),
        ]);

        return $report;
    }

    /**
     * A payment Mollie never sees (a zero total, cash at the desk): a capture
     * of the amount under a minted id, unique per placement so a
     * re-placement is an attempt of its own.
     *
     * @param string $prefix
     * @param int $amount
     * @param string|null $method
     * @return PaymentSettled
     *
     * @throws \Random\RandomException If the system has no secure randomness.
     */
    private function settleOnTheSpot(
        string $prefix,
        int $amount,
        ?string $method = null
    ): PaymentSettled {
        $paymentId = $prefix . '_' . bin2hex(random_bytes(8));

        return new PaymentSettled(
            new PaymentReport(
                $paymentId,
                PaymentStatus::Paid,
                [new Movement(EntryKind::Captured, $paymentId, $amount)],
                method: $method
            )
        );
    }

    /**
     * What Mollie is sent for an online payment. A null option is left out
     * by the SDK, so Mollie's default holds.
     *
     * @param Order $order
     * @return array<string, mixed>
     */
    private function onlinePayload(Order $order): array
    {
        return [
            ...$this->commonPayload($order),
            'redirectUrl' => $this->returnUrl($order),
            'cancelUrl' => $this->cancelUrl($order),
            'locale' => $this->locale(),
            'method' => $this->methods(),
            'billingAddress' => $this->billingAddress($order),
        ];
    }

    /**
     * What Mollie is sent for a payment on the desk's terminal. Mollie pushes
     * it to the device; there is no checkout to return from or cancel.
     *
     * @param Order $order
     * @param string $terminalId
     * @return array<string, mixed>
     *
     * @see https://docs.mollie.com/reference/create-payment
     */
    private function terminalPayload(Order $order, string $terminalId): array
    {
        return [
            ...$this->commonPayload($order),
            'method' => DeskPayment::Terminal->value,
            // Not a named field of the SDK's request: it passes unknown keys
            // through to Mollie as they are.
            'terminalId' => $terminalId,
        ];
    }

    /**
     * What every Mollie payment is sent: the money, the reference, where to
     * report and which order it is for.
     *
     * @param Order $order
     * @return array<string, mixed>
     */
    private function commonPayload(Order $order): array
    {
        return [
            'amount' => [
                'currency' => 'EUR',
                // The order's money is integer cents; Mollie wants '12.50'
                // strings.
                'value' => Money::toDecimal($order->getTotal()),
            ],
            'description' => (string) $order->order_id,
            'webhookUrl' => $this->configuredString('mollie.webhook_url'),
            'metadata' => [
                'order_id' => (int) $order->id,
                'reference' => (string) $order->order_id,
            ],
        ];
    }

    /**
     * Mollie's status in the package's words. Never Refunded or
     * PartiallyRefunded: whether money went back is the ledger's arithmetic
     * over the movements.
     *
     * @param Payment $payment
     * @return PaymentStatus
     */
    private function statusFor(Payment $payment): PaymentStatus
    {
        return match (true) {
            // Mollie keeps a refunded or charged-back payment on paid.
            $payment->isPaid() => PaymentStatus::Paid,
            $payment->isFailed() => PaymentStatus::Failed,
            $payment->isCanceled() => PaymentStatus::Canceled,
            $payment->isExpired() => PaymentStatus::Expired,
            // open, pending — and authorized, where the money is only
            // reserved and a capture can still fail or be voided.
            default => PaymentStatus::Pending,
        };
    }

    /**
     * Every money movement Mollie knows of for the payment.
     *
     * @param Payment $payment
     * @return list<Movement>
     *
     * @throws \Tnt\Ecommerce\NotAnAmount If Mollie's amounts are unreadable.
     */
    private function movementsOf(Payment $payment): array
    {
        $movements = [];

        // A paid report must carry its capture: the ledger decides paid
        // from the money, not from the word.
        if ($payment->isPaid()) {
            $movements[] = new Movement(
                EntryKind::Captured,
                $payment->id,
                $this->cents($payment->amount)
            );
        }

        /** @var iterable<Refund> $refunds */
        $refunds = $payment->_embedded->refunds ?? [];

        foreach ($refunds as $refund) {
            $kind = $this->refundKind($refund);

            if ($kind !== null) {
                $movements[] = new Movement(
                    $kind,
                    $refund->id,
                    $this->cents($refund->amount)
                );
            }
        }

        /** @var iterable<Chargeback> $chargebacks */
        $chargebacks = $payment->_embedded->chargebacks ?? [];

        foreach ($chargebacks as $chargeback) {
            $amount = $this->cents($chargeback->amount);

            // Still reported once reversed: the reversal needs it.
            $movements[] = new Movement(
                EntryKind::Chargeback,
                $chargeback->id,
                $amount
            );

            if ($chargeback->reversedAt !== null) {
                $movements[] = new Movement(
                    EntryKind::ChargebackReversed,
                    $chargeback->id,
                    $amount
                );
            }
        }

        return $movements;
    }

    /**
     * Mollie's id for the method the payment was paid with (`bancontact`,
     * `creditcard`), or null while the visitor has not picked one. The SDK
     * hands an enum, or the raw string for a method it does not know.
     *
     * @param Payment $payment
     * @return string|null
     */
    private function methodOf(Payment $payment): ?string
    {
        $method = $payment->method;

        if ($method instanceof PaymentMethod) {
            return $method->value;
        }

        return is_string($method) && $method !== '' ? $method : null;
    }

    /**
     * The card's brand ("Mastercard"), which Mollie names in the details of
     * a paid card payment; else null.
     *
     * @param Payment $payment
     * @return string|null
     */
    private function cardLabelOf(Payment $payment): ?string
    {
        $label = $payment->details->cardLabel ?? null;

        return is_string($label) && $label !== '' ? $label : null;
    }

    /**
     * What a refund counts as, or null while it moved no money. Queued and
     * pending can still be canceled; canceled never happened. A failed one
     * is reported as reversed even if its refund was never seen — the
     * ledger drops a reversal whose counterpart it does not hold.
     *
     * @param Refund $refund
     * @return EntryKind|null
     */
    private function refundKind(Refund $refund): ?EntryKind
    {
        return match (true) {
            $refund->isProcessing(),
            $refund->isTransferred()
                => EntryKind::Refunded,
            $refund->isFailed() => EntryKind::RefundReversed,
            default => null,
        };
    }

    /**
     * A Mollie amount read as integer cents — the package's money.
     * Absent amounts (Mollie omits the zero ones) read as nothing.
     *
     * @param MollieMoney|null $amount
     * @return int
     *
     * @throws \Tnt\Ecommerce\NotAnAmount If the value is not an exact amount.
     */
    private function cents(?MollieMoney $amount): int
    {
        return $amount === null ? 0 : Money::fromDecimal($amount->value);
    }

    /**
     * The configured return page with the order appended as `order=`, so
     * the page can find the order whose state it renders. Identification,
     * not authentication — the page still decides who may see what.
     *
     * @param Order $order
     * @return string
     */
    private function returnUrl(Order $order): string
    {
        return $this->withOrder(
            $this->configuredString('mollie.redirect_url'),
            $order
        );
    }

    /**
     * The configured cancel page, as the return page has it, or else the
     * return page itself with `canceled=1`, so it can tell a visitor who
     * clicked cancel apart. Either way the webhook, not the page, decides
     * the payment's state.
     *
     * @param Order $order
     * @return string
     */
    private function cancelUrl(Order $order): string
    {
        $url = $this->configuredString('mollie.cancel_url');

        return $url === ''
            ? $this->returnUrl($order) . '&canceled=1'
            : $this->withOrder($url, $order);
    }

    /**
     * The configured checkout language, or null: left out, Mollie goes by
     * the browser. `mollie.locale` is one locale, or a map from the page's
     * language (`Response::$language`) to one. Anything Mollie would refuse
     * is left out too — a wrong locale must not cost the payment.
     *
     * @return string|null
     */
    private function locale(): ?string
    {
        $configured = $this->config->get('mollie.locale');

        $locale = is_array($configured)
            ? $configured[(string) \dry\http\Response::$language] ?? null
            : $configured;

        return in_array($locale, self::LOCALES, true) ? $locale : null;
    }

    /**
     * The configured payment methods, or null: left out, Mollie offers
     * every method the profile has enabled. One method skips Mollie's
     * selection screen; a list narrows it. Not checked against Mollie's
     * vocabulary — which methods exist is the profile's business.
     *
     * @return string|list<string>|null
     */
    private function methods(): string|array|null
    {
        $configured = $this->config->get('mollie.methods');

        if (is_string($configured)) {
            $configured = [$configured];
        }

        if (!is_array($configured)) {
            return null;
        }

        $methods = array_values(
            array_filter(
                $configured,
                fn($method): bool => is_string($method) && $method !== ''
            )
        );

        return match (count($methods)) {
            0 => null,
            1 => $methods[0],
            default => $methods,
        };
    }

    /**
     * The order's frozen identity and billing address, so Mollie's checkout
     * knows who pays — bank transfer mails its instructions to the email.
     * Each field goes only if Mollie would take it, and the address only
     * with what Mollie requires of one: an email, or a whole postal address;
     * else null. A badly typed order must not cost the payment.
     *
     * @param Order $order
     * @return array<string, string>|null
     */
    private function billingAddress(Order $order): ?array
    {
        $email = filter_var(trim($order->getEmail()), FILTER_VALIDATE_EMAIL);
        $postal = $this->postalAddress($order);

        if ($email === false && $postal === null) {
            return null;
        }

        return array_filter(
            [
                'givenName' => $this->personName($order->getFirstName()),
                'familyName' => $this->personName($order->getLastName()),
                'organizationName' => trim($order->getCompanyName()),
                'email' => $email,
                'streetAndNumber' => $postal['streetAndNumber'] ?? null,
                'streetAdditional' => $postal['streetAdditional'] ?? null,
                'postalCode' => $postal['postalCode'] ?? null,
                'city' => $postal['city'] ?? null,
                'country' => $postal['country'] ?? null,
            ],
            fn($value): bool => is_string($value) && $value !== ''
        );
    }

    /**
     * The billing address in Mollie's fields, or null unless it is whole:
     * street, postal code, city and an ISO 3166-1 alpha-2 country.
     *
     * @param Order $order
     * @return array<string, string>|null
     */
    private function postalAddress(Order $order): ?array
    {
        $billing = $order->getBillingAddress();

        $street = trim($billing->getStreet() . ' ' . $billing->getNumber());
        $postalCode = trim($billing->getPostalCode());
        $city = trim($billing->getCity());
        $country = strtoupper(trim($billing->getCountry()));

        if (
            $street === '' ||
            $postalCode === '' ||
            $city === '' ||
            preg_match('/^[A-Z]{2}$/', $country) !== 1
        ) {
            return null;
        }

        return [
            'streetAndNumber' => $street,
            'streetAdditional' => trim($billing->getBox()),
            'postalCode' => $postalCode,
            'city' => $city,
            'country' => $country,
        ];
    }

    /**
     * A name as Mollie takes one — two characters at least, not only
     * digits — or ''.
     *
     * @param string $name
     * @return string
     */
    private function personName(string $name): string
    {
        $name = trim($name);

        return mb_strlen($name) >= 2 && !ctype_digit($name) ? $name : '';
    }

    /**
     * A URL with the order appended as `order=`: its row id, or with
     * `mollie.return_order` set to `uuid` its uuid — the id is a count of the
     * shop's orders and can be guessed. See docs/gateway.md#3-the-return-page.
     *
     * @param string $url
     * @param Order $order
     * @return string
     */
    private function withOrder(string $url, Order $order): string
    {
        return $url .
            (str_contains($url, '?') ? '&' : '?') .
            'order=' .
            rawurlencode($this->orderRef($order));
    }

    /**
     * What a return or cancel URL names the order by: its uuid when
     * `mollie.return_order` asks for it and the order has one, else its row
     * id. An order without a uuid (a row inserted by hand) still gets a
     * return page that finds it, and a value other than `uuid` is logged —
     * a typo must not quietly bring back guessable URLs unnoticed.
     *
     * @param Order $order
     * @return string
     */
    private function orderRef(Order $order): string
    {
        $returnOrder = $this->configuredString('mollie.return_order');
        $rowId = (string) (int) $order->id;

        if ($returnOrder === '') {
            return $rowId;
        }

        if ($returnOrder !== self::RETURN_ORDER_UUID) {
            $this->debugLog('Unknown return_order, using the row id', [
                'return_order' => $returnOrder,
            ]);

            return $rowId;
        }

        $uuid = $order->uuid;

        if (!is_string($uuid) || $uuid === '') {
            $this->debugLog('Order has no uuid, using the row id', [
                'order' => $rowId,
            ]);

            return $rowId;
        }

        return $uuid;
    }

    /**
     * The payload as it may be logged: the billing address only by the
     * fields it carries, never their values.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function withoutPersonalData(array $payload): array
    {
        if (is_array($payload['billingAddress'] ?? null)) {
            $payload['billingAddress'] = array_keys($payload['billingAddress']);
        }

        return $payload;
    }

    /**
     * Mollie's own word for the payment's status, as it may be logged: the
     * SDK hands an enum, or the raw string for a status it does not know.
     *
     * @param Payment $payment
     * @return string
     */
    private function mollieStatus(Payment $payment): string
    {
        return is_string($payment->status)
            ? $payment->status
            : $payment->status->value;
    }

    /**
     * Extra logging to the app log while dry's debug mode is on. A log that
     * cannot be written must not cost the payment, so its failure is
     * dropped — in debug mode dry's Log throws for a missing logger.
     *
     * @param string $message
     * @param array<string, mixed> $context
     * @return void
     */
    private function debugLog(string $message, array $context = []): void
    {
        if (!Debug::enabled()) {
            return;
        }

        try {
            Log::default_info('Mollie: ' . $message, $context);
        } catch (\Throwable) {
            // Logging is best effort; see above.
        }
    }

    /**
     * A string from configuration (a URL, the terminal id), or '' when unset.
     *
     * @param string $key
     * @return string
     */
    private function configuredString(string $key): string
    {
        $configured = $this->config->get($key);

        return is_string($configured) ? $configured : '';
    }
}
