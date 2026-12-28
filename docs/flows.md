# Booking Flows — the whole package on one page

**Purpose.** This is the overview of everything `laravel-mollie-billing` does with money:
every path on which a subscription starts, renews, changes, fails, is refunded or ends —
who triggers it, which classes carry it, when Mollie is called, what is booked (invoice,
credit note, wallet), which events and mails go out, and what happens when a step fails.
The other documents in `docs/` explain single topics in depth; this one shows how they
connect.

**How to read it.** Start with the [state map](#0-state-map). Every other section is one
flow with one diagram. In the diagrams:

- a box names a real class from `src/` (or a `subscription_meta` key, in lower case);
- **Mollie** boxes and arrows name the request class from the Mollie SDK that is sent;
- every Mollie request goes through `MollieCall`, which refuses to send while a database
  transaction is open — so wherever a diagram shows a Mollie call, nothing is held;
- "customer mail" means the billable's own recipients (`MollieBilling::notifyBillingAdmins()`),
  "operator mail" means the system admins (`MollieBilling::notifyAdmin()`).

**This file is part of every change to a flow.** A new service, handler, job or event, a
changed transition, a new coupon type, a changed order of Mollie call and booking: the
diagram concerned is updated in the same change. `tests/Feature/Coverage/FlowDiagramGuardTest.php`
enforces the part a machine can check — every service, handler, job, controller, event and
enum case of the package is named here, and every class named here exists. Whether a
diagram is *right* remains the author's job.

## Contents

0. [State map](#0-state-map)
1. [Checkout of a paid plan](#1-checkout-of-a-paid-plan)
2. [Checkout with a trial or a zero-amount mandate](#2-checkout-with-a-trial-or-a-zero-amount-mandate)
3. [Free plan, and the upgrade from Local to Mollie](#3-free-plan-and-the-upgrade-from-local-to-mollie)
4. [Coupons](#4-coupons)
5. [Access grant and plan waiver](#5-access-grant-and-plan-waiver)
6. [Renewal](#6-renewal) — [6.1 Moving the next charge: PATCH or replacement](#61-moving-the-next-charge-patch-or-replacement)
7. [Failed renewal and dunning](#7-failed-renewal-and-dunning)
8. [Plan and interval change](#8-plan-and-interval-change)
9. [Seats and addons](#9-seats-and-addons)
10. [Scheduled change](#10-scheduled-change)
11. [Usage and overage](#11-usage-and-overage)
12. [One-time orders](#12-one-time-orders)
13. [Refunds, and the refunds the package makes on its own](#13-refunds-and-the-refunds-the-package-makes-on-its-own)
14. [Activation retry](#14-activation-retry)
15. [Cancellation, resubscribe, expiry](#15-cancellation-resubscribe-expiry)
16. [Chargeback](#16-chargeback)
17. [Webhook intake](#17-webhook-intake)
18. [VAT and OSS](#18-vat-and-oss) — [18.1 Invoice document and e-invoice](#181-invoice-document-and-e-invoice), [18.2 Admin invoice list and ZIP export](#182-admin-invoice-list-and-zip-export)
19. [Scheduled jobs](#19-scheduled-jobs)
20. [Entry points and supporting classes](#20-entry-points-and-supporting-classes)

---

## 0. State map

A billable has a **status** (`SubscriptionStatus`) and a **source** (`SubscriptionSource`).

| Status | Value | Meaning |
|---|---|---|
| `SubscriptionStatus::New` | `new` | billable exists, no subscription yet |
| `SubscriptionStatus::Trial` | `trial` | trial running; access granted, nothing charged yet |
| `SubscriptionStatus::Active` | `active` | running subscription |
| `SubscriptionStatus::PastDue` | `past_due` | a renewal is unpaid, a chargeback came in, or an overage debt stands |
| `SubscriptionStatus::Cancelled` | `cancelled` | cancelled, access until `subscription_ends_at` |
| `SubscriptionStatus::Expired` | `expired` | ended; plan fields wiped |

| Source | Value | Meaning |
|---|---|---|
| `SubscriptionSource::None` | `none` | no subscription (New, Expired) — also a Trial an operator gave to a New billable (T14): no mandate, no Mollie subscription |
| `SubscriptionSource::Local` | `local` | free plan or access grant; no Mollie subscription, nothing is charged |
| `SubscriptionSource::Mollie` | `mollie` | Mollie subscription with a mandate; renewals arrive as webhooks |

```mermaid
stateDiagram-v2
    state "New, source none" as New
    state "Trial, source mollie, or none after T14 from New" as Trial
    state "Active, source local" as ActiveLocal
    state "Active, source mollie" as ActiveMollie
    state "PastDue" as PastDue
    state "Cancelled, access until ends_at" as Cancelled
    state "Expired, source none" as Expired

    [*] --> New
    New --> ActiveLocal: T1 free plan or access grant
    New --> ActiveMollie: T2 first payment paid
    New --> Trial: T3 mandate captured, trial starts
    Trial --> ActiveMollie: T4 first charge paid
    Trial --> PastDue: T5 trial lapsed or first charge failed
    ActiveMollie --> PastDue: T6 renewal failed, chargeback, overage debt
    PastDue --> ActiveMollie: T7 recovered
    PastDue --> Cancelled: T8 auto-cancel after past_due_max_days
    ActiveLocal --> ActiveMollie: T9 upgrade payment paid
    ActiveMollie --> ActiveLocal: T10 downgrade to free plan
    ActiveMollie --> Cancelled: T11 cancel
    ActiveLocal --> Cancelled: T11 cancel
    Trial --> Cancelled: T11 cancel
    Cancelled --> ActiveMollie: T12 resubscribe
    Cancelled --> ActiveLocal: T12 resubscribe
    Cancelled --> Trial: T12 resubscribe inside the trial
    Cancelled --> Expired: T13 ends_at passed
    ActiveLocal --> Expired: T13 grant ran out or was revoked
    New --> Trial: T14 operator extends trial, source stays none
    ActiveMollie --> Trial: T14 operator extends trial
    PastDue --> Trial: T14 operator extends trial
    Expired --> ActiveMollie: T15 new checkout
    Expired --> Trial: T15 new checkout
    Expired --> ActiveLocal: T15 new checkout
```

| # | Transition | Triggered by | Flow |
|---|---|---|---|
| T1 | New → Active (local) | `ActivateLocalSubscription` from `StartSubscriptionCheckout` (order costs nothing), or `CouponService` redeeming an `access_grant` | [3](#3-free-plan-and-the-upgrade-from-local-to-mollie), [5](#5-access-grant-and-plan-waiver) |
| T2 | New → Active (mollie) | `FirstPaymentHandler`, or `MandateOnlyPaymentHandler` for a fully covered first period; both through `CreateSubscription` | [1](#1-checkout-of-a-paid-plan), [2](#2-checkout-with-a-trial-or-a-zero-amount-mandate) |
| T3 | New → Trial | `MandateOnlyPaymentHandler` with `pending_subscription_trial_days` | [2](#2-checkout-with-a-trial-or-a-zero-amount-mandate) |
| T4 | Trial → Active | `SubscriptionPaymentHandler` on Mollie's first recurring charge; `ProrataChargeHandler` when a plan or interval change ends the trial | [6](#6-renewal), [8](#8-plan-and-interval-change) |
| T5 | Trial → PastDue | `ProcessTrialLifecycleJob` (no mandate, or no charge within 14 days of the trial end); `SubscriptionPaymentHandler` when the first charge fails | [7](#7-failed-renewal-and-dunning) |
| T6 | Active → PastDue | `SubscriptionPaymentHandler` (renewal failed), `UndercollectionCharge` (its payment failed), `ChargebackHandler`, `ChargeUsageOverageDirectly` (a debt stands) | [7](#7-failed-renewal-and-dunning), [11](#11-usage-and-overage), [16](#16-chargeback) |
| T7 | PastDue → Active | `SubscriptionPaymentHandler` (renewal paid), `ProrataChargeHandler` (past-due reset), `ChargebackHandler` (reversal), `SingleChargeHandler` / `ChargeUsageOverageDirectly` (debt paid or written off). All ask `ChargeUsageOverageDirectly::statusAfterRecovery()` | [7](#7-failed-renewal-and-dunning), [11](#11-usage-and-overage) |
| T8 | PastDue → Cancelled | `PrepareUsageOverageJob` pass 4 through `CancelSubscription` | [7](#7-failed-renewal-and-dunning) |
| T9 | Active local → Active mollie | `LocalToMollieUpgradeHandler` | [3](#3-free-plan-and-the-upgrade-from-local-to-mollie) |
| T10 | Active mollie → Active local | `UpdateSubscription` when the target bills nothing | [8](#8-plan-and-interval-change) |
| T11 | → Cancelled | `CancelSubscription` (portal, admin), `CountryMatchService` (mismatch flagged), `PlanWaiver` end with `grant_on_expiry = end` | [15](#15-cancellation-resubscribe-expiry), [18](#18-vat-and-oss), [5](#5-access-grant-and-plan-waiver) |
| T12 | Cancelled → Active / Trial | `ResubscribeSubscription` | [15](#15-cancellation-resubscribe-expiry) |
| T13 | → Expired | `PrepareUsageOverageJob` pass 1; `CouponService::revokeGrant()` | [15](#15-cancellation-resubscribe-expiry), [5](#5-access-grant-and-plan-waiver) |
| T14 | → Trial | `HasBilling::extendBillingTrialUntil()` (admin panel, `trial_extension` coupon) — allowed from New, Trial, Active, PastDue | [4](#4-coupons) |
| T15 | Expired / Cancelled / PastDue without a live subscription → new subscription | a new checkout; `MandateOnlyPaymentHandler` and `FirstPaymentHandler` activate whenever no accessible subscription exists | [1](#1-checkout-of-a-paid-plan) |

Every transition dispatches an event (listed per flow); `RecordBillingAudit` writes each of
them to the audit trail.

---

## 1. Checkout of a paid plan

**Trigger:** portal checkout page (`BillingPortalController::checkout()` → Livewire
checkout) → `StartSubscriptionCheckout`. **Webhook:** `FirstPaymentHandler`.

```mermaid
sequenceDiagram
    autonumber
    participant U as Customer
    participant SC as StartSubscriptionCheckout
    participant M as Mollie
    participant WC as MollieWebhookController
    participant FH as FirstPaymentHandler
    participant WS as WebhookSupport
    participant CS as CreateSubscription

    U->>SC: plan, interval, addons, seats, coupon, amount_gross
    Note over SC: refuses hidden plans, plans and addons not sold in the billing country, unsold intervals, a past-due billable that owes, an uninvoiceable country, an activation in flight
    SC->>M: CreateCustomerRequest via MollieCustomerResolver, only if no customer yet
    SC->>M: CreatePaymentRequest, sequenceType first, metadata type subscription
    SC-->>U: checkout_url, event CheckoutStarted
    U->>M: pays on the hosted page
    M->>WC: POST webhook with the payment id
    WC->>M: GetPaymentRequest
    WC->>FH: handle, status paid, no subscriptionId
    FH->>WS: openGate in a short transaction
    Note over WS: row lock, then invoice guard, then duplicate guard, then claimActivation
    alt invoice already exists
        WS-->>FH: ActivationGate AlreadyBooked, re-delivery is swallowed
    else billable already has a subscription
        WS-->>FH: ActivationGate Duplicate
        FH->>WS: settleDuplicatePayment, outside any transaction
        Note over WS: UnwantedPaymentRefund reason duplicate_payment, invoice, credit note, Mollie CreatePaymentRefundRequest, then event DuplicatePaymentReceived. A re-delivery meets the invoice guard and UnwantedPaymentRefund resume
    else claim held by another payment
        WS-->>WC: ActivationClaimHeldException, answer 503
    else proceed
        FH->>FH: FirstPaymentCouponPricing afterPayment prices the coupon, campaign state not asked again
        FH->>FH: FirstPaymentArtifacts books mandate, customer and invoice
        FH->>CS: createSubscription, outside any transaction
        CS->>M: CreateSubscriptionRequest, startDate now plus one interval
        CS-->>FH: mollie_subscription_id and activated_by_payment_id stored in one save, event SubscriptionCreated
        FH->>FH: redeem coupon, recurring marker only if the code still carries a recurring discount, status active, source mollie, period anchor now
        FH->>WS: completeActivation
        Note over WS: wallet credit of included usage, CountryMatchService check, PaymentSucceeded, InvoiceAvailableNotification
        FH->>WS: releaseActivationClaim, always
    end
    WC-->>M: 200
```

- **Booked:** one invoice for the first period (`InvoiceService::createForPayment()`, serial
  from `InvoiceNumberGenerator`); wallets credited with the included usage
  (`WalletUsageService`, event `WalletCredited`); a `CouponRedemption` if a code was priced
  (event `CouponRedeemed`). A recurring code also writes `active_recurring_coupon` — except
  where the code itself ends its recurring part before the first renewal (switched off while
  the payment travelled, or `valid_until` before that charge): the payment is redeemed,
  Mollie runs at the full price, and no marker is written (`price()` → `recurring_marker`).
- **Events:** `CheckoutStarted`, `InvoiceCreated`, `SubscriptionCreated`, `PaymentSucceeded`;
  `PaymentAmountMismatch` when the paid gross differs from what the lines cost.
- **Mail:** `InvoiceAvailableNotification` to the customer.
- **Two phases, on purpose.** `openGate()` is a short transaction; the Mollie call runs after
  it with only the claim (`subscription_meta.activation_claim`,
  `WebhookSupport::ACTIVATION_CLAIM_TTL_MINUTES`) held. A *different* payment arriving in
  between gets `ActivationClaimHeldException` → 503 → Mollie re-delivers.
- **Failure:** `CreateSubscriptionRequest` throws → the invoice stays, the billable is *not*
  activated, `SubscriptionActivationFailed` is dispatched and the activation is retried —
  see [14](#14-activation-retry). A `trial_extension` code on a paid first payment is not
  redeemed. If `CouponService::redeem()` fails after the discount was granted,
  `CouponRedemptionRecordMissing` is dispatched and the operators are told.
- **Abandoned:** a `failed` / `canceled` / `expired` first payment never makes a billable
  past due; `CleanupOrphanedBillablesJob` removes a billable that never got further and
  dispatches `CheckoutAbandoned`.
- **Draft before the submit.** The checkout keeps what was typed and picked as a draft in
  the session (`CheckoutDraft`, `checkout_draft_ttl_minutes`), filed per signed-in user,
  billable and checkout URL. A reload or a later visit restores it and re-runs the step
  validators in order (VIES included) to resume at the furthest step that holds; the coupon
  is re-validated by code. Nothing is written to the billable for it, and no amount, VIES
  verdict or billable id is ever taken from it. It survives a payment left at Mollie (a
  signup's draft follows the billable it created, `CheckoutDraft::adoptCreated()`), and is
  dropped by `CheckoutDraft::forgetFor()` once the subscription exists — the return page,
  a booking that completes without Mollie, or the checkout redirecting an active billable —
  and when the billable is gone or the visitor may no longer act for it.
- **Return page.** It decides on load: the subscription has landed (activated), something
  is under way (`pending_first_payment_id`, `activation_claim`, `activation_retries`,
  `upgrade_from_local_origin` — it polls and asks Mollie about the pending payment), or
  nothing is: "no subscription has been taken out yet" with the way back into the
  checkout, and no polling. A failed / cancelled / expired payment is reported once and
  clears the marker, so a later visit lands in the last state. A first payment still
  `open` after ~10 s of polling counts as **abandoned** — "previous page" at Mollie lands on
  the redirect URL, not the cancel URL, and leaves the payment `open` — and the page says
  so and leads back into the checkout; the marker stays.
- **A second submit with a first payment on record** (`PendingFirstPayment::redirectFor()`,
  asked by the checkout, the plan page's upgrade and the purchase of extras on a gift, under
  their submit lock): an activation running or waiting for its retry, or the payment on
  record `paid` and not yet booked → the return page, no second payment
  (`StartSubscriptionCheckout` itself refuses the first case with
  `ActivationInFlightException`). A €0 authorisation whose activation was *refused* (its
  100% code lost its cover; marker `refused_without_charge`) does not count: it carries no
  money and its retry is refused the same way; `open` with a checkout link **for the same order** (plan,
  interval, addons, seats, the amount — the code on a €0 authorisation) → back to that link;
  `open` for **another order** → withdrawn at Mollie (`CancelPaymentRequest`, sent only
  when the payment does not report `isCancelable: false`) and a new payment, or, when Mollie
  will not withdraw it — for an open first payment always, measured — nothing new and
  `PendingPaymentForAnotherOrderException`: the checkout shows until when the earlier
  payment stays open (its `expiresAt`, else `createdAt` + 15 min, in the billable's
  timezone) with its checkout link to finish it — and so do the plan page's upgrade and the
  extras purchase on a gift (addons, seats), through the same `<x-mollie-billing::pending-other-order>`
  notice; `pending` → the return page; `open`
  *without* a checkout link (Mollie drops it once the customer has picked a method and gone
  back) or any terminal status → a new payment.
- **Opening the checkout while an activation is in flight** (`PendingFirstPayment::activationUnderway()`,
  asked in `checkout::mount()` for an authorized billable without an accessible
  subscription): the order-independent half of the question above — an activation running
  or waiting for its retry, or the payment on record `paid` and not yet booked → straight to
  the return page, no form. `RequireActiveSubscription` sends exactly this customer to the
  checkout. A refused €0 authorisation, an activation that failed for good, an `open` or
  `pending` payment (judged at the submit, against the order) and a probe that fails show the
  checkout as before.
- **A promotion link's code** (`checkout::adoptAutoApplyCoupon()`) is applied at mount and
  tried again on every change of plan or interval and on the confirm step: a code restricted
  to a plan, an addon or a minimum order cannot fit the empty selection the link arrives
  with. A code the customer removed is not put back.
- **The confirm button names the path** `StartSubscriptionCheckout::handle()` will take
  (`checkout::bookingPath()`): pay now, start the trial and add a payment method, add a
  payment method under a fully covering code, activate a free plan, or activate an access
  grant. A trial is announced only on the trial path.

---

## 2. Checkout with a trial or a zero-amount mandate

**Trigger:** the same checkout. `StartSubscriptionCheckout` hands over to
`StartMandateCheckout` when a trial starts (plan interval has `trial_days`, no mandate yet,
the order costs something) or when coupons bring the first charge to zero.
**Webhook:** `MandateOnlyPaymentHandler` (metadata `type = mandate_only`).

```mermaid
flowchart TD
    A["StartSubscriptionCheckout"] --> B{"trial_days above 0<br/>and no mandate yet<br/>and order costs something"}
    B -->|"yes"| C["StartMandateCheckout<br/>spec with trial_days"]
    B -->|"no"| D{"amount_gross is 0"}
    D -->|"yes, coupon covers all"| E["StartMandateCheckout<br/>spec without trial_days"]
    D -->|"no"| F["paid checkout, flow 1"]
    C --> G["Mollie CreatePaymentRequest<br/>amount 0, sequenceType first<br/>metadata type mandate_only<br/>pending_subscription keys"]
    E --> G
    G --> H["event CheckoutStarted"]
    H --> I["customer authorises on the hosted page"]
    I --> J["MollieWebhookController<br/>then MandateOnlyPaymentHandler paid"]
    J --> K["store mandate id<br/>event MandateUpdated"]
    K --> L["openGate, same two phases as flow 1"]
    L --> M{"pending_subscription_trial_days above 0"}
    M -->|"trial"| N["recurring coupon: CouponService applyRecurringMarkerFrom, periods from the trial end<br/>CreateSubscription with trial_days<br/>Mollie CreateSubscriptionRequest, startDate at trial end,<br/>or N periods later under a fully covering code"]
    N --> O["status trial, source mollie<br/>wallet credited pro rata by TrialQuota<br/>subscription_meta trial_quota"]
    O --> P["event TrialStarted<br/>no invoice, no PaymentSucceeded"]
    M -->|"coupon covers everything"| Q{"coupon still covers the full price"}
    Q -->|"no"| R["not activated<br/>WebhookSupport reportSkippedActivation<br/>retry, flow 14"]
    Q -->|"yes"| S["0 EUR invoice with the discount lines<br/>CreateSubscription<br/>Mollie CreateSubscriptionRequest"]
    S --> T["coupon redeemed, status active<br/>wallet credited in full<br/>PaymentSucceeded, InvoiceAvailableNotification"]
    J -.->|"status failed, canceled, expired"| U["MandateOnlyPaymentHandler failed<br/>never past due, after-checkout hook only"]
```

- **Trial:** nothing is charged and no invoice is written. Mollie's subscription starts at
  the trial end with the full amount; that first charge is a renewal ([6](#6-renewal)) and
  turns `trial` into `active` (`TrialConverted`, `TrialConvertedNotification`).
- **Coupons on a trial:** `recurring` → marker written before the subscription is created,
  so Mollie's amount is already discounted; a redemption with discount 0 occupies the
  campaign slot. `single_payment` → the same, as a marker of exactly one period
  (`CouponService::applyFirstChargeMarkerFrom()`, `first_charge_only`): the charge at the
  trial's end is the discounted one, and that renewal PATCHes Mollie back to the full
  amount; at 100 % Mollie starts one period after the trial end. (A code parked in
  `pending_first_charge_coupon` by an earlier release is still honoured by the first charge
  if the amount Mollie collected reflects it.)
  `trial_extension` → redeemed here, once the Mollie subscription exists.
- **Trial end is watched** by `ProcessTrialLifecycleJob`: `TrialEndingSoonNotification`
  ahead of the end; a trial without a mandate, or one whose first charge has not arrived
  14 days after the end, becomes `past_due` (`TrialExpired`, `TrialExpiredNotification`).
  A trial whose first charge a discount defers past its end (a fully covering code, free
  plan periods) becomes `active` at the first run after the end: the period starts at the
  trial end and runs on its day (`billing_anchor`), the trial quota is replaced by the full
  period quota, `TrialConverted` is dispatched (the conversion mail waits for the first
  charge's invoice). The free periods then turn over like any deferred subscription's
  (`PrepareUsageOverageJob`, case A0).
- **The same payment type changes a payment method.** `StartMandateCheckout` without a
  subscription spec only captures a new mandate: `MandateUpdated` →
  `RevokePreviousMandate` → a running Mollie subscription is first moved onto the new
  mandate (`MollieSubscriptionPatcher::rebindMandate()`, `UpdateSubscriptionRequest` with
  `mandateId`, no start date; when that fails the old mandate is kept). "Running" is not
  "accessible": past due after a failed renewal, Mollie is asked
  (`MollieSubscriptionGate::hasLiveMollieSubscription()`, `GetSubscriptionRequest`) and an
  `active`, `pending` or `suspended` subscription is moved too; only one Mollie reports
  cancelled, completed or gone is left behind, and a lookup that fails keeps it in play →
  `RevokeMollieMandateJob` (Mollie `RevokeMandateRequest`; 404 and
  410 count as done). `MollieMandateInspector` (`GetMandateRequest`) reads the mandate for
  the billing-data page and, once per page load and again only when the mandate id changes,
  for the admin billable header.
- **A trial whose local end passed while Mollie's first charge is still scheduled:**
  `MollieSubscriptionGate` (`GetSubscriptionRequest`) sends the customer to the dashboard
  instead of a second checkout; "Charge now" PATCHes the start date to today
  (`UpdateSubscriptionRequest`). A reference Mollie no longer knows is removed
  (`MollieSubscriptionReferenceCleared`).

---

## 3. Free plan, and the upgrade from Local to Mollie

**Trigger:** checkout of a plan whose order nets to zero → `ActivateLocalSubscription`
(no Mollie call at all). Later, plan page → `UpgradeLocalToMollie`.
**Webhook:** `LocalToMollieUpgradeHandler` (metadata `upgrade_from_local = true`).

```mermaid
flowchart TD
    A["StartSubscriptionCheckout<br/>plan price 0 and order net 0"] --> B["ActivateLocalSubscription"]
    B --> C["status active, source local<br/>stale meta cleared by SubscriptionMetaHygiene<br/>wallets credited, event SubscriptionCreated"]
    C --> D["nightly: PrepareUsageOverageJob case C<br/>refills the wallets and moves the period anchor<br/>there is no renewal webhook for Local"]
    C --> E["plan page: paid plan chosen"]
    E --> F["UpdateSubscription refuses with<br/>LocalSubscriptionUpgradeRequiresMolliePathException<br/>the page calls UpgradeLocalToMollie instead"]
    F --> G["Mollie CreatePaymentRequest<br/>sequenceType first<br/>metadata upgrade_from_local true"]
    G --> H["customer pays"]
    H --> I["MollieWebhookController<br/>then LocalToMollieUpgradeHandler"]
    I --> J["openGate, same two phases as flow 1"]
    J -.->|"a Mollie subscription already runs"| J2["duplicate: WebhookSupport settleDuplicatePayment<br/>booked and refunded, reason duplicate_payment, flow 13<br/>event DuplicatePaymentReceived"]
    J --> K["FirstPaymentArtifacts: mandate, customer, invoice"]
    K --> L["CreateSubscription<br/>Mollie CreateSubscriptionRequest"]
    L --> M["WalletPlanChangeAdjuster rebalances plan credits<br/>purchased balance kept"]
    M --> N["events SubscriptionUpgradedFromLocal, PaymentSucceeded<br/>InvoiceAvailableNotification<br/>CountryMatchService check"]
    L -.->|"throws"| O["SubscriptionActivationFailed<br/>retry, flow 14"]
    I -.->|"payment failed or expired"| P["free plan stays, never past due"]
    F --> Q["a recurring code covers the whole price<br/>nothing is due today"]
    Q --> R["StartMandateCheckout<br/>Mollie CreatePaymentRequest 0.00, type mandate_only<br/>metadata pending_subscription_upgrade_from_local"]
    R --> S["MandateOnlyPaymentHandler<br/>the gate admits the local plan as the one being replaced"]
    S --> T["flow 2: zero invoice, CreateSubscription at the full price<br/>first charge after the code"]
    T --> U["WalletPlanChangeAdjuster instead of a credit on top<br/>event SubscriptionUpgradedFromLocal"]
    R -.->|"authorisation abandoned or failed"| P
```

- A Local subscription cannot buy paid extras through `UpdateSubscription`
  (`LocalSubscriptionDoesNotSupportPaidExtrasException`) or products
  (`LocalSubscriptionCannotPurchaseProductsException`). The exception is a *gifted* plan —
  see [5](#5-access-grant-and-plan-waiver).
- An upgrade a recurring code covers in full has nothing to collect, but a paid plan needs
  a mandate: `UpgradeLocalToMollie` hands it to `StartMandateCheckout`, and from there it
  is flow [2](#2-checkout-with-a-trial-or-a-zero-amount-mandate) — the checkout's own
  activation, with the same invoice and the same deferred first charge. A customer who
  already has a mandate is asked for the €0 authorisation as well. The plan screen
  announces it: nothing today, the first charge on a named day.
- While that payment (or a paid upgrade's) is pending, the return page asks Mollie about
  it instead of taking the free plan the customer already has for the result.
- The way back, Mollie → free plan, is a plan change ([8](#8-plan-and-interval-change)).

---

## 4. Coupons

`CouponService` is the only entry point: `validate()` → `redeem()` (row lock on the coupon,
`redemptions_count` incremented, `CouponRedemption` written, event `CouponRedeemed`). Each
screen passes the types it accepts; anything else is refused with
`type_not_allowed_in_context`.

| `CouponType` | Value | Checkout | Dashboard code field | Plan page | Seats | Addons | Products |
|---|---|---|---|---|---|---|---|
| `CouponType::SinglePayment` | `single_payment` | yes | explains only | no | no | no | yes |
| `CouponType::Recurring` | `recurring` | yes | yes | yes | yes | yes | no |
| `CouponType::Credits` | `credits` | no | yes | no | no | no | no |
| `CouponType::TrialExtension` | `trial_extension` | yes, if a trial starts | yes, during a trial | no | no | no | no |
| `CouponType::AccessGrant` | `access_grant` | yes | yes | no | no | no | no |
| `CouponType::PeriodExtension` | `period_extension` | no | yes | no | no | no | no |
| `CouponType::PlanWaiver` | `plan_waiver` | no | yes, and admin | no | no | no | no |

The dashboard field is `RedeemCouponFromPortal`, which recognises the type and answers
with a `PortalCouponOutcome`. An auto-apply link goes through `PromotionController`, which
parks the code in the session and redirects to checkout.

Common gates for every type: active, `valid_from` / `valid_until`, `max_redemptions`,
`max_redemptions_per_billable`, plan / interval / addon / product filters, minimum order,
stackability (`CouponNotStackableException`), at most one `recurring` per apply set.

### 4.1 `single_payment`

```mermaid
flowchart TD
    A["single_payment code"] --> B{"where is it entered"}
    B -->|"checkout"| C{"does a trial start"}
    C -->|"yes"| D["discounts the charge at the trial end<br/>MandateOnlyPaymentHandler: applyFirstChargeMarkerFrom,<br/>a one-period marker first_charge_only, grant row with discount 0"]
    D --> D2{"discount covers 100 percent"}
    D2 -->|"no"| D3["Mollie subscription created at the DISCOUNTED amount<br/>trial-end renewal books the coupon line and the redemption,<br/>then PATCHes Mollie back to the full amount"]
    D2 -->|"yes"| D4["Mollie subscription at the FULL amount<br/>start date one period after the trial end"]
    C -->|"no"| E{"discount covers 100 percent"}
    E -->|"no"| F["first payment reduced<br/>FirstPaymentHandler redeems against the first invoice"]
    E -->|"yes"| G["mandate-only checkout, flow 2<br/>0 EUR invoice, redeemed in MandateOnlyPaymentHandler"]
    F --> H["Mollie subscription created at the FULL amount<br/>every renewal is charged in full"]
    G --> H
    B -->|"products page"| I{"covers the whole product"}
    I -->|"no"| J["CreatePaymentRequest for the rest<br/>OneTimeOrderHandler redeems when paid"]
    I -->|"yes"| K["StartOneTimeOrderCheckout completes inline<br/>0 EUR invoice, no Mollie call"]
    B -->|"dashboard"| L["never redeemed<br/>RedeemCouponFromPortal says what the code is for"]
    B -->|"plan, seats, addons"| M["refused, type not allowed"]
```

### 4.2 `recurring`

```mermaid
flowchart TD
    A["recurring code"] --> B{"where is it entered"}
    B -->|"checkout"| B2{"a trial starts and valid_until is not after its end"}
    B2 -->|"yes"| B3["refused at the form: coupon_ends_before_first_charge<br/>asked again on every change of selection and at submit,<br/>an applied code is dropped"]
    B2 -->|"no"| C["first payment reduced, periods counted from now<br/>with a trial: from the trial end<br/>marker active_recurring_coupon written<br/>Mollie subscription created at the DISCOUNTED amount"]
    B -->|"plan, seats, addons"| D["marker built before the PATCH, which is sent discounted<br/>periods counted from the running period when the code<br/>discounts the change's own charge, else from the next charge<br/>redeemed with the change in phase 3"]
    B -->|"dashboard"| E["RedeemCouponFromPortal<br/>marker counted from the next charge<br/>redemption with discount 0, then Mollie PATCH"]
    B -->|"products"| F["refused, nothing recurs"]
    C --> G{"discount covers 100 percent"}
    D --> G
    E --> G
    G -->|"no"| H["every renewal: SubscriptionPaymentHandler puts the discount line<br/>on the invoice and writes one redemption per renewal"]
    G -->|"yes"| I["Mollie cannot charge 0<br/>full amount stays, start date = charge_resumes_at:<br/>the first regular charge the coupon no longer covers<br/>charge_deferred_until stored, see ChargeDeferral"]
    I --> J["no renewal webhook while deferred<br/>PrepareUsageOverageJob turns the period over:<br/>collects overage, moves the anchor, refills wallets"]
    H --> K{"marker over at the next charge<br/>valid_until passed, discount_periods used up,<br/>or coupon deactivated"}
    K -->|"no"| H
    K -->|"yes"| L["MollieSubscriptionPatcher PATCHes back to the full price<br/>marker cleared<br/>on failure: pending_subscription_patch, RetrySubscriptionPatchJob"]
    J --> M["deferral ends: the first real charge is at full price<br/>a deactivated 100 percent coupon is ended by the nightly pass"]
```

- Lifetime is fixed when the marker is written: the earlier of the coupon's `valid_until`
  and the day before `from + discount_periods` **billing periods** — calendar months or
  years on the subscription's billing day (`Support\BillingAnchor`, 31 Jan → 28 Feb →
  31 Mar), not 30-day blocks. `from` is the start of the first discounted period: the
  checkout or upgrade (now), the trial end, the next charge (dashboard, or a change whose
  own charge the code does not discount) or the running period (a change whose charge it
  does). The count of discounted charges is enforced as well.
- Under a fully covering code the marker carries `charge_resumes_at`, the first regular
  charge its window no longer covers — `from + N` periods, or for a code with a fixed end
  date the first regular charge on or after that day. `CreateSubscription` and
  `MollieSubscriptionPatcher` send it as Mollie's start date; the portal's next charge and
  `charge_deferred_until` are the same date. A marker written before 17 November 2026 has
  no `charge_resumes_at` and keeps `valid_until + 1 day`.
- The confirm step of the checkout names that first charge (`checkout.full_coverage_redirect_notice`,
  after a trial `checkout.trial_redirect_notice`), the plan screen too
  (`portal.upgrade_first_charge`). On the day of a deferred charge, until Mollie's charge
  has arrived, the portal names that day (`ChargeDeferral::pending()` in `NextChargeSummary`).
- The discount base is locked (`base_amount_net`): seats and addons added later are not
  discounted.
- A marker and a plan waiver share one slot — a second one is refused with
  `recurring_conflict`.

### 4.3 `credits`

```mermaid
flowchart TD
    A["credits code on the dashboard"] --> B["RedeemCouponFromPortal<br/>then CouponService redeem"]
    B --> C["WalletUsageService credit for each usage type in credits_payload"]
    C --> D["purchased balance raised<br/>the units survive period resets and plan changes"]
    D --> E["events CouponRedeemed, WalletCredited<br/>no payment, no invoice, no effect on renewals"]
```

### 4.4 `trial_extension`

```mermaid
flowchart TD
    A["trial_extension code"] --> B{"where"}
    B -->|"checkout"| C{"does a trial start for this customer"}
    C -->|"no, mandate on file or plan without trial"| D["refused with CouponRequiresTrialException<br/>FirstPaymentHandler also refuses to redeem it on a paid first payment"]
    C -->|"yes"| E["carried in the mandate-only metadata<br/>redeemed in MandateOnlyPaymentHandler after the subscription exists"]
    B -->|"dashboard, during a trial"| F["redeemed at once"]
    E --> G["HasBilling extendBillingTrialUntil<br/>trial_ends_at moved, event TrialExtended"]
    F --> G
    G --> G2["trial still running or past due, with a single_payment or recurring code none of whose charges is booked:<br/>CouponService moveTrialCouponMarkerTo<br/>its window of discounted charges and, at 100 percent, the deferral move to the new trial end"]
    G2 --> H{"source mollie"}
    H -->|"yes"| I["MollieSubscriptionPatcher setNextChargeDate<br/>Mollie UpdateSubscriptionRequest with the new start date<br/>a charged subscription is replaced instead, 6.1"]
    H -->|"no"| J["local date only"]
    I --> I2["partial code ending before that charge:<br/>MollieSubscriptionPatcher resetCouponMissingCharge<br/>Mollie back to the full price, marker cleared"]
    I2 --> K["first charge at the extended trial end, full price or discounted by a carried single_payment or recurring code<br/>no effect on later renewals"]
```

### 4.5 `access_grant`

```mermaid
flowchart TD
    A["access_grant code"] --> B{"what does the billable have"}
    B -->|"Mollie subscription"| C["refused with<br/>AccessGrantConflictsWithMollieSubscriptionException"]
    B -->|"no subscription"| D{"full grant or addon-only"}
    D -->|"addon-only"| E["refused with<br/>AccessGrantRequiresActiveSubscriptionException"]
    D -->|"full grant"| F["ActivateLocalSubscription with the granted plan and addons<br/>subscription_ends_at set to now plus grant_duration_days"]
    B -->|"Local subscription"| G{"full grant or addon-only"}
    G -->|"full, same plan"| H["end date moved later<br/>event SubscriptionExtended"]
    G -->|"full, other plan"| I["refused with GrantMismatchException"]
    G -->|"addon-only"| J["addons merged into active_addon_codes"]
    F --> K["no Mollie customer, no mandate, no payment, no invoice<br/>redemption keeps grant_applied_snapshot for a revoke"]
    H --> K
    J --> K
    K --> L["what happens next: flow 5"]
```

### 4.6 `period_extension`

```mermaid
flowchart TD
    A["period_extension code on the dashboard<br/>or AdminExtensionService extendByDays"] --> B{"subscription"}
    B -->|"Mollie, active"| C{"next charge within 24 hours"}
    C -->|"yes"| D["refused, too_close_to_charge"]
    C -->|"no"| E["MollieSubscriptionPatcher pushNextChargeDate<br/>Mollie UpdateSubscriptionRequest, start date plus N days<br/>appended to a deferred charge date if one is stored<br/>a charged subscription is replaced instead, 6.1"]
    B -->|"Mollie, trial"| F["the extension is a longer trial<br/>trial_ends_at and Mollie start date move together"]
    B -->|"Local with an end date"| G["subscription_ends_at plus N days"]
    B -->|"Local without end date, or cancelled Mollie"| H["refused, requires_active_subscription"]
    E --> I["event SubscriptionExtended<br/>plan and addons run on unchanged<br/>next charge after the extension is at full price"]
    F --> I
    G --> I
```

On an active Mollie subscription a `period_extension` is also refused with
`recurring_conflict` while a `recurring` coupon (not a waiver) is running.

### 4.7 `plan_waiver`

```mermaid
flowchart TD
    A["plan_waiver code on the dashboard<br/>or AdminExtensionService freePlanPeriods"] --> B{"subscription"}
    B -->|"Local"| C["waiver_periods added to subscription_ends_at"]
    B -->|"Mollie"| D{"slot active_recurring_coupon"}
    D -->|"recurring coupon runs"| E["refused, recurring_conflict"]
    D -->|"waiver runs"| F["PlanWaiver extendByPeriods<br/>free periods appended"]
    D -->|"free"| G["PlanWaiver grant<br/>marker with kind plan_waiver"]
    F --> H["PlanWaiver syncMollieOrQueue"]
    G --> H
    H --> I{"anything else billed<br/>seats, addons"}
    I -->|"yes"| J["Mollie UpdateSubscriptionRequest<br/>amount reduced by the plan line"]
    I -->|"no"| K["full amount stays, charge deferred<br/>ChargeDeferral, as for a 100 percent recurring coupon"]
    J --> L["each waived renewal: discount line on the invoice<br/>one redemption per waived renewal"]
    K --> L
    L --> M["after N charges: flow 5, end of a waiver"]
```

Counted in charges from the next one (during a trial: from the trial end), not in days, on
the subscription's billing day (`BillingAnchor` — from a next charge on 28 February of a
cycle on the 31st, two periods end on 30 April).
Deactivating the coupon does not end a running waiver; a revoke does (`GrantRevoked`,
`PlanWaiver::remove()`) — of the waiver its periods went into, never of one given after it
ran out. Periods given on a Local gift and carried with it into a waiver (flow 5, extras
bought on a gift) come off that waiver's end instead (`PlanWaiver::shortenByDays()`); the
gift stays, and when it no longer reaches the next charge it ends the way a carry-over of
such a gift does — cancelled with the covered period (`end`) or the full price at Mollie
(`continue_paid`). An interval change is refused while a waiver runs.

---

## 5. Access grant and plan waiver

**Trigger:** an `access_grant` code (checkout, dashboard) or the admin panel's "issue grant"
screen; afterwards the addons and seats pages (`StartGrantExtrasPurchase`), the admin
subscription tab (`AdminExtensionService`), and the nightly pass.

```mermaid
flowchart TD
    A["access grant redeemed<br/>Local subscription with an end date"] --> B{"what happens during the gift"}
    B -->|"nothing"| C["PrepareUsageOverageJob refills the wallets each period<br/>but not on the boundary the gift ends at"]
    C --> D["end date passed: pass 1 sets Expired, source none<br/>plan fields wiped, live grants marked ended, event SubscriptionExpired"]
    D -->|"operator revokes later"| D2["CouponService revokeGrant, a record only<br/>the free plan or gift held now is not touched"]
    B -->|"operator revokes"| E["CouponService revokeGrant<br/>event GrantRevoked, Expired if nothing is left"]
    B -->|"operator extends"| F["AdminExtensionService extendGrant<br/>event SubscriptionExtended"]
    B -->|"tenant buys paid addons or seats"| G["StartGrantExtrasPurchase<br/>then UpgradeLocalToMollie handleKeepingGrant"]
    G --> H{"billing country known"}
    H -->|"no"| I["refused with BillingCountryRequiredException"]
    H -->|"yes"| J["Mollie CreatePaymentRequest for one period of the extras only<br/>sequenceType first, metadata upgrade_from_local and keep_grant"]
    J --> K["LocalToMollieUpgradeHandler"]
    K --> L{"does the gift still run<br/>GrantExtrasPurchaseRefund grantStillRuns"}
    L -->|"no"| M["purchase NOT carried out, see below"]
    L -->|"yes"| N["invoice for the extras<br/>CreateSubscription, source becomes mollie<br/>rest of the gift becomes a PlanWaiver marker until the gift's end date"]
    N --> O["every renewal on a day before the end date<br/>days, not hours: PlanWaiver endDay<br/>plan line and granted addons waived, extras charged"]
    O --> P{"waiver will not cover the next charge<br/>grant_on_expiry"}
    P -->|"end"| Q["CancelSubscription with reason grant_expired<br/>subscription ends with the last free period, extras included"]
    P -->|"continue_paid"| R["MollieSubscriptionPatcher PATCHes to the full amount<br/>marker cleared, the plan is charged from the next renewal"]
```

**Quantities on a gift.** Extras can be bought in a quantity (three registers), and
more units of an addon the gift itself included are extras too: only the added units are
paid. The payment's metadata carries `addon_quantities` and `granted_addon_quantities`, and
the waiver marker keeps the granted quantity (`PlanWaiver::grantedAddons()`): a waiver
covers a granted addon at most at the quantity the gift included, never the units bought
on top. A renewal that Mollie prepared before a quantity moved is settled like one before
an addon change (flow 6): units added are collected, units given back are refunded.

**The gift is gone when the payment for the extras arrives** (SEPA settles days later):
`GrantExtrasPurchaseRefund` books the payment as an invoice, returns it in full as its
credit note (`InvoiceService::createRefund()` → Mollie `CreatePaymentRefundRequest`),
creates no subscription and no waiver, revokes the captured mandate
(`RevokeMollieMandateJob`), dispatches `GrantExtrasPurchaseRefunded` and mails
`GrantExtrasPurchaseRefundedNotification` — each once per payment. A refund Mollie does not
accept is parked under `pending_refund_retries` for `RetryRefundLineJob`.

**Admin without a code** (`AdminExtensionService`, each leaves a one-off coupon and a
redemption as the audit trail): `extendByDays()` = a `period_extension`,
`freePlanPeriods()` = a `plan_waiver`, `extendGrant()` = the gift's end moves later, also
after it became a waiver; `PlanWaiver::setOnExpiry()` switches between `end` and
`continue_paid`. The identical action twice within `REPEAT_GUARD_SECONDS` (a double click,
a second tab) is refused: the claim is written to `subscription_meta.admin_extension_guard`
under the row lock before the action runs, so it holds across processes whatever the cache
store; a refused or failed action removes it at once. Once a gift has ended there is
nothing for `extendGrant()` to extend — free time is then given anew with
`freePlanPeriods()` or `extendByDays()`.

---

## 6. Renewal

**Trigger:** Mollie creates the recurring payment and calls the webhook; the payment
carries a `subscriptionId`. **Handler:** `SubscriptionPaymentHandler::paid()`. No Mollie
call is made to *collect* a renewal — Mollie does that on its own.

```mermaid
flowchart TD
    A["webhook: paid payment with subscriptionId"] --> B{"invoice for this payment exists"}
    B -->|"yes"| Z0{"renewals_after_end_unsettled names this payment"}
    Z0 -->|"no"| Z["re-delivery, nothing to do"]
    Z0 -->|"yes, the first delivery died after the invoice"| H
    B -->|"no"| C["ScheduleSubscriptionChange applyAtRenewal<br/>a change due at this boundary that Mollie was told about is applied first"]
    C --> D["expected net from the LIVE configuration, SubscriptionAmount<br/>minus CouponService computeMarkerDiscount<br/>VAT from VatCalculationService"]
    D --> E["WebhookSupport reconcileWithPaidAmount<br/>difference becomes an adjustment line, event PaymentAmountMismatch"]
    E --> G{"status active, trial or past_due"}
    G -->|"no, cancelled or expired"| F0["renewals_after_end_unsettled: this payment<br/>written before the invoice"]
    F0 --> F1["InvoiceService createForPayment"]
    F1 --> H["WebhookSupport reportRenewalForEndedSubscription<br/>event RenewalCollectedForEndedSubscription<br/>Mollie CancelSubscriptionRequest<br/>UnwantedPaymentRefund, reason renewal_after_end<br/>then the entry is dropped"]
    G -->|"yes"| F["InvoiceService createForPayment<br/>a stale renewals_after_end_unsettled entry for this payment dropped first<br/>period = payment createdAt to plus one interval,<br/>on the anchor day, BillingAnchor forCycle"]
    F --> I
    I{"payment was created for another configuration<br/>SupersededRenewalRefund settle"}
    I -->|"bought nothing: source no longer mollie,<br/>or the cadence has changed"| J0["whole payment refunded through RefundInvoiceService<br/>NOT booked as a new period, handler stops"]
    I -->|"collected too much"| J["surplus refunded through RefundInvoiceService"]
    I -->|"collected too little"| K["UndercollectionCharge settle<br/>event RenewalUndercollected"]
    I -->|"matches"| L["coupon bookkeeping"]
    J --> L
    K --> L
    L --> M["redeemRecurringCouponForRenewal: one redemption per discounted renewal<br/>parked first-charge coupon consumed<br/>spent charge_deferred_until forgotten"]
    M --> N{"marker over at the NEXT charge"}
    N -->|"waiver with on_expiry end"| O["CancelSubscription, reason grant_expired"]
    N -->|"coupon or waiver over"| P["MollieSubscriptionPatcher PATCH to full price<br/>updateRecurringAmountAfterCharge: the amount, no start date<br/>failure: pending_subscription_patch"]
    N -->|"still running"| C2
    O --> Q
    P --> C2
    C2{"period end on the anchor day is not<br/>simply one interval after this charge"}
    C2 -->|"yes, not deferred"| C3["MollieSubscriptionPatcher pinNextChargeDate<br/>Mollie GetSubscriptionRequest: is its own next date the anchor day<br/>no: the date is moved, 6.1, replacing the charged subscription<br/>failure: pending_subscription_patch, reason anchor_pin"]
    C2 -->|"no"| Q
    C3 --> Q
    Q["WebhookSupport collectOutstandingOverage<br/>ChargeUsageOverageDirectly, a Mollie payment of its own"] --> R["WebhookSupport creditPeriodQuota<br/>rollover types add, others reset and credit<br/>a debt still owed is preserved"]
    R --> S["period anchor moved with its anchor day, billing_anchor, seat_count from the invoice<br/>trial to active, past_due to active via statusAfterRecovery<br/>dunning keys cleared<br/>a past_due trial never converted converts here too:<br/>trial_ends_at cleared, trial_converted_at, trial_quota dropped"]
    S --> T["events TrialConverted if it was a trial, also a past_due one, PaymentSucceeded<br/>mails TrialConvertedNotification, InvoiceAvailableNotification"]
    T --> U["CountryMatchService check, last, after everything is booked"]
```

- **Booked:** one invoice per renewal; wallets refilled (`WalletReset`, `WalletCredited`);
  redemption rows for a running discount.
- **Undercollection** (`UndercollectionCharge`): a seat or addon booked after Mollie had
  already created the debit, or a plan change whose payment spanned the renewal. The case is
  claimed under the row lock, a recurring payment for the difference is created with a
  stable idempotency key (`CreatePaymentRequest`, metadata `type = prorata_charge`), the
  customer gets `UndercollectionChargedNotification`, the settlement is invoiced with one
  line naming the plan, or — for seats and addons — one line per component (`seats`, `addon`,
  `addon_seats`, each marked `undercollection`; `UndercollectionCharge::split()`), at the
  total and VAT of the single amount. `SupersededRenewalRefund` writes on the renewal's
  `adjustment` which lines it reduces (`reduces`), so a later credit comes out of the renewal
  line and its balance line in the same share. If the payment fails,
  `SubscriptionPaymentHandler::failed()` takes over — ordinary dunning; a plan or interval
  change from there is an ordinary change, not the reset ([7](#7-failed-renewal-and-dunning)).
  Operators are told only when no automatic way exists. A create that throws is not taken
  for a refusal: Mollie's payment list (`GetPaginatedCustomerPaymentsRequest`) is asked for
  the case's payment, and one found is the case's payment, announced as usual. Only an
  empty list is "Mollie refused" (`payment_not_created`); a list that cannot be read is
  `payment_unknown` — the operators are told to look at Mollie before charging by hand, and
  a payment of that case that arrives later is adopted by `UndercollectionCharge::paid()` /
  `failed()` and booked with the lines and the period it was priced for.
- **Renewal after the end:** booked, credited and refunded automatically
  ([13](#13-refunds-and-the-refunds-the-package-makes-on-its-own)); the lingering Mollie
  subscription is cancelled, or queued as `pending_subscription_cancel`. The decision is
  recorded before the invoice (`subscription_meta.renewals_after_end_unsettled`) and dropped
  once the refund and the cancel are through, so a re-delivery after a first delivery that
  died behind the invoice finishes them instead of stopping at the invoice guard — and a
  renewal that was booked while the subscription ran is never given back on a re-delivery
  after a later cancel. The entry follows the decision of the delivery that writes the
  invoice: a first delivery that judged the renewal ended and died *before* the invoice, with
  the subscription resumed before the re-delivery, leaves an entry the live booking drops.
- **A trial that went past due on its first charge** (the charge failed, or no outcome came
  within the grace days, [7](#7-failed-renewal-and-dunning)) converts with the paid charge
  that recovers it, exactly as a trial does: `trial_ends_at` cleared, `trial_converted_at`,
  the `trial_quota` grant dropped, `TrialConverted`.
- **The anchor day** (`BillingAnchor`, `SubscriptionPaymentHandler::pinNextChargeOnAnchor()`):
  a subscription keeps the day of the month it is charged on through the months that do not
  have it — 31 Jan → 28 Feb → 31 Mar → 30 Apr. `BillingAnchor::forCycle()` derives the day
  from the charge (a charge on a month's last day continues the previous period's longer
  day — or, for the first charge after a trial, the trial end's day), the renewal stores it as `subscription_meta.billing_anchor` beside the period start,
  and `nextBillingDate()` ends the period on it. Wherever that is not simply one interval
  after the charge, the renewal asks Mollie for its own next date and, where that is not the
  anchor day, moves it (`pinNextChargeDate`, [6.1](#61-moving-the-next-charge-patch-or-replacement)),
  so Mollie charges where the period ends whether it counts on from the charge ("drift") or
  from its start date ("clamp"). Under "clamp" that happens once at most — when the start date
  itself was a shortened day; under "drift" after every month shorter than the anchor day. Not for a deferred charge, not when the gift ends the subscription; a deferred
  period is turned over on the anchor day by `PrepareUsageOverageJob`, and the charge that
  ends a deferral — on that day too, since a coupon's free periods are billing periods —
  continues it. A plan, seat or addon change without an interval change
  keeps the running period and with it the day (a change on 28 February of a cycle on the
  31st still renews on 31 March); only a new period start — an interval change, an upgrade
  from Local, a checkout — sets a new day, the day it starts. A Local subscription keeps its
  day the same way: `PrepareUsageOverageJob` turns its period over on the anchor day and
  refills then.
- **Local subscriptions and deferred charges have no renewal webhook.** Their period is
  turned over by `PrepareUsageOverageJob` ([19](#19-scheduled-jobs)).

### 6.1 Moving the next charge: PATCH or replacement

**Trigger:** anything that has to move the date of the next charge of a running Mollie
subscription — the anchor day after a short month (`pinNextChargeDate`), a trial or period
extension (`setNextChargeDate`, `pushNextChargeDate`, `deferNextChargeDate`), and every
`updateRecurringAmount()` that carries a start date: a fully covering code given mid-subscription,
a plan waiver, the end of a deferral, an interval change and the past-due reset.
**Classes:** `MollieSubscriptionPatcher::sendUpdate()`, `MollieSubscriptionReplacer`.
Mollie refuses a new start date once it has charged a subscription (422 "The start date
cannot be changed when the subscription is already charged", measured 17 November 2026);
amount, interval, description and metadata are still taken.

```mermaid
flowchart TD
    A["MollieSubscriptionPatcher sendUpdate<br/>billing:mollie-subscription lock, MollieSubscriptionReplacer withLock"] --> B{"pending_subscription_replacement on the row"}
    B -->|"yes"| B1["MollieSubscriptionReplacer resume first<br/>the id on the row is cancelled"]
    B -->|"no"| C
    B1 --> C["Mollie UpdateSubscriptionRequest<br/>amount, interval, description, metadata, start date"]
    C -->|"taken: not charged yet, trial or deferred start"| Z["done, the subscription keeps its id"]
    C -->|"422 already charged, a start date was sent"| D["MollieSubscriptionReplacer replace<br/>Mollie GetSubscriptionRequest of the old one"]
    C -->|"any other failure"| Y["thrown to the caller: its own retry,<br/>pending_subscription_patch, RetrySubscriptionPatchJob"]
    D --> E["pending_subscription_replacement written<br/>the whole successor: amount, interval, description,<br/>metadata, mandate, webhook, start date"]
    E --> F["Mollie CancelSubscriptionRequest of the old one<br/>404, 410 or 422 has been cancelled count as done"]
    F --> G["Mollie CreateSubscriptionRequest<br/>start date never today or earlier, else tomorrow<br/>idempotency key subscription-replace:old id:date:amount:interval<br/>moved on by each 4xx refusal, marker key_refusals"]
    G -->|"422 same description exists"| H["an earlier attempt created it, answer lost:<br/>Mollie GetPaginatedSubscriptionsRequest, adopted"]
    G -->|"created"| I["mollie_subscription_id = new id, marker cleared<br/>event MollieSubscriptionReplaced"]
    H --> I
    I --> J{"status still active, trial or past_due,<br/>and not Local"}
    J -->|"no, cancelled or downgraded to free meanwhile"| K["WebhookSupport cancelMollieSubscriptionById, the new one"]
    E -.->|"cancel or create failed"| R["marker stays, caller's change stands<br/>RetrySubscriptionReplacementJob after a minute<br/>SweepPendingRetriesJob hourly, never given up<br/>operator mail once after 24 h"]
    R --> B1
```

- **Cancel first, then create.** Mollie keeps a customer's subscription descriptions unique
  among the active ones, so creating first would need another description — and an
  interruption between the two would leave two subscriptions charging. Cancelled first, an
  interruption leaves none: nothing is collected until the successor exists, and the
  marker finishes it. Once the old one is cancelled at most one subscription with this
  description can exist, so a create whose answer was lost cannot be repeated into a second.
- **While a replacement is pending** `MollieSubscriptionGate` neither drops the cancelled id
  (no `MollieSubscriptionReferenceCleared`) nor lets a checkout start
  (`hasLiveMollieSubscription()` answers yes). A customer who cancels in between ends it: the
  retry drops the marker and creates nothing. So does a downgrade to a free plan: its write
  (`UpdateSubscription`, phase 3) drops the marker with the subscription id, and the retry
  abandons a replacement for a Local billable whatever its status — Active alone let it create
  the paid subscription again.
- **Payments of the old subscription** — a renewal that settles days later, its refund, a
  failure, a chargeback — still arrive and are booked as before: the webhook finds the
  billable through the payment's metadata ([17](#17-webhook-intake)), never through the
  subscription id. A cancel aimed at the old id later (`reportRenewalForEndedSubscription`)
  meets Mollie's 422 "has been cancelled", which counts as done.
- **`MollieSubscriptionGate::forceImmediateCharge()`** (the dashboard's "charge now" while a
  trial's first charge is still ahead) stays a plain PATCH to today: it is offered only for a
  subscription whose start date lies ahead, which Mollie has not charged; a refusal is shown
  as an error and replaces nothing.

---

## 7. Failed renewal and dunning

**Trigger:** webhook with status `failed` / `canceled` / `expired` for a payment that has a
`subscriptionId` → `SubscriptionPaymentHandler::failed()`.

```mermaid
flowchart TD
    A["renewal payment failed"] --> B{"status active, trial or past_due"}
    B -->|"no"| Z["ignored"]
    B -->|"yes"| C["status past_due<br/>payment_failure recorded<br/>past_due_since set once, never restarted"]
    C --> D["event PaymentFailed<br/>customer mail SubscriptionPaymentFailedNotification"]
    D --> E{"what happens next"}
    E -->|"Mollie retries and it is paid"| F["SubscriptionPaymentHandler paid<br/>status active, dunning keys cleared"]
    E -->|"customer changes plan or interval"| G0{"BillingPolicy runningPeriodIsPaid"}
    G0 -->|"no, the renewal failed"| G["past-due reset, flow 8<br/>full first period of the new plan charged<br/>ProrataChargeHandler sets active"]
    G0 -->|"yes, only a balance of UndercollectionCharge was declined"| G1["ordinary change, flow 8<br/>unused paid share credited, new plan charged for the days left<br/>period and Mollie start date unchanged"]
    G1 --> G2["UndercollectionCharge configurationLeft closes the declined balance<br/>dunning keys cleared, status active<br/>by UpdateSubscription phase 3 or ProrataChargeHandler"]
    E -->|"customer adds seats or a paid addon"| H["refused with PastDueExpansionNotAllowedException"]
    E -->|"nothing for past_due_max_days, default 30"| I["PrepareUsageOverageJob pass 4"]
    I --> J["CancelSubscription immediately, reason past_due_auto_cancel<br/>Mollie CancelSubscriptionRequest<br/>event SubscriptionCancelled, SubscriptionCancelledNotification"]
    J --> K["next nightly run, pass 1: Expired<br/>event SubscriptionExpired"]
```

What is locked while past due, and what stays:

| | Renewal unpaid (`past_due_since`) | Overage debt only (`overage_past_due_since`) |
|---|---|---|
| Access to the product | stays | stays |
| Usage | only what the wallets hold; nothing may go below zero (`UsageLimitExceededException`) | the same |
| More seats, paid addons, products, a new checkout | refused | refused |
| Fewer seats, addon off, free addon | allowed | allowed |
| Plan or interval change | allowed — the past-due reset; an ordinary change when the period is paid and only a balance was declined | refused — the period is paid |
| Auto-cancel clock `past_due_max_days` | runs | does not run |
| Ends when | a renewal is paid, or a plan or interval change is made | the debt is paid or written off |

Both can hold at once; each ends only its own episode.

---

## 8. Plan and interval change

**Trigger:** plan page, `ChangePlan`, `HasBilling::changeBillingPlan()` →
`UpdateSubscription::update()`. Preview on the page comes from `PreviewService`.
**Webhook:** `ProrataChargeHandler` (metadata `type = prorata_charge`).

`plan_change_mode` (`PlanChangeMode`): `immediate` — only immediate changes;
`end_of_period` — a plan or interval change is scheduled ([10](#10-scheduled-change));
`user_choice` — the caller decides. Seat and addon changes are never governed by it.

```mermaid
sequenceDiagram
    autonumber
    participant U as Plan page
    participant US as UpdateSubscription
    participant V as ValidateSubscriptionChange
    participant PE as ProrataExecutor
    participant M as Mollie
    participant PH as ProrataChargeHandler
    participant P as MollieSubscriptionPatcher

    U->>US: update with a SubscriptionUpdateRequest
    Note over US: cache lock billing subscription-change, loser gets SubscriptionChangeInProgressException
    rect rgb(235, 235, 235)
    Note over US,V: phase 1, decide, nothing sent
    US->>V: validate a SubscriptionChangeContext
    Note over V: hidden plan, plan or addon not sold in the billing country, unsold interval, seats, addons, wallet usage, mandate, no change pending, period not lapsed
    US->>US: coupons validated, ProrataComposer builds charge and refund lines from a PlanChangeIntent
    US->>US: a recurring code: CouponService recurringMarkerFor builds the marker phase 3 will write, carried on the PlanChangeIntent
    end
    rect rgb(235, 235, 235)
    Note over US,M: phase 2, Mollie, no transaction open
    US->>PE: execute
    alt charge lines, upgrade
        PE->>M: CreatePaymentRequest, recurring, type prorata_charge
        PE-->>US: pending_prorata_change stored, event PlanChangePending
        Note over US: the plan is NOT switched yet
    else charge equals credit, sidegrade
        PE->>PE: InvoiceService createPlanSwitchInvoice, nets to zero
        PE->>P: PATCH the recurring amount, UpdateSubscriptionRequest
    else credit only, downgrade
        PE->>P: PATCH the recurring amount, UpdateSubscriptionRequest
        PE->>M: CreatePaymentRefundRequest per credited line, credit note
    else target bills nothing, downgrade to free
        US->>P: cancelForFreeDowngrade, CancelSubscriptionRequest
    end
    end
    rect rgb(235, 235, 235)
    Note over US: phase 3, write, one short transaction, row lock re-taken
    US->>US: plan, interval, seats, addons, coupon redemptions
    US->>US: WalletPlanChangeAdjuster adjust, overage charge handed out
    end
    US->>M: deferred overage charge, CreatePaymentRequest, after the commit
    US-->>U: events PlanChanged, SubscriptionUpdated, after commit
    M->>PH: webhook for the prorata charge, days later with SEPA
    alt paid
        PH->>PH: invoice, document, wallets rebalanced, refund lines paid out, plan switched, coupons redeemed
        Note over PH: each step recorded in pending_prorata_change.progress, a re-delivery after a crash resumes after the last one
        PH->>P: PATCH amount, and cadence for an interval change or past-due reset
        PH-->>U: events PaymentSucceeded, PlanChanged, InvoiceAvailableNotification
    else failed
        PH->>PH: pending state cleared, seats and addons put back
        PH->>P: recurring amount reverted
        PH-->>U: event PlanChangeFailed, PlanChangeFailedNotification
    end
```

- **Three phases, one cache lock.** No Mollie call sits in a transaction; phase 3 re-reads
  `subscription_meta` because a job may have written to it in between.
- **The last attempt's outcome goes when a new change is accepted:** `plan_change_failed_at`,
  its reason and `plan_change_unfinished` are dropped after validation, before any Mollie
  call, so the plan and addon pages report the change the customer is watching, not the one
  before it.
- **Booked:** upgrade → prorata invoice when the charge clears; sidegrade → a plan-switch
  invoice that nets to zero; downgrade → a credit note per refunded line
  (`CreditNoteIssued`); wallets rebalanced, purchased units kept.
- **Downgrade to a free plan:** Mollie subscription cancelled, source becomes `local`,
  status normalised to `active`, coupon marker and dunning keys cleared.
- **Past-due reset:** a plan or interval change on a subscription with an unpaid renewal
  charges the full first period of the target and restarts the cycle.
- **During a trial:** a plan or interval change ends the trial and is charged; seats and
  addons inside the trial are free.
- **Failures and stragglers:**
  - PATCH fails → `pending_subscription_patch` → `RetrySubscriptionPatchJob` (dispatched at
    once and by `SweepPendingRetriesJob`); given up after 24 h with an operator mail.
  - An interval change or past-due reset moves Mollie's start date; on a charged subscription
    Mollie refuses that, and the subscription is replaced with the new amount, interval and
    start date ([6.1](#61-moving-the-next-charge-patch-or-replacement)).
  - Refund line refused → `pending_refund_retries` → `RetryRefundLineJob`.
  - The prorata webhook never arrives → `CleanupStalePendingProrataChangeJob` asks Mollie;
    a paid charge with no invoice is delivered from there through
    `MollieWebhookController::replayDelivery()`, so the change is carried out as the webhook
    would have.
  - The webhook run dies after the invoice (a fatal, the time limit) → the next delivery
    finds the invoice *and* the change still waiting for this payment, and
    `ProrataChargeHandler::paid()` resumes after the last step recorded in
    `pending_prorata_change.progress` instead of skipping it as done. If a renewal was
    booked in between, it does not resume and alerts the operators
    (`AdminPlanChangeFailedNotification`) instead. A refund line of the dead run counts as
    paid only while its credit-note booking stands (`InvoiceService::refundTokenBookings()`);
    one whose refund Mollie reported `failed`/`canceled` since is posted again through
    `createRefund()`, not held as an outcome nobody knows.
  - The customer cancels the pending change (`UpdateSubscription::cancelPendingPlanChange()`,
    Mollie `CancelPaymentRequest`); if the payment settles anyway it is returned by
    `UnwantedPaymentRefund` (`change_cancelled`), likewise when the subscription has ended in
    the meantime (`subscription_ended`).
  - The charge settles in the *next* period → `ProrataChargeHandler` recomposes the credit,
    then `UndercollectionCharge` or `SupersededRenewalRefund::refundOverpaid()` settles the
    period the change landed in.
- The legacy mid-cycle payment types `prorata`, `addon`, `seats` are still accepted by
  `SingleChargeHandler` (`UpdateSubscription::applyPendingPlanChange()`).
- **A second change in a period whose plan change settled after the renewal** is settled
  as if the period had been paid on the plan in between from its first day:
  `ProrataComposer::planRefundLines()` credits the renewal's plan line (and the balance line
  of `UndercollectionCharge`, which names the plan and carries `undercollection`).
  A balance still open when its plan or interval is left is noted by
  `UndercollectionCharge::configurationLeft()` and, if it is paid later, returned except for
  the days the configuration ran; a declined one is closed by the same call. Seats or addons
  given back while their balance is out are noted by `componentsGivenBack()`.
- **From past due**, `BillingPolicy::isPastDueReset()` decides: a failed renewal → the reset
  (full first period, `ProrataComposer` charges only, Mollie start date moved); a paid
  period with a declined balance (`BillingPolicy::runningPeriodIsPaid()`) → this flow as it
  stands, and the change ends the dunning.
- **Under a fixed-amount coupon after a downgrade that settled across the renewal**, plan,
  seat and addon lines are credited at no more than the share the discount leaves of the
  current configuration (`ProrataComposer`).
- **A cancelled or expired subscription** is not charged for a change:
  `ValidateSubscriptionChange::assertSubscriptionStillRuns()` throws
  `SubscriptionEndedChangeNotAllowedException` for a plan or interval change before anything
  is collected; the preview carries the blocking error `subscription_ended`.
- **Addons the target plan does not allow** are dropped by the change itself
  (`UpdateSubscription`), as the preview announces.
- **An interval change starts a new cycle on the day it is made.** Charged, the prorata
  webhook moves the period start; in force at once (a recurring code covers its whole
  charge) phase 3 does, so the period runs on the day Mollie's reset start date runs on.
- **A recurring code with a change** prices Mollie's PATCH with the discount as it will be
  on the next charge (`CouponService::computeDiscountOfMarkerOn()`), and counts its periods
  from the running period when it discounts the change's own charge, otherwise from the next
  charge ([4.2](#42-recurring)).

---

## 9. Seats and addons

**Trigger:** seats page → `SyncSeats`; addons page → `EnableAddon` / `DisableAddon` /
`SetAddonQuantity` (also the admin's subscription tab); the app, asynchronously →
`SyncSeatsJob`. All end in `UpdateSubscription::update()`.

```mermaid
flowchart TD
    A["seats page: SyncSeats<br/>absolute count, max_seats enforced<br/>SeatCountExceedsMaximumException"] --> D
    B["addons page: EnableAddon, DisableAddon or SetAddonQuantity<br/>pass a CLOSURE, resolved under the change lock<br/>AddonQuantityOutOfRangeException outside min..max"] --> D
    C["app: SyncSeatsJob, preferably byDelta<br/>cache lock billing seat-sync, requeued up to 5 times<br/>also when another change holds the change lock, SubscriptionChangeInProgressException<br/>waits for another change's payment: requeued every 10 min, 7 days at most"] --> A
    D["UpdateSubscription update"] --> E{"state of the subscription"}
    E -->|"trial"| F["free: no charge, no credit<br/>Mollie PATCHed, the first real charge carries it"]
    E -->|"past_due and more seats or a paid addon"| G["refused with PastDueExpansionNotAllowedException"]
    E -->|"Local and a paid extra"| H["refused with LocalSubscriptionDoesNotSupportPaidExtrasException<br/>a gifted plan goes through StartGrantExtrasPurchase, flow 5"]
    E -->|"active Mollie"| I{"more or less"}
    I -->|"more"| J["phase 2: CreatePaymentRequest for the prorata, type prorata_charge<br/>and PATCH of the recurring amount in the same call"]
    J --> K["phase 3: seat_count, active_addon_codes and addon_quantities written AT ONCE<br/>events SeatsChanged, AddonEnabled, AddonQuantityChanged, SubscriptionUpdated"]
    K --> L{"prorata payment"}
    L -->|"paid"| M["ProrataChargeHandler: invoice, PaymentSucceeded"]
    L -->|"failed"| N["seats, addons and quantities put back, Mollie amount reverted<br/>PlanChangeFailed, PlanChangeFailedNotification"]
    L -->|"subscription cancelled first"| N2["CancelSubscription, UpdateSubscription tryCancelPendingPlanChange<br/>payment cancelled or returned when it settles, flow 13<br/>seats and addons put back, ProrataChargeHandler restoreUnpaidChange"]
    I -->|"less"| O["PATCH, then credit note per line through InvoiceService createRefund<br/>events SeatsChanged, AddonDisabled, AddonQuantityChanged, SubscriptionUpdated"]
```

- **Quantifiable addons** (`quantity` in the catalog, "extra register × 3") move like seats:
  more units are charged pro rata and PATCHed, fewer are credited per unit. The quantity is
  stored in `subscription_meta.addon_quantities` (only above 1) through
  `AddonQuantities::writeToMeta()`; `active_addon_codes` stays the answer to "is it active".
  An addon set given as a list of codes keeps the quantities held, a `code => quantity` map
  names them. The checkout carries `addon_quantities` next to `addon_codes` in the payment
  metadata and the subscription spec (flows 1 and 2), and Mollie's subscription metadata
  gains `addon_quantities` only when a quantity is above 1. What a plan includes and every
  unit grants (`included_capacities`, `grants_capacity`) is read with
  `HasBilling::getBillingCapacity()`; the package does not count what the app uses.
  Every path that sets a quantity checks it with `AddonQuantities::assertSellable()` — a
  change now, one scheduled for the period end (`ScheduleSubscriptionChange`), a gifted
  tenant's purchase, an upgrade from a free plan. A higher quantity counts as an expansion
  (`AddonQuantities::expanded()`): refused while past due, now and for the period end. A gift
  coupon covers one unit of each addon it names. A plan change that waits for its charge (flow 8) announces a moved
  quantity from `ProrataChargeHandler` when it is applied: `AddonQuantityChanged` and
  `addonQuantitiesChanged` in the `SubscriptionUpdated` diff. A quantity goes with its code:
  `HasBilling` drops it, on the row re-read under a lock, whenever `active_addon_codes` no
  longer lists the addon. A change scheduled with a list of codes — and every change stored
  before quantities existed — takes the quantities held when it is applied; only one that
  named its quantities (`addon_quantities_named`) keeps them.

- **A seat or addon change is applied before its charge clears**, a plan change after —
  that is the one difference from flow 8, and why the failure path has to take it back.
  So does every path that takes the waiting change off: the withdraw
  (`UpdateSubscription::tryCancelPendingPlanChange()`, which `CancelSubscription` calls) and a
  charge that settles after the subscription was cancelled
  (`ProrataChargeHandler::reportUnapplicableCharge()`, while the subscription is `Cancelled`).
- **Addons priced per seat** have two lines, `addon` and `addon_seats`. Switching the addon
  moves both; a seat change moves only the difference in *charged* addon seats
  (`SubscriptionAmount::addonChargedSeats()`). The plan's seat count is read from the plan's
  own `seats` line only.
- **A recurring coupon** entered with the change is redeemed in phase 3, but its marker is
  built in phase 1 (`CouponService::recurringMarkerFor()`) and travels on the
  `PlanChangeIntent`: every PATCH of the change — the executor's and phase 2c's — is priced
  from it, so the first amount Mollie is sent is already the discounted one. Nothing of the
  coupon is written before the change itself: a phase 3 that rolls back (the campaign filled
  up in the meantime) leaves no redemption, and Mollie, which already holds the discount, is
  re-priced from the committed state (`PlanWaiver::syncMollieOrQueue()`). A PATCH that
  failed is queued as before; the retry reads the marker as written. Only then — the PATCH
  did not reach Mollie — is Mollie re-priced once more after the commit.
- **A relative change is never wrapped in a transaction.** `AddonNotAllowedException` and
  `SeatDowngradeRequiredException` come from `ValidateSubscriptionChange`.
- **On a cancelled subscription** an added seat or paid addon is refused
  (`SubscriptionEndedChangeNotAllowedException`); one given back is credited at the unused
  paid share, the end date stays, and `MollieSubscriptionPatcher::updateForIntent()` sends
  nothing to the cancelled Mollie subscription. In the grace period (cancelled, end still
  ahead) the refusal is its subclass `SubscriptionEndingBookingNotAllowedException`, which
  names the end date and says to withdraw the cancellation first; the addons and seats
  screens do not offer the booking at all and link to the dashboard's "Resubscribe". An
  addon that bills nothing stays bookable.
- **The seat and addon screens show the amount collected or credited now** before the
  change is confirmed, from `PreviewService::previewUpdate()`.

---

## 10. Scheduled change

**Trigger:** `UpdateSubscription::update()` resolving to `end_of_period` →
`ScheduleSubscriptionChange::schedule()`. **Applied by:** the renewal itself, or the nightly
pass 5 → `ApplyScheduledChangesJob`. **Admin:** the scheduled-changes list.

```mermaid
flowchart TD
    A["ScheduleSubscriptionChange schedule<br/>scheduled_change and scheduled_change_at stored<br/>event SubscriptionChangeScheduled"] --> B["Mollie is told the new amount ahead of the boundary<br/>when the target keeps the cadence, mollie_prepatched"]
    B --> C{"before the boundary"}
    C -->|"customer cancels it"| D["cancel: event SubscriptionChangeCancelled<br/>Mollie amount put back<br/>a change waiting for this change's own payment is withdrawn with it"]
    C -->|"another change moves the configuration"| E["realignScheduled<br/>event SubscriptionChangeRescheduled"]
    C -->|"subscription is cancelled"| D
    C -->|"boundary reached"| F{"who gets there first"}
    F -->|"renewal webhook"| G["SubscriptionPaymentHandler calls applyAtRenewal<br/>the renewal is invoiced for the NEW configuration"]
    F -->|"nightly pass 5"| H["PrepareUsageOverageJob dispatches ApplyScheduledChangesJob<br/>unique per billable"]
    H --> I{"subscription still runs"}
    I -->|"no"| J["change dropped, never applied to an ended subscription"]
    I -->|"yes"| K{"renewal of this period booked yet"}
    K -->|"no"| L["waits, at most WAIT_FOR_RENEWAL_DAYS, 7"]
    K -->|"yes"| M["apply: UpdateSubscription update as an internal re-entry"]
    L --> M
    M -->|"ok"| N["scheduled_change cleared<br/>events PlanChanged and the others of flow 8"]
    M -->|"throws"| R{"had the attempt already created the prorata payment"}
    R -->|"yes"| S["payment id noted on scheduled_change, charge_payment_id<br/>later attempts are refused by the validator: no second payment"]
    R -->|"Mollie took it, the answer was lost"| Y["prorata_charge_in_creation noted before the call, token in the metadata<br/>token noted on scheduled_change, charge_token"]
    Y --> O
    Y -.->|"next attempt, same change"| Z["InvoiceService resolveChargeInCreation, Mollie GetPaginatedCustomerPaymentsRequest<br/>adoptChargeInCreation: the lost payment becomes the pending one, no second payment"]
    Y -.->|"its webhook first"| Z2["ProrataChargeHandler paid adopts it and carries the change out"]
    R -->|"no"| O{"attempt below MAX_APPLY_ATTEMPTS, 3"}
    S --> O
    O -->|"yes"| P["kept, tried again on the next nightly run"]
    P --> M
    S -.->|"the payment settles before the next attempt"| T["ProrataChargeHandler paid carries the change out<br/>the next run finds it in place and clears scheduled_change"]
    O -->|"no, or the state refuses it for good"| Q["dropped: event SubscriptionChangeApplyFailed<br/>customer mail ScheduledChangeNotAppliedNotification<br/>operator mail AdminPlanChangeFailedNotification<br/>scheduled_change_dropped kept 14 days for the screens"]
    Q --> U{"a change is waiting for this change's own payment"}
    U -->|"no"| V["nothing else to undo"]
    U -->|"yes"| W["UpdateSubscription withdrawPendingChangeForPayment<br/>Mollie GetPaymentRequest, CancelPaymentRequest where still allowed<br/>pending_prorata_change and pending_plan_change cleared<br/>seats, addons and the Mollie amount put back"]
    W -->|"not cancelable, or settled already"| X["orphaned_prorata_payment kept<br/>when the payment arrives: UnwantedPaymentRefund, reason change_cancelled, flow 13"]
    G --> N
```

- A renewal that was created at Mollie *before* the change could reach it settles at the old
  amount: `SupersededRenewalRefund` returns the surplus, `UndercollectionCharge` collects a
  shortfall ([6](#6-renewal)).
- Applied on request ("apply now" in the portal) a failure is shown on the screen and the
  change stays booked — attempts are only counted for the unattended run. A payment that
  attempt created is noted on the change all the same.
- **Applied before the boundary, a pre-announced upgrade waits for its prorata payment** like
  any immediate upgrade (flow 8), and `scheduled_change` — with `mollie_prepatched` — is cleared.
  `apply()` therefore puts Mollie back to the configuration the customer is on now
  (`restoreRecurringAmount()`); Phase 2 PATCHes it forward when the charge clears, and a
  declined or withdrawn change leaves nothing at Mollie to undo.
  The portal's "Apply now" announces nothing at that point (it used to say "Plan changed."):
  the waiting notice speaks, and the poll that sees the charge settle says "changed" or
  "failed".
- **A failure after the prorata payment exists** (`update()` threw once
  `InvoiceService::createCharge()` had returned — an app listener on `PlanChangePending`, a
  failed write) leaves the payment in flight. No later attempt creates a second one: the
  validator refuses a change while another waits for its payment. If the stored change is then
  given up — attempts used up, refused, cancelled by the customer or the operator — the change
  waiting for *that* payment goes with it (`UpdateSubscription::withdrawPendingChangeForPayment()`),
  so a payment that settles later is returned in full ([13](#13-refunds-and-the-refunds-the-package-makes-on-its-own))
  instead of carrying out a change the customer was told is off. A waiting change that names a
  different payment — an immediate seat change made in the meantime — is not touched.
- **A payment whose creation went unanswered** (Mollie took it, the answer was lost) is found
  again by the token written into `prorata_charge_in_creation` before the call: adopted by the
  next attempt for the same change or by its own webhook, cancelled or returned for a different
  one, withdrawn with a dropped change. The daily `CleanupStalePendingProrataChangeJob` drops a
  note nobody took over within 48 hours and retries the cancel of a payment Mollie could not be
  asked about (`lookup_failed`). See plan-changes.md, "A payment whose creation went unanswered".
- **While past due** `ScheduleSubscriptionChange::schedule()` refuses an expansion
  (`PastDueExpansionNotAllowedException`) and, under a pure overage debt, every plan or
  interval change; a reduction is stored and the plan screen says the open payment remains
  due. `ScheduleSubscriptionChange::apply()` gives the same answer on the night: an expansion
  is dropped at once, a reduction applied.
- **What became of a scheduled change is shown**: `ScheduleSubscriptionChange::retryState()`
  ("attempt n of 3") and `ScheduleSubscriptionChange::droppedNotice()` feed the dashboard,
  the plan screen and the operator's list; `UndercollectionCharge::cases()` feeds the
  balance-charge notices and the operator's table.

---

## 11. Usage and overage

**Trigger:** the app calls `HasBilling::recordBillingUsage()` → `WalletUsageService::debit()`.
Collection: `PrepareUsageOverageJob` (nightly, or `billing:prepare-overage` →
`PrepareOverageCommand`) → `ChargeUsageOverageDirectly` → webhook `SingleChargeHandler`
(metadata `type = overage`).

```mermaid
flowchart TD
    A["WalletUsageService debit<br/>billable row lock, then wallet lock"] --> B{"may this billable go below zero<br/>canChargeBillingOverage"}
    B -->|"no: Local, no mandate, overage not allowed,<br/>no overage price, or past_due"| C{"enough units left"}
    C -->|"no"| D["nothing booked<br/>UsageLimitExceededException, event UsageLimitReached"]
    C -->|"yes"| E["units withdrawn"]
    B -->|"yes"| F["units withdrawn, balance may go negative<br/>event UsageLimitReached when it crosses zero"]
    E --> G["threshold crossed: UsageThresholdNotification, sent after the commit"]
    F --> G
    F --> H["night before the renewal, or before a cancelled subscription ends:<br/>PrepareUsageOverageJob cases A and B"]
    H --> I{"a charge already in flight"}
    I -->|"yes"| J["skipped, one overage charge at a time"]
    I -->|"no"| I2{"below minimum_overage_charge_net<br/>no standing debt, the subscription has not ended,<br/>and the plan has overage for every type owed"}
    I2 -->|"yes"| I3["BelowMinimum: no payment, no snapshot<br/>units stay on the wallet with price and usage period, the next quota pays for them<br/>the rest adds up until the minimum is met"]
    I2 -->|"no"| K["ChargeUsageOverageDirectly handle<br/>lines from the negative wallets<br/>snapshot usage_overage with the usage period, status pending"]
    K --> L["Mollie CreatePaymentRequest, recurring, type overage<br/>idempotency key on the dunning cycle and the payment before it<br/>moved on by each 4xx refusal, snapshot key_refusals"]
    L -.->|"4xx refusal, MollieRefusal isDefinite"| L1["nothing charged, known: no payment_unknown_at<br/>refusal counted, snapshot stays pending without id<br/>RetryUsageOverageChargeJob ladder, then nightly pass 3"]
    L1 --> L
    L -.->|"timeout, 5xx, lost answer"| L2["payment_unknown_at: debt frozen<br/>until CleanupStalePendingOverageChargeJob has asked Mollie"]
    L --> M{"webhook"}
    M -->|"paid"| N["SingleChargeHandler paid<br/>invoice for the snapshot usage period, units credited back to the wallet<br/>markers cleared, past due for debt released<br/>events OverageCharged, PaymentSucceeded, InvoiceAvailableNotification"]
    M -->|"failed"| O["RetryUsageOverageChargeJob<br/>event OverageChargeFailed per failed payment"]
    O --> O2{"cycle already over, status failed"}
    O2 -->|"yes: a late failure, e.g. canceled after the cleanup"| O3["nothing: the debt rests for a renewal"]
    O2 -->|"no"| P{"3 payments of this cycle failed"}
    P -->|"no"| P2["failed id leaves payment_id for previous_payment_ids"]
    P2 --> L
    P -->|"yes"| Q["ChargeUsageOverageDirectly deferFailedCycle"]
    Q --> R{"renewal re-collections used, MAX_RENEWAL_RECOLLECTIONS 3"}
    R -->|"left"| S["debt STANDS: taken off the wallet, kept as money<br/>status past_due under overage_past_due_since<br/>customer mail OverageBillingFailedNotification"]
    S --> T["each later renewal: WebhookSupport collectOutstandingOverage<br/>a fresh cycle, not before RECOLLECT_AFTER_DAYS 3<br/>or the operator's Retry in the past-due list"]
    T --> L
    R -->|"spent"| U["written off: event OverageWrittenOff<br/>operator mail AdminOverageBillingFailedNotification<br/>past due for debt released"]
    M -->|"never arrives"| V["CleanupStalePendingOverageChargeJob asks Mollie<br/>GetPaymentRequest, finishes the lost delivery or frees the slot"]
```

- **The sweep only creates the payment.** Wallet reset and period anchor belong to the
  renewal ([6](#6-renewal)); the renewal also charges whatever the sweep missed, and its
  reset preserves a debt that is still owed.
- **The invoice states the period the usage was in**, not the billable's period when the payment
  settles: every snapshot line carries its usage period from its first charge on, so a SEPA
  payment that settles after the renewal, a retry created in the next period and a standing debt
  collected later together with new overage are each invoiced line by line for the period they
  charge. The payment's metadata carries the lines without periods and labels, and
  no lines at all where they would exceed Mollie's 1024 bytes; the webhook completes them from
  the snapshot (`SingleChargeHandler::overageLines()`). A payment from before the upgrade is dated by Mollie's
  `createdAt`.
- **A create-payment call that never came back** leaves a snapshot without a payment id
  (`payment_unknown_at`). It is not retried blindly beyond Mollie's one-hour idempotency
  window; the cleanup job looks the payment up
  (`GetPaginatedCustomerPaymentsRequest`) and adopts it or frees the slot. That holds for
  every payment of a cycle, not only its first: a retry moves the failed payment's id to
  `previous_payment_ids` before it asks for the next one, so its key is new (Mollie would
  otherwise answer with the failed payment), a lost answer is marked, and the lookup skips
  the cycle's earlier payments and waits an hour from the retry rather than from the cycle.
  "Mollie holds no such payment" is not the end of the cleanup's pass: a cycle older than
  `HARD_LIMIT_DAYS` (14) whose payment cannot be created — a mandate Mollie invalidated
  after the previous attempt failed — is deferred there (`deferFailedCycle`, past due for
  the debt) instead of being retried by pass 3 every night.
- **A create-payment call Mollie refused** (a 4xx per `MollieRefusal::isDefinite()`: not 408,
  409 or a refusal of the key itself; 429 counts) charged nothing, and that is known — so it
  is **not** marked `payment_unknown_at` and the debt is not frozen (27 November 2026). The
  refusal is counted (`key_refusals`, the next attempt sends a new key), the snapshot stays
  `pending` without an id, and the retry ladder runs at once; pass 3 dispatches it again the
  next night. A ladder spent on refusals ends in `failed()` as before (operator mail, no
  dunning). A refused plan-change charge stays in the snapshot rather than also going back
  to the wallet.
- **The whole pass fails three times:** `AdminOverageSweepFailedNotification`.
- **Local subscriptions** are hard-capped and never charged; the one exception is a debt a
  downgrade to the free plan left behind with a recorded price, collected at the Local
  period boundary if the mandate survived.
- **Plan change with usage:** `WalletPlanChangeAdjuster` rebalances; what it cannot resolve
  is charged by `ChargeUsageOverageDirectly::handleExplicit()` after the commit. Debt that is
  not consumption on the plan being left — units an in-flight overage charge is collecting,
  excess an earlier change left with its price — is carried, not billed again
  (`WalletPlanChangeAdjuster::carriedDebtUnits()`), and `PreviewService` quotes the excess
  without it, so the screen shows what the change bills. While another overage charge holds
  the slot (`ChargeUsageOverageDirectly::slotIsTaken()`: a payment on its way, or a charge
  Mollie refused that waits for its retry), `handleExplicit()` refuses and
  the excess stays on the wallet for the next sweep; the preview says so
  (`usageOverageAwaitsChargeInFlight`). Without a mandate an excess the new plan cannot
  absorb is not charged later: `ValidateSubscriptionChange::validateWalletUsage()` refuses
  the change (`DowngradeRequiresMandateException`, also when a scheduled change is applied),
  and the preview runs the same check (`assertUnresolvedOverageIsChargeable()`), flags
  `usageOverageRequiresMandate` and blocks the change.
- **Units priced per quantity that come to 0.00** are held back with their price and period, or let
  go where the plan has no overage for the type (`settleUnitsWorthNothing()`, before every charge
  from the wallets; at a plan change `recordedUnitsDue()`).
- **Two processes charging one customer:** the second stands down (`UsageOverageChargeOutcome::InProgress`)
  — it does not get the lock `billing:overage-charge:{id}`, or what is owed has changed since it was
  read (charged, settled, or set aside by the expiry). It writes nothing; what it had read is charged
  by the first one or stays on the wallet for the next pass.
- **A charge from the wallets after one Mollie refused** replaces its snapshot and takes the lines
  along that are on no wallet any more (`refusedLinesOffTheWallet()`).
- **An excess below `minimum_overage_charge_net`** is not charged by the change either: it goes back
  on the wallet with the old plan's price, and the preview says so (`usageOverageBelowMinimum`).
  Where the new plan has no overage for the type it is charged with the change all the same
  (`usageOverageDueWithChange`), together with what earlier periods held back — carried on, it
  would never reach the minimum and refuse the customer all usage.
- **At the end of a subscription** what is open is charged whatever the amount: by the expiry
  (pass 1 of `PrepareUsageOverageJob`, before it wipes the plan), or at once by an immediate
  cancellation. The night before the end the minimum still applies, so what it holds back and the
  usage of the last day are one payment. While another overage payment is in flight — the direct
  debit of the night before — there is no slot for a second one: the rest leaves the wallet with its
  price and period (`ChargeUsageOverageDirectly::setAsideAfterEnd()`, `subscription_meta.usage_overage_after_end`),
  and pass 3 charges it the first night the slot is free. Without a mandate the units stay on the
  wallet and the quota of a later subscription pays for them.
- **Immediate cancellation** charges the open overage at once ([15](#15-cancellation-resubscribe-expiry)),
  for a period that ends with the cancellation day, not with the billing date it never
  reaches (`ChargeUsageOverageDirectly::currentUsagePeriodEnd()`: bound 00:00 UTC of the
  day after an end that has passed, capped at the next billing date).
- `UsageOverageChargeResult` / `UsageOverageChargeOutcome` say which of "nothing owed",
  "payment created", "failed" happened.

---

## 12. One-time orders

**Trigger:** products page, `HasBilling::purchaseOneTimeOrder()` →
`StartOneTimeOrderCheckout`. **Webhook:** `OneTimeOrderHandler` (metadata
`type = one_time_order`).

```mermaid
flowchart TD
    A["StartOneTimeOrderCheckout"] --> B{"allowed"}
    B -->|"past_due"| C["refused with PastDueExpansionNotAllowedException"]
    B -->|"Local subscription"| D["refused with LocalSubscriptionCannotPurchaseProductsException"]
    B -->|"yes"| E["quote: price minus single_payment coupons, stackable ones in turn"]
    E --> F{"net is 0"}
    F -->|"yes"| G["inline, no Mollie call:<br/>0 EUR invoice and redemptions in ONE transaction<br/>a refused redemption aborts the order"]
    F -->|"no"| H["Mollie CreatePaymentRequest<br/>metadata type one_time_order, product, coupon codes"]
    H --> I{"webhook"}
    I -->|"paid"| J["OneTimeOrderHandler paid<br/>invoice, coupons redeemed"]
    I -->|"failed"| K["event OneTimeOrderFailed"]
    G --> L["wallet credited when the product carries usage<br/>purchased balance raised, survives resets"]
    J --> L
    L --> M["events OneTimeOrderCompleted, PaymentSucceeded<br/>InvoiceAvailableNotification"]
```

Refunds made in the Mollie dashboard for such a payment are synced like any other
([13](#13-refunds-and-the-refunds-the-package-makes-on-its-own)).

---

## 13. Refunds, and the refunds the package makes on its own

**Trigger (manual):** admin refunds list / invoices tab → `RefundInvoiceService`
(`MollieBilling::refunds()`). **Trigger (sync):** a refund created in the Mollie dashboard →
webhook → `RefundHandler`.

```mermaid
sequenceDiagram
    autonumber
    participant A as Admin panel
    participant R as RefundInvoiceService
    participant DB as Database
    participant M as Mollie
    participant I as InvoiceService

    A->>R: refundFully, refundPartially, refundLine, refundOverageUnits
    Note over R: cache lock billing invoice-refund, loser gets RefundInProgressException
    R->>DB: phase 1 decide, row lock, remaining refundable amount
    Note over R: InvalidRefundTargetException, RefundExceedsInvoiceAmountException, RefundExceedsLineAmountException
    R->>M: phase 2, CreatePaymentRefundRequest with idempotency key invoice-refund<br/>metadata reason_code, reason_text
    alt Mollie refuses
        R-->>A: nothing booked, operator mail AdminRefundFailedNotification
        Note over R: a 4xx is counted under refund_key_refusals, the retry sends the next key<br/>a timeout, 5xx or lost answer keeps the key
    else accepted
        R->>DB: phase 3 write, row lock
        R->>I: createCreditNote with deferDocument, refunded_net raised
        R->>DB: wallet units handed back when requested
        R->>I: PDF rendered and stored after the commit
        R-->>A: events CreditNoteIssued, InvoiceRefunded, WalletCredited
        R-->>A: customer mail RefundProcessedNotification
    end
```

- **By line** (`RefundInvoiceService::refundLine()`, the line select in the admin refund
  modal): the credit note carries one line for that invoice line
  (`InvoiceService::creditLineFor()`), at its rate and within what is left of it
  (`InvoiceService::refundableLines()`); more is refused with
  `RefundExceedsLineAmountException`. Money only — an overage line's units are handed back
  by `refundOverageUnits`. An amount refund is spread over the lines by what is left of
  each, so a line refunded before takes no share of a later one.
- **Webhook sync** (`RefundHandler`): deduplicated by Mollie refund id; a refund Mollie
  later reports as `failed` or `canceled` is taken out again with a reversal document —
  `RefundReversed`, operator mail `AdminRefundFailedNotification`. A dashboard refund is
  booked as Other, "synced from Mollie dashboard"; a refund `RefundInvoiceService` posted
  whose answer was lost (or whose phase 3 failed) is booked under the reason it carries as
  metadata — so a country correction's own refund still reads as the correction's.
- **Refund lines of a plan change** go through `InvoiceService::createRefund()`; a refused
  line is parked under `pending_refund_retries` and posted again by `RetryRefundLineJob`
  (1 min, 5 min, 30 min, 2 h, then every 2 h; 7 days at most, then dead-lettered with an
  operator mail). One job per line, one at a time per billable. The line's token goes to
  Mollie as refund metadata, and `RefundHandler` stamps it onto the credit note it books for
  that refund: a retried line whose token or replayed refund id is already on a credit note
  is settled, not posted again; a line whose earlier call threw is first looked up in the
  payment's refund list by its token (Mollie keeps the idempotency key one hour only). A
  token whose booking was reversed (Mollie reported the refund `failed`/`canceled`) settles
  nothing: the line is posted again under a moved-on key.
- **A refusal moves the key on, nothing else does.** Mollie binds an idempotency key to a 4xx
  for an hour (measured 26 November 2026), so a retry with the same key after the reason has
  gone — the balance topped up, the mandate replaced — is refused again. After a definite
  refusal (`MollieRefusal::isDefinite()`: a 4xx other than 408, 409 or a refusal of the key
  itself) the next attempt sends the stable key plus `:refused-n`
  (`MollieRefusal::key()`): the admin refund counts it in `subscription_meta.refund_key_refusals`
  per invoice, a refund line on the line (`refund_key_refusals`, read back by
  `RetryRefundLineJob` from the stored entry), the overage charge and the subscription
  replacement on their snapshot or marker (`key_refusals`). A timeout, a 5xx or a lost answer
  leaves the count alone, so that retry replays what Mollie may have done. A refund line's
  `refund_token` in the metadata never changes, so the lookup after a lost answer finds the
  refund whichever key created it.
- Every announcement after a refund has been paid and booked (`CreditNoteIssued`,
  `InvoiceRefunded`, `RefundProcessedNotification`) goes through
  `InvoiceService::announceBooked()` or an equivalent guard: a listener's throw is
  reported, never turned into a failed refund.
- A regenerated document dispatches `InvoicePdfRegenerated`.

### Automatic refunds

Every payment the package receives becomes an invoice, and a payment nobody wants becomes
that invoice's credit note — never a refund without a trace.

```mermaid
flowchart TD
    A["a payment settles for something that is gone"] --> B{"which case"}
    B -->|"prorata charge of a change the customer cancelled<br/>or of a scheduled change that was dropped"| C["UnwantedPaymentRefund, reason change_cancelled"]
    B -->|"prorata charge, subscription has ended since"| D["UnwantedPaymentRefund, reason subscription_ended"]
    B -->|"renewal for a cancelled or expired subscription"| E["UnwantedPaymentRefund, reason renewal_after_end<br/>plus Mollie CancelSubscriptionRequest"]
    B -->|"first payment whose activation failed for good"| F["UnwantedPaymentRefund, reason activation_failed"]
    B -->|"second first payment or upgrade payment<br/>another payment already activated the subscription<br/>at the gate, or found by the activation retry"| F2["WebhookSupport settleDuplicatePayment<br/>UnwantedPaymentRefund, reason duplicate_payment<br/>then event DuplicatePaymentReceived"]
    B -->|"extras on a gift that has ended"| G["GrantExtrasPurchaseRefund"]
    B -->|"renewal created for an older, dearer configuration"| H["SupersededRenewalRefund<br/>surplus only, through RefundInvoiceService"]
    B -->|"paid payment whose billable does not exist"| I["MollieWebhookController reportPaidWithoutBillable<br/>trace row, operator mail AdminPaidWithoutBillableNotification, once"]
    C --> J["invoice for the payment, one line flagged payment_not_applied"]
    D --> J
    E --> J
    F --> J
    F2 --> J
    J --> K["InvoiceService createRefund<br/>Mollie CreatePaymentRefundRequest, credit note"]
    K --> L["event UnwantedPaymentRefunded<br/>customer mail UnwantedPaymentRefundedNotification, once per payment"]
    K -.->|"Mollie refuses"| M["pending_refund_retries, RetryRefundLineJob<br/>operators told only in this case"]
    K -.->|"createRefund throws: lock store, credit note write"| M2["QueuesThrownRefund parks the line in pending_refund_retries<br/>marked refund_outcome_unknown, same token every attempt<br/>the retry asks Mollie by the token before posting"]
    M2 --> M
    I --> N["RefundUnassignedPaymentsJob, daily"]
    N --> O{"after 14 days"}
    O -->|"billable has turned up"| P["booked through the ordinary webhook path"]
    O -->|"still nobody"| Q["Mollie CreatePaymentRefundRequest in full<br/>no invoice and no credit note: there is no addressee<br/>operator told after 3 further days of failed attempts"]
```

The invoice and credit note of an `UnwantedPaymentRefund` carry the VAT rate **the payment
was charged at**. For a billable without a billing country (it was removed after the
charge) the rate is read off the last document the billable was charged with
(`UnwantedPaymentRefund::rateThePaymentWasChargedAt()`, asked before
`ensureBillingCountry()` fills in the fallback country) — the money was exact before, but a payment priced at 20 % was documented
at the fallback country's 19 %.

---

## 14. Activation retry

**Trigger:** an activation that did not finish — `CreateSubscriptionRequest` failed, the
process died between invoice and subscription, or the state refused it.
`WebhookSupport::scheduleActivationRetry()` → `RetrySubscriptionActivationJob`.

```mermaid
flowchart TD
    A["activation did not finish<br/>FirstPaymentHandler, MandateOnlyPaymentHandler, LocalToMollieUpgradeHandler"] --> B["WebhookSupport: marker activation_retries per payment<br/>event SubscriptionActivationFailed, once"]
    B --> C["RetrySubscriptionActivationJob, first run after 60 s<br/>unique per payment"]
    C --> D{"activation complete meanwhile"}
    D -->|"yes"| D2{"activated by this payment<br/>activated_by_payment_id, written by CreateSubscription"}
    D2 -->|"yes, or no record from before it existed"| E["marker cleared"]
    D2 -->|"another payment"| D3["duplicate: WebhookSupport settleDuplicatePayment<br/>UnwantedPaymentRefund, reason duplicate_payment, invoice of this payment credited<br/>event DuplicatePaymentReceived, no operator mail"]
    D3 --> E
    D -->|"no"| F["Mollie GetPaymentRequest"]
    F --> G{"still paid"}
    G -->|"no"| E
    G -->|"yes"| H["replay through MollieWebhookController replayDelivery<br/>with ActivationRetry resuming: the gate is re-claimed, the existing invoice reused"]
    H --> H2{"WebhookSupport claimForResume, under the row lock<br/>complete by now"}
    H2 -->|"yes, another payment won: stands down"| J
    H2 -->|"no"| I["before creating: GetPaginatedSubscriptionsRequest<br/>a subscription the first attempt created is adopted, not duplicated"]
    I --> J{"complete now"}
    J -->|"yes"| D2
    J -->|"no"| K{"attempts left<br/>ladder 1 min, 5 min, 15 min, 1 h, 6 h"}
    K -->|"yes"| C
    K -->|"no"| L{"did the payment collect money"}
    L -->|"yes"| M["UnwantedPaymentRefund, reason activation_failed<br/>invoice, credit note, customer mail"]
    L -->|"no, mandate only"| N["nothing to return"]
    M --> R["the mandate this payment captured is given back<br/>Mollie GetPaymentRequest, nothing held<br/>then under the row lock: still this mandate, same customer, no subscription<br/>only then mollie_mandate_id cleared, RevokeMollieMandateJob"]
    N --> R
    M --> O["operator mail AdminPlanChangeFailedNotification<br/>the first and only time an operator hears of it"]
    N --> O
```

A lost job (flushed queue, dead worker) is restarted by `SweepPendingRetriesJob`, which reads
the marker once it is older than the ladder. On the `sync` driver the sweep is the ladder: it
runs the job hourly from the start, and a sync run that does not finish keeps the marker
until the ladder's time is over.

---

## 15. Cancellation, resubscribe, expiry

**Trigger:** dashboard or admin panel → `CancelSubscription`; dashboard →
`ResubscribeSubscription`; nightly `PrepareUsageOverageJob`.

```mermaid
flowchart TD
    A["CancelSubscription handle"] --> B{"status new or expired"}
    B -->|"yes"| C["InvalidSubscriptionStateException"]
    B -->|"no"| B1{"at period end, and"}
    B1 -->|"already cancelled"| B2["nothing written, nothing announced"]
    B1 -->|"no access to keep, e.g. past due for an unpaid period"| B3["treated as immediate"]
    B1 -->|"otherwise"| D
    B3 --> D["scheduled change dropped: SubscriptionChangeCancelled<br/>pending change cancelled through UpdateSubscription<br/>seats and addons it wrote put back"]
    D --> E{"source"}
    E -->|"local"| F["status cancelled<br/>ends_at = now when immediate, else the end date it had,<br/>30 days from now if it had none, the trial end during a trial"]
    E -->|"mollie"| G["Mollie CancelSubscriptionRequest, 404 and 410 count as done<br/>done: MollieSubscriptionGate snapshot forgotten"]
    G -->|"fails"| H["pending_subscription_cancel stored<br/>operator mail AdminPlanChangeFailedNotification<br/>SweepPendingRetriesJob then RetrySubscriptionCancelJob, 24 h at most"]
    G --> I["status cancelled<br/>ends_at = now when immediate, else the next billing date,<br/>the trial end during a trial"]
    H --> I
    I -->|"immediately"| J["ChargeUsageOverageDirectly: open overage charged now<br/>period ends with the cancellation day, currentUsagePeriodEnd"]
    F --> K["event SubscriptionCancelled<br/>customer mail SubscriptionCancelledNotification"]
    I --> K
    J --> K
    K --> L{"before ends_at"}
    L -->|"customer resubscribes"| M["ResubscribeSubscription<br/>billing:subscription-change lock, row re-read under it<br/>held elsewhere: SubscriptionChangeInProgressException"]
    M --> N{"source"}
    N -->|"mollie, pending_subscription_cancel stored"| N1["CancelSubscriptionRequest sent once more"]
    N1 -->|"done or already gone"| P
    N1 -->|"refused again"| N2["PreviousSubscriptionStillRunningException<br/>nothing written, the sweep retries the cancel"]
    N -->|"local"| O["status active or trial, earlier end date restored<br/>a period boundary passed in the grace: anchor moved to the period running now,<br/>WebhookSupport creditPeriodQuota for it"]
    N -->|"mollie"| P["CreateSubscription: a NEW Mollie subscription<br/>CreateSubscriptionRequest, start at the paid period's end or the trial end<br/>running coupon marker honoured"]
    O --> Q["event SubscriptionResumed<br/>no wallet credit for the restored period, its units are still there"]
    P --> Q
    L -->|"ends_at passes"| R["PrepareUsageOverageJob pass 1<br/>open overage of a Mollie subscription charged, whatever the amount<br/>status expired, source none, plan, interval, addons wiped<br/>event SubscriptionExpired"]
    R --> S["RequireActiveSubscription sends the user to checkout<br/>a new checkout starts again at flow 1 or 2"]
```

- A cancelled Mollie subscription whose period ends tomorrow gets its last overage charge
  from the nightly pass ([11](#11-usage-and-overage)). What is used after it, or was below the
  minimum, is charged when the subscription expires.
- `ResubscribeSubscription` refuses while a country mismatch is open
  (`InvalidSubscriptionStateException`).
- A resume leaves one subscription at Mollie: it is serialised with every other change by
  the change lock, and a cancel that never reached Mollie is finished before the new
  subscription is created — or the resume is refused until it has been.
- A cancel at period end keeps only the access there is: past due for a period that was
  never paid (a failed first charge after the trial, a chargeback) it ends now, like an
  immediate cancel, so there is no grace and nothing to resume. Past due for an overage
  debt only keeps its access and its grace.
- A Local grace is 30 days and usually crosses a period boundary, which the nightly pass
  does not renew while the subscription is cancelled. Resuming after it turns the period
  over itself: anchor on the period now running, that period's quota credited.
- The mandate is left alive on purpose; it is revoked only when replaced or when an
  orphaned checkout is cleaned up.
- A renewal Mollie still collects after the end is returned automatically
  ([13](#13-refunds-and-the-refunds-the-package-makes-on-its-own)).

---

## 16. Chargeback

**Trigger:** the customer's bank pulls a settled payment back. Mollie re-calls the webhook
for the same payment; the status stays `paid`, only the charged-back total changes — which
is why the webhook's outcome signature carries it. **Handler:** `ChargebackHandler`.

```mermaid
flowchart TD
    A["webhook: payment with chargebacks"] --> B["ChargebackHandler handle<br/>deduplicated by Mollie chargeback id"]
    B --> C{"chargeback already reversed when first seen"}
    C -->|"yes"| D["not booked"]
    C -->|"no"| E["credit note against the original invoice<br/>net resolved from the invoice's own lines<br/>events CreditNoteIssued, InvoiceRefunded"]
    E --> F{"status active, trial or past_due"}
    F -->|"yes"| G["status past_due, payment_failure names the chargeback<br/>past_due_since set once, a running clock is not restarted<br/>event PaymentFailed, operator mail"]
    F -->|"no, cancelled or expired"| I["booked only, status untouched"]
    E --> R{"chargeback larger than what was left to credit<br/>after a refund"}
    R -->|"yes"| S["event ChargebackOnRefundedPayment, operator mail, once per chargeback<br/>a failing listener or mail is reported, never stops past_due<br/>nothing left at all: no credit note, not past_due,<br/>id noted in chargebacks_on_refunded_payment"]
    G --> J["the ordinary dunning of flow 7 owns what follows<br/>the Mollie subscription is NOT cancelled here"]
    E --> K{"later: Mollie reports reversedAt"}
    K -->|"yes"| L["reversal document through InvoiceService reverseBookedCredit<br/>event ChargebackReversed, operator mail"]
    L --> M{"is this chargeback what the billable is past due for"}
    M -->|"yes"| N["status back to active via statusAfterRecovery"]
    M -->|"no, a renewal failed since"| O["status left alone"]
```

---

## 17. Webhook intake

**Trigger:** every Mollie payment webhook → `MollieWebhookController`. Mollie does not sign
these webhooks; integrity comes from fetching the payment (`GetPaymentRequest`) and from
the processed-webhook table.

```mermaid
flowchart TD
    A["POST webhook, id of the payment"] --> B{"reserve: pending row for this payment"}
    B -->|"another delivery in flight"| C["503, Mollie re-delivers<br/>a reservation older than RESERVATION_TTL_MINUTES, 15, is taken over"]
    B -->|"reserved"| D["Mollie GetPaymentRequest"]
    D -->|"PaymentNotFoundException"| E["200, reservation released"]
    D -->|"Mollie unreachable"| F["503, reservation released"]
    D --> G{"outcome signature<br/>terminal status, refunded total, charged-back total"}
    G -->|"open, pending, authorized"| H["200, nothing recorded<br/>the later terminal delivery still books"]
    G -->|"this outcome already processed<br/>and no refund or chargeback on the books"| I["200, skipped"]
    G -->|"new outcome"| J{"billable resolvable from the metadata"}
    J -->|"no, and paid"| K["reportPaidWithoutBillable, flow 13"]
    J -->|"yes"| L{"route by status and metadata"}
    L -->|"paid, type mandate_only"| M1["MandateOnlyPaymentHandler"]
    L -->|"paid, type one_time_order"| M2["OneTimeOrderHandler"]
    L -->|"paid, type prorata_charge"| M3["ProrataChargeHandler"]
    L -->|"paid, type country_correction"| M4["CountryCorrectionHandler"]
    L -->|"paid, type overage or a legacy mid-cycle type"| M5["SingleChargeHandler"]
    L -->|"paid, has subscriptionId"| M6["SubscriptionPaymentHandler"]
    L -->|"paid, upgrade_from_local"| M7["LocalToMollieUpgradeHandler"]
    L -->|"paid, anything else"| M8["FirstPaymentHandler"]
    L -->|"failed, canceled, expired"| M9["the same handler's failed side<br/>an aborted checkout payment never makes a billable past due"]
    M2 --> N["then RefundHandler and ChargebackHandler<br/>sync refunds and chargebacks on the same payment"]
    M3 --> N
    M4 --> N
    M5 --> N
    M6 --> N
    M7 --> N
    M8 --> N
    N --> O["reservation becomes the processed row with the signature<br/>200"]
    M1 --> O
    L -.->|"ActivationClaimHeldException"| P["503, reservation released"]
    L -.->|"any other exception"| Q["500, reservation released, Mollie re-delivers"]
```

- **Idempotency has two layers:** the reservation plus outcome signature above, and the
  invoice guard (`WebhookSupport::invoiceAlreadyExistsForPayment()`) at the top of every
  handler that writes an invoice — a re-delivery after a crash must not trip the unique
  index on `mollie_payment_id`. "Invoice exists" means "skip" only where the invoice is
  the last thing written; `ProrataChargeHandler` writes it first and resumes instead
  ([8](#8-plan-and-interval-change)).
- **Activation is gated** by `ActivationGate` (`ActivationGate::Proceed`, `ActivationGate::AlreadyBooked`,
  `ActivationGate::Duplicate`) and
  the activation claim ([1](#1-checkout-of-a-paid-plan)).
- `PruneProcessedWebhooksJob` deletes processed rows older than 180 days.
- `billing:webhook-replay` (`WebhookReplayCommand`) and the jobs that poll Mollie replay a
  payment through `MollieWebhookController::replayDelivery()`.

---

## 18. VAT and OSS

**Trigger:** every price calculation (`VatCalculationService`), the billing-data form (VIES),
every booked payment (`CountryMatchService::check()`), the admin OSS page.

```mermaid
flowchart TD
    A["VatCalculationService calculate<br/>country, net, billable"] --> B{"country invoiceable"}
    B -->|"no"| C["NonEuCountryException<br/>checkout refuses before any payment"]
    B -->|"yes"| D{"VAT number on file and VIES-valid,<br/>customer country differs from the seller's"}
    D -->|"yes"| E["reverse charge, rate 0"]
    D -->|"no"| F["rate of the customer's country"]
    G["billing-data form: VAT number entered"] --> H["validateAndPersist, VIES lookup"]
    H -->|"VIES down"| I["ViesUnavailableException, form blocks"]
    H -->|"valid"| J["validation row stored, reverse charge applies"]
    K["after every booked payment:<br/>CountryMatchService check"] --> L{"B2B with VAT number"}
    L -->|"yes"| M["skipped"]
    L -->|"no"| N{"user country matches the payment country<br/>or the IP country"}
    N -->|"yes"| M
    N -->|"no"| O["flag: mismatch row, invoices linked<br/>CancelSubscription at period end<br/>event CountryMismatchFlagged<br/>customer mail CountryMismatchSelfNotification"]
    O --> P["booking pages redirect to the dashboard<br/>RequireResolvedCountryMismatch"]
    P --> Q["customer or operator picks the country: resolve<br/>the portal's confirmation names CountryMatchService refundsOnResolve:<br/>the invoices with something left, and what is left of each"]
    Q --> R["what is left of each linked invoice refunded through RefundInvoiceService<br/>money only, no wallet units<br/>billing country corrected, event CountryMismatchResolved"]
    R --> S["InvoiceService issueCorrectionCharge<br/>what remained paid, at the new rate; none for an invoice refunded in full before<br/>Mollie CreatePaymentRequest, recurring, type country_correction"]
    S --> T{"webhook"}
    T -->|"paid"| U["CountryCorrectionHandler paid<br/>reissued invoice at the right rate, original period kept<br/>event PaymentSucceeded<br/>a booking that fails answers 5xx, Mollie re-delivers"]
    T -->|"failed"| V["CountryCorrectionHandler failed<br/>mismatch back to pending, cancelled again at period end<br/>customer mail CountryMismatchReissueFailedNotification"]
    T -->|"never arrives"| W["CleanupStalePendingCountryCorrectionJob, hourly<br/>asks Mollie, GetPaymentRequest"]
    U --> X["no automatic resume: the customer clicks Reactivate, flow 15"]
```

- **A correction re-issues a tax document, not the service.** The reissue charges what
  remained paid when the correction started: a refund made before it stays refunded (one
  negative `refunded` line per credited line), and an overage invoice's units stay where
  they are. Every write of `subscription_meta.country_corrections` re-reads it under the
  row lock (`mutateBillingMeta`).
  The portal's confirmation ("n invoice(s) totalling …") reads
  `CountryMatchService::refundsOnResolve()`, the same targets and remainders `resolve()`
  refunds, so it never names an earlier refund or a fully refunded invoice again.
- **The rate comes from the country lookup, never from the gross.** A paid amount that
  differs from net plus VAT is booked as paid and reported with `PaymentAmountMismatch`.
- **OSS:** `OssProtocolService::export()` builds the yearly CSV from the invoices and credit
  notes; it is started from the admin OSS page (`GenerateOssExportJob`) or
  `billing:oss-export` (`OssExportCommand`) and downloaded through
  `OssExportDownloadController`. Credit notes carry the original period, so a refund and its
  reissue net out in the right quarter.
- A visitor from a blocked country is shown `BlockedCountryController`'s page.

### 18.1 Invoice document and e-invoice

**Trigger:** every booked invoice and credit note (`InvoiceService::createForPayment()`,
`createInvoice()`, `createCreditNote()` and the other writers, after `persistWithSerial()`),
`InvoiceService::regeneratePdf()`, and `InvoiceDownloadController` when the stored PDF is
missing.

```mermaid
flowchart TD
    A["InvoiceService generateAndStorePdf<br/>locale pinned per invoice"] --> B["buildPdfInvoice<br/>readable PDF via DOMPDF,<br/>exemption note from EInvoiceService taxExemptionNote"]
    B --> C{"invoices.e_invoice.enabled"}
    C -->|"no"| G["plain PDF stored on invoices.disk"]
    C -->|"yes"| D["InvoiceService attachEInvoice<br/>EInvoiceService embedIntoPdf"]
    D --> E["EN 16931 CII from the stored invoice:<br/>profile en16931 ZUGFeRD or xrechnung,<br/>380 invoice or 381 credit note,<br/>VAT category S, AE, O or E"]
    E --> F["PDF/A-3 with factur-x.xml attached"]
    F --> H["hybrid PDF stored on invoices.disk"]
    D -->|"throws: missing seller data, library error"| I["error logged,<br/>plain PDF stored instead"]
    I --> G
```

- **Built from the stored invoice, not from the billable's current state** — the VAT
  category comes from the invoice's own rates, country and VIES validation. Only the buyer's
  name and address are read from the billable, as for the readable PDF.
- **No Mollie call, no transaction:** the document is rendered after the invoice row is
  committed (`deferDocument` for credit notes inside a refund).
- The structured part is what makes the PDF an e-invoice under § 14 UStG; see
  `docs/e-invoicing.md`.
- **A missing document is regenerated on demand** by `InvoiceService::ensureStoredPdf()` —
  no pointer, or a pointer to a file that is gone — serialised per invoice by a cache lock.
  Both readers go through it: `InvoiceDownloadController` (download, and the admin's
  inline view) and `InvoiceArchiveService`.
- **The PDF link is shown on every invoice row** (portal dashboard and invoice list, admin
  billable invoices tab, admin refund detail, admin invoice list) — also before the
  document exists; the click renders it. The deferred render after a commit
  (`InvoiceService::renderDeferredDocument()`, behind `issueInvoiceDocument()`,
  `storeInvoiceDocument()` and `issueCreditNoteDocument()`) takes the same per-invoice lock
  (`billing:invoice-pdf-regenerate:{id}`) and keeps a document a click stored first. A render
  never draws a serial number: that happens once, in `persistWithSerial()`.

### 18.2 Admin invoice list and ZIP export

**Trigger:** the admin's invoice list (`billing/admin/invoices`), its quick filters (this
or last month, this or last year) and its "Export as ZIP" link. Read-only: nothing is
booked, Mollie is not called.

```mermaid
flowchart TD
    A["admin invoice list<br/>AdminInvoiceFilter: UTC days, inclusive,<br/>type, status, search"] -->|"Export as ZIP link,<br/>same filter as query string"| B["InvoiceExportController"]
    B --> C{"how many match"}
    C -->|"none"| D["404"]
    C -->|"more than invoices.export_max"| E["422, narrow the range"]
    C -->|"otherwise"| F["InvoiceArchiveService build<br/>the ids selected once, loaded in pages"]
    F --> K{"PDF on its disk<br/>InvoiceService hasStoredPdf"}
    K -->|"yes"| H
    K -->|"no, its regeneration failed<br/>within FAILED_REGENERATION_TTL_SECONDS"| I
    K -->|"no, within MAX_REGENERATIONS (25)"| G["InvoiceService ensureStoredPdf"]
    K -->|"no, over the limit"| L["named in MISSING.txt:<br/>export the range again to continue"]
    G -->|"stored"| H["PDF added under its download file name<br/>remote copy checked against its size"]
    G -->|"cannot be regenerated:<br/>remembered for FAILED_REGENERATION_TTL_SECONDS"| I["named in MISSING.txt inside the archive"]
    L --> J
    H --> J["ZIP streamed, temporary file deleted after sending"]
    I --> J
```

- **The archive holds exactly what the list shows:** both build their query from one
  `AdminInvoiceFilter`, in UTC days like the whole admin panel, which labels every time
  it shows as UTC. The controller selects the ids once, at most one past
  `invoices.export_max`, so an invoice booked while the archive is built neither pushes it
  past the cap nor slips in.
- **Never silently incomplete:** an invoice whose PDF cannot be produced, arrived
  truncated from a remote disk, is empty, could not be checked or read on its disk, or was
  over the regeneration limit is listed in `MISSING.txt`, not dropped; only failing to
  write the archive itself fails the export. Two serials that slug to one file name never
  overwrite each other in the archive.
- **Bounded work per request:** at most `InvoiceArchiveService::MAX_REGENERATIONS` missing
  PDFs are rendered per export, so an export after a disk migration does not run into the
  web server's timeout; what was rendered is stored, and the next export gets further. An
  invoice whose regeneration failed is skipped (and named) by exports for
  `InvoiceArchiveService::FAILED_REGENERATION_TTL_SECONDS`, so a head of unrenderable
  invoices cannot use up the budget of every export and hide the regenerable ones behind
  it. A single download still tries at once.
- **A failed export leaves nothing behind:** the half-built archive is discarded before its
  temporary file is deleted (ZipArchive's destructor would otherwise write it back).

---

## 19. Scheduled jobs

Registered in `MollieBillingServiceProvider::registerScheduledJobs()`; all times UTC.

| Job | Schedule | What it does |
|---|---|---|
| `PrepareUsageOverageJob` | daily, `overage_job_time` (02:00) | Pass 1: charge what subscriptions whose `subscription_ends_at` passed still owe in overage, and expire them (`SubscriptionExpired`). Pass 2: per billable — overage charge the night before a renewal or an end; period turnover for Local subscriptions and deferred charges; end the deferral of a deactivated 100 % coupon. Pass 3: charge what an expired subscription still owed when another overage payment was in flight, once that is through; `RetryUsageOverageChargeJob` for charges that never reached Mollie. Pass 4: auto-cancel after `past_due_max_days`. Pass 5: `ApplyScheduledChangesJob` for due changes. |
| `ProcessTrialLifecycleJob` | daily, `trial_lifecycle_job_time` (02:05) | `TrialEndingSoonNotification`; lapsed trials → `past_due` (`TrialExpired`, `TrialExpiredNotification`); a trial whose first charge a discount defers past its end → `active` (`TrialConverted`, period from the trial end, full quota). |
| `PruneProcessedWebhooksJob` | monthly, 1st, 03:00 | Deletes webhook rows older than 180 days. |
| `PruneBillingAuditJob` | monthly, 1st, 03:30 — only when `audit.retention_days` is set | Deletes the package's own audit rows past retention. |
| `CleanupStalePendingProrataChangeJob` | daily, 03:45 | Resolves a plan-change charge whose webhook never arrived (after 24 h, hard limit 7 days); retries the cancel of a withdrawn change's payment Mollie could not be asked about (`lookup_failed`); drops a `prorata_charge_in_creation` note nobody took over within 48 h, cancelling its payment where possible. |
| `RefundUnassignedPaymentsJob` | daily, 04:15 | Refunds paid payments without a billable after 14 days. |
| `CleanupStalePendingOverageChargeJob` | daily, 04:15 | Resolves an overage charge whose webhook never arrived, or whose creation call never came back. |
| `CleanupStalePendingCountryCorrectionJob` | hourly | Resolves a country-correction charge whose webhook never arrived. |
| `SweepPendingRetriesJob` | hourly | Queues `RetrySubscriptionReplacementJob`, `RetrySubscriptionPatchJob`, `RetrySubscriptionCancelJob`, `RetryRefundLineJob` and `RetrySubscriptionActivationJob` for every marker without a running chain. |
| `CleanupOrphanedBillablesJob` | `cleanup.cron_expression` (every 15 min), when `cleanup.enabled` | Removes billables of abandoned checkouts (`CheckoutAbandoned`), revokes their mandate (`RevokeMollieMandateJob`). Also `billing:cleanup-orphans` (`CleanupOrphanedBillablesCommand`). |

Queued on demand, not scheduled:

| Job | Queued by | What it does |
|---|---|---|
| `ApplyScheduledChangesJob` | `PrepareUsageOverageJob` pass 5 | Applies one billable's due change ([10](#10-scheduled-change)). |
| `RetryUsageOverageChargeJob` | `SingleChargeHandler` on a failed overage payment; pass 3 | Next payment of a dunning cycle ([11](#11-usage-and-overage)). |
| `RetrySubscriptionActivationJob` | `WebhookSupport`; the sweep | Runs an unfinished activation again ([14](#14-activation-retry)). |
| `RetrySubscriptionPatchJob` | `UpdateSubscription`, `ProrataExecutor`, `ProrataChargeHandler`, `ScheduleSubscriptionChange`; the sweep | Repeats a failed PATCH of the recurring amount; 24 h at most. |
| `RetrySubscriptionCancelJob` | `MollieSubscriptionPatcher`; the sweep | Repeats a failed cancel at Mollie; 24 h at most. A 404, 410 or 422 "has been cancelled" is success. |
| `RetrySubscriptionReplacementJob` | `MollieSubscriptionReplacer`; the sweep | Finishes a replacement of a charged subscription ([6.1](#61-moving-the-next-charge-patch-or-replacement)): cancel if not confirmed, create or adopt the successor. Never gives up; one operator mail after 24 h. |
| `RetryRefundLineJob` | the sweep | Posts a parked refund line again; 7 days at most. |
| `RevokeMollieMandateJob` | `RevokePreviousMandate`, `CleanupOrphanedBillablesJob`, `GrantExtrasPurchaseRefund`, `RetrySubscriptionActivationJob` | Revokes a mandate at Mollie. |
| `SyncSeatsJob` | the host app; itself, put back | Seat change under a lock ([9](#9-seats-and-addons)); put back when the seat lock or the change lock is busy (5×, 1 min) or another change waits for its payment (every 10 min, 7 days). |
| `GenerateOssExportJob` | admin OSS page | Builds the OSS CSV ([18](#18-vat-and-oss)). |

**On the `sync` queue driver** a job runs inside the request that dispatched it and one that
throws has failed for good (`BillingQueue::isSyncRun()`). The retry jobs therefore do not
throw on a sync run: `RetryRefundLineJob`, `RetrySubscriptionPatchJob` and
`RetrySubscriptionCancelJob` keep their marker — with the first failure's time, so the window
still counts from there — and `SweepPendingRetriesJob` is their ladder, hourly, until the
window ends with the one operator mail. `RetryUsageOverageChargeJob` leaves the charge
`pending` for pass 3 of the next night and lets the third failed night reach `failed()` (the
operator mail). The activation retry is not dispatched from the webhook on `sync` at all;
the sweep runs it hourly from the start and it keeps its marker until the ladder's time is
over ([14](#14-activation-retry)). `billing:check-config` warns about a sync connection.

---

## 20. Entry points and supporting classes

Controllers — none of them books anything itself:

| Controller | Role |
|---|---|
| `MollieWebhookController` | the webhook ([17](#17-webhook-intake)) |
| `BillingPortalController` | renders the portal pages: checkout, dashboard, plan, seats, addons, products, usage, invoices, billing data, return. The Livewire components on them call the services above. |
| `BillingAdminController` | renders the admin panel shell |
| `PromotionController` | auto-apply coupon link → session → checkout |
| `InvoiceDownloadController` | serves an invoice or credit-note PDF from the configured disk — as an attachment, or inline on the admin's view route |
| `InvoiceExportController` | the admin's ZIP export of the filtered invoice list ([18.2](#182-admin-invoice-list-and-zip-export)) |
| `OssExportDownloadController` | serves a generated OSS export |
| `BlockedCountryController` | the page a blocked country is shown |

Supporting classes that appear in several flows:

| Class | Role |
|---|---|
| `InvoiceService` | every invoice, credit note, plan-switch invoice, prorata charge and refund line; `MollieSalesInvoiceService` is its deprecated alias |
| `InvoiceNumberGenerator` | gap-free serial numbers per invoice kind |
| `InvoiceArchiveService` | packs invoice PDFs into the admin's ZIP export ([18.2](#182-admin-invoice-list-and-zip-export)) |
| `EInvoiceService` | the EN 16931 e-invoice (ZUGFeRD / XRechnung CII) embedded in every invoice PDF ([18.1](#181-invoice-document-and-e-invoice)) |
| `WebhookSupport` | what the webhook handlers share: gate, claim, reconciliation, quota credit, activation reporting |
| `FirstPaymentArtifacts` / `FirstPaymentCouponPricing` | book and price a first payment |
| `MollieSubscriptionPatcher` | every PATCH and cancel of a Mollie subscription for future periods |
| `MollieSubscriptionGate` / `MollieSubscriptionSnapshot` | what Mollie currently says about the subscription (cached 60 s) |
| `MollieMandateInspector` | reads the mandate for display |
| `NextChargeSummary` | what the next charge will be, for the dashboard |
| `PreviewService` | prices a change without applying it |
| `ValidateSubscriptionChange` | every rule a change must pass |
| `ProrataComposer` / `ProrataExecutor` | compute and carry out the prorata of a change |
| `PlanChangeIntent`, `SubscriptionChangeContext`, `SubscriptionUpdateRequest` | the data a change travels in |
| `WalletUsageService` / `WalletPlanChangeAdjuster` | wallet debit, credit, reset; rebalance on a plan change |
