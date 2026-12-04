<?php

namespace App\Services;

/**
 * Read-only comparison of a Stays reservation and its explicitly linked
 * accounting transactions. This is not an authorization to charge.
 */
class ExistingReservationLedgerAudit
{
    private const MAX_BOOKING_PAYMENTS = 30;

    private const DEADLINE_SECONDS = 8;

    public function __construct(private readonly StaysExternalApiClient $stays) {}

    public function confirmsCandidate(string $code, string $reservationId, int $expectedTotalCents, int $expectedBalanceCents): bool
    {
        $audit = $this->inspect($code, $reservationId);

        return $audit['status'] === 'consistent_candidate' && $audit['total_cents'] === $expectedTotalCents
            && $audit['balance_cents'] === $expectedBalanceCents;
    }

    /** @param array<string, mixed> $snapshot */
    public function confirmsSnapshot(array $snapshot): bool
    {
        if (! is_string($snapshot['reservation_code'] ?? null) || ! is_string($snapshot['_id'] ?? null)
            || ! is_int($snapshot['reservation_total_cents'] ?? null) || ! is_int($snapshot['pending_amount_cents'] ?? null)) {
            return false;
        }
        $audit = $this->inspect($snapshot['reservation_code'], $snapshot['_id']);
        if (($snapshot['reported_paid_present'] ?? false) === true
            && (! is_int($snapshot['reported_paid_cents'] ?? null)
                || ($audit['paid_cents'] ?? null) !== $snapshot['reported_paid_cents'])) {
            return false;
        }
        if (($snapshot['bootstrap_receivable'] ?? false) === true && ($snapshot['payment_id'] ?? null) === null) {
            return $audit['status'] === 'consistent_candidate' && $audit['total_cents'] === $snapshot['reservation_total_cents']
                && ($audit['pending_payment_id'] ?? null) === null && ($audit['pending_cents'] ?? null) === null
                && ($audit['balance_cents'] ?? null) === ($snapshot['outstanding_balance_cents'] ?? $snapshot['pending_amount_cents']);
        }

        return $audit['status'] === 'consistent_candidate' && $audit['total_cents'] === $snapshot['reservation_total_cents']
            && ($audit['pending_payment_id'] ?? null) === ($snapshot['payment_id'] ?? null)
            && ($audit['pending_provider_id'] ?? null) === ($snapshot['pending_provider_id'] ?? null)
            && ($audit['pending_cents'] ?? null) === ($snapshot['receivable_amount_cents'] ?? $snapshot['pending_amount_cents'])
            && is_int($audit['balance_cents'] ?? null) && $audit['balance_cents'] >= $snapshot['pending_amount_cents'];
    }

