<?php

declare(strict_types=1);

namespace GraystackIT\MollieBilling\Http\Middleware;

use Closure;
use GraystackIT\MollieBilling\Facades\MollieBilling;
use GraystackIT\MollieBilling\Support\BillingRoute;
use Illuminate\Http\Request;

class RequirePlanFeature
{
    public function handle(Request $request, Closure $next, string ...$features)
    {
        $billable = MollieBilling::resolveBillable($request);

        if ($billable !== null && MollieBilling::features()->hasAny($billable, $features)) {
            return $next($request);
        }

        // Included, but not in this country: sending them to an upgrade would be wrong.
        $reason = $billable !== null && MollieBilling::features()->lockedByCountry($billable, $features)
            ? __('billing::portal.feature_not_in_country')
            : __('billing::portal.upgrade_required');

        if ($request->expectsJson()) {
            return response()->json(['message' => $reason], 403);
        }

        $urlParams = MollieBilling::resolveUrlParameters($billable);

        // One key, and a sentence rather than a slug: `billing.status` was read by nothing,
        // so the customer was bounced to the dashboard without being told why.
        return redirect()->route(BillingRoute::name('index'), $urlParams)
            ->with('billing_status', $reason);
    }
}
