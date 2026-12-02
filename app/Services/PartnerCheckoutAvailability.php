<?php

namespace App\Services;

use App\Models\PartnerCheckoutOrder;
use App\Services\Payments\CieloDirectConfiguration;

/** Separates the public ImobSys rollout from the local Cielo sandbox tooling. */
class PartnerCheckoutAvailability
{
    public function __construct(private readonly CieloDirectConfiguration $cielo) {}

    public function sandboxEnabled(): bool
    {
        return app()->environment(['local', 'testing'])
            && $this->cielo->environment() === 'sandbox'
            && (bool) config('services.partner_checkout_sandbox.enabled', false);
    }

    public function customerEnabled(): bool
    {
        return app()->isProduction()
            && (bool) config('services.partner_checkout_customer.enabled', false)
            && $this->cielo->environment() === 'production'
            && $this->cielo->canCharge()
            && (bool) config('services.partner_api.reservations_enabled', false)
            && is_string(config('services.partner_api.reservation_key'))
            && trim((string) config('services.partner_api.reservation_key')) !== '';
    }

    /** Keeps the seller queue available to finish already-started orders during rollout rollback. */
    public function operationsEnabled(): bool
    {
        return app()->environment(['local', 'testing'])
            || (app()->isProduction() && (
                (bool) config('services.partner_checkout_operations.enabled', false)
                || (bool) config('services.partner_checkout_customer.enabled', false)
            ));
    }

    public function recoveryEnabled(): bool
    {
        return $this->sandboxEnabled()
            || (app()->isProduction() && $this->operationsEnabled());
    }

    /** Production seller actions are limited to orders paid through production Cielo. */
    public function canOperateOnOrder(PartnerCheckoutOrder $order): bool
    {
        if (app()->environment(['local', 'testing'])) {
            return true;
        }

        return app()->isProduction()
            && $this->operationsEnabled()
            && is_string($order->payment_id)
            && $order->paymentAttempts()
                ->where('gateway_payment_id', $order->payment_id)
                ->where('gateway_provider', 'cielo')
                ->exists();
    }

    public function canReconcileProvider(string $provider): bool
    {
        return match ($provider) {
            // Reconciliation is read-only. Let existing local/test sandbox payments
            // settle even if new sandbox sales were paused after they were created.
            'cielo_sandbox' => app()->environment(['local', 'testing']) && $this->cielo->environment() === 'sandbox',
            'cielo' => app()->isProduction() && $this->cielo->isAllowed(),
            default => false,
        };
    }

    public function enabled(): bool
    {
        return $this->sandboxEnabled() || $this->customerEnabled();
    }

    public function enabledForRequest(string $path): bool
    {
        if (str_starts_with($path, 'api/partner-sandbox/')) {
            return $this->sandboxEnabled();
        }
        if (str_starts_with($path, 'api/owner/admin/partner-checkout/')
            || str_starts_with($path, 'api/owner/admin/partner-sandbox/')) {
            return $this->operationsEnabled();
        }

        return app()->isProduction() ? $this->customerEnabled() : $this->sandboxEnabled();
    }

    public function canUsePaymentMethod(string $method): bool
    {
        if ($this->sandboxEnabled()) {
            return true;
        }
        if (! $this->customerEnabled()) {
            return false;
        }

        return match ($method) {
            'pix' => (bool) $this->cielo->value('pix_enabled'),
            'card' => (bool) $this->cielo->value('sop_enabled'),
            default => false,
        };
    }
}
