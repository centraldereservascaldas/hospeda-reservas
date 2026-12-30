<?php

namespace Tests\Feature;

use App\Models\DirectBookingOrder;
use App\Models\DirectBookingPaymentAttempt;
use App\Services\DirectStaysPaymentService;
use App\Services\ExistingReservationPaymentCycleRegistry;
use App\Services\LegalPageRegistry;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Synthetic end-to-end flow, with all Stays/Mercado Pago traffic faked. */
class ExistingReservationMercadoPagoCycleJourneyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->artisan('migrate');
        $this->useLegacyExistingReservationFixtures();
    }

    public function test_mercado_pago_deposit_and_remaining_balance_are_settled_sequentially(): void
    {
        $this->runDepositAndBalanceJourney(false);
    }

    public function test_legacy_approved_pix_without_cycle_can_be_reconciled_before_the_balance(): void
    {
        $this->runDepositAndBalanceJourney(true);
    }

    public function test_legacy_pix_is_not_recovered_when_gateway_reports_a_refund(): void
    {
        $this->runDepositAndBalanceJourney(true, true);
    }

    private function runDepositAndBalanceJourney(bool $legacy, bool $gatewayMismatch = false): void
    {
        $this->withoutExceptionHandling();
        config([
            'direct-booking.enabled' => true, 'direct-booking.payments_enabled' => true, 'direct-booking.confirmation_enabled' => true,
            'direct-booking.existing_reservation_checkout_enabled' => true, 'direct-booking.experimental_existing_order_history_enabled' => true,
            'direct-booking.experimental_existing_deposit_enabled' => true, 'direct-booking.experimental_existing_cycle_settlement_enabled' => true, 'direct-booking.experimental_existing_ledger_audit_enabled' => true,
            'direct-booking.payment_provider' => 'mercadopago_qr_orders', 'direct-booking.reservation_hold_minutes' => 60,
            'direct-booking.notification_queue_connection' => 'database', 'direct-booking.resume_token_ttl_days' => 2,
            'direct-booking.stays_payment_type' => 'credit', 'direct-booking.stays_payment_provider_id' => 'provider',
            'direct-booking.stays_mercadopago_pix_provider_id' => str_repeat('f', 24),
            'services.mercadopago_site_pix.enabled' => true, 'services.mercadopago_site_pix.user_id' => '123',
            'services.mercadopago_site_pix.application_id' => 'app', 'services.mercadopago_site_pix.access_token' => 'test-token',
            'services.mercadopago_site_pix.webhook_secret' => 'test-secret', 'services.mercadopago_site_pix.pos_external_id' => 'POS1',
            'services.mercadopago_site_pix.webhook_queue_connection' => 'database',
            'services.stays.base_url' => 'https://stays.test/external/v1', 'services.stays.client_id' => 'test', 'services.stays.client_secret' => 'test',
            'services.cielo.direct_environment' => 'sandbox', 'services.cielo.enabled' => true, 'services.cielo.pix_enabled' => true,
            'services.cielo.pix_qr_expiration_seconds' => 1800, 'services.cielo.merchant_id' => 'test-merchant', 'services.cielo.merchant_key' => 'test-key',
        ]);
        $reservationId = str_repeat('c', 24);
        $provider = str_repeat('f', 24);
        $amounts = [10, 10];
        $index = 0;
        $paid = 0;
        $completed = [];
        $current = null;
        $date = now('America/Sao_Paulo')->toDateString();
        $reservationType = 'reserved';
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use (&$paid, &$completed, &$current, &$index, &$reservationType, $reservationId, $provider, $date, $gatewayMismatch) {
            $this->assertSame(0, DB::transactionLevel(), 'External HTTP must remain outside the reservation lock.');
            if (str_contains($request->url(), 'stays.test')) {
                if (str_contains($request->url(), '/finance/payment-providers/')) {
                    return Http::response(['_id' => $provider, 'status' => 'active', 'internalName' => 'Mercado Pago Pix']);
                }
                if (str_contains($request->url(), '/content/listings/')) {
                    return Http::response(['_id' => str_repeat('e', 24), '_mstitle' => ['pt_BR' => 'Apartamento de teste']]);
                }
                if (str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/finance/accounting-transactions')) {
                    $rows = [];
                    foreach ([...array_values($completed), ...($current ? [$current] : [])] as $item) {
                        $settled = $item['status'] === 'completed';
                        $rows[] = ['_id' => $item['_id'], 'reserveId' => $reservationId, 'type' => 'credit', 'paid' => $settled,
                            'bankAccountId' => $provider, '_mcval' => ['BRL' => $item['_f_val']],
                            ...($settled ? ['payment' => ['paymentDate' => $date]] : [])];
                    }

                    return Http::response($rows);
                }
                if (str_contains($request->url(), '/finance/accounting-transactions/')) {
                    $id = basename($request->url());
                    $item = $completed[$id] ?? (($current['_id'] ?? null) === $id ? $current : null);
                    if ($item === null) {
                        return Http::response([], 404);
                    }
                    $settled = $item['status'] === 'completed';

                    return Http::response(['_id' => $id, 'reserveId' => $reservationId, 'type' => 'credit', 'paid' => $settled,
                        'bankAccountId' => $provider, '_mcval' => ['BRL' => $item['_f_val']],
                        ...($settled ? ['payment' => ['paymentDate' => $item['paymentDate'] ?? $date]] : [])]);
                }
                if ($request->method() === 'PATCH' && str_contains($request->url(), '/payments/')) {
                    $item = $current;
                    $item['status'] = 'completed';
                    $item['paymentDate'] = $date;
                    $item['desc'] = $request['desc'];
                    $item['name'] = $request['name'];
                    $item['_f_val'] = $request['_f_val'];
                    $completed[$item['_id']] = $item;
                    $paid += $item['_f_val'];
                    $current = null;

                    return Http::response([]);
                }
                if ($request->method() === 'POST' && str_ends_with($request->url(), '/payments')) {
                    $paymentId = str_repeat((string) (count($completed) + 1), 24);
                    $item = [...$request->data(), '_id' => $paymentId, '_idreserve' => $reservationId];
                    $completed[$paymentId] = $item;
                    $paid += $item['_f_val'];

                    return Http::response($item, 201);
                }
                if ($request->method() === 'GET' && str_contains($request->url(), '/payments/')) {
                    $id = basename($request->url());
                    $item = $completed[$id] ?? (($current['_id'] ?? null) === $id ? $current : null);

                    return $item ? Http::response($item) : Http::response([], 404);
                }
                if (str_ends_with($request->url(), '/payments')) {
                    return Http::response([...array_values($completed), ...($current ? [$current] : [])]);
                }
                if ($request->method() === 'PATCH' && str_ends_with($request->url(), '/booking/reservations/'.$reservationId)) {
                    $this->assertSame('booked', $request['type']);
                    $reservationType = 'booked';

                    return Http::response([]);
                }
                if ($request->method() === 'GET' && str_contains($request->url(), '/booking/reservations/')) {
                    return Http::response(['id' => 'ZY92K', 'partnerCode' => 'booking-test', '_id' => $reservationId,
                        '_idclient' => str_repeat('d', 24), '_idlisting' => str_repeat('e', 24), 'type' => $reservationType,
                        'checkInDate' => '2030-11-13', 'checkOutDate' => '2030-11-16', 'guests' => 1,
                        'creationDate' => now('America/Sao_Paulo')->toDateString(),
                        'guestsDetails' => ['adults' => 1, 'children' => 0, 'infants' => 0],
                        'price' => ['currency' => 'BRL', '_f_total' => 20], 'stats' => ['_f_totalPaid' => $paid], 'partner' => ['name' => 'API booking.com']]);
                }
            }
            if (str_contains($request->url(), 'api.mercadopago.com')) {
                $attempt = DirectBookingPaymentAttempt::query()->where('gateway_provider', 'mercadopago_qr_orders')->orderByDesc('created_at')->orderByDesc('id')->firstOrFail();
                $order = $attempt->order;
                $orderId = $attempt->gateway_order_id ?? 'ORDTEST'.($index + 1);
                $paymentId = $attempt->gateway_payment_id ?? 'PAYTEST12345'.($index + 1);
                if ($request->method() === 'POST') {
                    return Http::response(['id' => $orderId], 201);
                }
                if (str_contains($request->url(), '/v1/payments/')) {
                    return Http::response(['id' => 123456, 'status' => 'approved', 'status_detail' => 'accredited',
                        'payment_method_id' => 'pix', 'currency_id' => 'BRL', 'collector_id' => 123,
                        'external_reference' => $order->id, 'transaction_amount' => (float) $attempt->amount,
                        'date_approved' => ($attempt->paid_at ?? now())->toIso8601String()]);
                }

                return Http::response(['id' => $orderId, 'type' => 'qr', 'user_id' => '123', 'status' => $gatewayMismatch && $index === 1 ? 'refunded' : 'processed',
                    'status_detail' => 'accredited', 'external_reference' => $order->id,
                    'total_amount' => $attempt->amount, 'total_paid_amount' => $attempt->amount,
                    'config' => ['qr' => ['external_pos_id' => 'POS1']],
                    'transactions' => ['payments' => [['id' => $paymentId, 'amount' => $attempt->amount,
                        'paid_amount' => $attempt->amount, 'status' => 'processed', 'status_detail' => 'accredited',
                        'reference_id' => '123456', 'payment_method' => ['id' => 'pix']]]]]);
            }
            $this->fail('Unexpected external request: '.$request->method().' '.$request->url());
        });
        foreach ($amounts as $index => $amount) {
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.($index + 1)]);
            $current = $index === 0
                ? ['_id' => str_repeat('1', 24), '_idreserve' => $reservationId, '_idpaymentProvider' => $provider,
                    'type' => 'credit', 'status' => 'pending', '_f_val' => 20, 'name' => 'Pagamento da reserva']
                : null;
            $expectedBalanceCents = $index === 0 ? 2000 : 1000;
            $created = $this->withHeader('Idempotency-Key', 'three-order-key-123456-'.$index)
                ->postJson('/api/existing-reservations/ZY92K/checkout', ['expectedBalanceCents' => $expectedBalanceCents, 'paymentMethod' => 'pix', 'paymentPlan' => $index === 0 ? 'deposit' : 'full',
                    'guest' => ['fullName' => 'Test Guest', 'email' => 'guest@example.test', 'phone' => '64999999999', 'cpf' => '52998224725'], 'acceptedPayment' => true, ...$this->contractAcceptance()]);
            if ($gatewayMismatch && $index === 1) {
                $created->assertConflict()->assertJsonPath('code', 'existing_checkout_already_started');
                $this->assertDatabaseCount('direct_booking_orders', 1);
                $this->assertDatabaseCount('direct_booking_payment_attempts', 1);
                $this->assertDatabaseCount('existing_reservation_payment_cycles', 0);

                return;
            }
            $this->assertSame(201, $created->status(), json_encode($created->json()));
            $reference = $created->json('resume.reference');
            $token = $created->json('resume.token');
            $payment = $this->withHeaders(['Idempotency-Key' => 'three-payment-key-123456-'.$index, 'X-Checkout-Resume-Token' => $token])
                ->postJson('/api/checkout/'.$reference.'/payments', ['paymentMethod' => 'pix', 'paymentMethodId' => 'pix',
                    'payerIdentification' => ['type' => 'CPF', 'number' => '52998224725']]);
            $this->assertSame(201, $payment->status(), json_encode($payment->json()));
            $payment->assertJsonPath('payment.status', 'approved');
            $order = DirectBookingOrder::query()->where('public_reference', $reference)->firstOrFail();
            $result = app(DirectStaysPaymentService::class)->confirmPaidReservation($order);
            if ($index === 0) {
                $this->assertTrue($result['ready'], json_encode($result));
                $this->assertSame('existing_deposit_settled', $result['code']);
                $this->assertSame('entrada_conciliada', $order->fresh()->status->value);
                $this->assertSame('booked', $reservationType);
                $this->assertSame('booked', $order->fresh()->reservation_status);
                $this->assertSame(10.0, $paid);
                $this->assertSame(10.0, $completed[str_repeat('1', 24)]['_f_val']);
                if ($index === 0) {
                    $settledCycleCount = DB::table('existing_reservation_payment_cycles')->where('state', 'settled')->count();
                    $preparedCycles = app(ExistingReservationPaymentCycleRegistry::class)->prepare($reservationId);
                    $this->assertSame(1, $settledCycleCount);
                    $this->assertCount(1, $preparedCycles['verified'] ?? []);
                }
                if ($legacy) {
                    DB::table('existing_reservation_payment_cycles')->where('direct_booking_order_id', $order->id)->delete();
                }

            } else {
                $this->assertTrue($result['ready'], json_encode($result));
            }
        }
        $this->assertSame(20.0, $paid);
        $this->assertSame('booked', $reservationType);
        $this->assertCount(2, $completed);
        $this->assertDatabaseCount('direct_booking_orders', 2);
        $this->assertDatabaseCount('direct_booking_payment_attempts', 2);
        $this->assertSame(2, DB::table('existing_reservation_payment_cycles')->where('state', 'settled')->count());
    }

    /** @return array{acceptedContract: array{version: string, contentHash: string}} */
    private function contractAcceptance(): array
    {
        $contract = app(LegalPageRegistry::class)->find('contrato');
        $this->assertIsArray($contract);

        return ['acceptedContract' => ['version' => $contract['version'], 'contentHash' => hash('sha256', json_encode($contract, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))]];
    }
}
