<?php

namespace Tests\Feature;

use App\Http\Controllers\AffiliateRedirectController;
use App\Models\AffiliateAccount;
use App\Models\PartnerCheckoutOrder;
use App\Models\User;
use App\Services\AffiliateAttributionService;
use App\Services\StaysAccommodationCatalog;
use App\Services\StaysDiscoveryCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

class AffiliateShortLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_and_legacy_links_redirect_and_record_attribution(): void
    {
        $affiliateId = (string) Str::uuid();
        $this->createAffiliate($affiliateId);
        $legacy = $this->createLink($affiliateId);
        $this->get('/a/'.$legacy)->assertRedirect(config('app.url').'/apartamento/JQ08G');

        DB::table('affiliate_short_links')->where('token', $legacy)->update(['token' => 'Ab12Z']);
        $this->get('/a/Ab12Z')->assertRedirect(config('app.url').'/apartamento/JQ08G');
        $this->assertDatabaseCount('affiliate_clicks', 2);
    }

    public function test_collision_generates_another_code(): void
    {
        $firstAffiliate = (string) Str::uuid();
        $secondAffiliate = (string) Str::uuid();
        $this->createAffiliate($firstAffiliate);
        AffiliateAccount::query()->whereKey($firstAffiliate)->update(['nickname' => 'primeiro-afiliado']);
        $this->createAffiliate($secondAffiliate);
        $existing = $this->createLink($firstAffiliate);
        DB::table('affiliate_short_links')->where('token', $existing)->update(['token' => 'Ab12Z']);
        $this->actingAsVerifiedAffiliate($secondAffiliate);
        $this->mock(StaysAccommodationCatalog::class)->shouldReceive('get')->once()->andReturn([
            'success' => true, 'data' => [['id' => 'JQ08G']],
        ]);
        $codes = ['Ab12Z', 'Cd34X'];
        Str::createRandomStringsUsing(function (int $length) use (&$codes): string {
            return $length === 5 ? array_shift($codes) : substr(bin2hex(random_bytes($length)), 0, $length);
        });
        try {
            $this->postJson('/api/affiliate/links/JQ08G')->assertOk()
                ->assertJsonPath('shortUrl', config('app.url').'/a/Cd34X');
        } finally {
            Str::createRandomStringsNormally();
        }
        $this->assertDatabaseCount('affiliate_short_links', 2);
    }

    public function test_approved_affiliate_can_get_a_stable_short_link_and_record_clicks(): void
    {
        $affiliateId = (string) Str::uuid();
        $this->createAffiliate($affiliateId);
        $this->actingAsVerifiedAffiliate($affiliateId);
        $this->mock(StaysAccommodationCatalog::class)->shouldReceive('get')->twice()->andReturn([
            'success' => true,
            'data' => [['id' => 'JQ08G']],
        ]);
        $this->mock(StaysDiscoveryCatalog::class)->shouldReceive('listing')->andReturn([
            'id' => 'JQ08G', 'slug' => 'imovel', 'name' => 'Imóvel', 'city' => 'Caldas Novas',
            'description' => 'Descrição', 'images' => [], 'indexable' => true,
        ]);

        $this->getJson('/api/affiliate/links/JQ08G')->assertStatus(405);
        $this->assertDatabaseCount('affiliate_short_links', 0);

        $firstLinkResponse = $this->postJson('/api/affiliate/links/JQ08G')
            ->assertOk()
            ->assertJsonPath('nickname', 'afiliado-exemplo');
        $shortUrl = $firstLinkResponse->json('shortUrl');
        $this->assertMatchesRegularExpression('#^'.preg_quote(url('/a/'), '#').'\/[A-Za-z0-9]{5}$#', $shortUrl);
        $token = (string) DB::table('affiliate_short_links')->where('affiliate_user_id', $affiliateId)->value('token');
        $this->assertSame('affiliate.redirect', Route::getRoutes()->match(Request::create('/a/'.$token, 'GET'))->getName());
        $this->assertSame($shortUrl, $this->postJson('/api/affiliate/links/JQ08G')->json('shortUrl'));

        $redirect = (new AffiliateRedirectController)->__invoke(request(), $token, app(AffiliateAttributionService::class));
        $this->assertSame(config('app.url').'/apartamento/JQ08G', $redirect->getTargetUrl());
        $this->assertSame('no-store, private', $redirect->headers->get('Cache-Control'));
        $this->assertSame('no-referrer', $redirect->headers->get('Referrer-Policy'));
        $cookie = $redirect->headers->getCookies()[0];
        $this->assertSame(AffiliateAttributionService::COOKIE_NAME, $cookie->getName());
        $this->assertSame(7 * 24 * 60 * 60, $cookie->getMaxAge());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertDatabaseCount('affiliate_clicks', 1);
        $attribution = DB::table('affiliate_attributions')->where('affiliate_user_id', $affiliateId)->first();
        $this->assertNotNull($attribution);
        $this->assertTrue(Carbon::parse($attribution->expires_at, 'UTC')->equalTo(now()->addDays(7)->startOfSecond()));
    }

    public function test_public_affiliate_urls_ignore_untrusted_host_headers(): void
    {
        config(['app.url' => 'https://centraldereservascaldas.com']);
        $affiliateId = (string) Str::uuid();
        $this->createAffiliate($affiliateId);
        $this->actingAsVerifiedAffiliate($affiliateId);
        $this->mock(StaysAccommodationCatalog::class)->shouldReceive('get')->once()->andReturn([
            'success' => true,
            'data' => [['id' => 'JQ08G']],
        ]);
        $this->mock(StaysDiscoveryCatalog::class)->shouldReceive('listing')->andReturn([
            'id' => 'JQ08G', 'slug' => 'imovel', 'name' => 'Imóvel', 'city' => 'Caldas Novas',
            'description' => 'Descrição', 'images' => [], 'indexable' => true,
        ]);

        $shortUrl = $this->postJson('/api/affiliate/links/JQ08G', [], ['Host' => 'attacker.example'])
            ->assertOk()->json('shortUrl');

        $this->assertStringStartsWith('https://centraldereservascaldas.com/a/', $shortUrl);
        $token = (string) DB::table('affiliate_short_links')->where('affiliate_user_id', $affiliateId)->value('token');
        $redirect = (new AffiliateRedirectController)->__invoke(
            Request::create('http://attacker.example/a/'.$token),
            $token,
            app(AffiliateAttributionService::class),
        );

        $this->assertSame('https://centraldereservascaldas.com/apartamento/JQ08G', $redirect->getTargetUrl());
    }

    public function test_imobsys_short_link_reopens_eligible_property_on_internal_page(): void
    {
        $affiliateId = (string) Str::uuid();
        $this->createAffiliate($affiliateId);
        $this->actingAsVerifiedAffiliate($affiliateId);
        config([
            'services.partner_checkout_sandbox.enabled' => true,
            'services.partner_api.search_fallback_enabled' => true,
            'services.partner_api.base_url' => 'https://partner.example.test',
            'services.partner_api.key' => 'test-key',
        ]);
        $this->mock(StaysAccommodationCatalog::class)->shouldReceive('get')->never();

        $response = $this->postJson('/api/affiliate/links/imobsys-crcn-1-1038')->assertOk();
        $token = (string) DB::table('affiliate_short_links')->where('affiliate_user_id', $affiliateId)->value('token');
        $redirect = (new AffiliateRedirectController)->__invoke(
            Request::create('/a/'.$token),
            $token,
            app(AffiliateAttributionService::class),
        );

        $this->assertSame(config('app.url').'/apartamento/imobsys-crcn-1-1038?canal=afiliado', $redirect->getTargetUrl());
        $this->assertDatabaseHas('affiliate_attributions', [
            'affiliate_user_id' => $affiliateId,
            'listing_id' => 'imobsys-crcn-1-1038',
        ]);
        foreach (['2027-05-01', '2027-06-01'] as $checkIn) {
            $checkOut = date('Y-m-d', strtotime($checkIn.' +2 days'));
            $destination = "/apartamento/parceiro-crcn-1-1038?checkin={$checkIn}&checkout={$checkOut}";
            $destinationResponse = $this->postJson('/api/affiliate/links', ['destinationUrl' => $destination])
                ->assertOk()->assertJsonPath('destinationPath', $destination);
            $destinationToken = basename((string) parse_url($destinationResponse->json('shortUrl'), PHP_URL_PATH));
            $destinationRedirect = (new AffiliateRedirectController)->__invoke(
                Request::create('/a/'.$destinationToken),
                $destinationToken,
                app(AffiliateAttributionService::class),
            );

            $this->assertSame(config('app.url').$destination.'&canal=afiliado', $destinationRedirect->getTargetUrl());
        }
        $this->assertDatabaseCount('affiliate_short_links', 3);
        $this->assertNotSame('', $response->json('shortUrl'));
    }

    public function test_last_valid_click_replaces_the_affiliate_and_restarts_seven_day_window(): void
    {
        $firstAffiliate = (string) Str::uuid();
        $lastAffiliate = (string) Str::uuid();
        $this->createAffiliate($firstAffiliate);
        AffiliateAccount::query()->create([
            'user_id' => $lastAffiliate,
            'full_name' => 'Segundo Afiliado',
            'nickname' => 'segundo-afiliado',
            'status' => 'approved',
            'commission_basis_points' => 500,
        ]);
        $firstToken = $this->createLink($firstAffiliate);
        $lastToken = $this->createLink($lastAffiliate);

        $firstClick = app(AffiliateAttributionService::class)->recordClick(request(), $firstToken);
        $this->assertNotNull($firstClick);
        $this->travel(2)->days();
        $request = request();
        $request->cookies->set(AffiliateAttributionService::COOKIE_NAME, $firstClick['attributionId']);
        $lastClick = app(AffiliateAttributionService::class)->recordClick($request, $lastToken);

        $this->assertSame($firstClick['attributionId'], $lastClick['attributionId']);
        $this->assertDatabaseHas('affiliate_attributions', [
            'id' => $firstClick['attributionId'],
            'affiliate_user_id' => $lastAffiliate,
            'affiliate_short_link_id' => DB::table('affiliate_short_links')->where('token', $lastToken)->value('id'),
        ]);
        $expiresAt = DB::table('affiliate_attributions')->where('id', $firstClick['attributionId'])->value('expires_at');
        $this->assertTrue(Carbon::parse($expiresAt, 'UTC')->equalTo(now()->addDays(7)->startOfSecond()));
        $this->assertDatabaseCount('affiliate_clicks', 2);
    }

    public function test_expired_attribution_and_suspended_or_excluded_links_cannot_receive_conversion(): void
    {
        $affiliateId = (string) Str::uuid();
        $this->createAffiliate($affiliateId);
        $token = $this->createLink($affiliateId);
        $service = app(AffiliateAttributionService::class);
        AffiliateAccount::query()->whereKey($affiliateId)->update(['status' => 'suspended']);
        $this->assertNull($service->recordClick(request(), $token));
        AffiliateAccount::query()->whereKey($affiliateId)->update(['status' => 'approved']);
        $click = $service->recordClick(request(), $token);
        $this->assertNotNull($click);

        $this->travel(8)->days();
        $this->assertFalse($service->recordConversion($click['attributionId'], ['JQ08G'], (string) Str::uuid()));
        $this->assertNull($service->recordClick(request(), 'not-exist0'));

        $this->travelBack();
        DB::table('affiliate_listing_exclusions')->insert(['listing_id' => 'JQ08G', 'updated_by' => $affiliateId, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertNull($service->recordClick(request(), $token));
        $this->assertDatabaseCount('affiliate_clicks', 1);
    }

    public function test_attribution_expires_exactly_seven_days_after_the_click(): void
    {
        $affiliateId = (string) Str::uuid();
        $this->createAffiliate($affiliateId);
        $token = $this->createLink($affiliateId);
        $click = app(AffiliateAttributionService::class)->recordClick(request(), $token);
        $this->assertNotNull($click);

        $this->travel(7)->days();
        $this->travel(-1)->seconds();
        $this->assertTrue(Carbon::parse(DB::table('affiliate_attributions')->where('id', $click['attributionId'])->value('expires_at'), 'UTC')->isFuture());
        $this->travel(1)->seconds();
        $this->assertFalse(Carbon::parse(DB::table('affiliate_attributions')->where('id', $click['attributionId'])->value('expires_at'), 'UTC')->isFuture());
    }

    public function test_eligible_partner_order_conversion_is_idempotent_and_snapshots_charged_total(): void
    {
        $affiliateId = (string) Str::uuid();
        $this->createAffiliate($affiliateId);
        $listingId = 'imobsys-crcn-2-663';
        $linkId = (string) Str::uuid();
        $token = Str::random(24);
        DB::table('affiliate_short_links')->insert([
            'id' => $linkId,
            'affiliate_user_id' => $affiliateId,
            'token' => $token,
            'listing_id' => $listingId,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $click = app(AffiliateAttributionService::class)->recordClick(request(), $token);
        $order = PartnerCheckoutOrder::create([
            'public_reference' => Str::random(40),
            'supplier_property_id' => $listingId,
            'check_in' => now()->addDays(30)->toDateString(),
            'check_out' => now()->addDays(32)->toDateString(),
            'guests' => 2,
            'base_cents' => 50000,
            'payment_cents' => 53350,
            'currency' => 'BRL',
            'status' => 'quoted',
            'merchant_order_id' => Str::random(25),
            'payment_method' => 'card',
            'reservation_idempotency_key' => Str::random(48),
            'encrypted_customer' => ['fullName' => 'Pessoa Teste'],
        ]);

        $service = app(AffiliateAttributionService::class);
        $this->assertTrue($service->recordPartnerConversion($click['attributionId'], $listingId, $order->id));
        $this->assertTrue($service->recordPartnerConversion($click['attributionId'], $listingId, $order->id));

        $this->assertDatabaseCount('affiliate_conversions', 1);
        $this->assertDatabaseHas('affiliate_conversions', [
            'affiliate_user_id' => $affiliateId,
            'direct_booking_order_id' => null,
            'partner_checkout_order_id' => $order->id,
            'affiliate_attribution_id' => $click['attributionId'],
            'commission_basis_points' => 350,
            'commission_base_cents' => 53350,
            'status' => 'pending',
            'approved_amount_cents' => null,
        ]);

        try {
            (require database_path('migrations/2026_12_07_130000_link_partner_orders_to_affiliate_conversions.php'))->down();
            $this->fail('Migration rollback must preserve partner conversion history.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Partner affiliate conversions exist; migration rollback would discard attribution history.', $exception->getMessage());
            $this->assertDatabaseCount('affiliate_conversions', 1);
        }
    }

    public function test_production_attribution_cookie_is_secure(): void
    {
        $affiliateId = (string) Str::uuid();
        $this->createAffiliate($affiliateId);
        $token = $this->createLink($affiliateId);
        $this->app->detectEnvironment(fn (): string => 'production');

        $response = (new AffiliateRedirectController)->__invoke(request(), $token, app(AffiliateAttributionService::class));

        $this->assertTrue($response->headers->getCookies()[0]->isSecure());
    }

    private function createAffiliate(string $id): void
    {
        AffiliateAccount::query()->create([
            'user_id' => $id,
            'full_name' => 'Afiliado Exemplo',
            'nickname' => 'afiliado-exemplo',
            'status' => 'approved',
            'commission_basis_points' => 500,
        ]);
    }

    private function createLink(string $affiliateId): string
    {
        $token = Str::random(24);
        DB::table('affiliate_short_links')->insert([
            'id' => (string) Str::uuid(),
            'affiliate_user_id' => $affiliateId,
            'token' => $token,
            'listing_id' => 'JQ08G',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $token;
    }

    private function actingAsVerifiedAffiliate(string $id): void
    {
        $user = User::factory()->create(['email' => 'affiliate@example.test', 'name' => 'Afiliado Exemplo']);
        $user->forceFill(['identity_uuid' => $id])->save();
        $this->actingAs($user);
    }
}
