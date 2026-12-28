# Configuration

This document describes the structure of the package's two configuration files:

- `config/mollie-billing.php` — global behavior, ENV-driven switches, invoicing, VAT/OSS extensions
- `config/mollie-billing-plans.php` — catalog: plans, intervals, addons, features, products and product groups

Both files are loaded by the service provider. The plan catalog is read through `SubscriptionCatalogInterface` (default: `Support\ConfigSubscriptionCatalog`) — apps can replace this binding in their `AppServiceProvider` with a custom implementation (e.g. database-driven) without having to change the config structure.

> All monetary amounts are **integer net values in the smallest currency unit** (cents for EUR). `2900` therefore represents 29.00 €. Gross/VAT is added at runtime by `VatCalculationService`.

---

## `config/mollie-billing.php`

Global settings. Most values can be overridden via ENV variables — the default in the file is used when the ENV is not set.

### Billable & Branding

| Key | ENV | Description |
|-----|-----|-------------|
| `billable_model` | `BILLING_BILLABLE_MODEL` | FQCN of the model that implements `Billable` (User, Team, Organization, …). Required before the first migration. |
| `logo_url` | `BILLING_LOGO_URL` | URL of the logo shown in portal/checkout headers. |
| `favicon_url` | `BILLING_FAVICON_URL` | URL of the favicon used by the portal views. |
| `primary_color` | `BILLING_PRIMARY_COLOR` | Flux/Tailwind color name (`teal`, `indigo`, …). Default: `teal`. |
| `company_name` | — | Default: `APP_NAME`. Used in mails and views. |
| `dashboard_url` | `BILLING_DASHBOARD_URL` | Target of the portal logo link and of the portal sidebar's "Back to dashboard" item. Accepts a URL or `route:<name>` (e.g. `route:dashboard`). `null` → the logo links back to the billing dashboard and the sidebar item is hidden. |
| `admin_back_url` | `BILLING_ADMIN_BACK_URL` | Target of the **admin panel** sidebar's "Back to app" item. Same two forms. Unset falls back to `dashboard_url`, so a single-app install configures one value; set it explicitly when staff administer from somewhere other than where customers land. Both are resolved by `BillingRoute::configuredUrl()`, which returns `null` for a `route:` name that is not registered — a missing link rather than a 500 on every page of the panel. `billing:check-config` reports that as an **error**. |
| `checkout_back_url` | `BILLING_CHECKOUT_BACK_URL` | Default target of the "Back" link in the checkout when no explicit `$backUrl` is set. |
| `checkout_draft_ttl_minutes` | `BILLING_CHECKOUT_DRAFT_TTL_MINUTES` | Minutes since its last change a checkout draft is kept (default `1440`); `0` switches drafts off. The draft lives in the session only, is separated by signed-in user, billable and checkout URL, and holds input only — prices, VAT, the VIES result, coupons and permissions are worked out again on resume. The session's own lifetime caps it. See [flows § 1](flows.md#1-checkout-of-a-paid-plan). |
| `checkout_draft_custom_data` | — | `customData` keys of app-provided checkout steps a draft may keep (default `[]`). Anything else of `customData` is never stored; a step whose answer is not kept is shown again on resume. List only plain answers (a ticked box, a chosen option) — never a confirmation code or anything a step verifies server-side. |
| `header_components` | — | Array of Livewire component aliases rendered in the portal, checkout and admin headers (e.g. a language switcher). Default: `[]`. See below. |
| `admin_locale` | `BILLING_ADMIN_LOCALE` | Locale the admin panel renders in. `null` (default) follows the application locale. Set a fixed locale (e.g. `en`) to pin the panel. See below. |

#### App components in the portal/checkout/admin header

`header_components` is the supported way to put your own Livewire component into the
bundled headers — publishing `layouts/portal.blade.php` just to add one is not needed
and leaves you maintaining a copy of the layout.

```php
// config/mollie-billing.php
'header_components' => [
    'pages::components.language-switcher',
],
```

Any alias that `@livewire()` can render works, including namespaced aliases from your
own Livewire component namespaces. Each entry is mounted with a stable key
(`billing-header-<index>`), so ordering is preserved across re-renders.

Where they render:

- **Portal** (`layouts/portal.blade.php`): in the sticky header, left of the theme switcher.
- **Checkout** (`layouts/checkout.blade.php`): top right, left of the "Back" link — the
  checkout is the public-facing flow, so a locale switch has to be reachable before signup.
- **Admin** (`layouts/admin.blade.php`): in the sticky header, left of the theme switcher.
  A language switcher only has an effect while `admin_locale` is `null` — see below.

#### Admin panel locale

The admin panel ships fully translated (`billing::admin.*`, English and German) and
renders in the application locale by default, so a `header_components` language switcher
applies there too.

```php
// config/mollie-billing.php
'admin_locale' => env('BILLING_ADMIN_LOCALE'),   // null → follow the app locale
```

Set a fixed locale when operators share one working language:

```dotenv
BILLING_ADMIN_LOCALE=en
```

