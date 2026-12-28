<?php

declare(strict_types=1);

namespace GraystackIT\MollieBilling\Tests\Browser;

use GraystackIT\MollieBilling\Services\Billing\PreviewService;
use GraystackIT\MollieBilling\Support\BillingMoney;
use GraystackIT\MollieBilling\Tests\Browser\Matrix\CheckoutMatrixWorld;
use Laravel\Dusk\Browser;

/**
 * An overage price stated per quantity (10 ct per 1,000 SMS), and overage below
 * `minimum_overage_charge_net`, on the screens a customer reads them on.
 */
class OveragePriceAndMinimumTest extends BrowserTestCase
{
    use CheckoutMatrixWorld;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cmConfig('mollie-billing-plans.plans.pro.intervals.monthly.usage_overage_prices', [
            'Tokens' => 10, 'SMS' => ['price' => 10, 'per' => 1_000],
        ]);
    }

    public function test_the_plan_cards_name_the_quantity_a_price_is_for(): void
    {
        $billable = $this->cmCustomer('DE');

        $this->browse(function (Browser $browser) use ($billable): void {
            $this->actAs($browser, $billable, '/billing/checkout');
            $browser->waitForText('Business', 15)->pause(400);
            $this->shot($browser, 'Checkout: overage price per 1,000');
            $browser->assertSee('/'.BillingMoney::count(1_000).' SMS')
                ->assertSee('/Token')
                ->assertDontSee('/Tokens');
        });
    }

    public function test_an_excess_below_the_minimum_is_shown_as_not_due_now(): void
    {
        $billable = $this->makeActiveSubscriber('pro', 'monthly');
        $billable->getWallet('SMS')->forceWithdraw(30_000, ['type' => 'SMS', 'reason' => 'usage']);

        $this->previewStarter($billable, 'Downgrade preview: excess charged', function (Browser $browser): void {
            $this->assertSame(0, count($browser->elements('[dusk="overage-below-minimum"]')));
            $this->assertStringContainsString(' / '.BillingMoney::count(1_000), $browser->text('[dusk="prorata-overage-SMS-units"]'));
        }, $charged);

        $this->cmConfig('mollie-billing.minimum_overage_charge_net', 500);

        $this->previewStarter($billable, 'Downgrade preview: excess below the minimum', function (Browser $browser): void {
            $this->assertSame(
                __('billing::portal.preview_usage_overage_below_minimum'),
                trim($browser->text('[dusk="overage-below-minimum"]')),
            );
        }, $spared);

        $gross = (int) app(PreviewService::class)->previewPlanChange($billable->fresh(), 'starter', 'monthly')['usageOverageChargeGross'];
        $this->assertGreaterThan(0, $gross);
        $this->assertSame($gross, $charged - $spared, 'the total due now leaves exactly the overage out');
    }

    /** SMS without a quota on either plan: only units to settle, and due with a change to a plan without overage. */
    public function test_pay_per_use_units_are_shown_without_a_quota_and_due_where_the_new_plan_has_no_overage(): void
    {
        foreach (['pro', 'starter'] as $plan) {
            $this->cmConfig("mollie-billing-plans.plans.{$plan}.intervals.monthly.included_usages.SMS", 0);
        }
        $this->cmConfig('mollie-billing-plans.plans.starter.intervals.monthly.usage_overage_prices.SMS', false);

        $billable = $this->makeActiveSubscriber('pro', 'monthly');
        $wallet = $billable->getWallet('SMS') ?? $billable->createWallet(['name' => 'SMS', 'slug' => 'SMS']);
        $wallet->forceWithdraw((int) $wallet->balanceInt + 30_000, ['type' => 'SMS', 'reason' => 'usage']); // 3.00

        $charged = __('billing::portal.preview_usage_overage_charge', ['count' => number_format(30_000)]);

        $this->previewStarter($billable, 'Pay-per-use units charged', function (Browser $browser) use ($charged): void {
            $this->assertSame(0, count($browser->elements('[dusk="overage-due-with-change"]')));
            $row = $browser->text('[dusk="usage-change-SMS"]');
            $this->assertStringContainsString($charged, $row);
            $this->assertStringNotContainsString(__('billing::portal.preview_no_change'), $row);
        }, $with);

        $this->cmConfig('mollie-billing.minimum_overage_charge_net', 500);

        $this->previewStarter($billable, 'Pay-per-use units due below the minimum', function (Browser $browser) use ($charged): void {
            $this->assertStringContainsString($charged, $browser->text('[dusk="usage-change-SMS"]'));
            $this->assertSame(__('billing::portal.preview_usage_overage_due_with_change'), trim($browser->text('[dusk="overage-due-with-change"]')));
            $this->assertSame(0, count($browser->elements('[dusk="overage-below-minimum"]')));
        }, $below);

        $this->assertSame($with, $below, 'the minimum does not change what is due');
        $this->assertSame(
            357, // 3.00 + 19 %
            (int) app(PreviewService::class)->previewPlanChange($billable->fresh(), 'starter', 'monthly')['usageOverageChargeGross'],
        );
    }

    public function test_the_dashboard_and_the_usage_page_name_the_minimum(): void
    {
        $this->cmConfig('mollie-billing.minimum_overage_charge_net', 500);
        $billable = $this->makeActiveSubscriber('pro', 'monthly');
        $wallet = $billable->getWallet('SMS');
        $wallet->forceWithdraw((int) $wallet->balanceInt + 30_000, ['type' => 'SMS', 'reason' => 'usage']); // 3.00

        $this->browse(function (Browser $browser) use ($billable): void {
            foreach (['/billing', '/billing/usage'] as $path) {
                $this->actAs($browser, $billable, $path);
                $this->waitForPresence($browser, '[dusk="overage-minimum"]', 15);
                $browser->scrollIntoView('[dusk="overage-minimum"]')->pause(400);
                $this->shot($browser, 'Minimum named on '.trim($path, '/'));

                $text = $browser->text('[dusk="overage-minimum"]');
                $this->assertStringContainsString(__('billing::portal.overage_minimum_notice', ['minimum' => BillingMoney::format(500)]), $text);
                $this->assertStringContainsString(__('billing::portal.overage_minimum_open', ['amount' => BillingMoney::format(300)]), $text);
            }
        });
    }

    /** Opens the preview for Starter; `$total` receives the "due now" total in cents. */
    private function previewStarter(object $billable, string $shot, callable $check, ?int &$total): void
    {
        $this->browse(function (Browser $browser) use ($billable, $shot, $check, &$total): void {
            $this->actAs($browser, $billable, '/billing/plan');
            $browser->waitFor('[wire\\:click="previewFor(\'starter\')"]', 15)->pause(400);
            $this->clickWire($browser, '[wire\\:click="previewFor(\'starter\')"]');
            $this->waitForPresence($browser, '[dusk="prorata-overage-SMS"]', 15);
            $browser->scrollIntoView('[dusk="prorata-overage-SMS"]')->pause(400);
            $this->shot($browser, $shot);
            $check($browser);
            $total = (int) preg_replace('/\D/', '', $browser->text('[dusk="prorata-total"]'));
        });
    }
}
