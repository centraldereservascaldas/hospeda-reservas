<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AffiliatePartnerCommissionPanelTest extends TestCase
{
    use RefreshDatabase;

    public function test_partner_sales_are_listed_with_charged_amount_estimates_and_no_stays_payout_actions(): void
    {
        $affiliateId = (string) Str::uuid();
        DB::table('affiliate_accounts')->insert([
            'user_id' => $affiliateId, 'full_name' => 'Afiliado', 'status' => 'approved',
            'commission_basis_points' => 350, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $paidConversionId = $this->createPartnerConversion($affiliateId, 'payment_verified', '105015');
        $pendingConversionId = $this->createPartnerConversion($affiliateId, 'payment_pending', '105015');
        $this->createPartnerConversion($affiliateId, 'payment_rejected', '105015');
        $this->createPartnerConversion($affiliateId, 'payment_cancelled', '105015');
        $sellerPaidConversionId = $this->createPartnerConversion($affiliateId, 'supplier_payment_recorded', '105015');
        $this->createPartnerConversion($affiliateId, 'attention_required', '105015', 'payment_refund_review');

        $affiliate = User::factory()->create(['name' => 'Afiliado Exemplo']);
        $affiliate->forceFill(['identity_uuid' => $affiliateId])->save();
        $dashboardResponse = $this->actingAs($affiliate)->getJson('/api/affiliate/dashboard')->assertOk()
            ->assertJsonCount(6, 'conversions');
        $dashboardRows = collect($dashboardResponse->json('conversions'))->keyBy('partner_payment_status');
        $this->assertSame('imobsys', $dashboardRows['payment_verified']['supplier']);
        $this->assertSame(100000, $dashboardRows['payment_verified']['base_amount_cents']);
        $this->assertSame(105015, $dashboardRows['payment_verified']['charged_amount_cents']);
        $this->assertSame(3676, $dashboardRows['payment_verified']['estimated_commission_cents']);
        $this->assertSame(null, $dashboardRows['payment_verified']['approved_amount_cents']);
        $this->assertTrue($dashboardRows->firstWhere('partner_payment_status', 'supplier_payment_recorded')['partner_payment_verified']);
        $this->assertFalse($dashboardRows['payment_pending']['partner_payment_verified']);
        $refundReview = $dashboardRows->firstWhere('partner_payment_status', 'attention_required');
        $this->assertSame('review', $refundReview['commission_status']);
        $this->assertSame(null, $refundReview['estimated_commission_cents']);
        $this->getJson('/api/affiliate/dashboard?commissionStatus=pending')->assertOk()->assertJsonCount(3, 'conversions');
        $this->getJson('/api/affiliate/dashboard?commissionStatus=review')->assertOk()->assertJsonCount(1, 'conversions');
        $this->getJson('/api/affiliate/dashboard?commissionStatus=cancelled')->assertOk()->assertJsonCount(1, 'conversions');

        config(['services.hospeda.owner_admin_emails' => ['admin@example.test']]);
        auth()->logout();
        $admin = User::factory()->create(['email' => 'admin@example.test', 'name' => 'Admin Exemplo']);
        $admin->forceFill(['identity_uuid' => (string) Str::uuid()])->save();
        $this->actingAs($admin);
        $response = $this->getJson('/api/owner/admin/affiliate-commissions')->assertOk()
            ->assertJsonCount(6, 'commissions')
            ->assertJsonMissingPath('commissions.0.partner_checkout_order_id')
            ->assertJsonMissingPath('commissions.0.partner_payment_cents')
            ->assertJsonMissingPath('commissions.0.commission_base_cents');
        $adminRows = collect($response->json('commissions'))->keyBy('partner_status');
        $this->assertSame(3676, $adminRows['payment_verified']['calculated_amount_cents']);
        $this->assertSame('imobsys', $adminRows['payment_verified']['supplier']);
        $this->assertSame(100000, $adminRows['payment_verified']['base_amount_cents']);
        $this->assertSame(105015, $adminRows['payment_verified']['charged_amount_cents']);
        $this->assertSame(null, $adminRows['payment_rejected']['calculated_amount_cents']);
        $this->assertSame(null, $adminRows['payment_cancelled']['calculated_amount_cents']);
        $this->assertSame('review', $adminRows['attention_required']['commission_display_status']);
        $this->assertSame(null, $adminRows['attention_required']['calculated_amount_cents']);

        $this->postJson("/api/owner/admin/affiliate-commissions/{$paidConversionId}/approve", [
            'reason' => 'Aguardando homologação do processo financeiro.',
        ])->assertStatus(409)->assertJsonPath('code', 'partner_commission_not_supported');
        $this->postJson("/api/owner/admin/affiliate-commissions/{$paidConversionId}/mark-paid", [
            'paymentReference' => 'manual-123',
        ])->assertStatus(409)->assertJsonPath('code', 'partner_commission_not_supported');
        $this->postJson("/api/owner/admin/affiliate-commissions/{$paidConversionId}/verify-stays")
            ->assertStatus(409)->assertJsonPath('code', 'partner_commission_not_supported');
        $this->postJson("/api/owner/admin/affiliate-commissions/{$paidConversionId}/reconcile-cancellation")
            ->assertStatus(409)->assertJsonPath('code', 'partner_commission_not_supported');

        $this->assertDatabaseHas('affiliate_conversions', [
            'id' => $paidConversionId, 'status' => 'pending', 'approved_amount_cents' => null,
        ]);
        $this->assertDatabaseHas('affiliate_conversions', [
            'id' => $pendingConversionId, 'status' => 'pending', 'approved_amount_cents' => null,
        ]);
    }

    private function createPartnerConversion(string $affiliateId, string $status, string $paymentCents, ?string $attentionReason = null): int
    {
        $orderId = (string) Str::uuid();
        DB::table('partner_checkout_orders')->insert([
            'id' => $orderId,
            'public_reference' => 'partner-'.Str::lower(Str::random(12)),
            'supplier_property_id' => 'IMOB-42',
            'check_in' => '2027-02-10',
            'check_out' => '2027-02-12',
            'guests' => 2,
            'base_cents' => 100000,
            'payment_cents' => $paymentCents,
            'currency' => 'BRL',
            'status' => $status,
            'attention_reason' => $attentionReason,
            'payment_id' => in_array($status, ['payment_verified', 'awaiting_seller_payment', 'supplier_payment_recorded'], true) ? 'payment-'.$orderId : null,
            'supplier_paid_at' => $status === 'supplier_payment_recorded' ? now() : null,
            'supplier_payment_reference' => $status === 'supplier_payment_recorded' ? 'supplier-payment-'.$orderId : null,
            'merchant_order_id' => (string) Str::uuid(),
            'payment_method' => 'pix',
            'reservation_idempotency_key' => (string) Str::uuid(),
            'encrypted_customer' => 'encrypted-test-data',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $conversionId = DB::table('affiliate_conversions')->insertGetId([
            'affiliate_user_id' => $affiliateId,
            'partner_checkout_order_id' => $orderId,
            'listing_id' => 'IMOB-42',
            'commission_base_cents' => $paymentCents,
            'commission_basis_points' => 350,
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return (int) $conversionId;
    }
}