    /** @return array{status: string, reason: string, total_cents: int|null, paid_cents: int|null, balance_cents: int|null} */
    public function inspect(string $code, ?string $expectedReservationId = null): array
    {
        if (! preg_match('/^[A-Z0-9]{5}$/D', $code)) {
            return $this->review('reservation_code_invalid');
        }

        $deadline = microtime(true) + self::DEADLINE_SECONDS;
        $path = '/booking/reservations/'.$code;
        $reservation = $this->getWithinDeadline($path, $deadline);
        $payments = $this->getWithinDeadline($path.'/payments', $deadline);
        if (! $this->isEligibleReservation($reservation, $payments, $code, $expectedReservationId)) {
            return $this->review('reservation_unavailable_or_ineligible');
        }
        if (count($payments) > self::MAX_BOOKING_PAYMENTS) {
            return $this->review('booking_payments_limit_exceeded');
        }

        $total = MoneyAmount::toCents($reservation['price']['_f_total'] ?? null);
        $paid = MoneyAmount::toCents($reservation['stats']['_f_totalPaid'] ?? null);
        if ($total === null || $total <= 0 || $paid === null || $paid < 0) {
            return $this->review('reported_paid_unverified');
        }

        $paymentDetails = [];
        $completed = 0;
        $pending = [];
        foreach ($payments as $payment) {
            if (! is_array($payment) || ! in_array($payment['type'] ?? null, ['credit', 'debit'], true)
                || ! is_string($payment['_id'] ?? null) || ! preg_match('/^[a-f0-9]{24}$/iD', $payment['_id'])
                || isset($paymentDetails[$payment['_id']])) {
                return $this->review('booking_payments_unverified');
            }

            $id = $payment['_id'];
            $transaction = $this->getWithinDeadline('/finance/accounting-transactions/'.rawurlencode($id), $deadline);
            if (! $this->transactionMatchesBookingPayment($transaction, $payment, $reservation['_id'])) {
                return $this->review('accounting_transaction_unavailable_or_mismatched');
            }
            $paymentDetails[$id] = $this->transactionFingerprint($transaction);

            if ($payment['type'] === 'debit') {
                if (mb_strtolower(trim((string) ($payment['name'] ?? ''))) !== 'res. fee api booking.com') {
                    return $this->review('unclassified_debit');
                }

                continue;
            }

            $value = MoneyAmount::toCents($payment['_f_val'] ?? null);
            if ($value === null || $value <= 0) {
                return $this->review('credit_amount_unverified');
            }
            if (($payment['status'] ?? null) === 'completed') {
                if ($value > PHP_INT_MAX - $completed) {
                    return $this->review('paid_amount_overflow');
                }
                $completed += $value;
            } else {
                $fee = MoneyAmount::toCents($payment['_f_fee'] ?? 0);
                $tax = MoneyAmount::toCents($payment['_f_tax'] ?? 0);
                if (($payment['name'] ?? null) !== 'Pagamento da reserva' || ($payment['readonly'] ?? false) !== false
                    || $fee === null || $tax === null || $fee > 0 || $tax > 0) {
                    return $this->review('unclassified_pending_credit');
                }
                $pending[] = ['amount' => $value, 'id' => $id, 'provider' => $payment['_idpaymentProvider']];
            }
        }

        if ($paid < $completed) {
            return $this->review('reported_paid_disagrees_with_linked_transactions');
        }

        $after = $this->getWithinDeadline($path, $deadline);
        $afterPayments = $this->getWithinDeadline($path.'/payments', $deadline);
        if (! $this->isEligibleReservation($after, $afterPayments, $code, $reservation['_id'])
            || $this->bookingFingerprint($reservation, $payments) !== $this->bookingFingerprint($after, $afterPayments)) {
            return $this->review('reservation_changed_during_audit');
        }

        $afterPaymentsById = [];
        foreach ($afterPayments as $payment) {
            if (is_array($payment) && is_string($payment['_id'] ?? null)) {
                $afterPaymentsById[$payment['_id']] = $payment;
            }
        }
        foreach ($pending as $pendingPayment) {
            $id = $pendingPayment['id'];
            $transaction = $this->getWithinDeadline('/finance/accounting-transactions/'.rawurlencode($id), $deadline);
            if (! isset($afterPaymentsById[$id])
                || ! $this->transactionMatchesBookingPayment($transaction, $afterPaymentsById[$id], $reservation['_id'])
                || $this->transactionFingerprint($transaction) !== $paymentDetails[$id]) {
                return $this->review('accounting_transaction_changed_during_audit');
            }
        }

        $balance = max(0, $total - $paid);
        if ($balance > 0 && (count($pending) > 1 || (count($pending) === 1 && $pending[0]['amount'] > $balance))) {
            return $this->review('pending_amount_ambiguous');
        }
        if ($balance === 0 && $pending !== []) {
            return $this->review('paid_reservation_has_pending_credit');
        }

        return ['status' => 'consistent_candidate', 'reason' => 'reservation_and_linked_transactions_agree_review_still_required',
            'total_cents' => $total, 'paid_cents' => $paid, 'balance_cents' => $balance,
            'pending_payment_id' => $pending[0]['id'] ?? null, 'pending_provider_id' => $pending[0]['provider'] ?? null,
            'pending_cents' => $pending[0]['amount'] ?? null];
    }

    /** @param array<string, mixed>|null $reservation
     * @param  array<int, mixed>|null  $payments
     */
    private function isEligibleReservation(?array $reservation, ?array $payments, string $code, ?string $expectedReservationId): bool
    {
        return is_array($reservation) && is_array($payments) && array_is_list($payments)
            && ($reservation['id'] ?? null) === $code && is_string($reservation['_id'] ?? null)
            && preg_match('/^[a-f0-9]{24}$/iD', $reservation['_id'])
            && ($expectedReservationId === null || (preg_match('/^[a-f0-9]{24}$/iD', $expectedReservationId)
                && hash_equals($expectedReservationId, $reservation['_id'])))
            && in_array($reservation['type'] ?? null, ['reserved', 'booked'], true)
            && is_string($reservation['partner']['name'] ?? null)
            && mb_strtolower(trim($reservation['partner']['name'])) === 'api booking.com'
            && ($reservation['price']['currency'] ?? null) === 'BRL';
    }