`AuthorizeBillingAdmin` then calls `app()->setLocale()` for the whole request, so it also
drives `<html lang>` (which suppresses Chrome's auto-translate prompt) and Flux's own
built-in strings. A pinned locale wins over whatever a header switcher sets.

### Checkout country selection

```php
'checkout_countries' => [
    'regions' => ['EU'],   // currently supported: 'EU' (27 member states)
    'include' => [],       // individual ISO-3166-1 alpha-2 codes that can be invoiced (see below)
    'exclude' => [],       // codes to remove from the resolved list
],
```

Countries from `additional_countries` (see below) are added automatically.

Only a country that can be invoiced is offered. That is an EU member state, or a code with its own `additional_countries` entry — which carries the VAT rate. A non-EU code under `include` alone (`'GB'`, `'CH'`) has no rate: it is left out of every country selector and `billing:check-config` reports it as an error. To sell to the United Kingdom, declare `'additional_countries' => ['GB' => ['vat_rate' => 20.0, 'name' => 'United Kingdom']]`; nothing needs to go under `include` for it. (Before this was enforced, such a country was priced at 0 % by the checkout and the paid payment could then not be booked.)

```php
'default_billing_country' => env('BILLING_DEFAULT_COUNTRY', 'AT'),
```

ISO-3166-1 alpha-2 fallback for the country dropdown when there is no persisted country on the billable yet and the IP-based lookup yields no usable result. See "IP geolocation" below for the lookup chain.

### Behavior

| Key | ENV | Description |
|-----|-----|-------------|
| `redirect_after_return` | `BILLING_REDIRECT_AFTER_RETURN` | URL to redirect to after a successful Mollie return. |
| `checkout_country_fallback` | `BILLING_CHECKOUT_COUNTRY_FALLBACK` | VAT country used when a billable has none persisted at the moment something has to be priced. Distinct from `default_billing_country`, which only pre-selects a dropdown: this one decides the rate actually charged. Checkout and webhook read the same key, because when they disagreed a paid order could not be invoiced at all and Mollie re-delivered the webhook forever. Default: `DE`. |
| `max_seats` | `BILLING_MAX_SEATS` | Largest seat count a single change may request; `SeatCountExceedsMaximumException` above it. Enforced in `ValidateSubscriptionChange` for every explicit seat count, so `MollieBilling::subscriptions()->update(['seats' => …])` is bound by it as well as `SyncSeats`. The portal's number input is client-side only, so a mistyped order of magnitude used to reach the pricing code and raise a prorata charge in the millions. Default: `1000`. |
| `currency` | `BILLING_CURRENCY` | ISO-4217 code. Amounts in `mollie-billing-plans.php` and coupons are interpreted in this currency, in its smallest unit. How many minor units make up one major unit is read off the currency itself (`Support\BillingMoney::minorUnitFactor()`), so a 0-decimal currency works: with `JPY`, `2900` is ¥2900 and goes out to Mollie as `2900`, not `29.00`. The admin refund field, the OSS export and `LifecycleSimulator` all scale by the same helper, so a 3-decimal currency such as `KWD` is exact too — `1.500 KWD` is read as 1500 fils. Default: `EUR`. |
| `currency_symbol` | `BILLING_CURRENCY_SYMBOL` | Optional override for the display symbol used by `Support\BillingMoney` wherever an amount is rendered. Unset (the default) derives the symbol from `currency`: `EUR` → `€`, `USD` → `$`, `GBP` → `£`, anything else → the ISO code followed by a space. Only set this when the derived symbol is wrong for your currency (e.g. `Fr.` for CHF) — a value here applies to the configured currency regardless of which one that is. |
| `allow_overage_default` | `BILLING_ALLOW_OVERAGE` | Default for `Billable::allowsBillingOverage()`. Overridable per billable. |
| `minimum_overage_charge_net` | `BILLING_MINIMUM_OVERAGE_CHARGE_NET` | Net amount in minor units (`500` = 5.00) from which overage is charged. Below it there is no payment and no invoice: the units stay on the wallet, are paid out of the next period's quota as far as it reaches, and what is left adds up until the amount is met. What is open when the subscription ends is charged whatever the amount. Default: `0`, every amount is charged. See [Usage billing](usage-billing.md#minimum-amount-for-a-charge). |
| `plan_change_mode` | `BILLING_PLAN_CHANGE_MODE` | `immediate` / `end_of_period` / `user_choice` — the enum's **backing values**, not its case names. Controls when plan changes are applied. An unrecognised value falls back to `user_choice` and is reported by `billing:check-config`. Default: `user_choice`. |
| `mollie_api_key` | `BILLING_MOLLIE_KEY` | Mollie API key. Alias for `MOLLIE_KEY` from `mollie/laravel-mollie` — when set, the package propagates it into `mollie.key` at boot so you can keep all settings on the `BILLING_*` prefix. Leave empty to keep using `MOLLIE_KEY` directly. |
| `mollie_locale` | `BILLING_MOLLIE_LOCALE` | Locale for Mollie hosted pages. `null` lets Mollie auto-detect. |
| `billable_key_type` | `BILLING_BILLABLE_KEY_TYPE` | `uuid` / `ulid` / `int`. **Set before the first migration** — affects FK column shapes. Anything other than `int` also retypes bavix's `wallets.holder` / `transactions.payable` morphs, which means dropping and re-creating the indexes on them (including the `unique(holder_type, holder_id, slug)` constraint). Default: `uuid`. |
| `user_key_type` | `BILLING_USER_KEY_TYPE` | `uuid` / `ulid` / `int`. Primary key type of your auth user model — used for columns like `billing_country_mismatches.resolved_by_user_id`. **Set before the first migration**. Default: `int`. |
| `overage_job_time` | `BILLING_OVERAGE_JOB_TIME` | Time of day (`HH:MM`) for `PrepareOverageCommand`. Default: `02:00`. |
| `trial_lifecycle_job_time` | `BILLING_TRIAL_LIFECYCLE_JOB_TIME` | Time of day (`HH:MM`) for `ProcessTrialLifecycleJob`. Sends trial-ending notifications and expires stale trials. Default: `02:05`. |
| `trial_ending_soon_notice_days` | `BILLING_TRIAL_ENDING_SOON_NOTICE_DAYS` | Days before `trial_ends_at` at which `TrialEndingSoonNotification` is dispatched (the notification picks with/without-mandate wording itself). `TrialConvertedNotification` is independent and fires from `SubscriptionPaymentHandler::paid()` when the first recurring charge actually lands. Missed windows are **not** backfilled when this value is increased. Default: `1`. |
| `usage_threshold_percent` | `BILLING_USAGE_THRESHOLD` | Threshold for usage-warning events (in %). Default: `80`. |
| `usage_rollover_fallback` | `BILLING_USAGE_ROLLOVER_FALLBACK` | Fallback for usage types that have no explicit entry under `usage_types` in `mollie-billing-plans.php`. When `true`, unused credits of such types carry over to the next billing period; when `false`, the wallet is reset to the plan's included quota on each renewal. Default: `false`. |
| `admin_kpi_cache_ttl` | `BILLING_ADMIN_KPI_TTL` | TTL of the admin-panel KPI cache (seconds). Default: `300`. |
| `show_yearly_savings` | `BILLING_SHOW_YEARLY_SAVINGS` | Shows the computed savings (yearly vs. monthly) in the plan selector. Default: `true`. |
| *(framework)* `cache.default` | `CACHE_STORE` | Not a package setting, but the package's plan-change, refund and seat-delta guards are `Cache::lock()`s on the default store. The `array` driver keeps the lock in one process's memory and `null` grants it to everyone — in both cases two concurrent changes proceed. `billing:check-config` warns. |
| *(bavix)* `wallet.lock.driver` | `WALLET_LOCK_DRIVER` | Also not a package setting. Defaults to the per-process `array` store, so a request recording usage and the queue worker charging the overage are not serialised against each other on the same wallet. `billing:check-config` warns when the queue is not `sync`. |
| `routes.auto_load_admin` | `BILLING_AUTO_LOAD_ADMIN_ROUTES` | Whether the service provider registers the admin-panel routes (`/billing/admin/*`) itself. Default: `true`. Set `false` when you mount them yourself with `MollieBilling::adminRoutes()` inside your own route group — leaving it on registers the same URIs twice, and the auto-loaded ones match first, so your middleware stack never runs. |
| `local_subscription.allow_one_time_orders` | `BILLING_LOCAL_ALLOW_ONE_TIME_ORDERS` | Whether free / Local subscribers may purchase one-time products. Default: `false` — purchase attempts throw `LocalSubscriptionCannotPurchaseProductsException` and the products page hides the buy buttons with an upgrade hint. Set `true` if your free plan is a default tier monetised through token packs etc. Paid add-ons and extra seats remain blocked on Local subs regardless of this flag (no mandate available). |
| `billing_timezone` | `BILLING_TIMEZONE` | IANA timezone for the customer-portal display (fallback when `Billable::getBillingTimezone()` is not overridden). Persistence and computation always remain UTC; the admin panel also renders UTC. Default: `UTC`. See [docs/timezone.md](timezone.md). |
| `cleanup.enabled` | `BILLING_CLEANUP_ORPHANED_ENABLED` | Master switch for `CleanupOrphanedBillablesJob`. Default: `true`. |
| `cleanup.threshold_minutes` | `BILLING_CLEANUP_ORPHANED_THRESHOLD_MINUTES` | Minimum age before an orphaned billable is eligible for deletion. Default: `60`. |
| `cleanup.cron_expression` | `BILLING_CLEANUP_ORPHANED_CRON` | Cron expression for the cleanup schedule. Default: `*/15 * * * *` (every 15 minutes). |
| `past_due_max_days` | `BILLING_PAST_DUE_MAX_DAYS` | Days a billable may sit in `past_due` before `PrepareUsageOverageJob` Pass 4 auto-cancels the subscription (`past_due → cancelled` with `subscription_ends_at = now`, then Pass 1 finalises to `expired` on the next run). Recovery (Mollie retries succeeding, manual portal payment) still works up to the cutoff. Set to `0` to disable and keep the legacy behavior (PastDue lives forever until manual action). Default: `30`. See [docs/lifecycle-and-cleanup.md](lifecycle-and-cleanup.md). |

### Audit trail (`audit`)

Records every billing event against the billable and renders it as a timeline in the admin panel. Full reference: [docs/audit.md](audit.md).

| Key | ENV | Meaning |
| --- | --- | --- |
| `audit.enabled` | `BILLING_AUDIT_ENABLED` | Master switch. Default: `true`. |
| `audit.log_name` | `BILLING_AUDIT_LOG_NAME` | `log_name` written to `activity_log`, and the filter every package query applies — keeps our rows separate from an app's own activitylog usage. Default: `billing`. |
| `audit.categories` | — | Which categories to record: `subscription`, `payment`, `invoice`, `payment_method`, `coupon`, `trial`, `usage`, `compliance`. Drop `usage` on high-volume metered setups: `UsageLimitReached` / `WalletCredited` can fire on every request, each costing a synchronous insert. Default: all. |
| `audit.retention_days` | `BILLING_AUDIT_RETENTION_DAYS` | Age at which `PruneBillingAuditJob` (monthly) deletes rows, scoped to `log_name`. Default: `3650` (10 years) — covers the statutory retention periods for billing records in AT/DE and most EU jurisdictions at negligible storage cost. `null` keeps everything. |

The package ships its own `activity_log` migration with string morph ids, so integer-, uuid- and ulid-keyed subjects and causers can coexist. **Do not additionally publish spatie's migrations** (`vendor:publish --tag=activitylog-migrations`) — spatie's stub uses `nullableMorphs()` (bigint), which cannot hold the default `uuid` billable keys, and you would get two migrations creating the same table. `billing:check-config` verifies the table exists, that neither `subject_id` nor `causer_id` is still numeric when the matching key type is `uuid`/`ulid`, that `audit.categories` and `audit.retention_days` are well-formed, and that every audit translation key resolves.

#### Orphaned-billable cleanup (`cleanup`)

Removes billables that were created during a checkout flow but never reached an active subscription — abandoned tabs, expired Mollie sessions, captured-but-unused mandates. Detection is hybrid:

- When the billable has a `pending_first_payment_id` in `subscription_meta` the job polls Mollie and only cleans up when the payment is in a terminal failure state (`failed`/`canceled`/`expired`).
- Otherwise the billable is cleaned purely based on age plus the absence of any accessible subscription (`subscription_source` is `none`/`null` and `subscription_status` is `new`/`null`).

Cascading cleanup (e.g. removing tenants and orphaned users) is delegated to the closure registered via `MollieBilling::cleanupOrphanedBillableUsing(...)`. When no closure is registered the package falls back to `$billable->delete()`. The closure may return `false` to veto cleanup for billables that legitimately exist without a subscription (admins, employees, internal accounts); in that case the job emits no `CheckoutAbandoned` event, no mandate revocation, and no log entry. Returning `true` or `void` keeps the legacy behaviour. A captured Mollie mandate is revoked best-effort after a successful cleanup so we don't leave permission-to-charge floating in Mollie.

### Invoices (`invoices`)

PDF invoices are generated locally via `elegantly/laravel-invoices` and stored on a Laravel filesystem disk.

```php
'invoices' => [
    'disk' => env('BILLING_INVOICE_DISK', 'local'),
    'locale' => env('BILLING_INVOICE_LOCALE'),   // null → app.fallback_locale
    'date_format' => env('BILLING_INVOICE_DATE_FORMAT'), // null → per locale: d.m.Y (de), Y-m-d (en)
    'path' => 'billing/invoices',           // → {disk}/billing/invoices/{YYYY/MM}/{serial}.pdf
    'logo' => env('BILLING_INVOICE_LOGO'),
    'seller' => [ /* company master data, incl. tax_number and vat_id */ ],
    'serial_number' => [
        'format' => 'PP-YYCCCCCC',           // P=prefix, Y=year, C=counter (each character = one slot)
        'prefix' => [
            'invoice'         => 'IN',
            'credit_note'     => 'CR',
            'one_time_order'  => 'OT',
        ],
    ],
    'temporary_url_expiry' => 30,            // minutes (relevant for S3-compatible disks)
    'export_max' => env('BILLING_INVOICE_EXPORT_MAX', 1000), // cap of one ZIP export in the admin invoice list
    'e_invoice' => [
        'enabled' => env('BILLING_E_INVOICE_ENABLED', true),
        'profile' => env('BILLING_E_INVOICE_PROFILE', 'en16931'),   // or 'xrechnung'
        'exemption_reason' => env('BILLING_E_INVOICE_EXEMPTION_REASON'),
        'reverse_charge_text' => env('BILLING_REVERSE_CHARGE_TEXT'),
        'font' => env('BILLING_E_INVOICE_FONT', 'DejaVu Sans'),
    ],
],
```

`e_invoice` embeds the structured EN 16931 invoice into every PDF (ZUGFeRD / Factur-X, or
XRechnung). See [E-invoicing](e-invoicing.md) for the legal background, the field mapping and
how to validate with KoSIT.

Supported `logo` formats:

- `${APP_URL}/logo.png` (resolved via `public_path`)
- relative path: `images/logo.png`
- absolute path: `/var/www/public/logo.png`
- data URI: `data:image/png;base64,…`

Serial numbers are issued atomically by `InvoiceNumberGenerator`: the number is allocated and the row inserted inside one transaction, so two concurrent webhooks cannot mint the same serial.

`invoices.locale` pins the language a PDF renders in. This matters because `InvoiceDownloadController` regenerates a PDF whose stored file has gone missing — without a pinned locale that regeneration follows whatever locale the triggering request ran in, so a German invoice re-downloaded from the admin panel came back with English labels and `€1,234.56`, permanently overwriting the archived document. Each invoice also stores its own `locale`, which wins over the config value; rows created before that column existed fall back to it.

`invoices.export_max` caps one ZIP export from the admin's invoice list (`billing/admin/invoices`). The archive is built inside the request — every PDF read from the disk, a missing one regenerated — so the cap keeps an "all invoices" export from running into the web server's timeout; above it the button is disabled and the route answers 422, and the operator narrows the date range. The export needs the PHP `zip` extension.

### IP geolocation

```php
'ip_geolocation' => [
    'driver'  => env('BILLING_IP_DRIVER', 'ipinfo_lite'),
    'drivers' => [
        'ipinfo_lite' => ['token' => env('IPINFO_TOKEN')],
        'db_ip'       => ['api_key' => env('DB_IP_API_KEY')],
        'null'        => [],
    ],
],
```

Used to pre-fill the country dropdown at checkout and in the billing-data portal. The lookup is cached for 24h per IP, gracefully falls back to `default_billing_country` when no token is configured / the lookup fails / the resolved country is not in `checkout_countries`. The IP country is **never persisted** on the billable — it is purely a UX default.

Built-in drivers:

- `ipinfo_lite` — uses [IPinfo Lite](https://ipinfo.io/lite). Requires `IPINFO_TOKEN`.
- `db_ip` — uses the [DB-IP API](https://db-ip.com/api/doc.php). Set `DB_IP_API_KEY` for paid tiers; when empty, the driver falls back to the public free tier (rate-limited, not recommended for production).
- `null` — disables lookups; every request resolves to `default_billing_country`.

Custom drivers can be registered through `MollieBilling::ipGeolocation(...)`.

> **Behind a reverse proxy / Cloudflare?** `request()->ip()` only returns the real client IP when Laravel's `App\Http\Middleware\TrustProxies` is configured for your environment. Without that, the geolocation will see the proxy IP and fall back to `default_billing_country`.

### IP-based country gating

```php
'ip_block' => [
    'enabled'       => env('BILLING_IP_BLOCK_ENABLED', false),
    'mode'          => env('BILLING_IP_BLOCK_MODE', 'blocklist'), // blocklist | allowlist
    'countries'     => array_values(array_filter(array_map(
        fn (string $iso): string => strtoupper(trim($iso)),
        explode(',', (string) env('BILLING_IP_BLOCK_COUNTRIES', ''))
    ))),
    'block_unknown' => env('BILLING_IP_BLOCK_UNKNOWN', false),
],
```

Blocks requests originating from disallowed countries on every package route — checkout, billing portal, admin portal, promotion links — based on the same `ip_geolocation` driver used for the country dropdown. The Mollie webhook is **never** wrapped: webhook calls come from Mollie's servers, not from the buyer, and would otherwise be falsely blocked.

When a request fails the gate, the user is redirected to a static blocked page (`/billing/blocked`) that names the detected country, explains that paid services are unavailable in their region, and links back to `/`. The page renders without any auth, tenant, or subscription middleware so it stays reachable in every flow.

Modes:

- `blocklist` — `countries` lists the codes to block. Everything else passes.
- `allowlist` — `countries` lists the only codes allowed. Everything else is blocked.

`block_unknown` controls what happens when geolocation returns no country (private IP, lookup failure, `null` driver). Defaults to `false` — unknown clients pass through. Set to `true` for strict allowlist setups.

`countries` accepts a comma-separated list via the `BILLING_IP_BLOCK_COUNTRIES` env variable, e.g.:

```env
BILLING_IP_BLOCK_ENABLED=true
BILLING_IP_BLOCK_MODE=blocklist
BILLING_IP_BLOCK_COUNTRIES=RU,KP,IR
```

Whitespace is trimmed and codes are upper-cased automatically. The env value takes precedence over any inline array in the published config.

> Combining the gate with `ip_geolocation.driver=null` effectively disables it (unknowns always pass) — `php artisan billing:check-config` warns about this combination.

### VAT / OSS

```php
'vat' => [
    'seller_country' => env('BILLING_SELLER_COUNTRY'),                    // ISO-3166-1 alpha-2
    'require_seller_country' => env('BILLING_REQUIRE_SELLER_COUNTRY', false),
],

'vat_rate_overrides' => [
    // 'DE' => 19.0,
],

'additional_countries' => [
    // 'CH' => ['vat_rate' => 8.1, 'name' => 'Switzerland'],
],

'oss' => [
    'disk' => env('BILLING_OSS_DISK'),                    // null → falls back to invoices.disk
    'path' => env('BILLING_OSS_PATH', 'billing/oss-exports'),
    'temporary_url_expiry' => 30,                         // minutes (S3-compatible disks)
],
```

- `vat.seller_country` — **your own** country. Reverse charge under Art. 196 VAT Directive applies to cross-border B2B supplies only, so this is what separates a domestic business customer (owes domestic VAT) from a cross-border one (0%, reverse charge). Falls back to `invoices.seller.address.country`. While neither is set the package logs a warning and grants reverse charge on VIES validity alone — which invoices a customer in your own country at 0% and under-declares your domestic output VAT. `VatCalculationService` owns the decision in two forms, and nothing outside it may re-implement either: `reverseChargeApplies()` for a billable with a *persisted* VIES validation (what the portal, the invoice and the preview price from), and `reverseChargeCountriesQualify()` for the country half alone, which is what a form needs while the number being typed is not saved yet. The checkout's net/gross display and the verification message both read the second one. A copy of that policy is how the two came apart before: the message promised reverse charge on a domestic supply while the total beside it correctly charged VAT.
- `vat.require_seller_country` — set `true` to refuse reverse charge entirely while no seller country is known, instead of the backwards-compatible fallback above.

  There are three states, not two, and `require_seller_country` only governs the middle one:

  | `vat.seller_country` | Reverse charge for a VIES-valid B2B customer |
  |---|---|
  | a valid alpha-2 code (`AT`, `de`, `" DE "`) | cross-border → 0%, domestic → your own VAT rate |
  | unset (and no `invoices.seller.address.country`) | granted unless `require_seller_country` is `true`; a warning is logged |
  | set but malformed (`AUT`, `Austria`, `de-AT`, `A1`) | **refused regardless of `require_seller_country`**, and logged once per offending value |

  The malformed case is deliberately not covered by the compat allowance: the operator opted into the setting, and the old behaviour silently reverse-charged every domestic B2B supply at 0% with the seller paying that VAT out of pocket — which cannot be unwound, while an over-charged invoice can (credit note plus correction). `billing:check-config` reports a malformed value as an **error**, which is where a typo should stop you. Validation is structural (two ASCII letters), not a registry lookup, so GB/CH/NO sellers stay configurable.
- `vat_rate_overrides` — overrides the rates resolved by `mpociot/vat-calculator` per ISO code (uppercase). The value is a **percentage**: `19.0`, not `0.19`.
- `additional_countries` — adds countries that are not part of the EU VAT system. They are automatically included in the checkout country list. This is the *only* way a non-EU country becomes invoiceable: "EU" is the package's own list of the 27 member states, not whatever `mpociot/vat-calculator` happens to ship a rate for (it also knows Switzerland, the Isle of Man and Monaco). `vat_rate` is a percentage as well. Reverse charge never applies to these countries — it is an intra-EU mechanism, so a business customer there is charged the configured rate however valid their VAT number is.

`billing:check-config` refuses a rate that is not numeric, is negative or above 100, or lies strictly between 0 and 1 — the last one is the decimal notation of the underlying library written where a percentage belongs, and it used to invoice a whole country at a fraction of a percent.
- `oss.disk` — Laravel filesystem disk where generated OSS protocol CSVs are stored. Works with any S3-compatible private bucket; the admin portal hands out a short-lived presigned URL via `Storage::temporaryUrl()`. When `null`, the disk configured under `invoices.disk` is reused.
- `oss.path` — base path on the disk. Files are written as `{path}/oss-export-{YYYY}-{timestamp}.csv` so previous exports remain available as an audit trail.
- `oss.temporary_url_expiry` — validity window of the download link in minutes (only relevant for non-`local` disks).

Both `temporary_url_expiry` keys are tested in two layers: `RemoteDiskSignedUrlTest` signs with a real S3 adapter and checks `X-Amz-Expires` without any server; `RemoteDiskLiveS3Test` uploads to a real S3-compatible server and fetches the signed link — 200 inside the window, 403 for a tampered link and after the window. The second is optional and skipped unless `BILLING_S3_ENDPOINT` is set: `composer test:s3` runs it against Laravel Herd's S3 service (RustFS/MinIO on `127.0.0.1:9000`, key `herd`, secret `secretkey`); anything else via `BILLING_S3_ENDPOINT`, `BILLING_S3_KEY`, `BILLING_S3_SECRET`, `BILLING_S3_REGION` with `./vendor/bin/pest tests/Feature/Config/RemoteDiskLiveS3Test.php`. It creates and removes a bucket of its own and waits about a minute for the expiry.

OSS exports run as a queued job (`GenerateOssExportJob`) — admins click "Generate" / "Regenerate" in the admin panel and the table auto-refreshes via `wire:poll` until the file is ready. The CLI command `php artisan billing:oss-export {year}` runs synchronously and persists a row in the same `billing_oss_exports` audit table, so CLI exports are downloadable from the portal too.

### Queue

```php
'queue' => [
    'connection' => env('BILLING_QUEUE_CONNECTION'),
    'name'       => env('BILLING_QUEUE_NAME'),
],
```

All background jobs shipped by the package (`PrepareUsageOverageJob`, `RetryUsageOverageChargeJob`, `RevokeMollieMandateJob`, `RetrySubscriptionPatchJob`, `RetryRefundLineJob`, `CleanupStalePendingProrataChangeJob`, `CleanupStalePendingCountryCorrectionJob`, `CleanupStalePendingOverageChargeJob`, `PruneProcessedWebhooksJob`, `ApplyScheduledChangesJob`, `SyncSeatsJob`, `GenerateOssExportJob`) and the queued `PlanChangeFailedNotification` are dispatched onto this connection/queue.

Both keys default to `null`, which falls back to the framework default connection (`config('queue.default')`) and the default queue name. Set `BILLING_QUEUE_NAME=billing` (and a dedicated worker) when you want to isolate billing work from the rest of your application's queue.

Run a real queue (`database`, `redis`, `sqs`, …) with a worker. On a connection with the `sync` driver every job runs inside the request that dispatches it, delays are ignored, and a job that throws has failed for good — the queue never retries it. The retry jobs then fall back to the scheduled passes: `RetryRefundLineJob`, `RetrySubscriptionPatchJob` and `RetrySubscriptionCancelJob` keep their marker and are run again by the hourly `SweepPendingRetriesJob` until their window (7 days / 24 h / 24 h) is over; `RetryUsageOverageChargeJob` leaves the charge `pending` for the nightly overage pass and tells the operator after three failed nights; the activation retry is run by the hourly sweep until its ladder (about seven and a half hours) is over. Nothing is lost, but every retry takes hours instead of minutes. `billing:check-config` warns about a `sync` connection.

---

## `config/mollie-billing-plans.php`

Defines the catalog: what customers can subscribe to, what is included and what overage costs.

Top-level sections:

```php
return [
    'plans'           => [ /* … */ ],
    'features'        => [ /* … */ ],
    'addons'          => [ /* … */ ],
    'product_groups'  => [ /* … */ ],
    'products'        => [ /* … */ ],
];
```

### `plans`

Each plan is keyed by its `planCode`.

```php
'pro' => [
    'name'           => 'Pro',                              // fallback when no translation exists
    'description'    => null,
    'hidden'         => false,                              // optional — true keeps the plan out of every customer-facing list
    'tier'           => 2,                                  // numeric plan rank, see the field table below
    'included_seats' => 3,
    'feature_keys'   => ['dashboard', 'advanced-reports'],  // references into 'features'
    'allowed_addons' => ['softdrinks'],                     // references into 'addons'
    'intervals' => [
        'monthly' => [
            'base_price_net'        => 2900,                // cents — base plan price
            'seat_price_net'        => 990,                 // cents per additional seat above included_seats, or null
            'trial_days'            => 14,                  // optional — interval-scoped trial length
            'included_usages'       => ['Tokens' => 100, 'SMS' => 50],
            'usage_overage_prices'  => ['Tokens' => 10, 'SMS' => 15],   // cents per unit
        ],
        'yearly' => [
            'base_price_net'        => 29000,
            'seat_price_net'        => 9900,
            'trial_days'            => 14,
            'included_usages'       => ['Tokens' => 1500, 'SMS' => 600],
            'usage_overage_prices'  => ['Tokens' => 10, 'SMS' => 15],
        ],
    ],
],
```

| Field | Description |
|-------|-------------|
| `name`, `description` | Display values. If a translation exists under `billing::plans.<code>.{name,description}` it overrides these. |
| `hidden` *(optional)* | Boolean, default `false`. Keeps the plan out of the checkout plan step and the portal's plan-change screen, and refuses it as a change target server-side. See [Hidden plans](#hidden-plans). |
| `tier` | Optional integer. Higher = more expensive/larger. Declares plan rank for your own app's use; the package itself never reads it. `billing:check-config` warns when it is absent and when two visible plans share a tier, and errors only when a value is present but not an integer. Up-/downgrade behaviour in `UpdateSubscription` is derived from the prorata amounts, not from `tier`. |
| `included_seats` | Number of seats included in the base price. `SyncSeats` charges anything above this as additional seats. |
| `feature_keys` | List of feature keys from the `features` block. Resolved together with addon features by `FeatureAccess`. |
| `countries` *(optional)* | ISO 3166-1 alpha-2 codes of the countries the plan is sold in. Missing or empty = everywhere. See [Plans sold in certain countries only](#plans-sold-in-certain-countries-only). |
| `allowed_addons` | Whitelist of addons. Other addons cannot be enabled on this plan. |
| `intervals` | Required — one block per supported interval (`monthly`, `yearly`). |

> **Breaking change**: Plan-level `trial_days` is no longer supported. Move the value into each interval that should offer a trial (`intervals.monthly.trial_days`, `intervals.yearly.trial_days`). `php artisan billing:check-config` will fail with a migration hint until the config is updated.

**Per interval block:**

| Field | Required | Description |
|-------|----------|-------------|
| `base_price_net` | ✓ | Net base price in cents. |
| `seat_price_net` | ✓ | Net price per additional seat in cents, or `null` if the plan does not allow seat upgrades. When `null` for every plan/interval in your config, the portal hides the **Seats** sidebar entry and the `/billing/seats` page returns the "not available" callout — there is nothing for the user to change. The server-side guard in `ValidateSubscriptionChange` also rejects explicit seat increases above `included_seats` for plans with `seat_price_net === null`. |
| `trial_days` *(optional)* | | Trial length in days for this specific interval. Missing or `0` means no trial. Trials only apply on fresh checkout — never on plan changes. See [Trial flow](subscription-lifecycle.md#trial-flow). |
| `included_usages` | ✓ | Map `usage_type => quantity`. These quantities are credited additively to the wallet on every period rollover (negative balances from prior overage are preserved). |
| `usage_overage_prices` | ✓ | Map `usage_type => price_in_cents_per_unit`, or `['price' => 10, 'per' => 100_000]` for a price below one cent (10 ct per 100,000 units). Charged once a wallet goes negative. Use `false` instead of a price to declare that a quota deliberately has no overage — see below. |

> **Important:** `included_usages`, `usage_overage_prices`, and `trial_days` live **inside** each `intervals.{monthly|yearly}` block, not at plan level. `SubscriptionCatalogInterface` lookups are always keyed by `(planCode, interval)`.

#### A plan does not have to offer both intervals

Declaring only `monthly` (or only `yearly`) is valid — `billing:check-config` requires at least one. Every customer-facing surface narrows itself accordingly: the checkout's interval toggle only lists intervals the selected plan is sold in and disappears entirely when there is just one, `?interval=` is ignored when the plan does not offer it, and the plan-change screen rejects the pair.

This matters because the price getters cannot express "not sold": `basePriceNet()` and `addonPriceNet()` return `0` for an interval that has no block, exactly as they do for a genuinely free plan. Ask `SubscriptionCatalogInterface::planOffersInterval()` / `addonOffersInterval()` whenever the interval comes from user input — `StartSubscriptionCheckout` throws `IntervalNotOfferedException` rather than trusting a zero, because an unpriced pair used to be activated as a free plan.

The change path enforces the same rule: `UpdateSubscription::update()` (via `ValidateSubscriptionChange`) and `ScheduleSubscriptionChange::schedule()` both throw `IntervalNotOfferedException` when the *target* plan or one of the target addons does not sell the target interval. For the plan and the addons already held it fires only when plan or interval actually move — an existing customer whose interval you later remove from the catalog can still change seats and keep their addons. An addon that is being *added* is always checked: it must be listed in the plan's `allowed_addons` (`AddonNotAllowedException` otherwise, also for an unknown code) and sold in the current interval. `StartSubscriptionCheckout` applies the same allowlist to its `addon_codes`.

The same applies to addons: an addon whose `intervals` block omits an interval is not enabled on that interval.

#### Declaring a quota with no overage

A quota whose usage type has no entry in `usage_overage_prices` cannot be charged for overuse. That is a legitimate setup (typical for internal and supplier plans) but indistinguishable from a forgotten price, so `billing:check-config` warns about it. Declare the intent explicitly instead:

```php
'included_usages'      => ['Tokens' => 5000],
'usage_overage_prices' => ['Tokens' => false],   // deliberate: quota, but no overage
```

`usageOveragePrice()` returns `null` for both the omitted key and the explicit `false` — runtime behaviour is identical, only the warning disappears. `true` is rejected as an error; it would read as a price without being one.

A quota with no chargeable overage is hard-capped. `WalletUsageService::debit()` refuses a booking beyond the remaining balance with `UsageLimitExceededException` whenever `Billable::canChargeBillingOverage($type)` is false — which needs all four of: a non-Local subscription, a Mollie mandate, `allowsBillingOverage()`, and an overage price > 0 for the current (plan, interval, usage type). Only when overage *is* chargeable does the booking go through and push the wallet negative, which `ChargeUsageOverageDirectly` bills later. Purchased credits are unaffected: any positive balance is always spendable.

Whether you omit the key or write `false` makes no difference to that gate — `usageOveragePrice()` returns `null` either way. The explicit `false` only documents the intent and silences the config warning.

### Hidden plans

Set `hidden => true` on a plan to keep it out of everything a customer chooses from. Internal, supplier, grandfathered and legacy plans are the typical cases.

**Hidden means unlisted, never unresolvable.** Filtering applies to listings only, never to lookup by code:

| | Behaviour with `hidden => true` |
|---|---|
| Checkout plan step | Plan is not offered. A hidden code passed via `?plan=` on `MollieBilling::checkoutUrl()` is ignored, and `StartSubscriptionCheckout` throws `HiddenPlanNotSelectableException` if one reaches it anyway. |
| Portal plan-change screen | Plan is not listed — except for the subscriber's own plan, which stays visible with its "current" badge so a hidden-plan subscriber sees name, features, seats and quota, and can still switch interval. |
| `SubscriptionCatalogInterface::allPlans()` | Still contains the plan. Admin pickers (access grants, coupon plan restrictions, bulk filters) rely on this. |
| `SubscriptionCatalogInterface::visiblePlans()` | Excludes the plan. Use this for anything customer-facing. |
| Every by-code lookup (`planName()`, `planFeatures()`, `includedSeats()`, `basePriceNet()`, …) | Resolves normally, so the portal and invoices render the plan like any other. |
| `ActivateLocalSubscription` | Unaffected — this is how hidden plans are assigned programmatically. |
| Plan change onto the plan | Refused with `HiddenPlanNotSelectableException`, both immediately and as a scheduled (`apply_at => end_of_period`) change. |
| Staying on the plan / changing interval within it | Allowed. |

At least one plan must stay visible — `billing:check-config` errors when every plan is hidden, since the checkout would have nothing to offer. A hidden plan is also exempt from the duplicate-`tier` warning: it is not part of the offered ladder, so it may mirror a public plan's tier.

**Moving an existing billable onto a hidden plan** is refused by default, including through `HasBilling::changeBillingPlan()`. When that is what you actually want (admin action, migration script), opt in explicitly:

```php
app(UpdateSubscription::class)->update($billable, new SubscriptionUpdateRequest(
    planCode: 'supplier',
    interval: 'monthly',
    allowHiddenPlan: true,
));
```

The override exists **only** on the typed `SubscriptionUpdateRequest` — as the constructor argument above or via `->withAllowHiddenPlan()`. `SubscriptionUpdateRequest::from()` ignores an `allow_hidden_plan` key in array payloads on purpose: it overrides an authorization check, so an app that forwards `request()->all()` into `update()` must not be able to hand a caller a hidden plan. Once set, it is carried through scheduled and deferred changes so a move that was deliberately allowed is not rejected later when it is applied.

> **Note for custom catalogs:** apps that implement `SubscriptionCatalogInterface` themselves (instead of extending `ConfigSubscriptionCatalog`) must add `visiblePlans()`, `planIsHidden()`, `planOffersInterval()` and `addonOffersInterval()`. The two `*OffersInterval()` methods must answer whether the interval is *sold*, not whether its price is non-zero — a free plan is sold at 0.

### Plans sold in certain countries only

```php
'austria' => [
    'name'      => 'Austria',
    'countries' => ['AT'],
    'intervals' => ['monthly' => ['base_price_net' => 2900]],
],
```

- The customer's `billing_country` decides. A customer without one is not sold a restricted plan
  until the address is complete.
- Elsewhere the plan is not listed in the checkout and on the plan-change page. In the checkout the
  list follows the country as it is chosen: a plan picked before is dropped, and one named by
  `?plan=` is selected as soon as its country is. Where no plan is sold the plan step says so.
- `StartSubscriptionCheckout`, `UpdateSubscription`, `ScheduleSubscriptionChange` and
  `UpgradeLocalToMollie` refuse it with `PlanNotSoldInCountryException`. `allowHiddenPlan` does not
  waive this.
- Only moving onto a plan is judged. A customer on it stays and is renewed when they move or the
  list is narrowed, and can still change interval, seats and addons. After the subscription has
  ended, booking it again is a new sale.
- `ActivateLocalSubscription` and an access grant (issued by an admin, or redeemed in the portal)
  are the operator's decision and are not checked. A grant code used in the checkout goes through
  the checkout's own plan list, as with a hidden plan.
- A catalog of your own implements `PlanCountryCatalogInterface`; without it every plan is sold
  everywhere.

### `usage_types`

Per-usage-type configuration. Each usage type referenced in `plans.*.intervals.*.included_usages` or `usage_overage_prices` can opt in or out of rollover here. Types without an entry fall back to `mollie-billing.usage_rollover_fallback`.

```php
'usage_types' => [
    'Tokens' => ['rollover' => true],
    'SMS'    => ['rollover' => false],
],
```

| Field | Description |
|-------|-------------|
| `rollover` | `true` → unused credits carry over to the next billing period. `false` → wallet is reset to the plan's included quota on each renewal. Purchased credits from one-time orders always survive both modes. Required in every entry. |
| `visible` | Optional. `false` keeps the type off the plan cards (see [Hidden usage types](#hidden-usage-types)). Absent or `true`: shown. |

Resolution order for `SubscriptionCatalogInterface::usageRollover($type)`:

1. `usage_types.<type>.rollover` (when boolean)
2. `mollie-billing.usage_rollover_fallback`
3. `false`

#### Hidden usage types

Set `'visible' => false` on a usage type to leave it off the plan cards a customer chooses from: the checkout's plan step and the plan cards of the plan-change screen.

```php
'usage_types' => [
    'Tokens' => ['rollover' => true],
    'SMS'    => ['rollover' => false, 'visible' => false],
],
```

Only the plan cards change. A hidden type is credited, debited, capped and charged for overage exactly like a visible one, and it stays wherever the customer reads what was used or what is billed: the usage meters on the dashboard and the usage page, the usage settlement and the overage lines of the plan-change preview, invoices, and the admin panel. Use it for a quota your app meters but does not sell as a feature of the plan.

The type is looked up case-insensitively, like every usage-type lookup, and only the literal `false` hides. `billing:check-config` rejects any other non-boolean `visible` (a `'false'` string from `env()` would otherwise leave the type on display) and warns when a hidden type has an overage price (anything but `false` or `null`) in any plan or interval: the customer would pay per unit for something the plan card they chose from does not mention. `rollover` stays required in the entry. A custom catalog implements `usageTypeIsVisible()` and `visibleIncludedUsages()`.

### `features`

Defines the features available in the system. Plans and addons reference these via `feature_keys`.

```php
'features' => [
    'dashboard' => [
        'name'        => 'Dashboard',
        'description' => null,
    ],
    'advanced-reports' => [
        'name'        => 'Advanced Reports',
        'description' => null,
    ],
],
```

**Hidden features.** Set `'visible' => false` on a feature to keep it out of everything a customer reads — the plan cards in the checkout, the plan-change screen and the addon cards:

```php
'features' => [
    'dashboard'       => ['name' => 'Dashboard'],
    'internal-beta'   => ['name' => 'Internal beta', 'visible' => false],
],
```

A hidden feature works exactly like a visible one: `MollieBilling::features()`, `@planFeature` and the `billing.feature` middleware all resolve it. Use it for technical feature codes your app gates on that are not a selling point. The admin panel shows hidden features. Only the literal `false` hides; `billing:check-config` rejects any other non-boolean value. A custom catalog implements `featureIsVisible()`, `visiblePlanFeatures()` and `visibleAddonFeatures()`.

A usage type can be hidden from the plan cards the same way, under `usage_types` — see [Hidden usage types](#hidden-usage-types).

**Features in certain countries only.** `countries` lists the ISO 3166-1 alpha-2 codes a feature is unlocked in; missing or empty = everywhere:

```php
'features' => [
    'fiscal-export' => ['name' => 'Fiscal export', 'countries' => ['AT', 'DE']],
],
```

The plans and addons keep the feature in their `feature_keys`; elsewhere it is not unlocked (`MollieBilling::features()`, `hasPlanFeature()`, `@planFeature`, `billing.feature`) and not listed on the plan and addon cards. The price does not change. The billable's current `billing_country` decides, so unlike a held plan or addon a feature is lost, or gained, the moment the country changes; without a country a restricted feature stays locked. Where only the country keeps a feature locked, the middleware says so instead of asking for an upgrade (`FeatureAccess::lockedByCountry()`). A custom catalog implements `FeatureCountryCatalogInterface`; without it every feature is unlocked everywhere.

`name` / `description` are overridden by translations under `billing::features.<key>.{name,description}` when present. Used by:

- `MollieBilling::features()` (list of active features for the billable)
- The `@planFeature('<key>')` Blade directive
- The `billing.feature:<key>[,<key>]` middleware (OR semantics)

### `addons`

Bookable add-ons that unlock additional features and/or cost.

```php
'addons' => [
    'softdrinks' => [
        'name'         => 'Softdrinks',
        'feature_keys' => ['softdrinks'],
        'intervals' => [
            'monthly' => ['price_net' => 490],
            'yearly'  => ['price_net' => 4900],
        ],
    ],
],
```

| Field | Description |
|-------|-------------|
| `name`, `description` *(optional)* | Overridden by `billing::addons.<code>.{name,description}` when a translation exists. |
| `feature_keys` | Features unlocked by the addon. Merged with the plan's features into the effective set. |
| `intervals.{monthly,yearly}.price_net` | Net **base** price in cents per interval. Required on every interval the addon defines; `0` is valid. |
| `intervals.{monthly,yearly}.seat_price_net` *(optional)* | Net price in cents **per seat**, charged on top of `price_net`. Omit it (or set `null`) and the addon is priced exactly as before. |
| `included_seats` *(optional, default `0`)* | Seats the addon's per-seat price does not charge for. |
| `countries` *(optional)* | ISO 3166-1 alpha-2 codes of the countries the addon is sold in. Missing or empty = everywhere. See below. |

#### Addons sold in certain countries only

```php
'fiscal-signature' => [
    'name'      => 'Fiscal signature',
    'countries' => ['AT'],
    'intervals' => ['monthly' => ['price_net' => 900]],
],
```

- The customer's `billing_country` decides. A customer without one is not sold a restricted
  addon until the address is complete.
- Elsewhere the addon is not listed in the checkout and on the addons page; in the checkout the
  list follows the country as it is chosen. Every service that books an addon refuses it with
  `AddonNotSoldInCountryException`.
- Only what is booked is judged. An addon a customer holds stays and is renewed when they move or
  the list is narrowed; they can reduce it or switch it off, not book more units or book it again.
- A coupon that grants an addon, and a grant an admin issues, are the operator's decision and are
  not checked.
- A catalog of your own implements `AddonCountryCatalogInterface`; without it every addon is sold
  everywhere.

#### Per-seat addon pricing

```php
'crm' => [
    'name'           => 'CRM',
    'included_seats' => 5,                                             // free addon seats
    'intervals'      => [
        'monthly' => ['price_net' => 2000, 'seat_price_net' => 500],   // 20 € + 5 €/seat
        'yearly'  => ['price_net' => 20000, 'seat_price_net' => 5000],
    ],
],
```

```
addon net = price_net + seat_price_net × max(0, seats − addon.included_seats)
```

- The per-seat price counts **every seat of the subscription**, the plan's included seats too.
  The addon's `included_seats` and the plan's `included_seats` are independent of each other.
- Example: a plan at 50 € with 10 seats included and 5 € per extra seat, plus an addon at
  20 € + 5 €/seat with no free seats, on 12 seats: `50 + 2 × 5 + 20 + 12 × 5 = 140 €` net.
  With `included_seats => 5` on the addon, 7 addon seats are charged.
- A subscription is billed for at least the plan's included seats, so a stored seat count
  below them counts as the included number here as well.
- It is invoiced as a second line: `kind: 'addon'` (the base price, unchanged) and
  `kind: 'addon_seats'` (same `code`, quantity = charged addon seats; absent when that is 0).
- An addon with `price_net => 0` and a `seat_price_net` is **not free** —
  `SubscriptionCatalogInterface::addonIsFree()` looks at both — and cannot be enabled on a
  Local (free-plan) subscription.
- `getBillingAddonQuantity()` multiplies the base price only.

A custom `SubscriptionCatalogInterface` has to implement `addonSeatPriceNet()`,
`addonIncludedSeats()` and `addonIsFree()`. Returning `null`, `0` and
`addonPriceNet() <= 0` respectively keeps the previous behaviour.

> Addons do **not** contribute to `included_usages` — wallet quotas are plan-scoped.

### `product_groups`

Optional grouping for the one-time-order overview in the portal.

```php
'product_groups' => [
    'top-ups'  => ['name' => 'Top-Ups',  'sort' => 1],
    'services' => ['name' => 'Services', 'sort' => 2],
],
```

| Field | Description |
|-------|-------------|
| `name` | Display name. Overridden by `billing::product_groups.<key>` when a translation exists. |
| `sort` | Sort order in the portal (ascending). |

### `products`

One-off purchases (top-ups, consulting hours, etc.). Sold through the one-time-order flows.

```php
'products' => [
    'token-pack-500' => [
        'name'        => '500 Token Pack',
        'description' => 'Top up your account with 500 tokens.',
        'image_url'   => null,
        'price_net'   => 4900,
        'usage_type'  => 'Tokens',   // optional — links to a wallet
        'quantity'    => 500,        // optional — units credited on purchase
        'group'       => 'top-ups',  // optional — key from 'product_groups'
        'show_unit_price' => true,   // optional — also show "€0.0980 per Tokens" (default: false)
    ],
    'consulting-hour' => [
        'name'        => '1h Consulting',
        'description' => 'Book a one-hour consulting session.',
        'price_net'   => 14900,
        'onetimeonly' => true,       // optional — purchasable only once per billable (default: false)
        'group'       => 'services',
    ],
],
```

| Field | Required | Description |
|-------|----------|-------------|
| `name`, `description` | `name` ✓ | Translatable via `billing::products.<code>.{name,description}`. |
| `image_url` | — | Optional — product image. |
| `price_net` | ✓ | Net price in cents. |
| `usage_type` | — | When set together with `quantity`, the purchase additionally credits that quantity to the corresponding wallet. |
| `quantity` | — | See `usage_type`. |
| `onetimeonly` | — | When `true`, the product can only be purchased once per billable. |
| `group` | — | Reference into `product_groups`. |
| `show_unit_price` | — | When `true`, the product card also shows the price of one unit (`billing::portal.products.unit_price`, e.g. "€0.0833 per SMS"), with two decimals more than the currency. It is the shown total divided by `quantity`, so it is gross for a customer who sees gross prices and net under reverse charge. Only for a product with a `usage_type` and a `quantity` above 1; `billing:check-config` warns otherwise and rejects a non-boolean. Display only — nothing is charged per unit. |

> **Sidebar visibility.** The portal sidebar dynamically hides entries that
> have nothing to manage:
>
> - **Addons** — hidden when `mollie-billing-plans.addons` is empty.
> - **Seats** — hidden when no plan in your config defines `seat_price_net`
>   for any interval (i.e. seats are not purchasable anywhere).
> - **Products** — hidden when `mollie-billing-plans.products` is empty.

---

## Translations

Display strings (`name`, `description`) are loaded from language files when a translation exists, overriding the values in the config. Translation keys used:

| Config area | Translation key |
|-------------|-----------------|
| `plans.<code>.name` / `description` | `billing::plans.<code>.{name,description}` |
| `addons.<code>.name` / `description` | `billing::addons.<code>.{name,description}` |
| `features.<key>.name` / `description` | `billing::features.<key>.{name,description}` |
| Usage type display | `billing::usages.<type>` |
| One unit of a usage type, next to a price ("+€0.10/Token") | `billing::usages.<type>_unit`, else the display name |
| `products.<code>.name` / `description` | `billing::products.<code>.{name,description}` |
| `product_groups.<key>` | `billing::product_groups.<key>` |

See [translations.md](translations.md) for details on language-file publishing.

---

## Database-driven catalog

To hold plan/addon data in the database instead of the config, implement `SubscriptionCatalogInterface` and bind the class in `AppServiceProvider`:

```php
$this->app->bind(SubscriptionCatalogInterface::class, MyDatabaseCatalog::class);
```

`config/mollie-billing-plans.php` is then ignored. The interface methods must respect the same lookup keys (`planCode`, `interval`, `usageType`, `addonCode`, `featureKey`, `productCode`, `groupKey`).

---

## Validating the configuration

The package ships a console command that validates both `mollie-billing.php` and `mollie-billing-plans.php`:

```bash
php artisan billing:check-config
```

It reports two classes of issues:

- **Errors** — broken references or invalid values that will cause runtime failures. Exit status `1`.
  - `billable_model` missing, not found, or not implementing `Billable` / not using `HasBilling`
  - `billable_key_type` not in `uuid|ulid|int`
  - `user_key_type` not in `uuid|ulid|int`
  - `plan_change_mode` not a valid `PlanChangeMode` enum value
  - `invoices.disk` not declared in `config/filesystems.php`
  - `oss.disk` (when set) not declared in `config/filesystems.php`
  - `invoices.serial_number.format` empty or missing the `C` (counter) slot
  - `ip_geolocation.driver` not declared in `ip_geolocation.drivers`
  - `checkout_countries.include|exclude` entries that are not uppercase ISO-3166-1 alpha-2 codes
  - `products.<code>.price_net` of 0 (a product cannot be sold for nothing — the purchase is refused)
  - `checkout_countries.include` entries that are neither an EU member state nor declared under `additional_countries` (no VAT rate to invoice them with)
  - `additional_countries.<ISO>.vat_rate` and `vat_rate_overrides.<ISO>` that are not a percentage: non-numeric, below 0, above 100, or strictly between 0 and 1 (decimal notation); `vat_rate_overrides` keys that are not uppercase ISO codes
  - `billing_timezone` not a valid IANA identifier
  - `overage_job_time` not in `HH:MM` format
  - `usage_threshold_percent` outside `0–100`
  - `plans` empty
  - Plan / addon `feature_keys` referencing undefined features
  - Plan `allowed_addons` referencing undefined addons
  - Plan `tier` missing or non-integer; `included_seats` invalid; `trial_days` set at plan root (must move into `intervals.{interval}.trial_days`)
  - Interval `base_price_net` / `seat_price_net` missing or negative
  - Plan, addon or feature `countries` that is not a list of uppercase ISO-3166-1 alpha-2 codes
  - Addon interval `price_net` missing (also next to a `seat_price_net`), addon `seat_price_net` negative or not an integer, addon `included_seats` negative
  - Plan / addon defining an unknown interval (only `monthly` and `yearly` are recognised)
  - Product `group` referencing an undefined product group
  - Product `quantity` invalid
  - `features.<key>.visible` or `usage_types.<type>.visible` set to anything but a boolean

- **Warnings** — likely misconfigurations that don't break runtime but degrade behavior. Exit status stays `0`.
  - `currency` not in uppercase ISO-4217 form (e.g. `eur` instead of `EUR`)
  - `invoices.seller.*` fields empty (generated invoices will be incomplete)
  - `invoices.serial_number.prefix.{invoice|credit_note|one_time_order}` missing
  - `ip_geolocation.drivers.ipinfo_lite.token` empty when IPinfo is selected
  - `ip_geolocation.drivers.db_ip.api_key` empty when DB-IP is selected (falls back to the public free tier)
  - `additional_countries.<ISO>.name` empty
  - An addon with `seat_price_net` on one interval and not on the other; `included_seats` on an addon without any `seat_price_net`; a plan that allows a per-seat addon but sells no extra seats and includes no more seats than the addon gives away (the seat price is never charged there)
  - Multiple plans sharing the same `tier` (ranking becomes ambiguous)
  - `included_usages` defines a quota without a matching `usage_overage_prices` entry — overages cannot be charged
  - `usage_overage_prices` defines a type without a matching `included_usages` entry — quota defaults to 0
  - A usage type hidden with `usage_types.<type>.visible => false` has an overage price (not `false` / `null`) in some plan or interval — the customer pays for something the plan card does not show
  - Addon with empty `feature_keys` (unlocks no features)
  - Plan, addon or feature `countries` naming a country the checkout does not offer as a billing country
  - A country the checkout offers in which no visible plan is sold
  - Product `usage_type` not declared in any plan's `included_usages` / `usage_overage_prices`
  - Product declaring `usage_type` without `quantity` (or vice versa)
  - Features defined but never referenced by any plan or addon

Run it after editing either config file or wire it into CI to catch typos before deployment.
