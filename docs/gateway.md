# The gateway

How dry-mollie sits on dry-ecommerce's payment ledger, and the three
things a project wires. Background: dry-ecommerce's `docs/payment.md`,
whose "Writing a gateway" guide this package is the worked proof of.

## Report, don't write

dry-ecommerce keeps an append-only payment ledger, and derives an order's
money and its `payment_status` from it. The rule for a gateway is **it
reports, the package writes**. `MolliePayment` never writes `payment_id`
or `payment_status`, never dispatches a payment event, never touches a
table and never redirects. It answers two questions, and the package turns
the answers into ledger entries:

- what did `pay()` do?
- what does Mollie say about this payment now?

Every entry is filed under `provider()`, which is `'mollie'`. Never change
it: the entries a shop already has would be orphaned.

## What the package does

`MolliePayment` implements `PaymentGatewayInterface`, and
`TestModeInterface` so a shop can tell its test orders apart; see
[Test mode](#test-mode). It also implements dry-ecommerce's three optional
payment contracts: `SupplementsPaymentInterface`, so a shop can charge the
balance due of an edited order
([Paying the balance due](#paying-the-balance-due)),
`ResolvesPaymentIdInterface`,
so the webhook finds that payment, and `CancelsPaymentInterface`, so an
abandoned attempt really stops taking money
([Withdrawing a payment](#withdrawing-a-payment)).

- **`pay($order)`** creates the Mollie payment and answers with a
  `PaymentOutcome`. The payment is for **what the order still owes**: its
  total less what a voucher already paid toward it
  (`Order::getOutstanding()`), from integer cents
  (`Money::toDecimal()`). It gets the order reference as description, and
  the configured return, webhook and cancel URLs. It also tells
  Mollie's checkout the order's id and reference (as `metadata`), who
  pays, and — when configured — the language and payment methods; see
  [Checkout options](#checkout-options). It is a payment of the Payments
  API, without order lines.

    | What happened                                 | `pay()` answers                      |
    | --------------------------------------------- | ------------------------------------ |
    | Mollie created a payment with a checkout      | `PaymentRedirect($id, $checkoutUrl)` |
    | Nothing is due (a zero total, or a voucher's) | `PaymentSettled` (below)             |
    | Mollie created a payment with no checkout     | `PaymentRefused($id)`                |
    | Anything that threw a `MollieException`       | `PaymentRefused()`                   |

    On a redirect, the package records the attempt, points `payment_id` at
    it and sends the visitor to Mollie. On a refusal, the order reads
    `failed`, stays re-placeable, and the visitor still has their basket.

    **Nothing due** never reaches Mollie: a zero total, or a voucher that
    paid the whole total. It is settled on the spot, like `NullPayment`: a
    `Paid` report with one €0 `captured` movement, under a payment id
    minted per placement (`free_…`). The package counts a €0 capture as
    paid. Nothing redirects after a settlement: `Cart::place()` returns the
    order and the project's controller sends the visitor to its thank-you
    page.

    An order model other than dry-ecommerce's `Order` has no balance, and
    is charged its total.

    Every failure to create the payment is refused the same way:

    | What went wrong                     | Mollie's exception                                           |
    | ----------------------------------- | ------------------------------------------------------------ |
    | Mollie refuses the payment (4xx)    | `ValidationException`, `NotFoundException`, … `ApiException` |
    | Mollie is down (503)                | `ServiceUnavailableException` → `ServerException`            |
    | The request times out (408)         | `RequestTimeoutException` → `NetworkRequestException`        |
    | The connection never lands          | `RetryableNetworkRequestException`                           |
    | The API key is missing or malformed | `InvalidAuthenticationException`                             |

    The catch is on `MollieException`, the root of every class in that
    column — not on `ApiException`, which in `mollie-api-php` v4 means only
    "the API answered with an error", and so covers the first row alone.
    None of them may escape: a refusal is an outcome, and a throw out of
    `pay()` would leave a placed order pending with nobody on the way to
    pay it.

    That is also why the client is **built inside** `pay()`, through
    `MollieClientFactoryInterface`, rather than injected: `setApiKey()`
    refuses a key that is not `test_`/`live_` by throwing, and an injected
    client would throw that while the container assembles the gateway —
    out of reach of any `catch` the gateway could write.

    One of those failures is slow. A dropped connection is _retryable_, so
    the Mollie client sleeps out its backoff before giving up — and it
    does that inside `pay()`, with a visitor watching a checkout that has
    not answered yet. The budget is configurable for that reason; see
    [Retries](#retries).

- **`reportOf($paymentId)`** asks Mollie's API about the payment — never
  the webhook body, which carries only the id — and answers with a
  `PaymentReport`: a status, every money movement Mollie knows of, and how
  the payment was paid.

    **The status** is Mollie's view of the payment:

    | Mollie says                     | Status     |
    | ------------------------------- | ---------- |
    | `paid`                          | `Paid`     |
    | `failed`                        | `Failed`   |
    | `canceled`                      | `Canceled` |
    | `expired`                       | `Expired`  |
    | `open`, `pending`, `authorized` | `Pending`  |

    `authorized` maps to pending deliberately: the money is only reserved,
    and a capture can still fail or be voided — Mollie sends another
    webhook when it settles into `paid`.

    The gateway never answers `Refunded` or `PartiallyRefunded`. Mollie
    keeps a refunded or charged-back payment on `paid`, and whether an
    order is refunded is arithmetic the ledger does over the movements.

    **The movements**, all in cents through `Money::fromDecimal()`, each
    under Mollie's own id for it:

    | Mollie has                               | Movement                                   |
    | ---------------------------------------- | ------------------------------------------ |
    | a `paid` payment                         | `captured`, reference `tr_…`               |
    | a refund `processing` or `refunded`      | `refunded`, reference `re_…`               |
    | a refund `failed`                        | `refund_reversed`, reference `re_…`        |
    | a refund `queued`, `pending`, `canceled` | nothing — no money moved                   |
    | a chargeback                             | `chargeback`, reference `chb_…`            |
    | a chargeback with `reversedAt`           | also `chargeback_reversed`, same reference |

    A `Paid` report always carries its capture: the ledger decides "paid"
    from the money, not from the word. A reversed chargeback keeps its
    `chargeback` movement, because the reversal needs its counterpart. A
    failed refund is reported as reversed even if its refund was never
    seen; the ledger drops a reversal whose counterpart it does not hold.

    Refunds and chargebacks come embedded in the one `GET`
    (`embed=refunds,chargebacks`). Pass the embeds to the SDK as a list:
    `mollie-api-php` drops a comma string without a word.

    **How it was paid** goes along as the report's `method` and
    `cardLabel`:

    | Mollie has                                 | Report                                                    |
    | ------------------------------------------ | --------------------------------------------------------- |
    | `method` (`bancontact`, `creditcard`, …)   | `method`, Mollie's own id — one the SDK does not know too |
    | `details.cardLabel` (`Mastercard`, …)      | `cardLabel`                                               |
    | no method yet (the visitor has not chosen) | both `null`                                               |

    dry-ecommerce keeps them on the `captured` entry, so they count only
    once the payment is paid, and reads them back with
    `$order->getPaymentMethod()` and `getPaymentCardLabel()`. A free order's
    settlement reports no method: dry-ecommerce reads its €0 capture as
    `free`. See dry-ecommerce's `docs/payment.md`, "How it was paid".

    **It reports everything, every time.** The ledger deduplicates on
    `(provider, kind, reference)` and writes only what it does not hold
    yet. A replayed webhook writes nothing, a late `expired` after the
    money arrived is recorded and outranked by the capture, and a refund
    still lands after `paid`. The gateway never remembers what it reported
    before.

    Unlike `pay()`, `reportOf()` **lets Mollie's failures out**. The
    webhook wants them: the host answers non-2xx, and Mollie retries for
    hours. Catching them here would answer 200 to a question that was
    never asked.

    A payment link's id (`pl_…`) is reported through the payments made on
    it; see [Paying the balance due](#paying-the-balance-due).

**Re-placement:** `Cart::place()` on a failed, canceled or expired order
calls `pay()` again. That is a fresh Mollie payment, and the new attempt
becomes the order's current one. The old attempt's entries stay, and a
late webhook for it still finds the order through the ledger: if that old
payment gets paid after all, its capture counts.

## Paying the balance due

A paid order whose total rose since has a balance due. dry-ecommerce's
`PaymentLedger::startSupplement($order, $gateway)` charges it, beside the
order's first payment, through the gateway's **`supplement($order, $cents)`**
(dry-ecommerce `docs/payment.md`, "Paying the balance due"). The order keeps
reading `paid` throughout.

`supplement()` creates a Mollie **payment link** (`pl_…`), not a payment: a
link lives until it is paid or withdrawn, so the shop can send it to the
customer by mail as well as redirect to it.

| The link gets    | From                                                          |
| ---------------- | ------------------------------------------------------------- |
| `amount`         | `$cents`, the balance due                                     |
| `description`    | the order reference, as `pay()` sends                         |
| `redirectUrl`    | the return page `pay()` uses, `?order=` appended              |
| `webhookUrl`     | `mollie.webhook_url`, left out when not configured            |
| `allowedMethods` | `mollie.methods` as a list (one method is a list of one)      |
| no `expiresAt`   | it lives until paid or withdrawn                              |
| no `metadata`    | Mollie's links do not take it; the description is the pointer |

| What happened                           | `supplement()` answers                    |
| --------------------------------------- | ----------------------------------------- |
| Mollie created the link                 | `PaymentRedirect($plId, $linkPage)`       |
| Mollie created a link with no page      | `PaymentRefused($plId)`                   |
| Anything that threw a `MollieException` | `PaymentRefused()`                        |
| An order model other than the package's | `PaymentRefused()`, without asking Mollie |

The ledger files the attempt under the link's `pl_…` id. A refusal leaves
the order `paid`; the shop decides what to do about the balance due.

**A supplement is always online.** It is never cash or the desk's terminal,
whatever the order's `getDeskPayment()` says: money taken at the desk for a
balance due is the shop's to record (dry-ecommerce's `receive()`).

### The webhook finds the link

The customer pays through the link, and Mollie posts the webhook the id of
the payment that made: a `tr_…`, not the link's `pl_…`. The ledger knows
nothing of that id, so dry-ecommerce's `PaymentWebhook` asks the gateway's
**`resolvePaymentId($id)`**, which asks Mollie for the payment and answers
the link it was made through:

| Mollie posts                  | `resolvePaymentId()` answers         |
| ----------------------------- | ------------------------------------ |
| a `tr_…` made through a link  | the link's `pl_…` (`paymentLinkId`)  |
| a `tr_…` made through no link | the posted id                        |
| a `tr_…` Mollie does not know | the posted id: recorded as unknown   |
| any other id                  | the posted id, without asking Mollie |
| Mollie cannot be asked        | the exception, so Mollie retries     |

The webhook asks only for an id the ledger does not know, so an ordinary
payment costs no extra call. **The route does not change**: the same
`mollie-webhook/` handler as below. An id nobody knows now costs one `GET`
before the 404.

### reportOf() a link

`reportOf('pl_…')` reports the link, under its own id, through the payments
made on it:

| The link has                      | Report                                           |
| --------------------------------- | ------------------------------------------------ |
| a `paid` payment                  | `Paid`, its capture and refunds and chargebacks  |
| two `paid` payments               | `Paid`, both captures: the extra is to give back |
| no paid payment, archived         | `Canceled`                                       |
| no paid payment, past `expiresAt` | `Expired`                                        |
| no paid payment, otherwise        | `Pending`                                        |

Each paid payment is reported as a payment is above: a capture under its own
`tr_…` reference, its refunds and chargebacks, all fetched with the payment
itself. The method and card label are the first paid payment's Mollie
lists. A payment that failed on the link's page leaves the link to pay
with, so it ends nothing: the link stays pending.

## Withdrawing a payment

dry-ecommerce **abandons** the payment under way before it starts another:
`restart()` (paying a failed order again), a second `startSupplement()`, and
`abandon()` itself. Through `CancelsPaymentInterface` it asks the gateway
bound to the ledger to withdraw it, and applies what **`cancel($id)`**
reports (dry-ecommerce `docs/payment.md`, "Abandoning an attempt"):

| The attempt is                                 | `cancel()` does                  | and reports                    |
| ---------------------------------------------- | -------------------------------- | ------------------------------ |
| a `tr_…` Mollie calls `isCancelable`           | cancels it at Mollie             | `Canceled`                     |
| a `tr_…` paid, ended, or no longer cancelable  | nothing                          | as `reportOf()` would          |
| a `pl_…` still open                            | archives it (`archived: true`)   | `reportOf('pl_…')`: `Canceled` |
| a `pl_…` paid, archived or expired             | nothing                          | `reportOf('pl_…')`             |
| Mollie refuses the cancel or the archive (422) | nothing — it got somewhere first | as `reportOf()` would          |
| an id Mollie does not know (404)               | nothing                          | `null`: the ledger abandons it |
| `free_…`, `cash_…`, any other id               | nothing, without asking Mollie   | `null`                         |
| Mollie cannot be asked                         | nothing                          | the exception                  |

Paid meanwhile lands as paid, with its capture. A `tr_…` the customer is
already paying at the bank is no longer cancelable: it reports `pending`,
the ledger records it abandoned, and its money still lands if it comes.
The same goes for a payment still under way on a link that was archived.

Mollie's update of a link asks its description again, so `cancel()` sends
the link's own along with `archived`. The SDK's `PaymentLink::archive()`
leaves it out and cannot be used.

An exception from `cancel()` writes nothing and leaves the attempt live:
**a Mollie outage now fails `restart()` and `startSupplement()`**, where
before they abandoned the attempt on the ledger alone.

## At the desk

A shop that takes orders at its desk can have the gateway take the money
there too. dry-ecommerce hands `pay()` nothing but the order, so the order
says how: its model implements `Tnt\Mollie\Contracts\PaysAtDeskInterface`,
whose `getDeskPayment()` answers a `Tnt\Mollie\DeskPayment`, or `null` for
an ordinary online payment. An order model without the interface always
pays online.

| `getDeskPayment()`                        | `pay()` answers                                            |
| ----------------------------------------- | ---------------------------------------------------------- |
| `DeskPayment::Cash`                       | `PaymentSettled`: paid on the spot, method `cash`          |
| `DeskPayment::Terminal`                   | `PaymentRedirect($id, <return page>)`, once Mollie took it |
| `DeskPayment::Terminal`, no `terminal_id` | `PaymentRefused()`, without asking Mollie                  |

- **Cash** settles like a zero total: a `Paid` report with one `captured`
  movement of what is due (the total less a voucher's part), under a
  payment id minted per placement
  (`cash_…`), reported with the method `cash`. Mollie never hears of it,
  so a cash order cannot be refunded through Mollie: the money goes back
  over the counter. A cash order with nothing due settles as free, with
  no method.
- **The terminal** gets a Mollie point-of-sale payment (`pointofsale`, on
  the `terminalId` from `mollie.terminal_id`) with the amount due,
  description, metadata and webhook of an online one, and no return,
  cancel, locale or billing details — Mollie pushes it to the device and
  there is no checkout. The cashier is sent to the return page with the
  order (the same `redirect_url`, `?order=<id>` or `<uuid>`) to wait there while the
  customer pays; the webhook settles it as it settles any payment, and
  the capture carries the method `pointofsale` and the card's brand.
  A terminal payment the customer cancels or that times out reports
  `canceled` or `expired`, and the order is re-placeable as after any
  failed payment.

A [supplement](#paying-the-balance-due) is never charged at the desk:
`supplement()` always makes an online payment link.

## What the project wires

### 1. Configuration — `config/mollie.php`

```php
return [
    // test_... or live_... — from the environment, never committed.
    'api_key' => getenv('MOLLIE_API_KEY'),

    // The return page (below). The gateway appends ?order=<id> — or
    // &order=<id> when the URL already carries a query; <uuid> instead of
    // <id> with return_order below.
    'redirect_url' => \dry\abs_url('checkout/return/'),

    // Optional: 'uuid' (MolliePayment::RETURN_ORDER_UUID) appends the
    // order's uuid instead of its row id — to the return and the cancel
    // page alike; an order without one keeps its row id. Any other value
    // is ignored and, in debug mode, logged. See the return page below.
    'return_order' => 'uuid',

    // Optional: where a visitor who cancels on Mollie's checkout lands,
    // ?order=<id> appended the same way. Left out, they land on
    // redirect_url with &canceled=1. See the return page below.
    'cancel_url' => \dry\abs_url('cart/'),

    // The one webhook route (below), as Mollie must reach it from
    // outside. On a local environment this needs a tunnel — Mollie
    // cannot post to localhost.
    'webhook_url' => \dry\abs_url('mollie-webhook/'),

    // Optional; see Checkout options below. One Mollie locale, or a map
    // from the page language to one.
    'locale' => ['nl' => 'nl_BE', 'fr' => 'fr_BE', 'en' => 'en_GB'],

    // Optional; see Checkout options below. One method, or a list.
    'methods' => ['bancontact', 'creditcard', 'ideal'],

    // Optional; the Mollie terminal at the desk (term_...). Only an order
    // paying on the terminal needs it; see At the desk above.
    'terminal_id' => getenv('MOLLIE_TERMINAL_ID'),

    // Optional; see Retries below. These are the defaults.
    'retries' => 5,
    'retry_delay_ms' => 1000,
];
```

And point dry-ecommerce at the gateway:

```php
// config/ecommerce.php
'payment' => \Tnt\Mollie\MolliePayment::class,
```

The service provider (register `\Tnt\Mollie\MollieServiceProvider` after
`EcommerceServiceProvider`) binds `MollieClientFactoryInterface`, and
`MollieApiClient` through it for project code that wants the client
itself; dry-ecommerce's provider sees the gateway implements
`PaymentGatewayInterface` and binds the webhook plumbing.

Note that resolving `MollieApiClient` from the container is what validates
the key, so a bad one throws there — the gateway goes through the factory
precisely to keep that throw inside `pay()`.

#### Checkout options

What Mollie's checkout page shows. All of it is optional, and none of it
may cost the payment: a value Mollie would refuse is left out rather than
sent, so a typo falls back to Mollie's default instead of refusing every
checkout.

- **`locale`** — the checkout's language. One Mollie locale (`'nl_BE'`),
  or a map from the page language (`\dry\http\Response::$language`) to
  one, for a site in several languages. Mollie only takes its own list —
  `nl_BE`, not `nl` or `nl-BE`; see `MolliePayment::LOCALES`. Unset, not
  in the map, or not on that list: no locale is sent and Mollie goes by
  the browser.
- **`methods`** — the payment methods on offer. One method (`'bancontact'`)
  sends the visitor straight to it, skipping Mollie's selection screen; a
  list narrows the selection to those. Unset: every method the Mollie
  profile has enabled. These are **not** checked: which methods exist is
  the profile's business, so test the list against the profile, as a
  method it has not enabled can make Mollie refuse the payment.

Two more go along on every payment, with nothing to configure:

- **`metadata`** — the order's row id and reference, so a payment in
  Mollie's dashboard leads back to its order.
- **`billingAddress`** — who pays, from what the order froze: first and
  last name, company, email and the billing address. Mollie prefills its
  checkout with it, and bank transfer mails its payment instructions to
  the email. Each field goes only if Mollie would take it (names of two
  characters or more, a valid email, a whole address with an ISO 3166-1
  alpha-2 country such as `BE`); the address goes only with an email or a
  whole postal address, because Mollie refuses one with neither.

#### Retries

`retries` and `retry_delay_ms` set what a **dropped connection** costs
before the client gives up. Only that one failure is retried — a refusal,
a 503 or a timeout is answered at once — and the wait before retry _n_ is
`n * retry_delay_ms`, so the defaults spend up to 15 seconds
(1 + 2 + 3 + 4 + 5) before giving an answer.

They are the Mollie client's own defaults, kept so nothing changes under a
project that has not thought about it. In `pay()` that waiting happens
inside the checkout request, with a person watching it, so most projects
want less:

```php
'retries' => 1,
'retry_delay_ms' => 250,
```

Set `retries` to `0` to never retry. A value that is not a whole number is
ignored and the default used.

The same budget applies to `reportOf()`, where it matters much less: the
failure goes out to the host either way, and Mollie's own retries — hours
of them — are the recovery there.

### 2. The webhook route

Mollie POSTs `id=tr_...` when a payment changes — also for a payment made
through a [supplement's link](#the-webhook-finds-the-link), which the
handler leads back to the link on its own. One route, project-side, handed
to the package handler:

```php
'mollie-webhook/' => function ($request) use ($app) {
    try {
        $app->get(\Tnt\Ecommerce\Payment\PaymentWebhook::class)->handle(
            (string) $request->post->string('id')
        );
    } catch (\Tnt\Ecommerce\UnknownPayment $e) {
        throw new \dry\route\NotFound();
    }
},
```

Answer 200 (an empty body is fine) when `handle()` returns; the 404 tells
Mollie the id means nothing here (the package has recorded it as an
`unknown_payment` entry by then). On an exception from Mollie's own API
(`reportOf()` interrogates it), let the request fail — Mollie retries for
hours, which is exactly the recovery you want.

### 3. The return page

Where Mollie sends the visitor back, `?order=<row id>` appended — or, with
`'return_order' => 'uuid'`, `?order=<uuid>` (dry-ecommerce 3.17's
`Order::$uuid`; find it with `OrderRepository::byUuid()`). The row id is a
count of the shop's orders and the next one is a guess away; the uuid gives
nothing away. Either way it identifies, it does not authenticate. The
webhook may or may not have arrived first, so the page reads **the
order's own state** and concludes nothing from the visit itself:

```php
// With 'return_order' => 'uuid':
$order = OrderRepository::create()->byUuid($orderRef)->firstOrNull();
// Without it:
$order = OrderRepository::create()->byId($orderRef)->firstOrNull();

match ($order->getPaymentStatus()) {
    PaymentStatus::Paid,
    PaymentStatus::PartiallyRefunded => /* thank-you */,
    PaymentStatus::Pending => /* "confirming your payment…" — the webhook
                                 is still on its way; poll or refresh. For
                                 a terminal payment the cashier waits here
                                 while the customer pays */,
    default => /* failed/canceled/expired/refunded: offer the basket
                  again — the order is re-placeable and the cart still
                  stands */,
};
```

The `order` parameter identifies, it does not authenticate — decide there
who may see the order, exactly as dry-ecommerce's docs say about
references.

Without a `cancel_url`, a visitor who cancels lands on this same page with
`canceled=1` added; a configured `cancel_url` is a second such page.
Either way the same rules hold. Landing there says the visitor clicked
cancel, not that the payment is canceled: the webhook may not have
arrived yet, so the order can still read pending. Read the order's state
there too.

## Test mode

- A `test_...` API key makes every payment a test payment: Mollie's
  checkout shows a status picker instead of moving money. The full
  webhook flow runs — but only if `webhook_url` is publicly reachable,
  so tunnel your local environment or test webhooks on staging.
- `MolliePayment` implements dry-ecommerce's optional `TestModeInterface`.
  `isTestMode()` is true on a `test_...` key and false on a `live_...`
  key. It reads the configured key and never asks Mollie, so a shop may
  ask on every placement. Without a key it is false: cash at the desk
  still settles, and that money is real. What a test order is, is the
  shop's; see dry-ecommerce `docs/payment.md`, "A gateway in test mode".
- With dry's debug mode on (`\dry\Debug::enable()`), the gateway logs to
  the app log (`log/app/app.log`), each line prefixed `Mollie:`: the
  payload `pay()` sends — the billing address by its fields only, never
  their values — the payment it got back, why a payment was refused, and
  the status, method, card label and movements `reportOf()` read; and the
  payment links `supplement()` creates, the ids `resolvePaymentId()`
  resolves and what `cancel()` reports. A log that cannot be written never
  costs the payment.
- The package's own suite runs against Mollie's mock client
  (`Mollie\Api\Fake\MockMollieClient`) — no network, no key. Copy that
  arrangement for project-level tests: the gateway asks
  `MollieClientFactoryInterface` for its client, so bind a factory that
  hands out the mock (see `tests/Support/FixedMollieClientFactory.php`).
  The webhook tests run dry-ecommerce's real `PaymentLedger` in memory
  (`tests/Support/InMemoryPaymentLedger.php`).

## Upgrading to 6.3

6.3 requires dry-ecommerce `^3.41`. Nothing to wire, but three things
behave differently:

- **`pay()` charges what is due, not the total.** An order a voucher paid
  part of is charged the rest; one a voucher paid whole settles as free,
  without Mollie. Before, Mollie was asked for the whole total again.
- **Abandoning withdraws at Mollie.** `restart()`, a second
  `startSupplement()` and `abandon()` cancel the Mollie payment, or archive
  the link, through `cancel()`. Before, the attempt was only abandoned on
  the ledger, and the old checkout could still take money. A Mollie outage
  there now throws, and the attempt stays live.
- **An unknown `tr_…` costs one call.** The webhook asks Mollie whether it
  was made through a link before it answers the 404.

## See also

- [Installation](installation.md) — requirements and the VCS repositories
- dry-ecommerce `docs/payment.md` — the ledger, the derived status, the events
- dry-ecommerce `docs/orders.md` — re-placement, the return page's rules
