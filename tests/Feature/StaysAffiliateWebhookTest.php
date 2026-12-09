<?php

namespace Tests\Feature;

use App\Models\AffiliateAccount;
use App\Models\User;
use App\Services\AffiliateStaysSyncService;
use App\Services\StaysExternalApiClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use OpenSSLAsymmetricKey;
use Tests\TestCase;

class StaysAffiliateWebhookTest extends TestCase
{
    use RefreshDatabase;

    private OpenSSLAsymmetricKey $privateKey;

    protected function setUp(): void
    {
        parent::setUp();
        $this->privateKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        config(['services.stays.affiliate_sync_enabled' => true, 'services.stays.client_id' => 'test-client',
            'services.stays.webhook_public_key_base64' => base64_encode(openssl_pkey_get_details($this->privateKey)['key'])]);
    }

    public function test_signed_delivery_is_persisted_once_without_guest_data(): void
    {
        $this->createOrder();
        $body = ['action' => 'reservation.modified', '_dt' => '2026-12-04T12:00:00.000Z',
            'payload' => ['_id' => 'reservation-1', 'guest_name' => 'Private Guest']];
        $this->sendSigned($body)->assertOk()->assertJsonPath('succeed', true);
        $this->sendSigned($body)->assertOk()->assertJsonPath('succeed', true);
        $this->assertDatabaseCount('affiliate_stays_webhooks', 1);
        $this->assertDatabaseHas('affiliate_stays_webhooks', ['action' => 'reservation.modified', 'reservation_id' => 'reservation-1', 'state' => 'pending']);
        $this->assertStringNotContainsString('Private Guest', json_encode(DB::table('affiliate_stays_webhooks')->first()));
    }

    public function test_general_webhook_fans_out_reservation_to_affiliate_once(): void
    {
        $this->createOrder();
        config(['services.stays.webhook_enabled' => true]);
        $event = ['action' => 'reservation.modified', '_dt' => '2026-12-04T12:00:00.000Z', 'payload' => ['_id' => 'reservation-1']];
        $this->sendSigned($event, '/api/webhooks/stays')->assertOk();
        $this->sendSigned($event, '/api/webhooks/stays')->assertOk();
        $this->assertDatabaseCount('stays_webhook_events', 1);
        $this->assertDatabaseCount('affiliate_stays_webhooks', 1);
        $this->assertDatabaseHas('affiliate_stays_webhooks', ['reservation_id' => 'reservation-1', 'state' => 'pending']);
    }

