<?php

declare(strict_types=1);

namespace GraystackIT\MollieBilling;

use Closure;
use GraystackIT\MollieBilling\Contracts\Billable;
use GraystackIT\MollieBilling\Features\FeatureAccess;
use GraystackIT\MollieBilling\IpGeolocation\IpGeolocationManager;
use GraystackIT\MollieBilling\Services\Billing\CouponService;
use GraystackIT\MollieBilling\Services\Billing\PreviewService;
use GraystackIT\MollieBilling\Services\Billing\RefundInvoiceService;
use GraystackIT\MollieBilling\Services\Billing\StartOneTimeOrderCheckout;
use GraystackIT\MollieBilling\Services\Billing\UpdateSubscription;
use GraystackIT\MollieBilling\Support\BillingRoute;
use GraystackIT\MollieBilling\Testing\MollieBillingFake;
use Illuminate\Http\Request;

class MollieBilling
{
    /** @var Closure(Request, Billable): bool|null */
    protected static ?Closure $authCallback = null;

    /** @var Closure(Request): ?Billable|null */
    protected static ?Closure $resolveBillableCallback = null;

    /** @var Closure(Billable): iterable|null */
    protected static ?Closure $notifyBillingAdminsCallback = null;

    /** @var Closure(): iterable|null */
    protected static ?Closure $notifyAdminCallback = null;

    /** @var Closure(string): ?string|null */
    protected static ?Closure $ipGeolocationCallback = null;

    /** @var Closure(array): Billable|null */
    protected static ?Closure $createBillableCallback = null;

    /** @var Closure(Billable): ?string|null */
    protected static ?Closure $beforeCheckoutCallback = null;

    /** @var Closure(Billable, bool): void|null */
    protected static ?Closure $afterCheckoutCallback = null;

    /** @var Closure(): array<int, array{key:string, label:string, headline:string, description:string, view:string, validate?:Closure}>|null */
    protected static ?Closure $checkoutStepsCallback = null;

    /** @var Closure(?Billable): array<string, mixed>|null */
    protected static ?Closure $urlParametersCallback = null;

    /** @var Closure(Billable): (void|bool)|null */
    protected static ?Closure $cleanupOrphanedBillableCallback = null;

    /** @var array<class-string, class-string> */
    protected static array $notificationMap = [];

    protected static ?MollieBillingFake $fake = null;

    /** The application instance `$fake` was built for — see fake(). */
    protected static ?object $fakeApp = null;

    public static function authUsing(Closure $callback): void
    {
        self::$authCallback = $callback;
    }

    public static function resolveBillableUsing(Closure $callback): void
    {
        self::$resolveBillableCallback = $callback;
    }

    public static function notifyBillingAdminsUsing(Closure $callback): void
    {
        self::$notifyBillingAdminsCallback = $callback;
    }

    public static function notifyAdminUsing(Closure $callback): void
    {
        self::$notifyAdminCallback = $callback;
    }

    public static function authorizes(Request $request, Billable $billable): bool
    {
        if (self::$authCallback === null) {
            return false;
        }

        return (bool) (self::$authCallback)($request, $billable);
    }

    public static function resolveBillable(Request $request): ?Billable
    {
        if (self::$resolveBillableCallback !== null) {
            $billable = (self::$resolveBillableCallback)($request);

            if ($billable !== null) {
                return $billable;
            }
        }

        // Fallback: when no tenant-resolution middleware ran for this request
        // (e.g. the checkout route is mounted outside any tenant prefix), look
        // up the billable directly from the request's route or query parameters
        // using the billable model's `getRouteKeyName()` as the matching column.
        // This lets `?organization=lev-jimenez` resolve a billable on the
        // checkout route without forcing the host app to mount custom
        // middleware on the package's routes.
        return self::resolveBillableFromRequestParameters($request);
    }