    /** @param array<string, mixed>|null $transaction
     * @param  array<string, mixed>  $payment
     */
    private function transactionMatchesBookingPayment(?array $transaction, array $payment, string $reservationId): bool
    {
        if (! is_array($transaction)) {
            return false;
        }

        $id = $payment['_id'] ?? null;
        $status = $payment['status'] ?? null;
        $paymentAmount = MoneyAmount::toCents($payment['_f_val'] ?? null);
        $transactionAmount = MoneyAmount::toCents($transaction['_mcval']['BRL'] ?? null);

        if (! is_string($id) || ($transaction['_id'] ?? null) !== $id
            || (isset($payment['_idreserve']) && $payment['_idreserve'] !== $reservationId)
            || (isset($transaction['reserveId']) && $transaction['reserveId'] !== $reservationId)
            || (isset($transaction['_idreserve']) && $transaction['_idreserve'] !== $reservationId)
            || ($transaction['type'] ?? null) !== ($payment['type'] ?? null)
            || ! in_array($status, ['pending', 'completed'], true)
            || ! is_bool($transaction['paid'] ?? null)
            || $transaction['paid'] !== ($status === 'completed')
            || ! is_string($payment['_idpaymentProvider'] ?? null)
            || ($transaction['bankAccountId'] ?? null) !== $payment['_idpaymentProvider']
            || $paymentAmount === null || $transactionAmount !== $paymentAmount) {
            return false;
        }

        if (($payment['type'] ?? null) === 'debit') {
            return is_string($payment['name'] ?? null)
                && mb_strtolower(trim($payment['name'])) === 'res. fee api booking.com'
                && ($transaction['transactionName'] ?? null) === $payment['name'];
        }

        $paymentFee = MoneyAmount::toCents($payment['_f_fee'] ?? 0);
        $paymentTax = MoneyAmount::toCents($payment['_f_tax'] ?? 0);
        $transactionFee = MoneyAmount::toCents($transaction['payment']['_mcfee']['BRL'] ?? 0);
        $transactionTax = MoneyAmount::toCents($transaction['payment']['_mctax']['BRL'] ?? 0);
        $paymentDate = $payment['paymentDate'] ?? null;
        $transactionPaymentDate = $transaction['payment']['paymentDate'] ?? $transaction['paymentDate'] ?? null;

        return $paymentFee !== null && $paymentTax !== null && $transactionFee !== null && $transactionTax !== null
            && (($status === 'completed') || ($paymentFee === 0 && $paymentTax === 0 && $transactionFee === 0 && $transactionTax === 0))
            && ($transactionPaymentDate === $paymentDate)
            && (($status !== 'completed') || (is_string($paymentDate) && $paymentDate !== ''));
    }

    private function getWithinDeadline(string $path, float $deadline): ?array
    {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            return null;
        }

        return $this->stays->get($path, timeout: max(1, min(3, (int) ceil($remaining))));
    }

    private function transactionFingerprint(?array $value): string
    {
        $fields = array_intersect_key($value ?? [], array_flip([
            '_id', 'reserveId', '_idreserve', 'bankAccountId', 'transactionName', 'type', 'paid', '_mcval', 'payment', 'paymentDate',
        ]));

        return hash('sha256', json_encode($fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private function bookingFingerprint(array $reservation, array $payments): string
    {
        $fields = array_intersect_key($reservation, array_flip(['_id', 'id', 'type', '_idclient', '_idlisting', 'checkInDate', 'checkOutDate', 'guests', 'creationDate', 'partner', 'price', 'stats']));
        $payments = array_map(fn (mixed $p): mixed => is_array($p) ? array_intersect_key($p, array_flip(['_id', '_idreserve', '_idpaymentProvider', 'type', 'status', '_f_val', '_f_fee', '_f_tax', 'paymentDate', 'readonly', 'name'])) : $p, $payments);
        usort($payments, fn (mixed $a, mixed $b): int => strcmp(is_array($a) ? (string) ($a['_id'] ?? '') : '', is_array($b) ? (string) ($b['_id'] ?? '') : ''));

        return hash('sha256', json_encode([$fields, $payments], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private function review(string $reason): array
    {
        return ['status' => 'review_required', 'reason' => $reason, 'total_cents' => null, 'paid_cents' => null, 'balance_cents' => null];
    }
}
