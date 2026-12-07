<?php

namespace App\Services;

class AffiliateListingCatalog
{
    public function __construct(
        private readonly StaysAccommodationCatalog $staysCatalog,
        private readonly StaysSimulator $simulator,
        private readonly ImobSysSearchClient $imobSys,
        private readonly PartnerCheckoutAvailability $checkoutAvailability,
    ) {}

    /** @return list<array<string, mixed>>|null */
    public function get(): ?array
    {
        $staysListings = $this->simulator->enabled()
            ? $this->simulator->catalog()
            : ($this->staysCatalog->get()['data'] ?? null);
        $imobSysAvailable = $this->imobSysAvailable();
        if (! is_array($staysListings) && ! $imobSysAvailable) {
            return null;
        }

        $imobSysListings = $imobSysAvailable ? $this->imobSys->observedCatalog('', 1) : [];

        return [...(is_array($staysListings) ? $staysListings : []), ...$imobSysListings];
    }

    /** @return array{available: bool, listing: array<string, mixed>|null} */
    public function find(string $listingId): array
    {
        if (preg_match('/^imobsys-crcn-[1-9]\d{0,8}-[1-9]\d{0,11}$/', $listingId) === 1) {
            return [
                'available' => true,
                'listing' => $this->imobSysAvailable() ? $this->imobSys->observedProperty($listingId) : null,
            ];
        }

        $staysListings = $this->simulator->enabled()
            ? $this->simulator->catalog()
            : ($this->staysCatalog->get()['data'] ?? null);

        if (! is_array($staysListings)) {
            return ['available' => false, 'listing' => null];
        }

        return ['available' => true, 'listing' => collect($staysListings)->first(
            static fn (mixed $listing): bool => is_array($listing) && ($listing['id'] ?? null) === $listingId,
        )];
    }

    private function imobSysAvailable(): bool
    {
        return $this->imobSys->isEnabled()
            && ($this->checkoutAvailability->canUsePaymentMethod('pix') || $this->checkoutAvailability->canUsePaymentMethod('card'));
    }
}
