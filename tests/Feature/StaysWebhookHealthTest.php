<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class StaysWebhookHealthTest extends TestCase
{
    use RefreshDatabase;

    public function test_empty_and_recent_queues_are_healthy(): void
    {
        $this->insertEvent('stays_webhook_events', 'pending', now()->subMinutes(2));
        $this->insertEvent('affiliate_stays_webhooks', 'processing', now(), now()->addMinute());
        Log::shouldReceive('warning')->never();
        $this->artisan('stays:webhook-health')->assertSuccessful();
    }

    public function test_failed_delayed_and_abandoned_events_report_only_aggregate_counts(): void
    {
        $this->insertEvent('stays_webhook_events', 'failed', now());
        $this->insertEvent('stays_webhook_events', 'pending', now()->subMinutes(21));
        $this->insertEvent('affiliate_stays_webhooks', 'processing', now(), now()->subSecond());
        Log::shouldReceive('warning')->once()->with('stays.webhook_health_degraded', \Mockery::on(
            fn (array $report): bool => $report['general']['failed'] === 1 && $report['general']['delayed'] === 1
                && $report['affiliate']['expired_leases'] === 1 && ! str_contains(json_encode($report), 'private-id')
        ));
        $this->artisan('stays:webhook-health')->assertFailed();
    }

    private function insertEvent(string $table, string $state, \DateTimeInterface $createdAt, ?\DateTimeInterface $leaseUntil = null): void
    {
        $event = ['fingerprint' => hash('sha256', $table.$state), 'action' => 'reservation.modified', 'state' => $state,
            'event_at' => now(), 'created_at' => $createdAt, 'updated_at' => now(), 'lease_until' => $leaseUntil];
        if ($table === 'affiliate_stays_webhooks') {
            $event['reservation_id'] = 'private-id';
        }
        DB::table($table)->insert($event);
    }
}