    /**
     * Only what the app's own `resolveBillableUsing()` callback returns — never the
     * query-parameter fallback.
     *
     * The two answers mean different things, and an unauthorized requester has to be
     * handled differently for each. When the app's resolver names a billable, the
     * request genuinely belongs to it (tenant middleware ran, the URL says so), so a
     * refused authorization is a 403: this user may not do billing here. The
     * query-parameter fallback is a *guess* — it matches any unreserved parameter
     * against a route key — so a refused authorization there means only "that guess
     * was not yours", and the caller should carry on as if nothing was resolved.
     *
     * Conflating the two either leaked a stranger's data (ignoring the refusal) or
     * silently created a second billable for a member who is simply not the billing
     * manager (403-ing everything).
     */
    public static function resolveBillableFromCallback(Request $request): ?Billable
    {
        return self::$resolveBillableCallback !== null
            ? (self::$resolveBillableCallback)($request)
            : null;
    }

    /**
     * Reserved query parameters used by package routes that must NEVER be
     * interpreted as billable-model lookup values.
     */
    private const RESERVED_QUERY_KEYS = ['back', 'plan', 'interval', 'redirect', 'token'];

    private static function resolveBillableFromRequestParameters(Request $request): ?Billable
    {
        $modelClass = config('mollie-billing.billable_model');
        if (! is_string($modelClass) || $modelClass === '' || ! class_exists($modelClass)) {
            return null;
        }

        $model = app($modelClass);
        if (! $model instanceof \Illuminate\Database\Eloquent\Model || ! $model instanceof Billable) {
            return null;
        }

        // Route parameters first — a route-bound model came from the router's own
        // binding, so it is safe on any route and takes precedence.
        // hasParameters() guard: Route::parameters() throws when the route object was
        // never bound to a request, which happens for synthetically built requests.
        $route = $request->route();

        if ($route !== null && $route->hasParameters()) {
            foreach ($route->parameters() as $value) {
                if ($value instanceof Billable) {
                    return $value;
                }
            }
        }

        // The query-parameter scan below is confined to the package's own routes.
        // It cannot know which parameter names the host app uses, so on an app route
        // it would iterate arbitrary request input: `?x=<slug-of-a-foreign-org>` used
        // to satisfy the `billing.feature` gate in RequirePlanFeature, and an
        // innocent `?utm_campaign=spring` gated the visitor against whichever billable
        // happened to be named "spring". No reserved list can cover that, because the
        // parameters belong to the app, not to us.
        if (! self::requestTargetsPackageRoute($request)) {
            return null;
        }

        $key = $model->getRouteKeyName();
        $query = $request->query();
        if (! is_array($query)) {
            return null;
        }

        foreach ($query as $name => $value) {
            if (! is_string($name) || in_array($name, self::RESERVED_QUERY_KEYS, true)) {
                continue;
            }
            if (! is_string($value) || $value === '') {
                continue;
            }

            // A value that cannot be this key is not worth a query. With the default integer
            // key, `where('id', 'newsletter')` is a hard error on PostgreSQL (22P02, invalid
            // input syntax for type integer) — an unhandled QueryException, i.e. a 500 on
            // /billing/checkout for any URL carrying `?utm_source=`, `?fbclid=` or `?gclid=`,
            // which is how marketing traffic actually arrives at a checkout. Where it does not
            // error it is still one wasted query per unreserved parameter.
            if ($key === $model->getKeyName() && $model->getKeyType() === 'int' && ! ctype_digit($value)) {
                continue;
            }

            $found = $model->newQuery()->where($key, $value)->first();
            if ($found instanceof Billable) {
                return $found;
            }
        }

        return null;
    }

