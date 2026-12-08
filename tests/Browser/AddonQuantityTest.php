<?php

declare(strict_types=1);

namespace GraystackIT\MollieBilling\Tests\Browser;

use GraystackIT\MollieBilling\Testing\TestBillable;
use Laravel\Dusk\Browser;
use Workbench\App\Support\WorkbenchSetting;

/**
 * Quantifiable addons in Chrome: the point-of-sale plan of the workbench includes three
 * registers and 100 booking lines; "extra register" and "50 booking lines" are booked any
 * number of times on top — in the checkout, on the addons page and by the operator.
 */
class AddonQuantityTest extends BrowserTestCase
{
    private function serverConfig(string $key, mixed $value): void
    {
        WorkbenchSetting::set('config.'.$key, json_encode($value));
        config([$key => $value]);
    }

    /** Phase 2 of a prorata charge: Mollie's webhook, delivered like Mollie would. */
    private function latestPaymentId(): ?string
    {
        $id = \Illuminate\Support\Facades\DB::table('fake_mollie_payments')->orderByDesc('created_at')->orderByDesc('id')->value('id');

        return $id !== null ? (string) $id : null;
    }

    private function settleLatestRecurringCharge(Browser $browser, ?string $before = null): void
    {
        // A click returns once it is dispatched: wait for a payment newer than the one
        // before the action, or the previous charge's webhook is delivered once more.
        $browser->waitUsing(15, 200, fn (): bool => $this->latestFakePayment()['sequence_type'] === 'recurring'
            && $this->latestFakePayment()['id'] !== $before,
            'Waited for the prorata charge to appear at Mollie.');

        $this->deliverWebhook($this->latestFakePayment()['id']);
    }

    private function posSubscriber(): TestBillable
    {
        $billable = $this->makeActiveSubscriber('pos', 'monthly');
        $billable->forceFill(['active_addon_codes' => ['extra-register']])->save();

        return $billable->refresh();
    }

    public function test_the_addons_screen_shows_the_capacities_and_books_more_registers_with_the_stepper(): void
    {
        $billable = $this->posSubscriber();

        $this->browse(function (Browser $browser) use ($billable): void {
            $this->actAs($browser, $billable, '/billing/addons');
            $browser->waitFor('@capacities', 10)->pause(500);
            $browser->assertSeeIn('@capacity-registers', '4');
            $this->shot($browser, 'Addons mit Kapazitäten (3 inklusive + 1 Kasse)');

            // Change the quantity of the booked register addon: 1 → 3.
            $browser->script("window.Flux.modal('quantity-addon-extra-register').show()");
            $browser->waitFor('@quantity-increase-extra-register', 10)->pause(300);
            $this->clickWire($browser, '@quantity-increase-extra-register');
            $browser->pause(600);
            $this->clickWire($browser, '@quantity-increase-extra-register');
            $browser->waitForTextIn('@quantity-total-extra-register', '3 ×', 10)->pause(400);
            $this->shot($browser, 'Menge ändern: 3 Kassen, anteilig fällig');

            $before = $this->latestPaymentId();
            $this->clickWire($browser, '@apply-quantity-extra-register');
            $this->settleLatestRecurringCharge($browser, $before);

            $browser->visit('/billing/addons')->waitFor('@capacities', 10)->pause(500);
            $browser->assertSeeIn('@capacity-registers', '6');
            $this->shot($browser, 'Nach der Änderung: 6 Kassen');

            // Book booking lines at 3 packs straight away.
            $browser->script("window.Flux.modal('enable-addon-booking-lines-pack').show()");
            $browser->waitFor('@quantity-increase-booking-lines-pack', 10)->pause(300);
            $this->clickWire($browser, '@quantity-increase-booking-lines-pack');
            $browser->pause(600);
            $this->clickWire($browser, '@quantity-increase-booking-lines-pack');
            $browser->waitForTextIn('@quantity-total-booking-lines-pack', '3 ×', 10)->pause(400);
            $this->shot($browser, 'Buchungszeilen-Paket in Menge 3 buchen');

            $before = $this->latestPaymentId();
            $this->clickWire($browser, '[wire\\:click="enableAddon(\'booking-lines-pack\')"]');
            $this->settleLatestRecurringCharge($browser, $before);

            $browser->visit('/billing/addons')->waitFor('@capacities', 10)->pause(500);
            $browser->assertSeeIn('@capacity-booking_lines', '250');
            $this->shot($browser, 'Kassen und Buchungszeilen erweitert');
        });

        $billable = TestBillable::sole();
        expect($billable->getBillingAddonQuantity('extra-register'))->toBe(3)
            ->and($billable->getBillingAddonQuantity('booking-lines-pack'))->toBe(3)
            ->and($billable->getBillingCapacity('registers'))->toBe(6)
            ->and($billable->getBillingCapacity('booking_lines'))->toBe(250);
    }

