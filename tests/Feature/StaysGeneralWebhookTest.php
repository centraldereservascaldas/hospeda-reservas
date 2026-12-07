<?php

namespace Tests\Feature;

use App\Jobs\RefreshStaysAccommodationCatalog;
use App\Services\StaysCalendarService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use OpenSSLAsymmetricKey;
use Tests\TestCase;

class StaysGeneralWebhookTest extends TestCase
{
    use RefreshDatabase;

    private OpenSSLAsymmetricKey $key;

    protected function setUp(): void
    {
        parent::setUp();
        $this->key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        config(['services.stays.webhook_enabled' => true, 'services.stays.client_id' => 'test-client',
            'services.stays.webhook_public_key_base64' => base64_encode(openssl_pkey_get_details($this->key)['key'])]);
    }

    public function test_verified_event_is_deduplicated_and_invalidates_inventory_without_storing_payload(): void
    {
        $event = ['action' => 'calendar.restrictions.modified', '_dt' => '2026-12-07T12:00:00Z', 'payload' => ['_idlisting' => 'listing-1', 'name' => 'private']];
        $this->sendSigned($event)->assertOk()->assertJsonPath('succeed', true);
        $this->sendSigned($event)->assertOk();
        $this->assertDatabaseCount('stays_webhook_events', 1);
        $this->assertStringNotContainsString('private', json_encode(DB::table('stays_webhook_events')->first()));
        $this->mock(StaysCalendarService::class)->shouldReceive('invalidateAll')->once();
        $this->artisan('stays:process-general-webhooks')->assertSuccessful();
        $this->assertDatabaseHas('stays_webhook_events', ['action' => 'calendar.restrictions.modified', 'state' => 'processed', 'attempts' => 1]);
    }

    public function test_listing_event_queues_catalog_refresh(): void
    {
        Bus::fake();
        $this->sendSigned(['action' => 'listing.modified', '_dt' => '2026-12-07T12:00:00Z', 'payload' => ['_id' => 'listing-1']])->assertOk();
        $this->mock(StaysCalendarService::class)->shouldReceive('invalidateAll')->once();
        $this->artisan('stays:process-general-webhooks')->assertSuccessful();
        Bus::assertDispatched(RefreshStaysAccommodationCatalog::class);
    }

    public function test_reservation_event_works_when_affiliate_sync_is_disabled(): void
    {
        config(['services.stays.affiliate_sync_enabled' => false]);
        $this->sendSigned(['action' => 'reservation.modified', '_dt' => '2026-12-07T12:00:00Z', 'payload' => ['_id' => 'reservation-1']])->assertOk();
        $this->assertDatabaseHas('stays_webhook_events', ['action' => 'reservation.modified', 'state' => 'pending']);
        $this->assertDatabaseCount('affiliate_stays_webhooks', 0);
    }

    public function test_unknown_events_are_ignored_and_signatures_and_feature_flag_are_enforced(): void
    {
        $event = ['action' => 'client.modified', '_dt' => '2026-12-07T12:00:00Z', 'payload' => ['_id' => 'client-1', 'email' => 'private@example.test']];
        config(['services.stays.webhook_enabled' => false]);
        $this->sendSigned($event)->assertStatus(503);
        config(['services.stays.webhook_enabled' => true]);
        $this->postJson('/api/webhooks/stays', $event, ['x-stays-client-id' => 'wrong', 'x-stays-signature' => 'bad'])->assertUnauthorized();
        $this->sendSigned($event)->assertOk();
        $this->assertDatabaseHas('stays_webhook_events', ['action' => 'client.modified', 'state' => 'ignored']);
        $this->assertStringNotContainsString('private@example.test', json_encode(DB::table('stays_webhook_events')->first()));
    }

    public function test_processing_failure_is_retried(): void
    {
        $this->sendSigned(['action' => 'calendar.rates.modified', '_dt' => '2026-12-07T12:00:00Z', 'payload' => ['_idlisting' => 'listing-1']])->assertOk();
        $attempt = 0;
        $this->mock(StaysCalendarService::class)->shouldReceive('invalidateAll')->twice()->andReturnUsing(function () use (&$attempt): void {
            if (++$attempt === 1) {
                throw new \RuntimeException('private error');
            }
        });
        $this->artisan('stays:process-general-webhooks')->assertSuccessful();
        $this->assertDatabaseHas('stays_webhook_events', ['state' => 'pending', 'attempts' => 1, 'last_error' => 'processing_failed']);
        $this->travel(3)->minutes();
        $this->artisan('stays:process-general-webhooks')->assertSuccessful();
        $this->assertDatabaseHas('stays_webhook_events', ['state' => 'processed', 'attempts' => 2, 'last_error' => null]);
    }

    public function test_expired_lease_is_recovered_and_attempt_limit_is_enforced(): void
    {
        $this->sendSigned(['action' => 'calendar.rates.modified', '_dt' => '2026-12-07T12:00:00Z', 'payload' => ['_idlisting' => 'listing-1']])->assertOk();
        DB::table('stays_webhook_events')->update(['state' => 'processing', 'attempts' => 1, 'lease_until' => now()->subSecond()]);
        $this->mock(StaysCalendarService::class)->shouldReceive('invalidateAll')->once();
        $this->artisan('stays:process-general-webhooks')->assertSuccessful();
        $this->assertDatabaseHas('stays_webhook_events', ['state' => 'processed', 'attempts' => 2]);
        DB::table('stays_webhook_events')->update(['state' => 'processing', 'attempts' => 10, 'lease_until' => now()->subSecond()]);
        $this->artisan('stays:process-general-webhooks')->assertSuccessful();
        $this->assertDatabaseHas('stays_webhook_events', ['state' => 'failed', 'attempts' => 10, 'last_error' => 'attempt_limit_reached']);
    }

    private function sendSigned(array $body): TestResponse
    {
        $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR);
        openssl_sign($json, $signature, $this->key, OPENSSL_ALGO_SHA256);

        return $this->postJson('/api/webhooks/stays', $body, ['x-stays-client-id' => 'test-client', 'x-stays-signature' => base64_encode($signature)]);
    }
}