    /**
     * Whether this request is for one of the package's own routes — checkout,
     * portal, return, admin, promotion — the only contexts the query-parameter
     * fallback was built for.
     *
     * Route names are the primary signal. Synthetic requests built with
     * Request::create() carry no bound route, so the package's URI prefix is used
     * as a secondary signal for them.
     */
    private static function requestTargetsPackageRoute(Request $request): bool
    {
        $route = $request->route();

        if ($route !== null) {
            $name = $route->getName();

            if (! is_string($name) || ! str_contains($name, 'billing.')) {
                return false;
            }

            // The name alone is not proof: the package's names can carry any prefix
            // (`tenant.billing.checkout`), so it has to be a substring match — which an
            // app's own `settings.billing.history` satisfies as well, and that is exactly
            // the kind of page `billing.feature` is applied to. Every package route is
            // served by one of the package's controllers, which an app route is not.
            $controller = $route->getControllerClass();

            return is_string($controller)
                && str_starts_with(ltrim($controller, '\\'), 'GraystackIT\\MollieBilling\\');
        }

        return str_contains('/'.trim($request->path(), '/').'/', '/billing/');
    }

    /** @return iterable<int, mixed> */
    public static function notifyBillingAdmins(Billable $billable): iterable
    {
        return self::$notifyBillingAdminsCallback
            ? (self::$notifyBillingAdminsCallback)($billable)
            : [];
    }

    /** @return iterable<int, mixed> */
    public static function notifyAdmin(): iterable
    {
        return self::$notifyAdminCallback
            ? (self::$notifyAdminCallback)()
            : [];
    }

    // ── Checkout callbacks ──

    public static function createBillableUsing(Closure $callback): void
    {
        self::$createBillableCallback = $callback;
    }

    public static function beforeCheckoutUsing(Closure $callback): void
    {
        self::$beforeCheckoutCallback = $callback;
    }

    public static function afterCheckoutUsing(Closure $callback): void
    {
        self::$afterCheckoutCallback = $callback;
    }

    public static function checkoutStepsUsing(Closure $callback): void
    {
        self::$checkoutStepsCallback = $callback;
    }

    public static function urlParametersUsing(Closure $callback): void
    {
        self::$urlParametersCallback = $callback;
    }

    /** @return array<string, mixed> */
    public static function resolveUrlParameters(?Billable $billable = null): array
    {
        if (self::$urlParametersCallback === null) {
            return [];
        }

        return (self::$urlParametersCallback)($billable);
    }

    /**
     * @return array<int, array{key:string, label:string, headline:string, description:string, view:string, validate?:Closure, enter?:Closure}>
     *
     * `validate` runs when the step is left forwards; the optional `enter` runs whenever the
     * step is arrived at, in either direction, so a step whose state can go stale while the
     * user is elsewhere can re-establish it.
     */
    public static function resolveCheckoutSteps(): array
    {
        return self::$checkoutStepsCallback ? (self::$checkoutStepsCallback)() : [];
    }

    public static function createBillable(array $data): Billable
    {
        if (self::$createBillableCallback === null) {
            throw new \RuntimeException(
                'No createBillable callback registered. Call MollieBilling::createBillableUsing() in your AppServiceProvider.',
            );
        }

        return (self::$createBillableCallback)($data);
    }

    public static function runBeforeCheckout(Billable $billable): ?string
    {
        if (self::$beforeCheckoutCallback === null) {
            return null;
        }

        return (self::$beforeCheckoutCallback)($billable);
    }

    public static function runAfterCheckout(Billable $billable, bool $success): void
    {
        if (self::$afterCheckoutCallback !== null) {
            (self::$afterCheckoutCallback)($billable, $success);
        }
    }

    /**
     * Register a closure that performs the actual deletion when
     * CleanupOrphanedBillablesJob identifies an abandoned-checkout billable.
     *
     * The closure receives the Billable and is responsible for cascading
     * cleanup (e.g. removing related users, tenants, organizations). When no
     * closure is registered the package falls back to `$billable->delete()`.
     *
     * The closure MAY return a bool: `false` signals that the billable is not
     * actually orphan (e.g. an admin/employee user that legitimately exists
     * without a subscription) and should be left untouched. In that case the
     * job ALSO suppresses the surrounding side-effects — no CheckoutAbandoned
     * event, no mandate revocation, no log entry. Returning `true` or `void`
     * keeps the legacy behaviour: the closure is treated as having performed
     * the cleanup.
     */
    public static function cleanupOrphanedBillableUsing(Closure $callback): void
    {
        self::$cleanupOrphanedBillableCallback = $callback;
    }

