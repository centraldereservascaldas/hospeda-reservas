<?php

namespace Tests\Feature;

use App\Models\AffiliateAccount;
use App\Models\User;
use App\Notifications\AffiliateApprovedNotification;
use App\Services\AffiliateAttributionService;
use App\Services\StaysAccommodationCatalog;
use App\Services\StaysDiscoveryCatalog;
use Database\Seeders\StaysSimulatorSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class AffiliateAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_verified_user_can_request_access_but_cannot_self_approve(): void
    {
        $this->getJson('/api/affiliate/access')->assertUnauthorized();
        $id = '575c8054-6646-443c-bf62-07945019a32f';
        $this->authenticateAffiliate($id, 'affiliate@example.test', 'Afiliado Exemplo');
        $this->getJson('/api/affiliate/access')->assertOk()->assertJsonPath('status', 'none');
        $this->postJson('/api/affiliate/access', ['status' => 'approved', 'referral_code' => 'chosen'])
            ->assertOk()->assertJsonPath('status', 'pending');
        $this->assertDatabaseHas('affiliate_accounts', ['user_id' => $id, 'status' => 'pending', 'referral_code' => null]);
        $this->postJson('/api/affiliate/links/JQ08G')->assertForbidden();
        AffiliateAccount::query()->whereKey($id)->update(['status' => 'suspended']);
        $this->postJson('/api/affiliate/access')->assertForbidden();
    }

    public function test_inactive_short_link_does_not_block_creating_an_active_replacement(): void
    {
        $id = '575c8054-6646-443c-bf62-07945019a32f';
        $this->authenticateAffiliate($id, 'affiliate@example.test', 'Afiliado Exemplo');
        AffiliateAccount::query()->create([
            'user_id' => $id, 'full_name' => 'Afiliado Exemplo', 'nickname' => 'afiliado-exemplo',
            'status' => 'approved', 'commission_basis_points' => 500,
        ]);
        DB::table('affiliate_short_links')->insert([
            'id' => (string) Str::uuid(), 'affiliate_user_id' => $id, 'token' => 'oldInactiveLink01',
            'listing_id' => 'JQ08G', 'status' => 'inactive', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->mock(StaysAccommodationCatalog::class)->shouldReceive('get')->once()->andReturn([
            'success' => true, 'data' => [['id' => 'JQ08G']],
        ]);

        $this->postJson('/api/affiliate/links/JQ08G')->assertOk();

        $this->assertDatabaseCount('affiliate_short_links', 2);
        $this->assertDatabaseHas('affiliate_short_links', [
            'affiliate_user_id' => $id,
            'listing_id' => 'JQ08G',
            'status' => 'active',
        ]);
    }

    public function test_only_admin_can_approve_pending_affiliate_once(): void
    {
        Notification::fake();
        $id = '575c8054-6646-443c-bf62-07945019a32f';
        $this->authenticateAffiliate($id, 'affiliate@example.test', 'Afiliado Exemplo');
        config(['services.hospeda.owner_admin_emails' => ['admin@example.test']]);
        AffiliateAccount::query()->create(['user_id' => $id, 'full_name' => 'Afiliado Exemplo', 'status' => 'pending']);
        $this->postJson("/api/owner/admin/affiliates/{$id}/approve", ['commissionBasisPoints' => 500])->assertForbidden();
        config(['services.hospeda.owner_admin_emails' => ['affiliate@example.test']]);
        $this->completeAdminEmailVerification();
        $this->postJson("/api/owner/admin/affiliates/{$id}/approve", ['commissionBasisPoints' => 10001])->assertUnprocessable();
        $this->postJson("/api/owner/admin/affiliates/{$id}/approve", ['commissionBasisPoints' => 500])->assertOk();
        $this->postJson("/api/owner/admin/affiliates/{$id}/approve", ['commissionBasisPoints' => 500])->assertStatus(409);
        $user = User::query()->where('identity_uuid', $id)->firstOrFail();
        Notification::assertSentToTimes($user, AffiliateApprovedNotification::class, 1);
        $account = AffiliateAccount::query()->findOrFail($id);
        $this->assertSame('approved', $account->status);
        $this->assertSame(500, (int) $account->commission_basis_points);
        $this->assertSame(40, strlen($account->referral_code));
        $this->getJson('/api/affiliate/access')->assertOk()
            ->assertJsonMissingPath('referralCode')
            ->assertJsonPath('commissionBasisPoints', 500)
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->mock(StaysAccommodationCatalog::class)->shouldReceive('get')->twice()->andReturn([
            'success' => true, 'data' => [['id' => 'JQ08G']], 'count' => 1, 'source' => 'test',
        ]);
        $this->mock(StaysDiscoveryCatalog::class)->shouldReceive('listing')->andReturn([
            'id' => 'JQ08G', 'slug' => 'imovel', 'name' => 'Imóvel', 'city' => 'Caldas Novas',
            'description' => 'Descrição', 'images' => [], 'indexable' => true,
        ]);
        $link = $this->postJson('/api/affiliate/links/JQ08G')->assertOk()
            ->assertJsonPath('nickname', $account->nickname)->json('shortUrl');
        $this->postJson('/api/affiliate/links/NOTFOUND')->assertNotFound();
        $this->get('/api/affiliate/capture')->assertNotFound();
        AffiliateAccount::query()->whereKey($id)->update(['status' => 'suspended']);
        AffiliateAccount::query()->whereKey($id)->update(['status' => 'approved']);
        $this->getJson('/api/owner/admin/affiliates/approved')->assertOk()
            ->assertJsonPath('accounts.0.commission_basis_points', 500)
            ->assertJsonPath('accounts.0.nickname', $account->nickname);
        $this->postJson("/api/owner/admin/affiliates/{$id}/rate", ['commissionBasisPoints' => 700])->assertOk();
        $this->assertDatabaseHas('affiliate_accounts', ['user_id' => $id, 'commission_basis_points' => 700, 'referral_code' => $account->referral_code]);
    }

    public function test_approval_email_contains_portal_link_in_html_and_text(): void
    {
        config(['app.url' => 'https://centraldereservascaldas.com']);
        $user = User::factory()->make(['name' => 'Maria Silva']);
        $mail = (new AffiliateApprovedNotification)->toMail($user);

        $this->assertSame('Seu cadastro de afiliado foi aprovado', $mail->subject);
        $html = view($mail->view[0], $mail->viewData)->render();
        $text = view($mail->view[1], $mail->viewData)->render();
        $this->assertStringContainsString('Maria Silva', $html);
        $this->assertStringContainsString('https://centraldereservascaldas.com/afiliados', $html);
        $this->assertStringContainsString('https://centraldereservascaldas.com/afiliados', $text);
    }

    public function test_admin_controls_affiliate_status_and_stops_clicks_for_excluded_listings(): void
    {
        $id = '575c8054-6646-443c-bf62-07945019a32f';
        $this->authenticateAffiliate($id, 'affiliate@example.test', 'Afiliado Exemplo');
        config(['services.hospeda.owner_admin_emails' => ['admin@example.test']]);
        AffiliateAccount::query()->create(['user_id' => $id, 'full_name' => 'Afiliado Exemplo', 'status' => 'pending']);
        $this->postJson("/api/owner/admin/affiliates/{$id}/status", ['action' => 'reject'])->assertForbidden();
        $this->postJson('/api/owner/admin/affiliate-listings/JQ08G', ['enabled' => false])->assertForbidden();
        config(['services.hospeda.owner_admin_emails' => ['affiliate@example.test']]);
        $this->completeAdminEmailVerification();
        $this->postJson("/api/owner/admin/affiliates/{$id}/status", ['action' => 'reject'])->assertOk();
        $this->postJson("/api/owner/admin/affiliates/{$id}/status", ['action' => 'reactivate'])->assertStatus(409);
        $this->postJson("/api/owner/admin/affiliates/{$id}/status", ['action' => 'reconsider'])->assertOk()->assertJsonPath('status', 'pending');
        AffiliateAccount::query()->whereKey($id)->update(['status' => 'approved', 'referral_code' => str_repeat('A', 40)]);
        $this->postJson("/api/owner/admin/affiliates/{$id}/status", ['action' => 'suspend'])->assertOk();
        $this->getJson('/api/affiliate/dashboard')->assertForbidden();
        $this->postJson("/api/owner/admin/affiliates/{$id}/status", ['action' => 'reactivate'])->assertOk();
        $this->assertDatabaseHas('affiliate_accounts', ['user_id' => $id, 'status' => 'approved', 'referral_code' => str_repeat('A', 40)]);
        $this->mock(StaysAccommodationCatalog::class)->shouldReceive('get')->andReturn(['data' => [['id' => 'JQ08G', 'title' => 'Primeiro'], ['id' => 'OTHER', 'title' => 'Segundo']]]);
        $this->postJson('/api/affiliate/links/JQ08G')->assertOk();
        $existingToken = (string) DB::table('affiliate_short_links')->where('affiliate_user_id', $id)->value('token');
        $this->getJson('/api/affiliate/catalog')->assertJsonCount(2, 'data');
        $this->postJson('/api/owner/admin/affiliate-listings/JQ08G', ['enabled' => false])->assertOk();
        $this->getJson('/api/affiliate/catalog')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', 'OTHER');
        $this->postJson('/api/affiliate/links/JQ08G')->assertNotFound();
        $this->assertNull(app(AffiliateAttributionService::class)->recordClick(request(), $existingToken));
        $this->getJson('/api/owner/admin/affiliate-listings')->assertJsonPath('listings.0.enabled', false);
        $this->postJson('/api/owner/admin/affiliate-listings/JQ08G', ['enabled' => true])->assertOk();
        $this->getJson('/api/affiliate/catalog')->assertJsonCount(2, 'data');
    }

    public function test_affiliate_catalog_and_links_include_eligible_imobsys_properties_without_stays_catalog(): void
    {
        $id = '575c8054-6646-443c-bf62-07945019a32f';
        $this->authenticateAffiliate($id, 'affiliate@example.test', 'Afiliado Exemplo');
        AffiliateAccount::query()->create([
            'user_id' => $id, 'full_name' => 'Afiliado Exemplo', 'nickname' => 'afiliado-exemplo',
            'status' => 'approved', 'commission_basis_points' => 500,
        ]);
        config([
            'services.partner_checkout_sandbox.enabled' => true,
            'services.partner_api.search_fallback_enabled' => true,
            'services.partner_api.base_url' => 'https://partner.example.test',
            'services.partner_api.key' => 'test-key',
        ]);
        $this->mock(StaysAccommodationCatalog::class)->shouldReceive('get')->once()->andReturn(['data' => null]);

        $catalog = $this->getJson('/api/affiliate/catalog')->assertOk();

        $this->assertTrue(collect($catalog->json('data'))->contains(
            static fn (array $listing): bool => ($listing['id'] ?? null) === 'imobsys-crcn-1-1038',
        ));
        $datedLink = $this->postJson('/api/affiliate/links', [
            'destinationUrl' => '/apartamento/parceiro-crcn-1-1038?checkin=2027-05-01&checkout=2027-05-03',
        ])->assertOk()->json('shortUrl');
        $this->postJson('/api/affiliate/links', [
            'destinationUrl' => '/apartamento/parceiro-crcn-invalido',
        ])->assertNotFound();
        $link = $this->postJson('/api/affiliate/links/imobsys-crcn-1-1038')->assertOk();
        $this->postJson('/api/affiliate/links/parceiro-crcn-1-1038')->assertNotFound();
        $this->assertDatabaseHas('affiliate_short_links', [
            'affiliate_user_id' => $id,
            'listing_id' => 'imobsys-crcn-1-1038',
            'status' => 'active',
        ]);

        $this->postJson('/api/affiliate/links', [
            'destinationUrl' => '/apartamento/imobsys-crcn-1-1038',
        ])->assertOk()->assertJsonPath('destinationPath', '/apartamento/imobsys-crcn-1-1038');
        foreach (['2027-05-01', '2027-06-01'] as $checkIn) {
            $checkOut = date('Y-m-d', strtotime($checkIn.' +2 days'));
            $destination = "/apartamento/parceiro-crcn-1-1038?checkin={$checkIn}&checkout={$checkOut}";
            $this->postJson('/api/affiliate/links', ['destinationUrl' => $destination])
                ->assertOk()->assertJsonPath('destinationPath', $destination);
        }
        $this->assertDatabaseCount('affiliate_short_links', 3);
        $this->assertSame(3, DB::table('affiliate_short_links')->where('listing_id', 'imobsys-crcn-1-1038')->count());
        $this->assertNotSame($datedLink, $link->json('shortUrl'));
    }

    public function test_affiliate_catalog_combines_simulated_stays_and_enabled_imobsys_inventory(): void
    {
        $id = '575c8054-6646-443c-bf62-07945019a32f';
        $this->authenticateAffiliate($id, 'affiliate@example.test', 'Afiliado Exemplo');
        AffiliateAccount::query()->create([
            'user_id' => $id, 'full_name' => 'Afiliado Exemplo', 'nickname' => 'afiliado-exemplo',
            'status' => 'approved', 'commission_basis_points' => 500,
        ]);
        config([
            'services.stays_simulator.enabled' => true,
            'services.partner_checkout_sandbox.enabled' => true,
            'services.partner_api.search_fallback_enabled' => true,
            'services.partner_api.base_url' => 'https://partner.example.test',
            'services.partner_api.key' => 'test-key',
            'database.connections.stays_simulator.database' => ':memory:',
        ]);
        DB::purge('stays_simulator');
        Artisan::call('migrate', [
            '--database' => 'stays_simulator',
            '--path' => 'database/migrations/stays_simulator',
            '--force' => true,
        ]);
        app(StaysSimulatorSeeder::class)->run();
        $this->mock(StaysAccommodationCatalog::class)->shouldReceive('get')->never();

        $this->getJson('/api/affiliate/catalog')->assertOk()
            ->assertJsonFragment(['id' => 'JQ08G'])
            ->assertJsonFragment(['id' => 'imobsys-crcn-1-1038']);
    }

    public function test_admin_can_navigate_all_affiliates_beyond_the_first_page(): void
    {
        $id = '575c8054-6646-443c-bf62-07945019a32f';
        $this->authenticateAffiliate($id, 'admin@example.test', 'Admin Exemplo');
        config(['services.hospeda.owner_admin_emails' => ['admin@example.test']]);
        $this->completeAdminEmailVerification();
        foreach (range(1, 51) as $index) {
            AffiliateAccount::query()->create(['user_id' => sprintf('00000000-0000-4000-8000-%012d', $index), 'full_name' => 'Pessoa '.sprintf('%03d', $index), 'status' => 'pending']);
        }
        $this->getJson('/api/owner/admin/affiliates?page=1')->assertOk()->assertJsonCount(50, 'accounts')->assertJsonPath('hasMore', true);
        $this->getJson('/api/owner/admin/affiliates?page=2')->assertOk()->assertJsonCount(1, 'accounts')->assertJsonPath('hasMore', false);
        $this->getJson('/api/owner/admin/affiliates?page=0')->assertUnprocessable();
        auth()->logout();
        $this->getJson('/api/owner/admin/affiliates?page=2')->assertUnauthorized();
    }

    public function test_reservation_pages_are_complete_and_isolated_by_affiliate(): void
    {
        $id = '575c8054-6646-443c-bf62-07945019a32f';
        $this->authenticateAffiliate($id, 'admin@example.test', 'Admin Exemplo');
        $other = '6c2b1b31-c76e-4881-b11e-38f7d551b7a0';
        config(['services.hospeda.owner_admin_emails' => ['admin@example.test']]);
        $this->completeAdminEmailVerification();
        foreach ([$id, $other] as $affiliate) {
            AffiliateAccount::query()->create(['user_id' => $affiliate, 'full_name' => 'Afiliado Exemplo', 'status' => 'approved']);
        }
        foreach (range(1, 52) as $index) {
            $order = sprintf('00000000-0000-4000-9000-%012d', $index);
            DB::table('direct_booking_orders')->insert(['id' => $order, 'idempotency_key' => 'page-key-'.$index, 'request_fingerprint' => str_repeat('a', 64), 'listing_id' => 'listing-'.$index, 'stays_listing_id' => 'stays-'.$index, 'check_in' => '2027-01-01', 'check_out' => '2027-01-02', 'guests' => '[]', 'guest_name' => 'Guest Private', 'guest_email' => 'private@example.test', 'guest_phone' => '1234567890', 'quote_total' => '100.00', 'currency' => 'BRL', 'quote_snapshot' => '{}', 'accepted_terms_version' => 'v1', 'accepted_terms_snapshot' => '{}', 'terms_accepted_at' => now(), 'operational_events' => '[]', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('affiliate_conversions')->insert(['affiliate_user_id' => $index === 52 ? $other : $id, 'direct_booking_order_id' => $order, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->getJson('/api/affiliate/dashboard?page=1')->assertOk()->assertJsonCount(50, 'conversions')->assertJsonPath('hasMore', true)->assertDontSee('private@example.test')->assertDontSee('listing-52');
        $this->getJson('/api/affiliate/dashboard?page=2')->assertOk()->assertJsonCount(1, 'conversions')->assertJsonPath('hasMore', false)->assertDontSee('listing-52');
        $this->getJson('/api/owner/admin/affiliate-commissions?page=1')->assertOk()->assertJsonCount(50, 'commissions')->assertJsonPath('hasMore', true);
        $this->getJson('/api/owner/admin/affiliate-commissions?page=2')->assertOk()->assertJsonCount(2, 'commissions')->assertJsonPath('hasMore', false);
    }

    public function test_dashboard_requires_approval_and_only_shows_the_affiliates_own_conversions(): void
    {
        $id = '575c8054-6646-443c-bf62-07945019a32f';
        $this->authenticateAffiliate($id, 'affiliate@example.test', 'Afiliado Exemplo');
        $other = '6c2b1b31-c76e-4881-b11e-38f7d551b7a0';
        AffiliateAccount::query()->create(['user_id' => $id, 'full_name' => 'Afiliado Exemplo', 'status' => 'pending']);
        AffiliateAccount::query()->create(['user_id' => $other, 'full_name' => 'Outro Afiliado', 'status' => 'approved']);
        $this->getJson('/api/affiliate/dashboard')->assertForbidden();
        AffiliateAccount::query()->whereKey($id)->update(['status' => 'approved']);
        foreach ([$id, $other] as $index => $affiliate) {
            $order = $index === 0 ? '62f03c01-e16a-4acf-817e-88f54cc62201' : '62f03c01-e16a-4acf-817e-88f54cc62202';
            DB::table('direct_booking_orders')->insert([
                'id' => $order, 'idempotency_key' => 'key-'.$index, 'request_fingerprint' => str_repeat('a', 64),
                'listing_id' => 'listing-'.$index, 'stays_listing_id' => 'stays-'.$index,
                'check_in' => '2027-01-01', 'check_out' => '2027-01-02', 'guests' => '[]',
                'guest_name' => 'Guest Private', 'guest_email' => 'private@example.test', 'guest_phone' => '1234567890',
                'quote_total' => '100.00', 'currency' => 'BRL', 'quote_snapshot' => '{}',
                'accepted_terms_version' => 'v1', 'accepted_terms_snapshot' => '{}', 'terms_accepted_at' => now(),
                'operational_events' => '[]', 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('affiliate_conversions')->insert(['affiliate_user_id' => $affiliate, 'direct_booking_order_id' => $order,
                'commission_basis_points' => 350, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->getJson('/api/affiliate/dashboard')->assertOk()
            ->assertJsonCount(1, 'conversions')->assertJsonPath('conversions.0.listing_id', 'listing-0')
            ->assertJsonPath('conversions.0.commission_status', 'pending')->assertDontSee('private@example.test');
        $conversionId = DB::table('affiliate_conversions')->where('affiliate_user_id', $id)->value('id');
        config(['services.hospeda.owner_admin_emails' => ['admin@example.test']]);
        $approval = ['amountCents' => 1, 'reason' => 'Reserva validada pela equipe.'];
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversionId}/approve", $approval)->assertForbidden();
        $this->getJson("/api/owner/admin/affiliate-commissions/{$conversionId}/reconciliation")->assertForbidden();
        config(['services.hospeda.owner_admin_emails' => ['affiliate@example.test']]);
        $this->completeAdminEmailVerification();
        $this->getJson("/api/owner/admin/affiliate-commissions/{$conversionId}/reconciliation")
            ->assertOk()->assertJsonPath('status', 'review_required')
            ->assertJsonPath('reasons.0', 'reservation_reference_missing')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson('/api/owner/admin/affiliate-commissions/999999/reconciliation')->assertNotFound();
        $this->travel(2)->minutes();
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversionId}/approve", ['amountCents' => 5000])->assertUnprocessable();
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversionId}/approve", $approval)->assertStatus(409);
        DB::table('direct_booking_orders')->where('id', '62f03c01-e16a-4acf-817e-88f54cc62201')
            ->update(['status' => 'confirmado', 'reservation_status' => 'booked', 'check_in' => now()->subDays(2)->toDateString(),
                'check_out' => now()->subDay()->toDateString(), 'payment_status' => 'approved']);
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversionId}/approve", $approval)->assertStatus(409);
        $this->getJson("/api/owner/admin/affiliate-commissions/{$conversionId}/events")
            ->assertOk()->assertJsonPath('events.1.type', 'approval_blocked')
            ->assertJsonPath('events.1.evidence.reasons.0', 'stay_not_completed');
        DB::table('direct_booking_orders')->where('id', '62f03c01-e16a-4acf-817e-88f54cc62201')
            ->update(['status' => 'concluido', 'check_out' => now()->toDateString()]);
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversionId}/approve", $approval)->assertStatus(409);
        $this->getJson("/api/owner/admin/affiliate-commissions/{$conversionId}/events")
            ->assertJsonPath('events.2.evidence.reasons.0', 'checkout_not_elapsed');
        DB::table('direct_booking_orders')->where('id', '62f03c01-e16a-4acf-817e-88f54cc62201')
            ->update(['check_out' => now()->subDay()->toDateString()]);
        config(['services.stays.affiliate_sync_enabled' => true]);
        $booking = DB::table('direct_booking_orders')->where('id', '62f03c01-e16a-4acf-817e-88f54cc62201')->first();
        DB::table('affiliate_stays_syncs')->insert(['direct_booking_order_id' => $booking->id, 'state' => 'matched', 'reservation_status' => 'booked', 'payment_state' => 'verified', 'order_updated_at' => $booking->updated_at, 'checked_at' => now()->addSecond(), 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversionId}/confirm-stay", $approval)->assertOk();
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversionId}/approve", $approval)->assertOk();
        $this->getJson("/api/owner/admin/affiliate-commissions/{$conversionId}/events")
            ->assertJsonPath('events.4.type', 'approved')
            ->assertJsonPath('events.4.evidence.reason', 'Reserva validada pela equipe.')
            ->assertJsonPath('events.4.evidence.calculated_amount_cents', 350);
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversionId}/approve", $approval)->assertStatus(409);
        $this->getJson('/api/affiliate/dashboard')->assertJsonPath('conversions.0.approved_amount_cents', 350);
        DB::table('direct_booking_orders')->where('id', '62f03c01-e16a-4acf-817e-88f54cc62201')
            ->update(['status' => 'reembolsado', 'payment_status' => 'refunded']);
        $this->getJson('/api/affiliate/dashboard')
            ->assertJsonPath('conversions.0.commission_status', 'review')
            ->assertJsonPath('conversions.0.approved_amount_cents', null);
        $this->travel(2)->minutes();
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversionId}/mark-paid", ['paymentReference' => 'pix-123'])
            ->assertStatus(409)->assertJsonPath('code', 'affiliate_payouts_disabled');
        $this->assertDatabaseHas('affiliate_commission_events', [
            'affiliate_conversion_id' => $conversionId,
            'event_type' => 'payment_blocked',
        ]);
        DB::table('direct_booking_orders')->where('id', '62f03c01-e16a-4acf-817e-88f54cc62201')
            ->update(['status' => 'concluido', 'reservation_status' => 'booked', 'check_in' => now()->subDays(2)->toDateString(),
                'check_out' => now()->subDay()->toDateString(), 'payment_status' => 'approved']);
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversionId}/mark-paid", [])->assertUnprocessable();
        config(['services.hospeda.affiliate_payouts_enabled' => true, 'services.stays.affiliate_sync_enabled' => false]);
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversionId}/mark-paid", ['paymentReference' => 'pix-123'])->assertStatus(409);
        config(['services.stays.affiliate_sync_enabled' => true]);
        $booking = DB::table('direct_booking_orders')->where('id', '62f03c01-e16a-4acf-817e-88f54cc62201')->first();
        DB::table('affiliate_stays_syncs')->where('direct_booking_order_id', $booking->id)->update(['state' => 'matched', 'reservation_status' => 'booked', 'payment_state' => 'verified', 'order_updated_at' => $booking->updated_at, 'checked_at' => now()->addSecond(), 'updated_at' => now()]);
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversionId}/confirm-stay", ['reason' => 'Saída confirmada pela recepção.'])->assertOk();
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversionId}/mark-paid", ['paymentReference' => 'pix-123'])->assertOk();
        $this->postJson("/api/owner/admin/affiliate-commissions/{$conversionId}/mark-paid", ['paymentReference' => 'pix-123'])->assertStatus(409);
        $this->assertDatabaseHas('affiliate_conversions', ['id' => $conversionId, 'status' => 'paid', 'payment_reference' => 'pix-123']);
    }

    private function authenticateAffiliate(string $id, string $email, string $name): User
    {
        $user = User::factory()->create(['email' => $email, 'name' => $name]);
        $user->forceFill(['identity_uuid' => $id])->save();
        $this->actingAs($user);

        return $user;
    }
}
