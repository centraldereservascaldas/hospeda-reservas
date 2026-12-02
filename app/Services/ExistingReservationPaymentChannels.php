<?php

namespace App\Services;

class ExistingReservationPaymentChannels
{
    public function __construct(private readonly StaysExternalApiClient $stays) {}

    /** @return array{pix: string|null, cards: array<int, string|null>} */
    public function snapshot(?string $gatewayProvider = null): array
    {
        if ($gatewayProvider === 'mercadopago_qr_orders') {
            return ['pix' => $this->validId(config('direct-booking.stays_mercadopago_pix_provider_id')), 'cards' => []];
        }
        $cardConfig = config('direct-booking.stays_cielo_card_provider_ids', []);
        $cards = [];
        foreach (range(1, 6) as $installments) {
            $cards[$installments] = $this->validId(is_array($cardConfig) ? ($cardConfig[$installments] ?? null) : null);
        }

        return ['pix' => $this->validId(config('direct-booking.stays_cielo_pix_provider_id')), 'cards' => $cards];
    }

    /** @param list<string> $gatewayMethods
     * @return list<string>
     */
    public function availableMethods(array $gatewayMethods, ?string $gatewayProvider = null): array
    {
        if (config('direct-booking.experimental_existing_cycle_settlement_enabled', false) === true
            && config('direct-booking.experimental_existing_ledger_audit_enabled', false) !== true) {
            return [];
        }
        $snapshot = $this->snapshot($gatewayProvider ?? (string) config('direct-booking.payment_provider'));
        $provider = $gatewayProvider ?? (string) config('direct-booking.payment_provider');

        return array_values(array_filter($gatewayMethods, fn (string $method): bool => match ($method) {
            'card' => $provider !== 'mercadopago_qr_orders' && $snapshot['pix'] !== null,
            'pix' => $snapshot['pix'] !== null,
            default => false,
        }));
    }

    /**
     * Both methods settle through the active external Cielo channel in Stays.
     *
     * @param  list<string>  $gatewayMethods
     * @param  list<mixed>  $payments
     * @return array{methods: list<string>, card_installments: list<int>}
     */
    public function availableForReceivable(array $gatewayMethods, array $payments, ?string $paymentId, ?string $gatewayProvider = null): array
    {
        $none = ['methods' => [], 'card_installments' => []];
        if ($paymentId === null) {
            return $none;
        }
        $matching = array_values(array_filter($payments, fn (mixed $payment): bool => is_array($payment) && ($payment['_id'] ?? null) === $paymentId));
        if (count($matching) !== 1 || ! is_string($matching[0]['_idpaymentProvider'] ?? null)) {
            return $none;
        }
        $provider = $matching[0]['_idpaymentProvider'];
        $snapshot = $this->snapshot($gatewayProvider);
        $configured = $this->availableMethods($gatewayMethods, $gatewayProvider);
        $methods = [];
        $installments = [];
        if (in_array('pix', $configured, true) && $snapshot['pix'] === $provider
            && $this->verifiedProvider($snapshot, 'pix', null, $gatewayProvider) === $provider) {
            $methods[] = 'pix';
        }
        if (in_array('card', $configured, true)
            && $this->verifiedProvider($snapshot, 'card', 1, $gatewayProvider) === $provider) {
            $methods[] = 'card';
            $installments = range(1, 6);
        }

        return ['methods' => $methods, 'card_installments' => $installments];
    }

    /** @param list<string> $gatewayMethods
     * @return array{methods: list<string>, card_installments: list<int>}
     */
    public function availableForNewReceivable(array $gatewayMethods, ?string $gatewayProvider = null): array
    {
        $snapshot = $this->snapshot($gatewayProvider);
        $configured = $this->availableMethods($gatewayMethods, $gatewayProvider);
        $methods = [];
        $installments = [];
        if (in_array('pix', $configured, true) && $this->verifiedProvider($snapshot, 'pix', null, $gatewayProvider) !== null) {
            $methods[] = 'pix';
        }
        if (in_array('card', $configured, true) && $this->verifiedProvider($snapshot, 'card', 1, $gatewayProvider) !== null) {
            $methods[] = 'card';
            $installments = range(1, 6);
        }

        return ['methods' => $methods, 'card_installments' => $installments];
    }

    /** @param array<string, mixed> $snapshot */
    public function verifiedProvider(array $snapshot, string $method, ?int $installments, ?string $gatewayProvider = null): ?string
    {
        $current = $this->snapshot($gatewayProvider);
        $candidate = $snapshot['pix'] ?? null;
        $expected = $current['pix'];
        $name = $gatewayProvider === 'mercadopago_qr_orders' ? 'Mercado Pago Pix' : 'Cielo Site Externo';
        if (! in_array($method, ['pix', 'card'], true) || ($gatewayProvider === 'mercadopago_qr_orders' && $method !== 'pix')
            || ($method === 'card' && ($installments === null || $installments < 1 || $installments > 6))
            || ! is_string($candidate) || ! is_string($expected) || ! hash_equals($expected, $candidate)) {
            return null;
        }
        $provider = $this->stays->get('/finance/payment-providers/'.rawurlencode($candidate));
        if (! is_array($provider) || ($provider['_id'] ?? null) !== $candidate || ($provider['status'] ?? null) !== 'active'
            || ! is_string($provider['internalName'] ?? null) || mb_strtolower(trim($provider['internalName'])) !== mb_strtolower($name)) {
            return null;
        }

        return $candidate;
    }

    private function validId(mixed $id): ?string
    {
        return is_string($id) && preg_match('/^[a-f0-9]{24}$/iD', $id) ? $id : null;
    }
}
