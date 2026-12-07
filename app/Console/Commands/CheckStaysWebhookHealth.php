<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CheckStaysWebhookHealth extends Command
{
    protected $signature = 'stays:webhook-health';

    protected $description = 'Reports failed or delayed Stays webhook processing without exposing event data';

    public function handle(): int
    {
        $queues = [
            'general' => ['table' => 'stays_webhook_events', 'enabled' => (bool) config('services.stays.webhook_enabled')],
            'affiliate' => ['table' => 'affiliate_stays_webhooks', 'enabled' => (bool) config('services.stays.affiliate_sync_enabled')],
        ];
        $report = [];
        $unhealthy = false;
        foreach ($queues as $name => $queue) {
            $table = $queue['table'];
            $report[$name] = [
                'enabled' => $queue['enabled'],
                'failed' => DB::table($table)->where('state', 'failed')->count(),
                'delayed' => DB::table($table)->where('state', 'pending')->where('created_at', '<=', now()->subMinutes(20))->count(),
                'expired_leases' => DB::table($table)->where('state', 'processing')->where(fn ($query) => $query->whereNull('lease_until')->orWhere('lease_until', '<=', now()))->count(),
            ];
            $unhealthy = $unhealthy || $report[$name]['failed'] > 0 || $report[$name]['delayed'] > 0 || $report[$name]['expired_leases'] > 0;
        }
        $this->line(json_encode(['healthy' => ! $unhealthy, 'queues' => $report], JSON_THROW_ON_ERROR));
        if ($unhealthy) {
            Log::warning('stays.webhook_health_degraded', $report);
        }

        return $unhealthy ? self::FAILURE : self::SUCCESS;
    }
}