    public function test_administrator_can_verify_a_commission_against_stays(): void
    {
        $orderId = $this->createOrder();
        $conversionId = DB::table('affiliate_conversions')->where('direct_booking_order_id', $orderId)->value('id');
        $admin = User::factory()->create(['email' => 'admin@example.test']);
        $admin->forceFill(['identity_uuid' => (string) Str::uuid()])->save();
        config(['services.hospeda.owner_admin_emails' => ['admin@example.test']]);
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversionId}/verify-stays")->assertUnauthorized();
        $this->actingAs($admin);
        $this->mock(StaysExternalApiClient::class)->shouldReceive('get')->twice()->andReturn($this->reservation($orderId, 'booked'), [['type' => 'credit', 'status' => 'completed', '_f_val' => 100]]);
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversionId}/verify-stays")
            ->assertOk()->assertJsonPath('reservationStatus', 'booked')->assertJsonPath('paymentState', 'verified')
            ->assertJsonFragment(['stay_not_completed']);
        $this->assertDatabaseHas('affiliate_stays_syncs', ['direct_booking_order_id' => $orderId, 'state' => 'matched', 'payment_state' => 'verified']);
    }

    public function test_administrator_verification_cancels_a_confirmed_cancelled_reservation(): void
    {
        $orderId = $this->createOrder();
        $conversionId = DB::table('affiliate_conversions')->where('direct_booking_order_id', $orderId)->value('id');
        $admin = User::factory()->create(['email' => 'admin@example.test']);
        $admin->forceFill(['identity_uuid' => (string) Str::uuid()])->save();
        config(['services.hospeda.owner_admin_emails' => ['admin@example.test']]);
        $this->actingAs($admin);
        $this->mock(StaysExternalApiClient::class)->shouldReceive('get')->times(3)->andReturn($this->reservation($orderId, 'canceled'), [], $this->reservation($orderId, 'canceled'));
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversionId}/verify-stays")
            ->assertOk()->assertJsonPath('reservationStatus', 'canceled')->assertJsonPath('cancellationCode', 'commission_cancelled');
        $this->assertDatabaseHas('affiliate_conversions', ['id' => $conversionId, 'status' => 'cancelled']);
    }

    public function test_administrator_verification_cancels_commission_when_local_refund_is_confirmed(): void
    {
        $orderId = $this->createOrder();
        DB::table('direct_booking_orders')->where('id', $orderId)->update(['status' => 'reembolsado']);
        $conversionId = DB::table('affiliate_conversions')->where('direct_booking_order_id', $orderId)->value('id');
        $admin = User::factory()->create(['email' => 'admin@example.test']);
        $admin->forceFill(['identity_uuid' => (string) Str::uuid()])->save();
        config(['services.hospeda.owner_admin_emails' => ['admin@example.test']]);
        $this->actingAs($admin);
        $this->mock(StaysExternalApiClient::class)->shouldReceive('get')->times(3)->andReturn($this->reservation($orderId, 'booked'), [], $this->reservation($orderId, 'booked'));
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversionId}/verify-stays")
            ->assertOk()->assertJsonPath('cancellationCode', 'commission_cancelled');
        $this->assertDatabaseHas('affiliate_conversions', ['id' => $conversionId, 'status' => 'cancelled']);
    }

    public function test_manual_stay_confirmation_is_audited_and_invalidated_when_order_changes(): void
    {
        $orderId = $this->createOrder();
        DB::table('direct_booking_orders')->where('id', $orderId)->update(['status' => 'confirmado', 'reservation_status' => 'booked', 'payment_status' => 'approved', 'updated_at' => now()->subSeconds(2)]);
        $conversionId = DB::table('affiliate_conversions')->where('direct_booking_order_id', $orderId)->value('id');
        $admin = User::factory()->create(['email' => 'admin@example.test']);
        $admin->forceFill(['identity_uuid' => (string) Str::uuid()])->save();
        config(['services.hospeda.owner_admin_emails' => ['admin@example.test']]);
        $this->actingAs($admin);
        $reason = ['reason' => 'Saída confirmada pela recepção.'];
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversionId}/confirm-stay", $reason)->assertStatus(409);
        $this->mock(StaysExternalApiClient::class)->shouldReceive('get')->twice()->andReturn($this->reservation($orderId, 'booked'), [['type' => 'credit', 'status' => 'completed', '_f_val' => 100]]);
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversionId}/verify-stays")->assertOk();
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversionId}/confirm-stay", $reason)->assertOk();
        $this->assertDatabaseHas('affiliate_commission_events', ['affiliate_conversion_id' => $conversionId, 'event_type' => 'stay_confirmed', 'actor_type' => 'user']);
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversionId}/approve", $reason)->assertOk();
        DB::table('direct_booking_orders')->where('id', $orderId)->update(['updated_at' => now()->addSecond()]);
        config(['services.hospeda.affiliate_payouts_enabled' => true]);
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversionId}/mark-paid", ['paymentReference' => 'pix-123'])->assertStatus(409);
    }

    public function test_disabled_invalid_signature_and_invalid_payload_are_rejected(): void
    {
        $body = ['action' => 'reservation.created', '_dt' => '2026-12-04T12:00:00.000Z', 'payload' => ['_id' => 'reservation-1']];
        config(['services.stays.affiliate_sync_enabled' => false]);
        $this->sendSigned($body)->assertStatus(503);
        config(['services.stays.affiliate_sync_enabled' => true]);
        $this->postJson('/api/webhooks/stays/affiliate', $body, ['x-stays-client-id' => 'other', 'x-stays-signature' => 'invalid'])->assertUnauthorized();
        $this->sendSigned(['action' => 'reservation.deleted', '_dt' => '2026-12-04T12:00:00.000Z', 'payload' => ['_id' => '../bad']])->assertUnprocessable();
        $this->sendSigned(['action' => 'reservation.modified', '_dt' => 'tomorrow', 'payload' => ['_id' => 'reservation-1']])->assertUnprocessable();
        $this->assertDatabaseCount('affiliate_stays_webhooks', 0);
    }

    public function test_processor_uses_current_stays_state_instead_of_notification_status(): void
    {
        $orderId = $this->createOrder();
        $this->sendSigned(['action' => 'reservation.canceled', '_dt' => '2026-12-04T12:00:00.000Z',
            'payload' => ['_id' => 'reservation-1', 'type' => 'canceled']])->assertOk();
        $this->mock(StaysExternalApiClient::class)->shouldReceive('get')->twice()->andReturn($this->reservation($orderId, 'booked'), [['type' => 'credit', 'status' => 'completed', '_f_val' => 100]]);
        $this->artisan('stays:process-affiliate-webhooks')->assertSuccessful();
        $this->assertDatabaseHas('affiliate_stays_syncs', ['direct_booking_order_id' => $orderId, 'state' => 'matched', 'reservation_status' => 'booked']);
        $this->assertDatabaseHas('affiliate_stays_webhooks', ['reservation_id' => 'reservation-1', 'state' => 'processed']);
        $this->assertDatabaseHas('direct_booking_orders', ['id' => $orderId, 'reservation_status' => 'reserved']);
        $affiliateId = DB::table('affiliate_conversions')->where('direct_booking_order_id', $orderId)->value('affiliate_user_id');
        $affiliate = User::factory()->create(['name' => 'Afiliado Exemplo']);
        $affiliate->forceFill(['identity_uuid' => $affiliateId])->save();
        $this->actingAs($affiliate)->getJson('/api/affiliate/dashboard')->assertOk()
            ->assertJsonPath('conversions.0.stays_status', 'booked')->assertJsonPath('conversions.0.stays_sync_state', 'current')
            ->assertDontSee('Test Guest');
        $this->sendSigned(['action' => 'reservation.canceled', '_dt' => '2026-12-04T12:00:00.000Z',
            'payload' => ['_id' => 'reservation-1', 'type' => 'canceled']])->assertOk();
        $this->assertDatabaseCount('affiliate_stays_webhooks', 1);
        $this->assertDatabaseHas('affiliate_stays_syncs', ['direct_booking_order_id' => $orderId, 'state' => 'matched', 'reservation_status' => 'booked']);
    }

    public function test_failed_check_marks_review_and_is_retried(): void
    {
        $orderId = $this->createOrder();
        $this->sendSigned(['action' => 'reservation.modified', '_dt' => '2026-12-04T12:00:00.000Z', 'payload' => ['_id' => 'reservation-1']])->assertOk();
        $this->mock(StaysExternalApiClient::class)->shouldReceive('get')->times(4)->andReturn(null, $this->reservation($orderId, 'canceled'), [['type' => 'credit', 'status' => 'completed', '_f_val' => 100]], $this->reservation($orderId, 'canceled'));
        $this->artisan('stays:process-affiliate-webhooks')->assertSuccessful();
        $this->assertDatabaseHas('affiliate_stays_syncs', ['direct_booking_order_id' => $orderId, 'state' => 'review', 'reason' => 'stays_unavailable']);
        $this->assertDatabaseHas('affiliate_stays_webhooks', ['reservation_id' => 'reservation-1', 'state' => 'pending', 'attempts' => 1]);
        $this->travel(3)->minutes();
        $this->artisan('stays:process-affiliate-webhooks')->assertSuccessful();
        $this->assertDatabaseHas('affiliate_stays_syncs', ['direct_booking_order_id' => $orderId, 'state' => 'matched', 'reservation_status' => 'canceled']);
        $this->assertDatabaseHas('affiliate_stays_webhooks', ['reservation_id' => 'reservation-1', 'state' => 'processed', 'attempts' => 2]);
        $this->assertDatabaseHas('affiliate_conversions', ['direct_booking_order_id' => $orderId, 'status' => 'cancelled']);
        $this->assertDatabaseHas('affiliate_commission_events', ['event_type' => 'cancelled', 'actor_user_id' => null, 'actor_type' => 'system']);
    }

    public function test_fresh_stays_and_payment_evidence_is_required_and_a_new_event_invalidates_it(): void
    {
        $orderId = $this->createOrder();
        DB::table('direct_booking_orders')->where('id', $orderId)->update([
            'status' => 'concluido', 'reservation_status' => 'booked', 'payment_status' => 'approved',
            'check_out' => now()->subDay()->toDateString(),
        ]);
        $conversionId = DB::table('affiliate_conversions')->where('direct_booking_order_id', $orderId)->value('id');
        $admin = User::factory()->create(['name' => 'Admin Exemplo', 'email' => 'admin@example.test']);
        $admin->forceFill(['identity_uuid' => (string) Str::uuid()])->save();
        $this->actingAs($admin);
        config(['services.hospeda.owner_admin_emails' => ['admin@example.test']]);
        $this->completeAdminEmailVerification();
        $approval = ['reason' => 'Conferência operacional concluída.'];
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversionId}/approve", $approval)->assertStatus(409);
        DB::table('affiliate_stays_syncs')->insert(['direct_booking_order_id' => $orderId, 'reservation_status' => 'booked',
            'state' => 'matched', 'payment_state' => 'verified', 'checked_at' => now(),
            'order_updated_at' => DB::table('direct_booking_orders')->where('id', $orderId)->value('updated_at'), 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversionId}/confirm-stay", $approval)->assertOk();
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversionId}/approve", $approval)->assertOk();
        $event = ['action' => 'reservation.modified', '_dt' => '2026-12-04T12:00:00.000Z', 'payload' => ['_id' => 'reservation-1']];
        $this->sendSigned($event)->assertOk();
        $this->assertDatabaseHas('affiliate_stays_syncs', ['direct_booking_order_id' => $orderId, 'state' => 'review', 'payment_state' => 'review', 'checked_at' => null]);
        $affiliateId = DB::table('affiliate_conversions')->where('id', $conversionId)->value('affiliate_user_id');
        $affiliate = User::factory()->create(['name' => 'Afiliado Exemplo']);
        $affiliate->forceFill(['identity_uuid' => $affiliateId])->save();
        $this->actingAs($affiliate);
        $this->getJson('/api/affiliate/dashboard')->assertOk()->assertJsonPath('conversions.0.commission_status', 'review')
            ->assertJsonPath('conversions.0.approved_amount_cents', null)->assertJsonPath('conversions.0.stays_sync_state', 'review');
    }

    public function test_deleted_event_does_not_infer_cancellation_when_stays_details_are_unavailable(): void
    {
        $orderId = $this->createOrder();
        $this->sendSigned(['action' => 'reservation.deleted', '_dt' => '2026-12-04T12:00:00.000Z', 'payload' => ['_id' => 'reservation-1']])->assertOk();
        $this->mock(StaysExternalApiClient::class)->shouldReceive('get')->once()->andReturnNull();
        $this->artisan('stays:process-affiliate-webhooks')->assertSuccessful();
        $this->assertDatabaseHas('affiliate_stays_syncs', ['direct_booking_order_id' => $orderId, 'state' => 'review', 'reason' => 'stays_unavailable']);
        $this->assertDatabaseHas('affiliate_conversions', ['direct_booking_order_id' => $orderId, 'status' => 'pending']);
        $this->assertDatabaseHas('affiliate_stays_webhooks', ['action' => 'reservation.deleted', 'state' => 'pending']);
    }

    public function test_same_second_order_change_requires_a_new_check_before_approval(): void
    {
        $orderId = $this->createOrder();
        DB::table('direct_booking_orders')->where('id', $orderId)->update([
            'status' => 'concluido', 'reservation_status' => 'booked', 'payment_status' => 'approved',
            'check_out' => now()->subDay()->toDateString(), 'updated_at' => now(),
        ]);
        $version = DB::table('direct_booking_orders')->where('id', $orderId)->value('updated_at');
        DB::table('affiliate_stays_syncs')->insert(['direct_booking_order_id' => $orderId, 'reservation_status' => 'booked',
            'state' => 'matched', 'payment_state' => 'verified', 'checked_at' => $version, 'order_updated_at' => $version,
            'created_at' => now(), 'updated_at' => now()]);
        $conversionId = DB::table('affiliate_conversions')->where('direct_booking_order_id', $orderId)->value('id');
        $admin = User::factory()->create(['name' => 'Admin Exemplo', 'email' => 'admin@example.test']);
        $admin->forceFill(['identity_uuid' => (string) Str::uuid()])->save();
        $this->actingAs($admin);
        config(['services.hospeda.owner_admin_emails' => ['admin@example.test']]);
        $this->completeAdminEmailVerification();
        $approval = ['reason' => 'Conferência operacional concluída.'];
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversionId}/approve", $approval)->assertStatus(409);
        $this->travel(2)->seconds();
        DB::table('affiliate_stays_syncs')->where('direct_booking_order_id', $orderId)->update(['checked_at' => now()]);
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversionId}/confirm-stay", $approval)->assertOk();
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversionId}/approve", $approval)->assertOk();
    }

    public function test_payment_discrepancy_does_not_confirm_financial_status(): void
    {
        $orderId = $this->createOrder();
        $this->sendSigned(['action' => 'reservation.modified', '_dt' => '2026-12-04T12:00:00.000Z', 'payload' => ['_id' => 'reservation-1']])->assertOk();
        $this->mock(StaysExternalApiClient::class)->shouldReceive('get')->twice()->andReturn(
            $this->reservation($orderId, 'booked'), [['type' => 'debit', 'status' => 'completed', '_f_val' => 100]],
        );
        $this->artisan('stays:process-affiliate-webhooks')->assertSuccessful();
        $this->assertDatabaseHas('affiliate_stays_syncs', ['direct_booking_order_id' => $orderId, 'state' => 'matched', 'payment_state' => 'review']);
    }

    public function test_stale_confirmation_blocks_approval_and_other_events_are_recorded_without_processing(): void
    {
        $orderId = $this->createOrder();
        DB::table('direct_booking_orders')->where('id', $orderId)->update([
            'status' => 'concluido', 'reservation_status' => 'booked', 'payment_status' => 'approved',
            'check_out' => now()->subDay()->toDateString(),
        ]);
        DB::table('affiliate_stays_syncs')->insert(['direct_booking_order_id' => $orderId, 'reservation_status' => 'booked',
            'state' => 'matched', 'payment_state' => 'verified', 'checked_at' => now()->subMinutes(21),
            'order_updated_at' => DB::table('direct_booking_orders')->where('id', $orderId)->value('updated_at'), 'created_at' => now(), 'updated_at' => now()]);
        $id = DB::table('affiliate_conversions')->where('direct_booking_order_id', $orderId)->value('id');
        $admin = User::factory()->create(['name' => 'Admin Exemplo', 'email' => 'admin@example.test']);
        $admin->forceFill(['identity_uuid' => (string) Str::uuid()])->save();
        $this->actingAs($admin);
        config(['services.hospeda.owner_admin_emails' => ['admin@example.test']]);
        $this->completeAdminEmailVerification();
        $this->postJson("/api/owner/admin/affiliate-commissions/{$id}/approve", ['reason' => 'Conferência operacional concluída.'])->assertStatus(409);
        $this->sendSigned(['action' => 'listing.modified', '_dt' => '2026-12-04T12:00:00.000Z', 'payload' => ['_id' => 'listing-1']])->assertOk();
        $this->assertDatabaseCount('affiliate_stays_webhooks', 1);
        $this->assertDatabaseHas('affiliate_stays_webhooks', ['action' => 'listing.modified', 'state' => 'ignored', 'reservation_id' => null]);
    }

    public function test_newer_notification_invalidates_a_check_in_progress(): void
    {
        $orderId = $this->createOrder();
        $reservation = $this->reservation($orderId, 'booked');
        $this->mock(StaysExternalApiClient::class)->shouldReceive('get')->twice()->andReturnUsing(function (string $endpoint) use ($reservation, $orderId) {
            if (str_ends_with($endpoint, '/payments')) {
                return [['type' => 'credit', 'status' => 'completed', '_f_val' => 100]];
            }
            DB::table('affiliate_stays_syncs')->where('direct_booking_order_id', $orderId)->update([
                'state' => 'review', 'revision' => DB::raw('revision + 1'), 'reason' => 'new_notification',
            ]);

            return $reservation;
        });
        $result = app(AffiliateStaysSyncService::class)->sync('reservation-1');
        $this->assertSame('superseded', $result);
        $this->assertDatabaseHas('affiliate_stays_syncs', ['direct_booking_order_id' => $orderId, 'state' => 'review', 'reason' => 'new_notification']);
    }

    public function test_cancelled_reservation_with_changed_price_still_cancels_commission(): void
    {
        $orderId = $this->createOrder();
        $this->sendSigned(['action' => 'reservation.canceled', '_dt' => '2026-12-04T12:00:00.000Z', 'payload' => ['_id' => 'reservation-1']])->assertOk();
        $reservation = $this->reservation($orderId, 'canceled');
        $reservation['price']['_f_total'] = 50;
        $this->mock(StaysExternalApiClient::class)->shouldReceive('get')->times(3)->andReturn($reservation, [], $reservation);
        $this->artisan('stays:process-affiliate-webhooks')->assertSuccessful();
        $this->assertDatabaseHas('affiliate_stays_syncs', ['direct_booking_order_id' => $orderId, 'reservation_status' => 'canceled',
            'state' => 'matched', 'payment_state' => 'review', 'reason' => 'reservation_details_mismatch']);
        $this->assertDatabaseHas('affiliate_conversions', ['direct_booking_order_id' => $orderId, 'status' => 'cancelled']);
    }

    public function test_cancellation_is_not_applied_if_newer_event_arrives_during_verification(): void
    {
        $orderId = $this->createOrder();
        $event = ['action' => 'reservation.canceled', '_dt' => '2026-12-04T12:00:00.000Z', 'payload' => ['_id' => 'reservation-1']];
        $this->sendSigned($event)->assertOk();
        $calls = 0;
        $this->mock(StaysExternalApiClient::class)->shouldReceive('get')->times(3)->andReturnUsing(function (string $endpoint) use ($orderId, &$calls) {
            $calls++;
            if (str_ends_with($endpoint, '/payments')) {
                return [['type' => 'credit', 'status' => 'completed', '_f_val' => 100]];
            }
            if ($calls === 3) {
                DB::table('affiliate_stays_syncs')->where('direct_booking_order_id', $orderId)->update([
                    'state' => 'review', 'revision' => DB::raw('revision + 1'), 'reason' => 'new_notification',
                ]);
            }

            return $this->reservation($orderId, 'canceled');
        });
        $this->artisan('stays:process-affiliate-webhooks')->assertSuccessful();
        $this->assertDatabaseHas('affiliate_conversions', ['direct_booking_order_id' => $orderId, 'status' => 'pending']);
        $this->assertDatabaseHas('affiliate_stays_webhooks', ['state' => 'pending', 'last_error' => 'cancellation_reconciliation_failed']);
        $this->assertDatabaseCount('affiliate_commission_events', 0);
    }

    public function test_cancelled_paid_commission_is_preserved_and_system_audit_is_not_duplicated(): void
    {
        $orderId = $this->createOrder();
        DB::table('affiliate_conversions')->where('direct_booking_order_id', $orderId)->update(['status' => 'paid', 'approved_amount_cents' => 350]);
        $this->mock(StaysExternalApiClient::class)->shouldReceive('get')->times(6)->andReturnUsing(function (string $endpoint) use ($orderId) {
            return str_ends_with($endpoint, '/payments')
                ? [['type' => 'credit', 'status' => 'completed', '_f_val' => 100]]
                : $this->reservation($orderId, 'canceled');
        });
        foreach (['2026-12-04T12:00:00.000Z', '2026-12-04T12:01:00.000Z'] as $timestamp) {
            $this->sendSigned(['action' => 'reservation.canceled', '_dt' => $timestamp, 'payload' => ['_id' => 'reservation-1']])->assertOk();
            $this->artisan('stays:process-affiliate-webhooks')->assertSuccessful();
        }
        $this->assertDatabaseHas('affiliate_conversions', ['direct_booking_order_id' => $orderId, 'status' => 'paid', 'approved_amount_cents' => 350]);
        $this->assertDatabaseCount('affiliate_commission_events', 1);
        $this->assertDatabaseHas('affiliate_commission_events', ['event_type' => 'paid_cancellation_review_required', 'actor_type' => 'system', 'actor_user_id' => null]);
    }

    public function test_reactivated_reservation_flags_cancelled_commission_for_review_without_reinstating_it(): void
    {
        $orderId = $this->createOrder();
        $conversionId = DB::table('affiliate_conversions')->where('direct_booking_order_id', $orderId)->value('id');
        DB::table('affiliate_conversions')->where('id', $conversionId)->update(['status' => 'cancelled']);
        DB::table('affiliate_commission_events')->insert(['affiliate_conversion_id' => $conversionId, 'actor_user_id' => (string) Str::uuid(),
            'actor_type' => 'user', 'event_type' => 'cancelled', 'from_status' => 'pending', 'to_status' => 'cancelled',
            'evidence' => json_encode(['reason' => 'stays_reservation_canceled']), 'created_at' => now()]);
        $this->sendSigned(['action' => 'reservation.reactivated', '_dt' => '2026-12-04T12:00:00.000Z', 'payload' => ['_id' => 'reservation-1']])->assertOk();
        $this->mock(StaysExternalApiClient::class)->shouldReceive('get')->twice()->andReturn(
            $this->reservation($orderId, 'booked'), [['type' => 'credit', 'status' => 'completed', '_f_val' => 100]],
        );
        $this->artisan('stays:process-affiliate-webhooks')->assertSuccessful();
        $this->assertDatabaseHas('affiliate_conversions', ['id' => $conversionId, 'status' => 'cancelled']);
        $this->assertDatabaseHas('affiliate_commission_events', ['affiliate_conversion_id' => $conversionId,
            'actor_type' => 'system', 'event_type' => 'reactivation_review_required', 'to_status' => 'cancelled']);
    }

    public function test_expired_processing_lease_is_recovered_and_reconciled(): void
    {
        $orderId = $this->createOrder();
        $this->sendSigned(['action' => 'reservation.modified', '_dt' => '2026-12-04T12:00:00.000Z', 'payload' => ['_id' => 'reservation-1']])->assertOk();
        DB::table('affiliate_stays_webhooks')->update(['state' => 'processing', 'attempts' => 1, 'lease_until' => now()->subMinute()]);
        $this->mock(StaysExternalApiClient::class)->shouldReceive('get')->twice()->andReturn(
            $this->reservation($orderId, 'booked'), [['type' => 'credit', 'status' => 'completed', '_f_val' => 100]],
        );
        $this->artisan('stays:process-affiliate-webhooks')->assertSuccessful();
        $this->assertDatabaseHas('affiliate_stays_webhooks', ['state' => 'processed', 'attempts' => 2, 'lease_until' => null]);
    }

    public function test_permanent_failures_are_marked_for_operational_review(): void
    {
        $orderId = $this->createOrder();
        $this->sendSigned(['action' => 'reservation.modified', '_dt' => '2026-12-04T12:00:00.000Z', 'payload' => ['_id' => 'reservation-1']])->assertOk();
        DB::table('affiliate_stays_webhooks')->update(['attempts' => 9]);
        $this->mock(StaysExternalApiClient::class)->shouldReceive('get')->once()->andReturnNull();
        $this->artisan('stays:process-affiliate-webhooks')->assertSuccessful();
        $this->assertDatabaseHas('affiliate_stays_webhooks', ['state' => 'failed', 'attempts' => 10, 'last_error' => 'stays_unavailable']);
        $this->assertDatabaseHas('affiliate_stays_syncs', ['direct_booking_order_id' => $orderId, 'state' => 'review']);
    }

    public function test_polling_enqueues_one_check_per_window(): void
    {
        $this->createOrder();
        $this->artisan('stays:enqueue-affiliate-polling')->assertSuccessful();
        $this->artisan('stays:enqueue-affiliate-polling')->assertSuccessful();
        $this->assertDatabaseCount('affiliate_stays_webhooks', 1);
        $this->assertDatabaseHas('affiliate_stays_webhooks', ['action' => 'poll', 'reservation_id' => 'reservation-1', 'state' => 'pending']);
    }

    public function test_polling_recovers_an_event_received_before_affiliate_attribution(): void
    {
        $this->sendSigned(['action' => 'reservation.created', '_dt' => '2026-12-04T12:00:00.000Z', 'payload' => ['_id' => 'reservation-1']])->assertOk();
        $this->assertDatabaseHas('affiliate_stays_webhooks', ['action' => 'reservation.created', 'state' => 'ignored']);
        $orderId = $this->createOrder();
        $this->mock(StaysExternalApiClient::class)->shouldReceive('get')->twice()->andReturn($this->reservation($orderId, 'booked'), [['type' => 'credit', 'status' => 'completed', '_f_val' => 100]]);
        $this->artisan('stays:enqueue-affiliate-polling')->assertSuccessful();
        $this->artisan('stays:process-affiliate-webhooks')->assertSuccessful();
        $this->assertDatabaseHas('affiliate_stays_syncs', ['direct_booking_order_id' => $orderId, 'state' => 'matched', 'reservation_status' => 'booked']);
    }

    public function test_unlinked_order_is_ignored_without_retry(): void
    {
        $orderId = $this->createOrder();
        $this->sendSigned(['action' => 'reservation.modified', '_dt' => '2026-12-04T12:00:00.000Z', 'payload' => ['_id' => 'reservation-1']])->assertOk();
        DB::table('direct_booking_orders')->where('id', $orderId)->update(['stays_reservation_id' => 'another-reservation']);
        $this->mock(StaysExternalApiClient::class)->shouldNotReceive('get');
        $this->artisan('stays:process-affiliate-webhooks')->assertSuccessful();
        $this->assertDatabaseHas('affiliate_stays_webhooks', ['reservation_id' => 'reservation-1', 'state' => 'ignored', 'attempts' => 1, 'last_error' => null]);
    }

    private function sendSigned(array $body, string $path = '/api/webhooks/stays/affiliate'): TestResponse
    {
        $canonical = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR);
        openssl_sign($canonical, $signature, $this->privateKey, OPENSSL_ALGO_SHA256);

        return $this->postJson($path, $body, ['x-stays-client-id' => 'test-client', 'x-stays-signature' => base64_encode($signature)]);
    }

    private function createOrder(): string
    {
        $affiliate = (string) Str::uuid();
        $order = (string) Str::uuid();
        AffiliateAccount::query()->create(['user_id' => $affiliate, 'full_name' => 'Afiliado Exemplo', 'status' => 'approved']);
        DB::table('direct_booking_orders')->insert([
            'id' => $order, 'idempotency_key' => 'sync-key', 'request_fingerprint' => str_repeat('a', 64),
            'listing_id' => 'JQ08G', 'stays_listing_id' => 'listing-1', 'stays_reservation_id' => 'reservation-1',
            'stays_client_id' => 'client-1', 'reservation_status' => 'reserved', 'check_in' => '2026-11-01', 'check_out' => '2026-11-02',
            'guests' => '{"adults":1,"children":0,"infants":0}', 'guest_name' => 'Test Guest', 'guest_email' => 'test@example.test', 'guest_phone' => '1234567890',
            'quote_total' => '100.00', 'currency' => 'BRL', 'quote_snapshot' => '{}', 'accepted_terms_version' => 'v1',
            'accepted_terms_snapshot' => '{}', 'terms_accepted_at' => now(), 'operational_events' => '[]', 'created_at' => now()->subSeconds(2), 'updated_at' => now()->subSeconds(2),
        ]);
        DB::table('affiliate_conversions')->insert(['affiliate_user_id' => $affiliate, 'direct_booking_order_id' => $order,
            'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);

        return $order;
    }

    /** @return array<string, mixed> */
    private function reservation(string $order, string $type): array
    {
        return ['_id' => 'reservation-1', '_idlisting' => 'listing-1', '_idclient' => 'client-1',
            'checkInDate' => '2026-11-01', 'checkOutDate' => '2026-11-02', 'internalNote' => 'CRCN_DIRECT_ORDER:'.$order, 'type' => $type,
            'guests' => 1, 'price' => ['currency' => 'BRL', '_f_total' => 100]];
    }
}
