<?php

namespace App\Http\Resources;

use App\Models\DirectBookingEmail;
use App\Services\ExistingDepositVerificationStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DirectBookingOperationsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $order = $this->resource;
        $ticket = $order->quote_snapshot['lagoa'] ?? null;
        $events = $this->operational_events ?? [];
        $lastEvent = is_array($events) && $events !== []
            ? $events[array_key_last($events)]
            : null;
        $manualCancellationReview = collect($events)->last(fn (mixed $event): bool => is_array($event)
            && ($event['event'] ?? null) === 'manual_cancellation_processing_started');
        $manualGatewayRefundReview = collect($events)->last(fn (mixed $event): bool => is_array($event)
            && ($event['code'] ?? null) === 'manual_gateway_refund_verified');
        $resumeTokenRevocation = collect($events)->last(fn (mixed $event): bool => is_array($event)
            && ($event['event'] ?? null) === 'visitor_resume_token_revoked');

        return [
            'id' => $this->id,
            'publicReference' => $this->public_reference,
            'status' => $this->status->value,
            'listingId' => $this->listing_id,
            'from' => $this->check_in->toDateString(),
            'to' => $this->check_out->toDateString(),
            'guestName' => $this->guest_name,
            'guestEmail' => $this->guest_email,
            'lagoa' => $this->when($order->payment_status === 'approved' && is_array($ticket), function () use ($ticket, $events): ?array {
                $date = $ticket['date'] ?? null;
                $quantity = $ticket['quantity'] ?? null;
                $price = $ticket['unitPriceCents'] ?? null;
                if (! is_string($date) || ! preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $date, $parts)
                    || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
                    || $date < $this->check_in->toDateString() || $date > $this->check_out->toDateString()
                    || ! is_int($quantity) || $quantity < 1 || $quantity > 300
                    || ! is_int($price) || $price <= 0 || $price > 1000000) {
                    return null;
                }
                $issued = collect($events)->contains(fn ($event): bool => is_array($event)
                    && ($event['event'] ?? null) === 'lagoa_issued'
                    && ($event['date'] ?? null) === $date && ($event['quantity'] ?? null) === $quantity
                    && is_string($event['supplierReference'] ?? null) && trim($event['supplierReference']) !== '');

                return [
                    'date' => $date,
                    'quantity' => $quantity,
                    'totalCents' => $quantity * $price,
                    'issued' => $issued,
                ];
            }),
            'quoteTotal' => $this->quote_total,
            'currency' => $this->currency,
            'paymentStatus' => $this->payment_status,
            'paymentMethod' => $this->payment_method,
            'gatewayPaymentId' => $this->gateway_payment_id,
            'staysReservationId' => $this->stays_reservation_id,
            'hasResumeToken' => is_string($this->resume_token),
            'resumeTokenExpiresAt' => $this->resume_token_expires_at?->toISOString(),
            'resumeTokenRevocation' => is_array($resumeTokenRevocation) ? [
                'reviewedBy' => is_string($resumeTokenRevocation['reviewed_by'] ?? null) ? $resumeTokenRevocation['reviewed_by'] : null,
                'at' => is_string($resumeTokenRevocation['at'] ?? null) ? $resumeTokenRevocation['at'] : null,
            ] : null,
            'existingDepositReviewRequired' => $this->origin === 'stays_existing'
                && $this->status->value === 'entrada_conciliada' && app(ExistingDepositVerificationStatus::class)->requiresReview(is_array($this->operational_events) ? $this->operational_events : []),
            'paymentApprovedWithoutConfirmedReservation' => $this->payment_status === 'approved'
                && ! ($this->origin === 'stays_existing' && $this->status->value === 'entrada_conciliada')
                && ! in_array($this->status->value, [
                    'confirmado',
                    'concluido',
                    'cancelamento_solicitado',
                    'reembolso_pendente',
                    'reembolsado',
                    'contestado',
                ], true),
            'latePaymentAfterHold' => collect($events)->contains(fn (mixed $event): bool => is_array($event)
                && (($event['code'] ?? null) === 'payment_approved_after_hold'
                    || ($event['source'] ?? null) === 'late_or_unreserved_payment')),
            'staysActionFailed' => $order->relationLoaded('staysActions')
                && $order->staysActions->contains(fn ($action): bool => in_array($action->status, ['failed', 'attention_required'], true)),
            'confirmationEmail' => $order->relationLoaded('confirmationEmails') && $order->confirmationEmails->isNotEmpty()
                ? [
                    'status' => $order->confirmationEmails->first()->status,
                    'attempts' => $order->confirmationEmails->first()->attempts,
                    'lastAttemptAt' => $order->confirmationEmails->first()->last_attempt_at?->toISOString(),
                    'queuedAt' => $order->confirmationEmails->first()->queued_at?->toISOString(),
                    'nextAttemptAt' => $order->confirmationEmails->first()->next_attempt_at?->toISOString(),
                    'sentAt' => $order->confirmationEmails->first()->sent_at?->toISOString(),
                ]
                : null,
            'staysCancellationConfirmed' => collect($events)->contains(fn (mixed $event): bool => is_array($event)
                && ($event['code'] ?? null) === 'stays_cancellation_verified'),
            'gatewayRefundConfirmed' => $this->payment_status === 'refunded',
            'manualCancellationReview' => is_array($manualCancellationReview) ? [
                'reason' => is_string($manualCancellationReview['reason'] ?? null) ? $manualCancellationReview['reason'] : null,
                'reviewedBy' => is_string($manualCancellationReview['reviewed_by'] ?? null) ? $manualCancellationReview['reviewed_by'] : null,
                'at' => is_string($manualCancellationReview['reviewed_at'] ?? null) ? $manualCancellationReview['reviewed_at'] : null,
            ] : null,
            'manualGatewayRefundReview' => is_array($manualGatewayRefundReview) ? [
                'reviewedBy' => is_string($manualGatewayRefundReview['reviewed_by'] ?? null) ? $manualGatewayRefundReview['reviewed_by'] : null,
                'at' => is_string($manualGatewayRefundReview['at'] ?? null) ? $manualGatewayRefundReview['at'] : null,
            ] : null,
            'createdAt' => $this->created_at?->toISOString(),
            'updatedAt' => $this->updated_at?->toISOString(),
            'lastEvent' => is_array($lastEvent) ? array_intersect_key($lastEvent, array_flip([
                'event', 'status', 'source', 'code', 'at',
                'previous_gateway_status', 'gateway_status', 'gateway_updated_at',
            ])) : null,
            'issue' => $this->resolveIssue($lastEvent),
        ];
    }

    /** @param array<string, mixed>|null $lastEvent
     * @return array{source: string, status: string, code: string|null}|null
     */
    private function resolveIssue(?array $lastEvent): ?array
    {
        $issues = collect();
        $order = $this->resource;

        if ($order->relationLoaded('staysActions')) {
            foreach ($order->staysActions as $action) {
                if (in_array($action->status, ['failed', 'attention_required'], true)) {
                    $issues->push([
                        'source' => 'stays',
                        'action' => $action->action_type,
                        'status' => $action->status,
                        'code' => $action->error_code,
                        'message' => $action->error_message,
                        'updatedAt' => $action->updated_at,
                    ]);
                }
            }
        }

        if ($order->relationLoaded('paymentAttempts')) {
            foreach ($order->paymentAttempts as $attempt) {
                if (in_array($attempt->status, ['failed', 'unknown', 'attention_required'], true)) {
                    $issues->push([
                        'source' => 'payment',
                        'action' => null,
                        'status' => $attempt->status,
                        'code' => $attempt->error_code,
                        'message' => null,
                        'updatedAt' => $attempt->updated_at,
                    ]);
                }

                if ($attempt->relationLoaded('webhooks')) {
                    foreach ($attempt->webhooks as $webhook) {
                        if (in_array($webhook->status, ['retrying', 'failed'], true)) {
                            $issues->push([
                                'source' => 'webhook',
                                'action' => null,
                                'status' => $webhook->status,
                                'code' => $webhook->error_code,
                                'message' => null,
                                'updatedAt' => $webhook->updated_at,
                            ]);
                        }
                    }
                }
            }
        }

        if ($order->relationLoaded('confirmationEmails')) {
            foreach ($order->confirmationEmails as $email) {
                $emailIsStuck = $email->status === 'pending'
                    && $email->created_at?->lte(now()->subMinutes(DirectBookingEmail::STALE_PENDING_MINUTES));
                $emailIsStale = $email->status === 'processing'
                    && $email->last_attempt_at?->lte(now()->subMinutes(DirectBookingEmail::STALE_PROCESSING_MINUTES));
                $emailIsQueuedStale = $email->status === 'queued'
                    && $email->queued_at?->lte(now()->subMinutes(DirectBookingEmail::STALE_QUEUED_MINUTES));

                if ($email->status === 'failed' || $emailIsStuck || $emailIsStale || $emailIsQueuedStale) {
                    $issues->push([
                        'source' => 'email',
                        'action' => null,
                        'status' => $email->status,
                        'code' => $email->error_code,
                        'message' => null,
                        'updatedAt' => $email->updated_at,
                    ]);
                }
            }
        }

        if ($issues->isNotEmpty()) {
            $issue = $issues->sortByDesc('updatedAt')->first();

            return [
                'source' => $issue['source'],
                'action' => $issue['action'],
                'status' => $issue['status'],
                'code' => $issue['code'],
                'message' => $issue['message'],
            ];
        }

        if (is_array($lastEvent) && is_string($lastEvent['code'] ?? null)) {
            return [
                'source' => (string) ($lastEvent['source'] ?? $lastEvent['event'] ?? 'order'),
                'action' => null,
                'status' => (string) ($lastEvent['status'] ?? 'attention_required'),
                'code' => $lastEvent['code'],
                'message' => null,
            ];
        }

        return null;
    }
}
