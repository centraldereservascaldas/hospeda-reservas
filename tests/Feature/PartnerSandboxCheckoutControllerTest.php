<?php

namespace Tests\Feature;

use App\Jobs\CompletePartnerCheckout;
use App\Models\AffiliateAccount;
use App\Models\PartnerCheckoutOrder;
use App\Services\ImobSysSearchClient;
use App\Services\PartnerCheckoutAvailability;
use App\Services\PartnerCheckoutOrderFactory;
use App\Services\PartnerPreReservationService;
use App\Services\Payments\CieloSilentOrderPostClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class PartnerSandboxCheckoutControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_checkout_is_unavailable_when_flag_is_disabled(): void
    {
        config(['services.partner_checkout_sandbox.enabled' => false]);
        $this->postJson('/api/partner-sandbox/checkout', [])->assertNotFound();
        $this->postJson('/api/partner-sandbox/checkout/'.str_repeat('A', 40).'/payment', [])->assertNotFound();
        $this->getJson('/api/partner-sandbox/checkout/'.str_repeat('A', 40))->assertNotFound();
    }

    public function test_checkout_requires_a_valid_customer_email_before_quoting(): void
    {
        config(['services.partner_checkout_sandbox.enabled' => true, 'services.cielo.direct_environment' => 'sandbox']);
        $input = ['propertyId' => 'imobsys-crcn-2-663', 'from' => now()->addDays(90)->toDateString(), 'to' => now()->addDays(92)->toDateString(), 'guests' => 2, 'method' => 'pix', 'acceptedBaseCents' => 52300, 'customer' => ['fullName' => 'Pessoa Teste', 'cpf' => '52998224725', 'phone' => '64999999999']];

        $this->mock(PartnerCheckoutOrderFactory::class)->shouldNotReceive('create');
        $this->postJson('/api/partner-sandbox/checkout', $input)->assertUnprocessable()->assertJsonValidationErrors('customer.email');
        $input['customer']['email'] = 'email inválido';
        $this->postJson('/api/partner-sandbox/checkout', $input)->assertUnprocessable()->assertJsonValidationErrors('customer.email');
    }

    public function test_checkout_accepts_one_guest_for_partner_properties(): void
    {
        config(['services.partner_checkout_sandbox.enabled' => true, 'services.cielo.direct_environment' => 'sandbox']);
        $input = ['propertyId' => 'imobsys-crcn-2-663', 'from' => now()->addDays(90)->toDateString(), 'to' => now()->addDays(92)->toDateString(), 'guests' => 1, 'method' => 'pix', 'acceptedBaseCents' => 52300, 'customer' => ['fullName' => 'Pessoa Teste', 'email' => 'pessoa@example.com', 'cpf' => '52998224725', 'phone' => '64999999999']];
        $this->mock(PartnerCheckoutOrderFactory::class)->shouldReceive('create')->once()->andReturn(PartnerCheckoutOrder::make(['public_reference' => str_repeat('A', 40), 'base_cents' => 52300, 'payment_cents' => 52300, 'status' => 'quoted']));

        $this->postJson('/api/partner-sandbox/checkout', $input, ['Idempotency-Key' => '33333333-3333-4333-8333-333333333333'])->assertCreated()->assertJsonPath('baseCents', 52300);
    }

    public function test_partner_checkout_attributes_a_real_cookie_and_retries_idempotently(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        config([
            'services.cielo.direct_environment' => 'production',
            'services.cielo.production.enabled' => true,
            'services.cielo.production.merchant_id' => 'merchant',
            'services.cielo.production.merchant_key' => 'secret',
            'services.partner_checkout_customer.enabled' => true,
            'services.partner_checkout_customer.pix_enabled' => true,
            'services.partner_api.reservations_enabled' => true,
            'services.partner_api.reservation_key' => 'reservation-key',
            'direct-booking.live_payments_enabled' => false,
        ]);
        $affiliateId = (string) Str::uuid();
        AffiliateAccount::query()->create([
            'user_id' => $affiliateId,
            'full_name' => 'Afiliado Teste',
            'nickname' => 'afiliado-teste',
            'status' => 'approved',
            'commission_basis_points' => 900,
        ]);
        $token = Str::random(24);
        DB::table('affiliate_short_links')->insert([
            'id' => (string) Str::uuid(),
            'affiliate_user_id' => $affiliateId,
            'token' => $token,
            'listing_id' => 'imobsys-crcn-2-663',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $clickResponse = $this->get('/a/'.$token)->assertRedirect();
        $clickCookie = $clickResponse->headers->getCookies()[0];
        $attributionId = $clickCookie->getValue();
        $this->assertSame('affiliate_attribution', $clickCookie->getName());
        $this->assertDatabaseHas('affiliate_attributions', ['affiliate_user_id' => $affiliateId]);
        $this->assertTrue(app(PartnerCheckoutAvailability::class)->customerEnabled());

        $from = now()->addDays(90)->toDateString();
        $to = now()->addDays(92)->toDateString();
        $input = ['propertyId' => 'imobsys-crcn-2-663', 'from' => $from, 'to' => $to, 'guests' => 2, 'method' => 'pix', 'acceptedBaseCents' => 52300, 'customer' => ['fullName' => 'Pessoa Teste', 'email' => 'pessoa@example.com', 'cpf' => '52998224725', 'phone' => '64999999999']];
        $this->mock(ImobSysSearchClient::class)->shouldReceive('offers')->once()->andReturn([['totalCents' => 52300]]);
        $this->mock(PartnerPreReservationService::class)->shouldReceive('create')->twice();
        $headers = ['Idempotency-Key' => '44444444-4444-4444-8444-444444444444'];

        $this->withUnencryptedCookie('affiliate_attribution', $attributionId)
            ->withCredentials()
            ->postJson('/api/partner-checkout', $input, $headers)
            ->assertCreated();
        $this->withUnencryptedCookie('affiliate_attribution', $attributionId)
            ->withCredentials()
            ->postJson('/api/partner-checkout', $input, $headers)
            ->assertCreated();

        $this->assertDatabaseCount('partner_checkout_orders', 1);
        $this->assertDatabaseCount('affiliate_conversions', 1);
        $this->assertDatabaseHas('affiliate_conversions', [
            'affiliate_user_id' => $affiliateId,
            'partner_checkout_order_id' => DB::table('partner_checkout_orders')->value('id'),
            'listing_id' => 'imobsys-crcn-2-663',
            'commission_basis_points' => 350,
            'commission_base_cents' => 52300,
        ]);
    }

    public function test_status_omits_customer_and_internal_payment_identifiers(): void
    {
        config(['services.partner_checkout_sandbox.enabled' => true, 'services.cielo.direct_environment' => 'sandbox']);
        $order = PartnerCheckoutOrder::create(['public_reference' => str_repeat('A', 40), 'supplier_property_id' => 'imobsys-crcn-2-663', 'check_in' => '2027-05-17', 'check_out' => '2027-05-19', 'guests' => 2, 'base_cents' => 52300, 'payment_cents' => 52300, 'currency' => 'BRL', 'status' => 'payment_pending', 'payment_id' => 'PAY1', 'payment_qr_code' => 'PIX-TESTE', 'merchant_order_id' => 'ORDER1', 'payment_method' => 'pix', 'reservation_idempotency_key' => 'partner-order-123456', 'encrypted_customer' => ['fullName' => 'Pessoa Teste', 'cpf' => '12345678901', 'phone' => '64999999999']]);
        $response = $this->getJson('/api/partner-sandbox/checkout/'.str_repeat('A', 40))->assertOk()->assertJsonPath('status', 'payment_pending')->assertJsonPath('pix', 'PIX-TESTE')->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringNotContainsString('12345678901', $response->getContent());
        $this->assertStringNotContainsString('PAY1', $response->getContent());
        $this->travel(31)->minutes();
        $this->getJson('/api/partner-sandbox/checkout/'.str_repeat('A', 40))->assertOk()->assertJsonPath('pix', null);
        $this->travelBack();
        Queue::fake();
        $this->postJson('/api/partner-sandbox/checkout/'.str_repeat('A', 40).'/reconcile')->assertAccepted();
        Queue::assertPushed(CompletePartnerCheckout::class, fn (CompletePartnerCheckout $job): bool => $job->orderId === $order->id);
        $order->update(['status' => 'payment_verified']);
        $this->getJson('/api/partner-sandbox/checkout/'.str_repeat('A', 40))->assertOk()->assertJsonPath('pix', null);
    }

    public function test_card_token_is_only_issued_for_an_active_card_order_in_sandbox(): void
    {
        config(['services.partner_checkout_sandbox.enabled' => true, 'services.cielo.direct_environment' => 'sandbox']);
        $order = PartnerCheckoutOrder::create(['public_reference' => str_repeat('B', 40), 'supplier_property_id' => 'imobsys-crcn-2-663', 'check_in' => '2027-05-17', 'check_out' => '2027-05-19', 'guests' => 2, 'base_cents' => 52300, 'payment_cents' => 55636, 'currency' => 'BRL', 'status' => 'quoted', 'merchant_order_id' => 'ORDER2', 'payment_method' => 'card', 'installments' => 1, 'reservation_idempotency_key' => 'partner-order-123457', 'encrypted_customer' => ['fullName' => 'Teste']]);
        $this->mock(CieloSilentOrderPostClient::class)->shouldReceive('createBrowserAccessToken')->once()->andReturn('sandbox-browser-token');
        $url = '/api/partner-sandbox/checkout/'.str_repeat('B', 40).'/card-token';
        $this->postJson($url)->assertOk()->assertJsonPath('environment', 'sandbox')->assertJsonPath('accessToken', 'sandbox-browser-token')->assertHeader('Cache-Control', 'no-store, private');
        $order->update(['status' => 'payment_pending']);
        $this->postJson($url)->assertStatus(409);
        $order->update(['status' => 'quoted', 'payment_method' => 'pix']);
        $this->postJson($url)->assertStatus(409);
        config(['services.partner_checkout_sandbox.enabled' => false]);
        $this->postJson($url)->assertNotFound();
    }

    public function test_late_payment_id_can_be_reconciled_without_repeating_supplier_requests(): void
    {
        config(['services.partner_checkout_sandbox.enabled' => true, 'services.cielo.direct_environment' => 'sandbox']);
        Queue::fake();
        $order = PartnerCheckoutOrder::create(['public_reference' => str_repeat('C', 40), 'supplier_property_id' => 'imobsys-crcn-2-663', 'check_in' => '2027-05-17', 'check_out' => '2027-05-19', 'guests' => 2, 'base_cents' => 52300, 'payment_cents' => 52300, 'currency' => 'BRL', 'status' => 'attention_required', 'attention_reason' => 'payment_outcome_unknown', 'payment_id' => 'PAYLATE', 'merchant_order_id' => 'ORDERL', 'payment_method' => 'pix', 'reservation_idempotency_key' => 'partner-order-late', 'encrypted_customer' => ['fullName' => 'Teste']]);
        $url = '/api/partner-sandbox/checkout/'.str_repeat('C', 40).'/reconcile';
        $this->postJson($url)->assertAccepted();
        Queue::assertPushed(CompletePartnerCheckout::class, fn (CompletePartnerCheckout $job): bool => $job->orderId === $order->id);
        Queue::fake();
        $order->update(['attention_reason' => 'supplier_outcome_unknown']);
        $this->postJson($url)->assertAccepted();
        Queue::assertNothingPushed();
    }
}
