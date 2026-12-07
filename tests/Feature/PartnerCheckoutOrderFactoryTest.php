<?php

namespace Tests\Feature;

use App\Models\AffiliateAccount;
use App\Services\AffiliateAttributionService;
use App\Services\ImobSysSearchClient;
use App\Services\PartnerCheckoutOrderFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class PartnerCheckoutOrderFactoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_invalid_supplier_customer_data_is_rejected_before_quote_or_payment(): void
    {
        config(['services.cielo.direct_environment' => 'sandbox', 'services.partner_checkout_sandbox.enabled' => true]);
        $input = ['propertyId' => 'imobsys-crcn-2-663', 'from' => now()->addDays(90)->toDateString(), 'to' => now()->addDays(92)->toDateString(), 'guests' => 2, 'method' => 'pix', 'acceptedBaseCents' => 52300, 'customer' => ['fullName' => 'Pessoa Teste', 'email' => 'pessoa@example.com', 'cpf' => '12345678901', 'phone' => '64999999999']];
        $this->mock(ImobSysSearchClient::class)->shouldNotReceive('offers');
        foreach ([['fullName' => 'Pessoa Teste', 'email' => 'pessoa@example.com', 'cpf' => '12345678901', 'phone' => '64999999999'], ['fullName' => 'A', 'email' => 'pessoa@example.com', 'cpf' => '52998224725', 'phone' => '64999999999'], ['fullName' => '<Teste>', 'email' => 'pessoa@example.com', 'cpf' => '52998224725', 'phone' => '64999999999'], ['fullName' => 'Pessoa Teste', 'email' => 'inválido', 'cpf' => '52998224725', 'phone' => '64999999999']] as $customer) {
            try {
                app(PartnerCheckoutOrderFactory::class)->create([...$input, 'customer' => $customer], '11111111-1111-4111-8111-111111111111');
                $this->fail('Dados rejeitados pelo fornecedor não devem criar pedido.');
            } catch (RuntimeException) {
                $this->assertDatabaseCount('partner_checkout_orders', 0);
            }
        }
    }

    public function test_order_uses_supplier_quote_and_encrypts_customer(): void
    {
        config(['services.cielo.direct_environment' => 'sandbox', 'services.partner_checkout_sandbox.enabled' => true]);
        $input = ['propertyId' => 'imobsys-crcn-2-663', 'from' => now()->addDays(90)->toDateString(), 'to' => now()->addDays(92)->toDateString(), 'guests' => 2, 'method' => 'pix', 'acceptedBaseCents' => 52300, 'customer' => ['fullName' => 'Pessoa Teste', 'email' => 'Pessoa@Example.com', 'cpf' => '52998224725', 'phone' => '64999999999']];
        $this->mock(ImobSysSearchClient::class)->shouldReceive('offers')->twice()->andReturn([['totalCents' => 52300]]);
        $factory = app(PartnerCheckoutOrderFactory::class);
        $key = '11111111-1111-4111-8111-111111111111';
        $order = $factory->create($input, $key);
        $this->assertSame($order->id, $factory->create($input, $key)->id);
        $this->assertSame(52300, (int) $order->payment_cents);
        $this->assertSame('Pessoa Teste', $order->fresh()->encrypted_customer['fullName']);
        $this->assertSame('pessoa@example.com', $order->fresh()->encrypted_customer['email']);
        $this->assertStringNotContainsString('pessoa@example.com', DB::table('partner_checkout_orders')->where('id', $order->id)->value('encrypted_customer'));
        $this->assertStringNotContainsString('52998224725', DB::table('partner_checkout_orders')->where('id', $order->id)->value('encrypted_customer'));
        try {
            $factory->create([...$input, 'acceptedBaseCents' => 52000], '22222222-2222-4222-8222-222222222222');
            $this->fail('A changed quote must be refused.');
        } catch (RuntimeException) {
            $this->assertDatabaseCount('partner_checkout_orders', 1);
        }
    }

    public function test_partner_checkout_accepts_a_single_guest_when_the_supplier_quote_matches(): void
    {
        config(['services.cielo.direct_environment' => 'sandbox', 'services.partner_checkout_sandbox.enabled' => true]);
        $input = ['propertyId' => 'imobsys-crcn-2-663', 'from' => now()->addDays(90)->toDateString(), 'to' => now()->addDays(92)->toDateString(), 'guests' => 1, 'method' => 'pix', 'acceptedBaseCents' => 52300, 'customer' => ['fullName' => 'Pessoa Teste', 'email' => 'pessoa@example.com', 'cpf' => '52998224725', 'phone' => '64999999999']];
        $this->mock(ImobSysSearchClient::class)->shouldReceive('offers')->once()->with($input['from'], $input['to'], 1, '', $input['propertyId'])->andReturn([['totalCents' => 52300]]);

        $order = app(PartnerCheckoutOrderFactory::class)->create($input, '33333333-3333-4333-8333-333333333333');

        $this->assertSame(1, (int) $order->guests);
    }

    public function test_sandbox_partner_order_does_not_create_an_affiliate_conversion(): void
    {
        config(['services.cielo.direct_environment' => 'sandbox', 'services.partner_checkout_sandbox.enabled' => true]);
        $affiliateId = (string) Str::uuid();
        AffiliateAccount::query()->create([
            'user_id' => $affiliateId,
            'full_name' => 'Afiliado Teste',
            'nickname' => 'afiliado-teste',
            'status' => 'approved',
            'commission_basis_points' => 350,
        ]);
        $listingId = 'imobsys-crcn-2-663';
        $token = Str::random(24);
        DB::table('affiliate_short_links')->insert([
            'id' => (string) Str::uuid(),
            'affiliate_user_id' => $affiliateId,
            'token' => $token,
            'listing_id' => $listingId,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $click = app(AffiliateAttributionService::class)->recordClick(request(), $token);
        $input = ['propertyId' => $listingId, 'from' => now()->addDays(90)->toDateString(), 'to' => now()->addDays(92)->toDateString(), 'guests' => 2, 'method' => 'pix', 'acceptedBaseCents' => 52300, 'customer' => ['fullName' => 'Pessoa Teste', 'email' => 'pessoa@example.com', 'cpf' => '52998224725', 'phone' => '64999999999']];
        $this->mock(ImobSysSearchClient::class)->shouldReceive('offers')->once()->andReturn([['totalCents' => 52300]]);

        app(PartnerCheckoutOrderFactory::class)->create($input, '55555555-5555-4555-8555-555555555555', $click['attributionId']);

        $this->assertDatabaseCount('partner_checkout_orders', 1);
        $this->assertDatabaseCount('affiliate_conversions', 0);
    }

    public function test_same_submission_key_cannot_be_used_for_another_customer(): void
    {
        config(['services.cielo.direct_environment' => 'sandbox', 'services.partner_checkout_sandbox.enabled' => true]);
        $input = ['propertyId' => 'imobsys-crcn-2-663', 'from' => now()->addDays(90)->toDateString(), 'to' => now()->addDays(92)->toDateString(), 'guests' => 2, 'method' => 'pix', 'acceptedBaseCents' => 52300, 'customer' => ['fullName' => 'Pessoa Teste', 'email' => 'pessoa@example.com', 'cpf' => '52998224725', 'phone' => '64999999999']];
        $this->mock(ImobSysSearchClient::class)->shouldReceive('offers')->once()->andReturn([['totalCents' => 52300]]);
        $factory = app(PartnerCheckoutOrderFactory::class);
        $key = '11111111-1111-4111-8111-111111111111';
        $factory->create($input, $key);
        $input['customer']['phone'] = '64999999998';
        try {
            $factory->create($input, $key);
            $this->fail('A submission key must not be reused with changed data.');
        } catch (RuntimeException) {
            $this->assertDatabaseCount('partner_checkout_orders', 1);
        }
    }
}
