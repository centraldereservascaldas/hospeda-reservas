<?php

namespace App\Console\Commands;

use App\Services\AffiliateCommissionAuditRecorder;
use App\Services\AffiliateCommissionCancellation;
use App\Services\AffiliateStaysSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessAffiliateStaysSyncEvents extends Command
{
    protected $signature = 'stays:process-affiliate-webhooks';

    protected $description = 'Process affiliate reservation notifications and periodic Stays checks';

    public function handle(AffiliateStaysSyncService $sync, AffiliateCommissionCancellation $cancellation, AffiliateCommissionAuditRecorder $audit): int
    {
        if (! config('services.stays.affiliate_sync_enabled')) {
            return self::SUCCESS;
        }
        for ($i = 0; $i < 5; $i++) {
            $event = DB::transaction(function () {
                $event = DB::table('affiliate_stays_webhooks')->where(function ($query): void {
                    $query->where(function ($pending): void {
                        $pending->where('state', 'pending')->where(function ($due): void {
                            $due->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now());
                        });
                    })->orWhere(function ($expired): void {
                        $expired->where('state', 'processing')->where('lease_until', '<=', now());
                    });
                })->orderBy('id')->lockForUpdate()->first();
                if ($event === null) {
                    return null;
                }
                if ((int) $event->attempts >= 10) {
                    DB::table('affiliate_stays_webhooks')->where('id', $event->id)->update([
                        'state' => 'failed', 'last_error' => 'attempt_limit_reached', 'updated_at' => now(),
                    ]);

                    return false;
                }
                DB::table('affiliate_stays_webhooks')->where('id', $event->id)->update([
                    'state' => 'processing', 'attempts' => (int) $event->attempts + 1,
                    'lease_until' => now()->addMinutes(2), 'updated_at' => now(),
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
                $result = $sync->sync($event->reservation_id);
                if ($result === 'synced') {
                    $conversion = DB::table('affiliate_conversions as conversion')
                        ->join('direct_booking_orders as booking', 'booking.id', '=', 'conversion.direct_booking_order_id')
                        ->join('affiliate_stays_syncs as sync', 'sync.direct_booking_order_id', '=', 'booking.id')
                        ->where('booking.stays_reservation_id', $event->reservation_id)->where('sync.state', 'matched')
                        ->first(['conversion.id', 'conversion.status', 'booking.status as booking_status', 'sync.reservation_status', 'sync.revision']);
                    if ($conversion !== null && $conversion->status !== 'cancelled'
                        && ($conversion->reservation_status === 'canceled' || $conversion->booking_status === 'reembolsado')) {
                        $outcome = $cancellation->reconcile((int) $conversion->id, null, (int) $conversion->revision);
                        if (! in_array($outcome['code'], ['commission_cancelled', 'paid_commission_requires_review'], true)) {
                            $result = 'cancellation_reconciliation_failed';
                        }
                    } elseif ($conversion !== null && $conversion->status === 'cancelled'
                        && in_array($conversion->reservation_status, ['booked', 'reserved'], true)) {
                        $this->recordReactivationReview((int) $conversion->id, (int) $conversion->revision, $audit);
                    }
                }
            } catch (Throwable $exception) {
                $result = 'sync_exception';
            }
            $ignored = $result === 'order_not_found';
            $completed = $ignored || in_array($result, ['synced', 'superseded'], true);
            $update = [
                'state' => $ignored ? 'ignored' : ($completed ? 'processed' : ((int) $event->attempts >= 10 ? 'failed' : 'pending')),
                'last_error' => $completed ? null : $result,
                'next_attempt_at' => $completed ? null : now()->addMinutes(min(60, 2 ** min((int) $event->attempts, 6))),
                'processed_at' => $completed ? now() : null, 'lease_until' => null, 'updated_at' => now(),
            ];
            DB::table('affiliate_stays_webhooks')->where('id', $event->id)->where('state', 'processing')
                ->where('attempts', $event->attempts)->update($update);
            if (! $completed) {
                Log::warning('affiliate.stays_sync_failed', ['event_id' => $event->id, 'reason' => $result, 'attempt' => $event->attempts]);
            }
        }

        return self::SUCCESS;
    }

    private function recordReactivationReview(int $conversionId, int $revision, AffiliateCommissionAuditRecorder $audit): void
    {
        DB::transaction(function () use ($conversionId, $revision, $audit): void {
            $conversion = DB::table('affiliate_conversions')->where('id', $conversionId)->lockForUpdate()->first();
            if ($conversion === null || $conversion->status !== 'cancelled') {
                return;
            }
            $snapshot = DB::table('affiliate_stays_syncs')->where('direct_booking_order_id', $conversion->direct_booking_order_id)->lockForUpdate()->first();
            if ($snapshot === null || $snapshot->state !== 'matched' || (int) $snapshot->revision !== $revision
                || ! in_array($snapshot->reservation_status, ['booked', 'reserved'], true)) {
                return;
            }
            $cancelled = DB::table('affiliate_commission_events')->where('affiliate_conversion_id', $conversionId)
                ->where('event_type', 'cancelled')->orderByDesc('id')->first();
            $evidence = $cancelled ? json_decode($cancelled->evidence, true) : null;
            if (! is_array($evidence) || ($evidence['reason'] ?? null) !== 'stays_reservation_canceled'
                || DB::table('affiliate_commission_events')->where('affiliate_conversion_id', $conversionId)
                    ->where('event_type', 'reactivation_review_required')->where('actor_type', 'system')->exists()) {
                return;
            }
            $audit->record($conversionId, null, 'reactivation_review_required', 'cancelled', 'cancelled', [
                'reason' => 'stays_reservation_reactivated',
            ]);
        });
    }
}
