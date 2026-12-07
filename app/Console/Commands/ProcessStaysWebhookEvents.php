<?php

namespace App\Console\Commands;

use App\Jobs\RefreshStaysAccommodationCatalog;
use App\Services\StaysAccommodationCatalog;
use App\Services\StaysCalendarService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessStaysWebhookEvents extends Command
{
    protected $signature = 'stays:process-general-webhooks';

    protected $description = 'Processa notificações gerais da Stays e invalida caches afetados';

    public function handle(StaysCalendarService $calendar, StaysAccommodationCatalog $catalog): int
    {
        if (! config('services.stays.webhook_enabled')) {
            return self::SUCCESS;
        }
        for ($i = 0; $i < 20; $i++) {
            $event = DB::transaction(function (): object|false|null {
                $event = DB::table('stays_webhook_events')->where(function ($query): void {
                    $query->where(fn ($q) => $q->where('state', 'pending')->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now())))
                        ->orWhere(fn ($q) => $q->where('state', 'processing')->where('lease_until', '<=', now()));
                })->orderBy('id')->lockForUpdate()->first();
                if ($event === null) {
                    return null;
                }
                if ((int) $event->attempts >= 10) {
                    DB::table('stays_webhook_events')->where('id', $event->id)->update([
                        'state' => 'failed', 'last_error' => 'attempt_limit_reached', 'lease_until' => null, 'updated_at' => now(),
                    ]);

                    return false;
                }
                DB::table('stays_webhook_events')->where('id', $event->id)->update([
                    'state' => 'processing', 'attempts' => $event->attempts + 1, 'lease_until' => now()->addMinutes(2), 'updated_at' => now(),
                ]);
                $event->attempts++;

                return $event;
            });
            if ($event === null) {
                break;
            }
            if ($event === false) {
                continue;
            }
            try {
                $calendar->invalidateAll();
                if (str_starts_with($event->action, 'listing.')) {
                    RefreshStaysAccommodationCatalog::dispatch($catalog->key());
                }
                $update = ['state' => 'processed', 'last_error' => null, 'next_attempt_at' => null, 'processed_at' => now()];
            } catch (Throwable $exception) {
                $update = ['state' => $event->attempts >= 10 ? 'failed' : 'pending', 'last_error' => 'processing_failed',
                    'next_attempt_at' => now()->addMinutes(min(60, 2 ** min($event->attempts, 6))), 'processed_at' => null];
                Log::warning('stays.webhook_processing_failed', ['event_id' => $event->id, 'attempt' => $event->attempts]);
            }
            DB::table('stays_webhook_events')->where('id', $event->id)->where('state', 'processing')->where('attempts', $event->attempts)
                ->update([...$update, 'lease_until' => null, 'updated_at' => now()]);
        }

        return self::SUCCESS;
    }
}
