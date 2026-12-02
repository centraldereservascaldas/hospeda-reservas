<?php

namespace Tests\Feature;

use App\Services\Payments\CieloDirectConfiguration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PartnerCheckoutProductionIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_partner_checkout_can_be_enabled_without_enabling_stays_direct_payments(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        config([
            'services.cielo.direct_environment' => 'production',
            'services.cielo.production.enabled' => true,
            'services.cielo.production.pix_enabled' => false,
            'services.cielo.production.sop_enabled' => false,
            'services.cielo.production.merchant_id' => 'merchant-id',
            'services.cielo.production.merchant_key' => 'merchant-key',
            'services.cielo.production.sop_client_id' => 'sop-client-id',
            'services.cielo.production.sop_client_secret' => 'sop-client-secret',
            'services.partner_api.reservations_enabled' => true,
            'services.partner_api.reservation_key' => 'reservation-secret',
            'services.partner_checkout_customer.enabled' => true,
            'services.partner_checkout_customer.pix_enabled' => true,
            'services.partner_checkout_customer.card_enabled' => true,
            'services.partner_checkout_sandbox.enabled' => false,
            'direct-booking.enabled' => false,
            'direct-booking.payments_enabled' => false,
            'direct-booking.confirmation_enabled' => false,
            'direct-booking.live_payments_enabled' => false,
        ]);

        $this->getJson('/api/partner-checkout/availability')
            ->assertOk()
            ->assertJsonPath('enabled', true)
            ->assertJsonPath('environment', 'production')
            ->assertJsonPath('methods', ['pix', 'card']);

        $cielo = app(CieloDirectConfiguration::class);
        $this->assertFalse($cielo->canCharge());
        $this->assertTrue($cielo->canChargePartnerCheckout('pix'));
        $this->assertTrue($cielo->canChargePartnerCheckout('card'));
    }
}