    /**
     * Invoke the registered cleanup closure (or fall back to a direct delete).
     *
     * Returns `false` only when the registered closure explicitly returns
     * `false` — see `cleanupOrphanedBillableUsing()` for the contract. Callers
     * use this to short-circuit the surrounding orphan-cleanup side-effects.
     */
    public static function runCleanupOrphanedBillable(Billable $billable): bool
    {
        if (self::$cleanupOrphanedBillableCallback !== null) {
            $result = (self::$cleanupOrphanedBillableCallback)($billable);

            return $result !== false;
        }

        if ($billable instanceof \Illuminate\Database\Eloquent\Model) {
            $billable->delete();
        }

        return true;
    }

    /**
     * Replace one of the package's notifications with a custom class. The app's
     * class is instantiated with the same constructor arguments as the original,
     * so it should accept the same signature (typically a Billable, optionally
     * additional context like an invoice or amount).
     *
     * @param  class-string  $original   Fully qualified class name of the package notification to replace.
     * @param  class-string  $replacement  Fully qualified class name of the app's notification.
     */
    public static function useNotification(string $original, string $replacement): void
    {
        self::$notificationMap[$original] = $replacement;
    }

    /**
     * Instantiate a notification, honoring any class swap registered via
     * `useNotification()`. All jobs/services that dispatch package notifications
     * go through this resolver so apps can override the mail template, channels,
     * or routing without touching package code.
     *
     * @template T of object
     * @param  class-string<T>  $class
     * @return T
     */
    public static function resolveNotification(string $class, mixed ...$args): object
    {
        $resolved = self::$notificationMap[$class] ?? $class;

        return new $resolved(...$args);
    }

    /**
     * Reset all class-swap registrations. Used by tests to avoid leaking
     * configuration between cases; apps generally don't need to call this.
     */
    public static function flushNotificationMap(): void
    {
        self::$notificationMap = [];
    }

    /**
     * Reset every app-supplied callback. These live in statics, so in a test run
     * they outlive the application instance that registered them: a closure that
     * still queries a rolled-back billable then decides authorization and billable
     * resolution for unrelated later tests, which is why failures moved around as
     * file order changed. Call from tearDown().
     */
    public static function flushCallbacks(): void
    {
        self::$authCallback = null;
        self::$resolveBillableCallback = null;
        self::$notifyBillingAdminsCallback = null;
        self::$notifyAdminCallback = null;
        self::$ipGeolocationCallback = null;
        self::$createBillableCallback = null;
        self::$beforeCheckoutCallback = null;
        self::$afterCheckoutCallback = null;
        self::$checkoutStepsCallback = null;
        self::$urlParametersCallback = null;
        self::$cleanupOrphanedBillableCallback = null;
    }

    public static function checkoutUrl(?string $backUrl = null, ?string $plan = null, ?string $interval = null): string
    {
        $params = [];
        if ($backUrl !== null) {
            $params['back'] = $backUrl;
        }
        if ($plan !== null) {
            $params['plan'] = $plan;
        }
        if ($interval !== null) {
            $params['interval'] = $interval;
        }

        return route(BillingRoute::checkout(), $params);
    }

    // ── Service accessors ──

    public static function ipGeolocation(): IpGeolocationManager
    {
        return app(IpGeolocationManager::class);
    }

    public static function features(): FeatureAccess
    {
        return app(FeatureAccess::class);
    }

    /**
     * How much of a capacity a billable holds: what its plan includes plus what its
     * quantifiable addons grant (e.g. 3 registers + 2 × "extra register" = 5). Without a
     * billable, the one the current request resolves to; 0 when there is none.
     */
    public static function capacity(string $capacityKey, ?Billable $billable = null): int
    {
        $billable ??= request() !== null ? self::resolveBillable(request()) : null;

        // The same answer as HasBilling::getBillingCapacity(): without a plan there is no
        // subscription, and what addons once granted is gone with it.
        if ($billable === null || (string) ($billable->getBillingSubscriptionPlanCode() ?? '') === '') {
            return 0;
        }

        return \GraystackIT\MollieBilling\Support\AddonQuantities::capacity(
            app(\GraystackIT\MollieBilling\Contracts\SubscriptionCatalogInterface::class),
            $billable,
            (string) ($billable->getBillingSubscriptionPlanCode() ?? ''),
            $billable->getActiveBillingAddonCodes(),
            $capacityKey,
        );
    }

