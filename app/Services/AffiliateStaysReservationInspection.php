<?php

namespace App\Services;

use App\Models\DirectBookingOrder;

class AffiliateStaysReservationInspection
{
    public function __construct(
        private readonly StaysExternalApiClient $stays,
        private readonly DirectStaysReservationMatcher $matcher,
    ) {}

    /** @return array{status: string, reasons: list<string>, observations: array<string, mixed>} */
    public function inspect(DirectBookingOrder $order): array
    {
        $review = static fn (array $reasons, array $observations = []): array => [
            'status' => 'review_required', 'reasons' => $reasons, 'observations' => $observations,
        ];
        if (! is_string($order->stays_reservation_id) || $order->stays_reservation_id === '') {
            return $review(['reservation_reference_missing']);
        }

        $endpoint = '/booking/reservations/'.rawurlencode($order->stays_reservation_id);
        $reservation = $this->stays->get($endpoint);
        $payments = $this->stays->get($endpoint.'/payments');
        if (! is_array($reservation) || ! is_array($payments) || ! array_is_list($payments)) {
            return $review(['stays_data_unavailable']);
        }

        $reasons = [];
        if (! $this->matcher->matches($reservation, $order)) {
            $reasons[] = 'reservation_details_mismatch';
        }
        if (($reservation['type'] ?? null) !== 'booked') {
            $reasons[] = 'reservation_not_booked';
        }
        $paymentStatuses = [];
        foreach ($payments as $payment) {
            if (! is_array($payment) || ! in_array($payment['type'] ?? null, ['credit', 'debit'], true)
                || ! in_array($payment['status'] ?? null, ['pending', 'completed'], true)
                || MoneyAmount::toCents($payment['_f_val'] ?? null) === null) {
                $reasons[] = 'payment_details_unrecognized';

                continue;
            }
            $paymentStatuses[] = $payment['type'].':'.$payment['status'];
            if ($payment['type'] === 'debit') {
                $reasons[] = 'debit_requires_review';
            }
        }
        if ($payments === []) {
            $reasons[] = 'payments_unavailable';
        }

        return $review(array_values(array_unique([...$reasons, 'manual_confirmation_required'])), [
            'reservation_type' => is_string($reservation['type'] ?? null) ? $reservation['type'] : null,
            'reservation_matches_order' => ! in_array('reservation_details_mismatch', $reasons, true),
            'payment_states' => array_values(array_unique($paymentStatuses)),
        ]);
    }
}
