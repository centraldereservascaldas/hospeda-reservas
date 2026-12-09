<?php

namespace Tests\Feature;

use App\Enums\DirectBookingOrderStatus;
use App\Models\DirectBookingOrder;
use App\Models\DirectBookingPaymentAttempt;
use App\Models\User;
use App\Notifications\AdminLoginCodeNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_login_code_notification_renders_for_on_demand_recipient_without_a_name(): void
    {
        $notification = new AdminLoginCodeNotification('123456');

        $html = $notification->toMail(new AnonymousNotifiable)->render();

        self::assertStringContainsString('Olá!', $html);
        self::assertStringContainsString('123456', $html);
    }

    public function test_team_login_requires_a_mail_code_with_expiry_attempt_limit_and_session_regeneration(): void
    {
        Notification::fake();
        config(['services.hospeda.owner_admin_emails' => ['admin@example.test']]);
        $admin = User::factory()->create(['name' => 'Admin Central', 'email' => 'admin@example.test']);
        $originalSession = session()->getId();

        $this->postJson('/api/auth/login', ['email' => $admin->email, 'password' => 'password'])
            ->assertOk()->assertJsonPath('requiresEmailVerification', true)->assertDontSee($admin->email);
        $this->getJson('/api/auth/user')->assertUnauthorized();
        $this->getJson('/api/admin/session')->assertUnauthorized();
        Notification::assertSentOnDemand(AdminLoginCodeNotification::class);

        $notification = Notification::sent(new AnonymousNotifiable, AdminLoginCodeNotification::class)->first();
        self::assertNotNull($notification);
        $code = $notification->code;
        self::assertContains($code, $notification->toMail($admin)->introLines);
        self::assertMatchesRegularExpression('/^\d{6}$/', $code);

        $this->postJson('/api/auth/admin/email-code', ['code' => '000000'])->assertUnprocessable();
        $this->getJson('/api/auth/user')->assertUnauthorized();
        $this->getJson('/api/admin/session')->assertUnauthorized();
        $this->postJson('/api/auth/admin/email-code', ['code' => $code])->assertOk()->assertJsonPath('success', true);
        $this->postJson('/api/auth/admin/email-code', ['code' => $code])->assertUnprocessable();
        self::assertNotSame($originalSession, session()->getId());
        $this->getJson('/api/admin/session')->assertOk()->assertJsonPath('profile.legacyAdmin', true);
        $this->postJson('/api/auth/logout')->assertOk();
        $this->getJson('/api/admin/session')->assertUnauthorized();
    }

    public function test_a_regular_verified_user_keeps_the_existing_password_login(): void
    {
        $user = User::factory()->create(['email' => 'guest@example.test']);
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])
            ->assertOk()->assertJsonMissingPath('requiresEmailVerification');
    }

    public function test_admin_email_code_cannot_be_used_after_five_failed_attempts(): void
    {
        Notification::fake();
        config(['services.hospeda.owner_admin_emails' => ['admin@example.test']]);
        $admin = User::factory()->create(['email' => 'admin@example.test']);
        $this->postJson('/api/auth/login', ['email' => $admin->email, 'password' => 'password'])->assertOk();
        $notification = Notification::sent(new AnonymousNotifiable, AdminLoginCodeNotification::class)->first();
        self::assertNotNull($notification);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/auth/admin/email-code', ['code' => '000000'])->assertUnprocessable();
        }
        $this->postJson('/api/auth/admin/email-code', ['code' => $notification->code])->assertUnprocessable();
        $this->getJson('/api/admin/session')->assertUnauthorized();
    }

    public function test_admin_email_code_expires_after_ten_minutes(): void
    {
        Notification::fake();
        config(['services.hospeda.owner_admin_emails' => ['admin@example.test']]);
        $admin = User::factory()->create(['email' => 'admin@example.test']);
        $this->postJson('/api/auth/login', ['email' => $admin->email, 'password' => 'password'])->assertOk();
        $notification = Notification::sent(new AnonymousNotifiable, AdminLoginCodeNotification::class)->first();
        self::assertNotNull($notification);

        $this->travel(11)->minutes();
        $this->postJson('/api/auth/admin/email-code', ['code' => $notification->code])->assertUnprocessable();
        $this->getJson('/api/admin/session')->assertUnauthorized();
    }

    public function test_admin_can_request_a_replacement_email_code_before_authentication(): void
    {
        Notification::fake();
        config(['services.hospeda.owner_admin_emails' => ['admin@example.test']]);
        $admin = User::factory()->create(['email' => 'admin@example.test']);
        $this->postJson('/api/auth/login', ['email' => $admin->email, 'password' => 'password'])->assertOk();
        $first = Notification::sent(new AnonymousNotifiable, AdminLoginCodeNotification::class)->first();
        self::assertNotNull($first);

        $this->postJson('/api/auth/admin/email-code/resend')->assertOk()->assertJsonPath('success', true);
        $this->postJson('/api/auth/admin/email-code/resend')->assertOk();
        $this->postJson('/api/auth/admin/email-code/resend')->assertTooManyRequests();
        Notification::assertSentOnDemandTimes(AdminLoginCodeNotification::class, 3);
        $replacement = Notification::sent(new AnonymousNotifiable, AdminLoginCodeNotification::class)->last();
        self::assertNotNull($replacement);
        $this->postJson('/api/auth/admin/email-code', ['code' => $first->code])->assertUnprocessable();
        $this->postJson('/api/auth/admin/email-code', ['code' => $replacement->code])->assertOk();
        $this->getJson('/api/admin/session')->assertOk();
    }

    public function test_legacy_owner_admin_status_also_requires_email_verification(): void
    {
        config(['services.hospeda.owner_admin_emails' => ['admin@example.test']]);
        $admin = User::factory()->create(['email' => 'admin@example.test']);

        Auth::guard('web')->setUser($admin);

        $this->getJson('/api/owner/admin/status')->assertForbidden()
            ->assertJsonPath('code', 'admin_email_verification_required');
    }

    public function test_panel_is_private_and_a_custom_profile_cannot_grant_itself_admin_privileges(): void
    {
        $finance = User::factory()->create(['name' => 'Financeiro Hospeda']);
        $this->getJson('/api/admin/session')->assertUnauthorized();
        $this->actingAs($finance)->getJson('/api/admin/session')->assertForbidden();
        $this->getJson('/api/admin/transactions')->assertForbidden();

        $super = $this->admin();
        $this->getJson('/api/admin/session')->assertOk()->assertJsonPath('profile.legacyAdmin', true)
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->postJson('/api/admin/profiles', ['name' => 'Escalada', 'permissions' => ['equipe']])->assertUnprocessable();
        $this->postJson('/api/admin/profiles', ['name' => 'Sem leitura', 'permissions' => ['conteudo']])->assertUnprocessable();
        $profile = $this->postJson('/api/admin/profiles', ['name' => 'Financeiro', 'permissions' => ['financeiro']])->assertCreated()->json('id');
        $this->putJson('/api/admin/members', ['email' => $finance->email, 'profileId' => $profile])->assertOk();

        $this->actingAs($finance);
        $this->getJson('/api/admin/session')->assertOk()->assertJsonPath('profile.permissions', ['financeiro']);
        $this->getJson('/api/admin/transactions')->assertOk();
        $this->getJson('/api/admin/account-movements')->assertOk();
        $this->getJson('/api/admin/catalog')->assertForbidden();
        $this->getJson('/api/admin/profiles')->assertForbidden();
        $this->postJson('/api/admin/profiles', ['name' => 'Outro', 'permissions' => ['financeiro']])->assertForbidden();

        $this->actingAs($super)->putJson('/api/admin/members', ['email' => $finance->email, 'profileId' => null])->assertOk();
        $this->getJson('/api/admin/audit')->assertOk()->assertJsonPath('items.0.action', 'perfil_revogado');
        $this->actingAs($finance)->getJson('/api/admin/transactions')->assertForbidden();
    }

    public function test_payment_attempts_keep_gateway_reservation_and_campaign_separate_from_account_settlement(): void
    {
        $this->admin();
        $order = $this->order(['marketing_attribution' => ['lastTouch' => ['values' => ['utm_campaign' => 'Termas Inverno', 'utm_medium' => 'cpc', 'gclid' => 'não exibir']]]]);
        $paid = $this->attempt($order, 'approved', 'PAY-123');
        $expired = $this->attempt($order, 'expired', 'PAY-124');
        $order->update(['gateway_payment_id' => 'PAY-123']);
        DB::table('direct_booking_stays_actions')->insert([
            'id' => (string) Str::uuid(), 'direct_booking_order_id' => $order->id, 'action_type' => 'register_payment',
            'status' => 'succeeded', 'request_snapshot' => '{}', 'idempotency_key' => (string) Str::uuid(), 'attempt_count' => 1,
        ]);

        $this->getJson('/api/admin/transactions?provider=mercadopago&source=campaign&status=approved&q=Termas')
            ->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.id', $paid->id)
            ->assertJsonPath('items.0.reservationId', $order->stays_reservation_id)->assertJsonPath('items.0.attribution.campaign', 'Termas Inverno')
            ->assertDontSee('gclid')->assertDontSee($order->guest_email);
        $this->getJson('/api/admin/transactions/'.$paid->id)
            ->assertOk()->assertJsonPath('item.staysAccounting', 'succeeded')->assertJsonPath('item.settlement', 'unavailable');
        $this->getJson('/api/admin/transactions/'.$expired->id)->assertOk()->assertJsonPath('item.staysAccounting', null);
        $this->getJson('/api/admin/reservations?q='.$order->stays_reservation_id)->assertOk()->assertJsonCount(1, 'items');
    }

    public function test_account_movements_only_return_approved_columns_and_link_exact_merchant_references(): void
    {
        $this->admin();
        $order = $this->order(['gateway_provider' => 'mercadopago_qr_orders']);
        config(['services.mercadopago_site_pix.access_token' => 'test-report-token']);
        Http::preventStrayRequests();
        Http::fake([
            'https://api.mercadopago.com/v1/account/settlement_report/search*' => Http::response(['results' => [
                ['status' => 'processed', 'file_name' => 'settlement-report-demo.csv', 'begin_date' => '2026-12-01T00:00:00Z', 'end_date' => '2026-12-03T23:59:59Z'],
            ]]),
            'https://api.mercadopago.com/v1/account/settlement_report/settlement-report-demo.csv' => Http::response(
                "TRANSACTION_TYPE;EXTERNAL_REFERENCE;SOURCE_ID;SETTLEMENT_NET_AMOUNT;SETTLEMENT_CURRENCY;PRIVATE_COLUMN\nSETTLEMENT;".$order->id.";MP-225;100.00;BRL;not-public\nWITHDRAWAL;;MP-280;-80.00;BRL;not-public"
            ),
        ]);
        $this->getJson('/api/admin/account-movements')->assertOk()->assertJsonPath('state', 'ready')
            ->assertJsonCount(2, 'items')->assertJsonPath('items.0.reservationId', $order->stays_reservation_id)
            ->assertJsonPath('items.1.reservationId', null)->assertDontSee('not-public');
        Http::assertSentCount(2);
    }

    public function test_site_metrics_replay_is_deduplicated_and_identifiers_are_not_stored_in_clear_text(): void
    {
        $visitor = (string) Str::uuid();
        $session = (string) Str::uuid();
        $event = ['id' => $session, 'visitor' => $visitor, 'session' => $session, 'event' => 'visit'];
        $this->postJson('/api/metrics/events', $event)->assertNoContent();
        $this->postJson('/api/metrics/events', $event)->assertNoContent();
        $this->postJson('/api/metrics/events', ['id' => (string) Str::uuid(), 'visitor' => $visitor, 'session' => $session, 'event' => 'view_item', 'listingId' => 'ST01A'])->assertNoContent();
        $this->assertDatabaseCount('hospeda_site_events', 2);
        $this->assertDatabaseMissing('hospeda_site_events', ['visitor' => $visitor]);
        $this->getJson('/api/admin/metrics')->assertUnauthorized();

        $this->admin();
        $this->getJson('/api/admin/metrics?days=7')->assertOk()->assertJsonPath('sessions', 1)
            ->assertJsonPath('metrics.visit', 1)->assertJsonPath('metrics.view_item', 1)->assertJsonPath('ranking.0.id', 'ST01A');
    }

    public function test_only_a_verified_stay_can_be_reviewed_and_only_published_reviews_are_public(): void
    {
        $guest = User::factory()->create(['name' => 'Pessoa Hóspede']);
        $order = $this->order(['guest_email' => $guest->email, 'status' => DirectBookingOrderStatus::Concluido,
            'check_in' => now()->subDays(7)->toDateString(), 'check_out' => now()->subDays(3)->toDateString(),
            'payment_status' => 'approved']);
        $request = '/api/my-direct-booking-orders/'.$order->public_reference.'/review';
        $public = '/api/public/accommodations/ST01A/reviews';
        $payload = ['rating' => 5, 'body' => 'Boa estadia no apartamento.'];
        $this->actingAs(User::factory()->create(['name' => 'Outra Pessoa']))->postJson($request, $payload)->assertNotFound();
        $this->actingAs($guest)->postJson($request, $payload)->assertCreated();
        $this->postJson($request, $payload)->assertConflict();
        $this->getJson($public)->assertOk()->assertJsonPath('count', 0);

        $this->admin();
        $review = $this->getJson('/api/admin/reviews')->assertOk()->json('items.0.id');
        $this->patchJson('/api/admin/reviews/'.$review, ['status' => 'published'])->assertOk();
        $this->getJson($public)->assertOk()->assertJsonPath('count', 1)->assertJsonPath('items.0.body', $payload['body'])->assertDontSee($guest->email);
        $this->getJson('/api/admin/audit')->assertOk()->assertJsonPath('items.0.action', 'avaliacao_published');
        $this->patchJson('/api/admin/reviews/'.$review, ['status' => 'hidden'])->assertOk();
        $this->getJson($public)->assertOk()->assertJsonPath('count', 0);
    }

    public function test_stays_reservations_link_the_internal_id_and_exclude_guest_data(): void
    {
        $this->admin();
        $this->order(['stays_reservation_id' => 'stays-internal-reservation-id', 'reservation_status' => 'confirmed']);
        config(['services.stays.client_id' => 'test-client', 'services.stays.client_secret' => 'test-secret', 'services.stays.base_url' => 'https://stays.example.test/external/v1']);
        Http::preventStrayRequests();
        Http::fake(['https://stays.example.test/external/v1/booking/reservations?*' => Http::response([[
            '_id' => 'stays-internal-reservation-id',
            'id' => 'RV01',
            'checkInDate' => '2026-12-10',
            'checkOutDate' => '2026-12-12',
            'type' => 'booked',
            'guest' => ['email' => 'guest@example.test'],
        ]])]);

        $this->getJson('/api/admin/catalog/listings/ST01A/reservations?from=2026-12-10&to=2026-12-17&page=2')
            ->assertOk()->assertExactJson(['items' => [[
                'id' => 'RV01', 'checkIn' => '2026-12-10', 'checkOut' => '2026-12-12',
                'status' => 'booked', 'localStatus' => 'confirmed',
            ]], 'hasMore' => false]);
        Http::assertSent(function (Request $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $request->method() === 'GET' && $query === [
                'listingId' => 'ST01A', 'from' => '2026-12-10', 'to' => '2026-12-17',
                'dateType' => 'included', 'skip' => '20', 'limit' => '20',
            ];
        });
    }

    public function test_stays_content_publication_preserves_other_languages_and_rejects_concurrent_changes(): void
    {
        $this->admin();
        config(['services.stays.client_id' => 'test-client', 'services.stays.client_secret' => 'test-secret', 'services.stays.base_url' => 'https://stays.example.test/external/v1']);
        $remote = ['_id' => 'stays-object-id', 'id' => 'ST01A', 'status' => 'active',
            '_mstitle' => ['pt_BR' => 'Antigo', 'en_US' => 'Previous'],
            '_mssummary' => ['pt_BR' => 'Antiga descrição', 'en_US' => 'Existing description'], 'images' => []];
        Http::preventStrayRequests();
        Http::fake(['https://stays.example.test/external/v1/content/listings/ST01A' => function (Request $request) use (&$remote) {
            if ($request->method() === 'PATCH') {
                $remote = array_replace($remote, $request->data());
            }

            return Http::response($remote);
        }]);
        $path = '/api/admin/catalog/listings/ST01A';
        $version = $this->getJson($path)->assertOk()->json('item.version');
        $this->postJson($path, ['title' => 'Novo anúncio', 'description' => 'Descrição atualizada', 'version' => $version])
            ->assertOk()->assertJsonPath('item.title', 'Novo anúncio');
        $this->assertSame('Existing description', $remote['_mssummary']['en_US']);
        $this->postJson($path, ['title' => 'Outro', 'description' => 'Concorrente', 'version' => $version])->assertConflict();
        Http::assertSentCount(5);
    }

    public function test_stays_photo_upload_appends_to_the_current_gallery_and_verifies_the_cover(): void
    {
        $this->admin();
        config(['services.stays.client_id' => 'test-client', 'services.stays.client_secret' => 'test-secret', 'services.stays.base_url' => 'https://stays.example.test/external/v1']);
        $remote = ['_id' => 'stays-object-id', 'id' => 'ST01A', '_mstitle' => ['pt_BR' => 'Apartamento'],
            '_mssummary' => ['pt_BR' => 'Descrição'], 'images' => [['_id' => 'photo-original']], '_idmainImage' => 'photo-original'];
        Http::preventStrayRequests();
        Http::fake([
            'https://stays.example.test/external/v1/content/upload-images' => Http::response(['photo-append']),
            'https://stays.example.test/external/v1/content/listings/ST01A' => function (Request $request) use (&$remote) {
                if ($request->method() === 'PATCH') {
                    $remote = array_replace($remote, $request->data());
                }

                return Http::response($remote);
            },
        ]);
        $path = '/api/admin/catalog/listings/ST01A';
        $version = $this->getJson($path)->assertOk()->json('item.version');
        $file = UploadedFile::fake()->createWithContent('galeria.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l2sAAAAASUVORK5CYII='));
        $this->withHeader('Accept', 'application/json')->post($path, ['version' => $version, 'image' => $file, 'cover' => '1'])
            ->assertOk()->assertJsonPath('item.cover', 'photo-append');
        $this->assertSame(['photo-original', 'photo-append'], array_column($remote['images'], '_id'));
        $this->assertDatabaseHas('hospeda_admin_events', ['action' => 'stays_foto_enviada', 'target' => 'ST01A:photo-append']);
    }

    public function test_admin_subdomain_redirects_to_the_workspace_and_does_not_redirect_the_api(): void
    {
        config(['services.hospeda.admin_host' => 'admin.example.test']);
        $this->get('http://admin.example.test/')->assertStatus(302)->assertHeader('Location', '/admin');
        $this->get('https://admin.example.test/')->assertStatus(302)->assertHeader('Location', '/admin');
        $this->getJson('http://admin.example.test/api/admin/session')->assertUnauthorized();
    }

    private function admin(): User
    {
        $user = User::factory()->create(['name' => 'Admin Hospeda']);
        config(['services.hospeda.owner_admin_emails' => [$user->email]]);
        $this->actingAs($user);

        return $user;
    }

    /** @param array<string, mixed> $changes */
    private function order(array $changes = []): DirectBookingOrder
    {
        return DirectBookingOrder::query()->create(array_replace([
            'status' => DirectBookingOrderStatus::Confirmado, 'reservation_status' => 'booked', 'public_reference' => Str::random(40),
            'idempotency_key' => (string) Str::uuid(), 'request_fingerprint' => str_repeat('a', 64),
            'listing_id' => 'ST01A', 'stays_listing_id' => 'ST01A', 'check_in' => '2026-12-16', 'check_out' => '2026-12-18',
            'guests' => [], 'guest_name' => 'Pessoa Hóspede', 'guest_email' => 'guest@example.test', 'guest_phone' => '000000000',
            'quote_total' => '100.00', 'currency' => 'BRL', 'quote_snapshot' => [], 'accepted_terms_version' => 'test',
            'accepted_terms_snapshot' => [], 'terms_accepted_at' => now(), 'stays_reservation_id' => 'RES-'.Str::random(8),
            'operational_events' => [],
        ], $changes));
    }

    private function attempt(DirectBookingOrder $order, string $status, string $paymentId): DirectBookingPaymentAttempt
    {
        return DirectBookingPaymentAttempt::query()->create([
            'direct_booking_order_id' => $order->id, 'idempotency_key' => (string) Str::uuid(),
            'request_fingerprint' => str_repeat('b', 64), 'gateway_provider' => 'mercadopago_qr_orders', 'gateway_payment_id' => $paymentId,
            'payment_method' => 'pix', 'payment_method_id' => 'pix', 'status' => $status, 'amount' => '100.00', 'currency' => 'BRL',
        ]);
    }
}