    public function test_the_checkout_books_extra_registers_in_a_quantity(): void
    {
        $this->serverConfig('mollie-billing-plans.plans.pos.hidden', false);

        $this->browse(function (Browser $browser): void {
            $browser->visit('/');
            $browser->driver->manage()->deleteAllCookies();
            $browser->visit('/billing/checkout');

            $browser->waitFor('input[name="company_name"]', 10);
            $browser->type('company_name', 'Café Kassa GmbH')
                ->type('billing_street', 'Musterweg 12')
                ->type('billing_postal_code', '10115')
                ->type('billing_city', 'Berlin')
                ->select('billing_country', 'DE')
                ->pause(600);
            $this->clickWire($browser, '[wire\\:click="next"]');

            $browser->waitForText('Kassensystem', 10)->pause(400);
            $browser->click('[wire\\:click*="\'pos\'"]')->pause(600);
            $this->clickWire($browser, '[wire\\:click="next"]');

            // Extras: two more registers on top of the three included.
            $browser->waitFor('@checkout-quantity-extra-register', 10)->pause(400);
            $this->shot($browser, 'Checkout: Extras mit Mengenwahl');
            $this->clickWire($browser, '@checkout-quantity-increase-extra-register');
            $browser->pause(600);
            $this->clickWire($browser, '@checkout-quantity-increase-extra-register');
            $browser->waitForTextIn('@checkout-quantity-value-extra-register', '3', 10)->pause(400);
            $this->shot($browser, 'Checkout: 3 zusätzliche Kassen gewählt');
            $this->clickWire($browser, '[wire\\:click="next"]');

            $browser->waitFor('[wire\\:click="submit"]', 10)->pause(400);
            $this->shot($browser, 'Checkout: Zusammenfassung mit Menge');
            $this->clickWire($browser, '[wire\\:click="submit"]');

            $browser->waitUsing(15, 200, fn (): bool => str_contains((string) $browser->driver->getCurrentURL(), '/fake-mollie/checkout/'));
            $browser->click('@fake-mollie-pay');
            $browser->waitForText(__('billing::portal.return.title'), 15);

            $browser->visit('/billing/addons')->waitFor('@capacities', 10)->pause(500);
            $this->shot($browser, 'Nach dem Checkout: 6 Kassen');
        });

        $billable = TestBillable::sole();
        expect($billable->getBillingSubscriptionPlanCode())->toBe('pos')
            ->and($billable->getActiveBillingAddonCodes())->toBe(['extra-register'])
            ->and($billable->getBillingAddonQuantity('extra-register'))->toBe(3)
            ->and($billable->getBillingCapacity('registers'))->toBe(6);
    }

    public function test_the_operator_sets_the_quantity_of_an_addon_in_the_subscription_tab(): void
    {
        $billable = $this->posSubscriber();

        $this->browse(function (Browser $browser) use ($billable): void {
            $this->loginAdmin($browser);
            $browser->visit('/billing/admin/billables/'.$billable->getKey())
                ->waitFor('@admin-addon-quantity-extra-register', 15)->pause(600);
            $browser->scrollIntoView('@admin-addon-quantity-extra-register')->pause(300);
            $this->shot($browser, 'Admin: Abo-Tab mit Kapazitäten und Mengen');

            $browser->type('addonQuantities.extra-register', '5')->pause(300);
            $before = $this->latestPaymentId();
            $this->clickWire($browser, '@admin-addon-quantity-extra-register button[type="submit"]');
            $browser->waitForDialog(10)->acceptDialog();
            $this->settleLatestRecurringCharge($browser, $before);

            $browser->visit('/billing/admin/billables/'.$billable->getKey())
                ->waitFor('@admin-addon-quantity-extra-register', 15)->pause(600);
            $browser->scrollIntoView('@admin-addon-quantity-extra-register')->pause(300);
            $this->shot($browser, 'Admin: 5 Kassen gebucht');
        });

        expect(TestBillable::sole()->getBillingAddonQuantity('extra-register'))->toBe(5)
            ->and(TestBillable::sole()->getBillingCapacity('registers'))->toBe(8);
    }
}
