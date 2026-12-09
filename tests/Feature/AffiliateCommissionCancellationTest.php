<?php

namespace Tests\Feature;

use App\Models\AffiliateAccount;
use App\Models\User;
use App\Services\StaysExternalApiClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AffiliateCommissionCancellationTest extends TestCase
{
    use RefreshDatabase;

    public function test_confirmed_stays_cancellation_cancels_approved_commission_once(): void
    {
        [$conversion, $order] = $this->createCommission('approved');
        $this->fakeReservation($order, 'canceled');
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversion}/reconcile-cancellation")->assertUnauthorized();
        $this->signInAdmin();
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversion}/reconcile-cancellation")->assertOk()->assertJsonPath('code', 'commission_cancelled');
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversion}/reconcile-cancellation")->assertOk();
        $this->assertDatabaseHas('affiliate_conversions', ['id' => $conversion, 'status' => 'cancelled', 'approved_amount_cents' => null]);
        $this->assertDatabaseCount('affiliate_commission_events', 1);
        $this->assertDatabaseHas('affiliate_commission_events', ['affiliate_conversion_id' => $conversion, 'event_type' => 'cancelled', 'from_status' => 'approved', 'to_status' => 'cancelled']);
    }

    public function test_pending_commission_is_cancelled_after_stays_confirms_cancellation(): void
    {
        [$conversion, $order] = $this->createCommission('pending');
        $this->fakeReservation($order, 'canceled');
        $this->signInAdmin();
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversion}/reconcile-cancellation")->assertOk();
        $this->assertDatabaseHas('affiliate_conversions', ['id' => $conversion, 'status' => 'cancelled', 'approved_amount_cents' => null]);
        $this->assertDatabaseHas('affiliate_commission_events', ['affiliate_conversion_id' => $conversion, 'from_status' => 'pending', 'to_status' => 'cancelled']);
    }

    public function test_verified_refunded_order_cancels_commission_even_if_stays_is_booked(): void
    {
        [$conversion, $order] = $this->createCommission('pending');
        DB::table('direct_booking_orders')->where('id', $order)->update(['status' => 'reembolsado']);
        $this->fakeReservation($order, 'booked');
        $this->signInAdmin();
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversion}/reconcile-cancellation")->assertOk();
        $this->assertDatabaseHas('affiliate_conversions', ['id' => $conversion, 'status' => 'cancelled']);
        $event = DB::table('affiliate_commission_events')->where('affiliate_conversion_id', $conversion)->first();
        $this->assertSame('gateway_refund_confirmed', json_decode($event->evidence, true)['reason']);
    }

    public function test_non_admin_cannot_cancel_and_paid_commission_is_preserved(): void
    {
        [$conversion, $order] = $this->createCommission('paid');
        $this->fakeReservation($order, 'canceled');
        $this->signInAdmin(false);
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversion}/reconcile-cancellation")->assertForbidden();
        config(['services.hospeda.owner_admin_emails' => ['admin@example.test']]);
        $this->completeAdminEmailVerification();
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversion}/reconcile-cancellation")->assertStatus(409)->assertJsonPath('code', 'paid_commission_requires_review');
        $this->assertDatabaseHas('affiliate_conversions', ['id' => $conversion, 'status' => 'paid', 'approved_amount_cents' => 350]);
        $this->assertDatabaseHas('affiliate_commission_events', ['affiliate_conversion_id' => $conversion, 'event_type' => 'paid_cancellation_review_required']);
    }

    public function test_non_cancelled_and_unknown_reservation_statuses_do_not_cancel_commission(): void
    {
        [$conversion, $order] = $this->createCommission('pending');
        $this->signInAdmin();
        $identity = [
            '_id' => 'reservation-1', '_idlisting' => 'listing-1', '_idclient' => 'client-1',
            'checkInDate' => '2026-11-01', 'checkOutDate' => '2026-11-02', 'internalNote' => 'CRCN_DIRECT_ORDER:'.$order,
        ];
        $this->mock(StaysExternalApiClient::class)->shouldReceive('get')->times(4)->andReturn(
            [...$identity, 'type' => 'reserved'], [...$identity, 'type' => 'booked'],
            [...$identity, 'type' => 'blocked'], [...$identity, 'type' => 'unknown'],
        );
        foreach (range(1, 4) as $_) {
            $this->postJson("/api/owner/admin/affiliate-commissions/{$conversion}/reconcile-cancellation")
                ->assertStatus(409)->assertJsonPath('code', 'cancellation_not_confirmed');
            $this->assertDatabaseHas('affiliate_conversions', ['id' => $conversion, 'status' => 'pending']);
        }
    }

    public function test_identity_mismatch_does_not_cancel_pending_commission(): void
    {
        [$conversion, $order] = $this->createCommission('pending');
        $this->signInAdmin();
        $this->mock(StaysExternalApiClient::class)->shouldReceive('get')->andReturn([
            '_id' => 'wrong-reservation', '_idlisting' => 'listing-1', '_idclient' => 'client-1',
            'checkInDate' => '2026-11-01', 'checkOutDate' => '2026-11-02', 'internalNote' => 'CRCN_DIRECT_ORDER:'.$order, 'type' => 'canceled',
        ]);
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversion}/reconcile-cancellation")
            ->assertStatus(409)->assertJsonPath('code', 'reservation_identity_mismatch');
        $this->assertDatabaseHas('affiliate_conversions', ['id' => $conversion, 'status' => 'pending']);
    }

    public function test_stays_outage_leaves_commission_unchanged(): void
    {
        [$conversion] = $this->createCommission('pending');
        $this->signInAdmin();
        $this->mock(StaysExternalApiClient::class)->shouldReceive('get')->andReturnNull();
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversion}/reconcile-cancellation")
            ->assertStatus(503)->assertJsonPath('code', 'stays_data_unavailable');
        $this->assertDatabaseHas('affiliate_conversions', ['id' => $conversion, 'status' => 'pending']);
    }

    private function signInAdmin(bool $admin = true): void
    {
        $user = User::factory()->create(['name' => 'Admin Exemplo', 'email' => 'admin@example.test']);
        $user->forceFill(['identity_uuid' => (string) Str::uuid()])->save();
        $this->actingAs($user);
        config(['services.hospeda.owner_admin_emails' => $admin ? ['admin@example.test'] : ['another@example.test']]);
        if ($admin) {
            $this->completeAdminEmailVerification();
        }
    }

    /** @return array{int, string} */
    private function createCommission(string $status): array
    {
        $affiliate = (string) Str::uuid();
        $order = (string) Str::uuid();
        AffiliateAccount::query()->create(['user_id' => $affiliate, 'full_name' => 'Afiliado Exemplo', 'status' => 'approved']);
        DB::table('direct_booking_orders')->insert([
            'id' => $order, 'idempotency_key' => 'cancel-key', 'request_fingerprint' => str_repeat('a', 64),
            'listing_id' => 'JQ08G', 'stays_listing_id' => 'listing-1', 'stays_reservation_id' => 'reservation-1',
            'stays_client_id' => 'client-1', 'check_in' => '2026-11-01', 'check_out' => '2026-11-02',
            'guests' => '{}', 'guest_name' => 'Test Guest', 'guest_email' => 'test@example.test', 'guest_phone' => '1234567890',
            'quote_total' => '100.00', 'currency' => 'BRL', 'quote_snapshot' => '{}',
            'accepted_terms_version' => 'v1', 'accepted_terms_snapshot' => '{}', 'terms_accepted_at' => now(),
            'operational_events' => '[]', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $id = DB::table('affiliate_conversions')->insertGetId(['affiliate_user_id' => $affiliate, 'direct_booking_order_id' => $order,
            'status' => $status, 'approved_amount_cents' => $status === 'pending' ? null : 350, 'created_at' => now(), 'updated_at' => now()]);

        return [$id, $order];
    }

    private function fakeReservation(string $order, string $type): void
    {
        $this->mock(StaysExternalApiClient::class)->shouldReceive('get')->andReturn([
            '_id' => 'reservation-1', '_idlisting' => 'listing-1', '_idclient' => 'client-1',
            'checkInDate' => '2026-11-01', 'checkOutDate' => '2026-11-02', 'internalNote' => 'CRCN_DIRECT_ORDER:'.$order, 'type' => $type,
        ]);
    }
}
