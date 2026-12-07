<?php

namespace Tests\Feature;

use App\Services\ExistingReservationLedgerAudit;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Synthetic integrations only: they cannot establish Stays consistency guarantees. */
class ExistingReservationLedgerAuditTest extends TestCase
{
    public function test_candidate_uses_reservation_and_transactions_looked_up_by_each_payment_id(): void
    {
        $this->configure();
        $this->fakeStays('consistent');

        $result = app(ExistingReservationLedgerAudit::class)->inspect('ZY92K');

        $this->assertSame(['status' => 'consistent_candidate', 'reason' => 'reservation_and_linked_transactions_agree_review_still_required',
            'total_cents' => 10000, 'paid_cents' => 5000, 'balance_cents' => 5000,
            'pending_payment_id' => str_repeat('b', 24), 'pending_provider_id' => str_repeat('f', 24), 'pending_cents' => 5000], $result);
        $this->assertCount(3, Http::recorded(fn (Request $r) => str_contains($r->url(), '/finance/accounting-transactions/')));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/finance/accounting-transactions/'.str_repeat('a', 24)));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/finance/accounting-transactions/'.str_repeat('b', 24)));
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/finance/accounting-transactions'));
        Http::assertNotSent(fn (Request $r) => $r->method() !== 'GET');
    }

    public function test_unpaid_opening_receivable_without_booking_payment_id_does_not_change_reservation_balance(): void
    {
        $this->configure();
        $this->fakeStays('opening_credit');

        $result = app(ExistingReservationLedgerAudit::class)->inspect('ZY92K');

        $this->assertSame('consistent_candidate', $result['status']);
        $this->assertSame(0, $result['paid_cents']);
        $this->assertSame(10000, $result['balance_cents']);
        $this->assertNull($result['pending_payment_id']);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/finance/accounting-transactions'));
    }

    public function test_payment_id_without_a_matching_finance_detail_requires_review(): void
    {
        $this->configure();
        $this->fakeStays('missing_transaction');

        $result = app(ExistingReservationLedgerAudit::class)->inspect('ZY92K');

        $this->assertSame('accounting_transaction_unavailable_or_mismatched', $result['reason']);
        $this->assertNull($result['balance_cents']);
    }

    public function test_payment_id_mismatch_or_wrong_reservation_requires_review(): void
    {
        $this->configure();
        $this->fakeStays('wrong_reservation');

        $result = app(ExistingReservationLedgerAudit::class)->inspect('ZY92K');

        $this->assertSame('accounting_transaction_unavailable_or_mismatched', $result['reason']);
    }

    public function test_disagreement_between_reservation_and_finance_views_requires_review(): void
    {
        $this->configure();
        $this->fakeStays('amount_mismatch');

        $result = app(ExistingReservationLedgerAudit::class)->inspect('ZY92K');

        $this->assertSame('accounting_transaction_unavailable_or_mismatched', $result['reason']);
    }

    public function test_changed_transaction_during_audit_requires_review(): void
    {
        $this->configure();
        $this->fakeStays('changed_transaction');

        $result = app(ExistingReservationLedgerAudit::class)->inspect('ZY92K');

        $this->assertSame('accounting_transaction_changed_during_audit', $result['reason']);
    }

    public function test_paid_amount_lower_than_linked_completed_transactions_requires_review(): void
    {
        $this->configure();
        $this->fakeStays('stats_mismatch');

        $result = app(ExistingReservationLedgerAudit::class)->inspect('ZY92K');

        $this->assertSame('reported_paid_disagrees_with_linked_transactions', $result['reason']);
    }

    public function test_candidate_is_bound_to_canonical_reservation_and_expected_amounts(): void
    {
        $this->configure();
        $this->fakeStays('consistent');
        $audit = app(ExistingReservationLedgerAudit::class);

        $this->assertTrue($audit->confirmsCandidate('ZY92K', str_repeat('c', 24), 10000, 5000));
        $this->assertFalse($audit->confirmsCandidate('ZY92K', str_repeat('d', 24), 10000, 5000));
        $this->assertFalse($audit->confirmsCandidate('ZY92K', str_repeat('c', 24), 10000, 4900));
        $this->assertFalse($audit->confirmsSnapshot(['_id' => str_repeat('c', 24), 'reservation_total_cents' => 10000, 'pending_amount_cents' => 5000]));
    }

    public function test_invalid_or_missing_payment_id_requires_review(): void
    {
        $this->configure();
        $this->fakeStays('invalid_payment_id');

        $result = app(ExistingReservationLedgerAudit::class)->inspect('ZY92K');

        $this->assertSame('booking_payments_unverified', $result['reason']);
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/finance/accounting-transactions/'.str_repeat('b', 24)));
    }

    private function configure(): void
    {
        config(['services.stays.base_url' => 'https://stays.test/external/v1', 'services.stays.client_id' => 'test', 'services.stays.client_secret' => 'test']);
    }

    private function fakeStays(string $mode): void
    {
        $reserveId = str_repeat('c', 24);
        $provider = str_repeat('f', 24);
        $a = str_repeat('a', 24);
        $b = str_repeat('b', 24);
        $reservation = ['id' => 'ZY92K', '_id' => $reserveId, '_idclient' => 'client', '_idlisting' => 'listing',
            'creationDate' => now('America/Sao_Paulo')->toDateString(), 'checkInDate' => '2030-11-19', 'checkOutDate' => '2030-11-22',
            'guests' => 2, 'type' => 'booked', 'partner' => ['name' => 'API booking.com'],
            'price' => ['currency' => 'BRL', '_f_total' => 100], 'stats' => ['_f_totalPaid' => in_array($mode, ['opening_credit', 'stats_mismatch'], true) ? 0 : 50]];
        $payments = [
            $a => ['_id' => $a, '_idreserve' => $reserveId, '_idpaymentProvider' => $provider, 'type' => 'credit', 'status' => 'completed', '_f_val' => 50, 'paymentDate' => '2026-11-10'],
            $b => ['_id' => $b, '_idreserve' => $reserveId, '_idpaymentProvider' => $provider, 'type' => 'credit', 'status' => 'pending', '_f_val' => 50, 'name' => 'Pagamento da reserva', 'readonly' => false],
        ];
        $transactions = [
            $a => ['_id' => $a, 'reserveId' => $reserveId, 'bankAccountId' => $provider, 'type' => 'credit', 'paid' => true,
                '_mcval' => ['BRL' => 50], 'payment' => ['paymentDate' => '2026-11-10']],
            $b => ['_id' => $b, 'reserveId' => $reserveId, 'bankAccountId' => $provider, 'type' => 'credit', 'paid' => false, '_mcval' => ['BRL' => 50]],
        ];
        if ($mode === 'invalid_payment_id') {
            unset($payments[$b]['_id']);
        }
        if ($mode === 'missing_transaction') {
            unset($transactions[$b]);
        }
        if ($mode === 'wrong_reservation') {
            $transactions[$b]['reserveId'] = str_repeat('d', 24);
        }
        if ($mode === 'amount_mismatch') {
            $transactions[$b]['_mcval']['BRL'] = 49;
        }
        $requestCounts = [];
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($mode, $reservation, $payments, $transactions, $a, $b, &$requestCounts) {
            foreach ([$a, $b] as $id) {
                if (str_ends_with($request->url(), '/finance/accounting-transactions/'.$id)) {
                    $requestCounts[$id] = ($requestCounts[$id] ?? 0) + 1;
                    if ($mode === 'changed_transaction' && $id === $b && $requestCounts[$id] > 1) {
                        return Http::response(array_replace($transactions[$b], ['_mcval' => ['BRL' => 49]]));
                    }

                    return isset($transactions[$id]) ? Http::response($transactions[$id]) : Http::response([], 404);
                }
            }
            if (str_ends_with($request->url(), '/payments')) {
                return Http::response($mode === 'opening_credit' ? [] : array_values($payments));
            }

            return Http::response($reservation);
        });
    }
}
