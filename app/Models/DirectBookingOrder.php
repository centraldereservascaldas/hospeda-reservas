<?php

namespace App\Models;

use App\Enums\DirectBookingOrderStatus;
use App\Services\MoneyAmount;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DirectBookingOrder extends Model
{
    use HasUuids;

    public const MAX_RECOVERY_EVENT_BYTES = 1000000;

    public function lodgingCents(): ?int
    {
        $total = MoneyAmount::toCents($this->quote_total);
        $ticket = $this->quote_snapshot['lagoa'] ?? null;
        if ($ticket === null || $total === null) {
            return $total;
        }

        return $total - $ticket['quantity'] * $ticket['unitPriceCents'];
    }

    public static function allowsLagoaVisit(string $date): bool
    {
        $now = now('America/Sao_Paulo');

        return date('N', strtotime($date)) !== '1'
            && ($date > $now->toDateString() || ($date === $now->toDateString() && $now->hour < 14));
    }

    protected $fillable = [
        'status',
        'idempotency_key',
        'public_reference',
        'resume_token',
        'resume_token_expires_at',
        'request_fingerprint',
        'existing_checkout_recovery_hash',
        'marketing_attribution',
        'listing_id',
        'stays_listing_id',
        'stays_client_id',
        'reservation_status',
        'check_in',
        'check_out',
        'guests',
        'guest_name',
        'guest_email',
        'guest_phone',
        'guest_cpf',
        'quote_total',
        'currency',
        'quote_snapshot',
        'accepted_terms_version',
        'accepted_terms_snapshot',
        'terms_accepted_at',
        'origin',
        'expires_at',
        'stays_reservation_id',
        'gateway_payment_id',
        'gateway_provider',
        'gateway_merchant_id',
        'payment_status',
        'payment_amount',
        'payment_currency',
        'payment_method',
        'payment_detail',
        'payment_status_detail',
        'payment_expires_at',
        'paid_at',
        'payment_qr_code',
        'guest_cpf',
        'operational_events',
    ];

    protected $hidden = [
        'idempotency_key',
        'request_fingerprint',
        'existing_checkout_recovery_hash',
        'resume_token',
        'payment_qr_code',
    ];

    protected function casts(): array
    {
        return [
            'status' => DirectBookingOrderStatus::class,
            'check_in' => 'date',
            'check_out' => 'date',
            'guests' => 'array',
            'quote_total' => 'decimal:2',
            'quote_snapshot' => 'array',
            'marketing_attribution' => 'array',
            'accepted_terms_snapshot' => 'array',
            'terms_accepted_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'payment_expires_at' => 'immutable_datetime',
            'paid_at' => 'immutable_datetime',
            'resume_token' => 'encrypted',
            'guest_cpf' => 'encrypted',
            'resume_token_expires_at' => 'immutable_datetime',
            'operational_events' => 'array',
        ];
    }

    public static function resumeTokenTtlDays(): ?int
    {
        $ttlDays = filter_var(config('direct-booking.resume_token_ttl_days'), FILTER_VALIDATE_INT);

        return is_int($ttlDays) && $ttlDays > 0 ? $ttlDays : null;
    }

    public function hasValidResumeToken(string $providedToken): bool
    {
        return $providedToken !== ''
            && is_string($this->resume_token)
            && $this->resume_token_expires_at?->isFuture() === true
            && hash_equals($this->resume_token, $providedToken);
    }

    /**
     * @return array{protocol: string, requestedAt: string}|null
     */
    public function cancellationReceipt(): ?array
    {
        foreach (array_reverse($this->operational_events ?? []) as $event) {
            if (($event['code'] ?? null) !== 'guest_cancellation_requested' || ! is_string($event['at'] ?? null)) {
                continue;
            }

            return [
                'protocol' => 'CANCEL-'.$this->public_reference,
                'requestedAt' => $event['at'],
            ];
        }

        return null;
    }

    public function confirmedReservationAction(): ?DirectBookingStaysAction
    {
        return $this->staysActions()
            ->where('action_type', 'confirm_reservation')
            ->where('status', 'succeeded')
            ->orderByDesc('completed_at')
            ->first();

    }

    public function confirmedReservationCode(?DirectBookingStaysAction $confirmationAction = null): ?string
    {
        $confirmationAction ??= $this->confirmedReservationAction();
        $reservationSnapshot = $confirmationAction?->response_snapshot;

        foreach ([
            is_array($reservationSnapshot) ? ($reservationSnapshot['partnerCode'] ?? null) : null,
            is_array($reservationSnapshot) ? ($reservationSnapshot['id'] ?? null) : null,
            $confirmationAction?->external_id,
        ] as $reservationCode) {
            if (is_string($reservationCode) && trim($reservationCode) !== '') {
                return trim($reservationCode);
            }
        }

        return null;
    }

    public function revokeResumeToken(string $reviewerId): bool
    {
        if (! is_string($this->resume_token)) {
            return false;
        }

        $events = $this->operational_events ?? [];
        $events[] = [
            'event' => 'visitor_resume_token_revoked',
            'source' => 'owner_admin',
            'reviewed_by' => $reviewerId,
            'at' => now()->toISOString(),
        ];
        $this->forceFill([
            'resume_token' => null,
            'resume_token_expires_at' => null,
            'operational_events' => $events,
        ])->save();

        return true;
    }

    public function transitionTo(DirectBookingOrderStatus $status, array $event = []): void
    {
        $transitions = [
            DirectBookingOrderStatus::Iniciado->value => [DirectBookingOrderStatus::Cotado, DirectBookingOrderStatus::AtencaoOperacional],
            DirectBookingOrderStatus::Cotado->value => [DirectBookingOrderStatus::PreReservado, DirectBookingOrderStatus::Expirado, DirectBookingOrderStatus::AtencaoOperacional],
            DirectBookingOrderStatus::PreReservado->value => [DirectBookingOrderStatus::PagamentoPendente, DirectBookingOrderStatus::LiberacaoPendente, DirectBookingOrderStatus::Expirado, DirectBookingOrderStatus::PagamentoRecusado, DirectBookingOrderStatus::AtencaoOperacional],
            DirectBookingOrderStatus::LiberacaoPendente->value => [DirectBookingOrderStatus::Expirado, DirectBookingOrderStatus::AtencaoOperacional, DirectBookingOrderStatus::Contestado],
            DirectBookingOrderStatus::PagamentoPendente->value => [DirectBookingOrderStatus::PagoEmConfirmacao, DirectBookingOrderStatus::LiberacaoPendente, DirectBookingOrderStatus::Expirado, DirectBookingOrderStatus::PagamentoRecusado, DirectBookingOrderStatus::AtencaoOperacional, DirectBookingOrderStatus::Contestado],
            DirectBookingOrderStatus::PagoEmConfirmacao->value => [DirectBookingOrderStatus::EntradaConciliada, DirectBookingOrderStatus::Confirmado, DirectBookingOrderStatus::AtencaoOperacional, DirectBookingOrderStatus::ReembolsoPendente, DirectBookingOrderStatus::Contestado],
            DirectBookingOrderStatus::EntradaConciliada->value => [DirectBookingOrderStatus::AtencaoOperacional, DirectBookingOrderStatus::ReembolsoPendente, DirectBookingOrderStatus::Contestado],
            DirectBookingOrderStatus::Confirmado->value => [DirectBookingOrderStatus::Concluido, DirectBookingOrderStatus::CancelamentoSolicitado, DirectBookingOrderStatus::Contestado, DirectBookingOrderStatus::AtencaoOperacional],
            DirectBookingOrderStatus::CancelamentoSolicitado->value => [DirectBookingOrderStatus::ReembolsoPendente, DirectBookingOrderStatus::AtencaoOperacional, DirectBookingOrderStatus::Contestado],
            DirectBookingOrderStatus::ReembolsoPendente->value => [DirectBookingOrderStatus::Reembolsado, DirectBookingOrderStatus::AtencaoOperacional, DirectBookingOrderStatus::Contestado],
            DirectBookingOrderStatus::AtencaoOperacional->value => [DirectBookingOrderStatus::EntradaConciliada, DirectBookingOrderStatus::PreReservado, DirectBookingOrderStatus::LiberacaoPendente, DirectBookingOrderStatus::PagamentoPendente, DirectBookingOrderStatus::PagamentoRecusado, DirectBookingOrderStatus::PagoEmConfirmacao, DirectBookingOrderStatus::Confirmado, DirectBookingOrderStatus::Expirado, DirectBookingOrderStatus::ReembolsoPendente, DirectBookingOrderStatus::Reembolsado, DirectBookingOrderStatus::Contestado],
            DirectBookingOrderStatus::Expirado->value => [DirectBookingOrderStatus::AtencaoOperacional, DirectBookingOrderStatus::Contestado],
            DirectBookingOrderStatus::PagamentoRecusado->value => [DirectBookingOrderStatus::PagamentoPendente, DirectBookingOrderStatus::LiberacaoPendente, DirectBookingOrderStatus::AtencaoOperacional, DirectBookingOrderStatus::Contestado],
            DirectBookingOrderStatus::Concluido->value => [DirectBookingOrderStatus::Contestado],
            DirectBookingOrderStatus::Reembolsado->value => [DirectBookingOrderStatus::Contestado],
            DirectBookingOrderStatus::Contestado->value => [DirectBookingOrderStatus::AtencaoOperacional, DirectBookingOrderStatus::ReembolsoPendente],
        ];

        if (! in_array($status, $transitions[$this->status->value] ?? [], true)) {
            throw new \InvalidArgumentException("Transição inválida de {$this->status->value} para {$status->value}.");
        }

        $this->status = $status;
        $events = $this->operational_events ?? [];
        $events[] = [...$event, 'status' => $status->value, 'at' => now()->toISOString()];
        $this->operational_events = $events;
    }

    public function paymentAttempts(): HasMany
    {
        return $this->hasMany(DirectBookingPaymentAttempt::class, 'direct_booking_order_id');
    }

    public function staysActions(): HasMany
    {
        return $this->hasMany(DirectBookingStaysAction::class, 'direct_booking_order_id');
    }

    public function confirmationEmails(): HasMany
    {
        return $this->hasMany(DirectBookingEmail::class, 'direct_booking_order_id');
    }
}