    public static function coupons(): CouponService
    {
        return app(CouponService::class);
    }

    public static function subscriptions(): UpdateSubscription
    {
        return app(UpdateSubscription::class);
    }

    public static function preview(): PreviewService
    {
        return app(PreviewService::class);
    }

    public static function refunds(): RefundInvoiceService
    {
        return app(RefundInvoiceService::class);
    }

    public static function orders(): StartOneTimeOrderCheckout
    {
        return app(StartOneTimeOrderCheckout::class);
    }

    /**
     * The fake binds Event/Notification fakes and container singletons into the
     * *current* application, so it is memoised per application instance rather than
     * for the whole process — otherwise the second test in a run received a fake
     * wired to the previous test's already-torn-down container.
     */
    public static function fake(): MollieBillingFake
    {
        $app = app();

        if (self::$fake === null || self::$fakeApp !== $app) {
            self::$fakeApp = $app;
            self::$fake = new MollieBillingFake;
        }

        return self::$fake;
    }

    public static function resetFake(): void
    {
        self::$fake = null;
        self::$fakeApp = null;
    }

    /**
     * Locale for Mollie's hosted checkout pages (`mollie-billing.mollie_locale`),
     * or null to let Mollie auto-detect from the customer's browser. Passed as the
     * `locale:` argument of CreatePaymentRequest by the checkout services.
     */
    public static function mollieLocale(): ?string
    {
        $locale = config('mollie-billing.mollie_locale');

        return is_string($locale) && $locale !== '' ? $locale : null;
    }

    /**
     * Tenant-scoped portal routes (dashboard, plan, invoices, return). Mount inside the
     * route group that carries auth + tenant resolution middleware.
     *
     * `routes()` is the documented name for this in the README; `dashboardRoutes()`
     * is the descriptive alias. They mount the same route file.
     */
    public static function routes(): void
    {
        self::dashboardRoutes();
    }

    /**
     * Tenant-scoped portal routes (dashboard, plan, invoices, return). Mount inside the
     * route group that carries auth + tenant resolution middleware.
     */
    public static function dashboardRoutes(): void
    {
        require __DIR__.'/../routes/web.php';
    }

    /**
     * Checkout route (`/billing/checkout`). Mount inside a route group that carries auth
     * middleware but NOT tenant resolution — the checkout creates the billable (tenant)
     * as part of its flow, so no tenant context exists yet.
     */
    public static function checkoutRoutes(): void
    {
        require __DIR__.'/../routes/checkout.php';
    }

    /**
     * Webhook route (`POST /billing/webhook`). Mount in `routes/api.php` or a
     * group WITHOUT the `web` middleware — Mollie calls this server-to-server
     * with no session, no CSRF token, and no tenant slug.
     */
    public static function webhookRoutes(): void
    {
        require __DIR__.'/../routes/webhook.php';
    }

    /**
     * Promotion route (`/promotion/{token}`). Mount WITHOUT tenant scoping —
     * the token identifies the promotion, no tenant context is needed.
     */
    public static function promotionRoutes(): void
    {
        require __DIR__.'/../routes/promotion.php';
    }

    /**
     * Admin-panel routes (`/billing/admin/*`). Mount inside a route group that authorizes
     * staff access — the package's `AuthorizeBillingAdmin` middleware is already applied
     * inside the group. Keep this separate from `routes()` so admins do not need a tenant
     * context to reach the panel.
     */
    public static function adminRoutes(): void
    {
        require __DIR__.'/../routes/admin.php';
    }
}
