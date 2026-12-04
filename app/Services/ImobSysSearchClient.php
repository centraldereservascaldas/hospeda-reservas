<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use JsonException;

class ImobSysSearchClient
{
    private const OFFERS_PAGE_SIZE = 50;

    private const MAX_OFFERS_PAGES = 10;

    /** @return list<array<string, mixed>>|null */
    public function offers(string $from, string $to, int $guests, string $destination, ?string $propertyId = null, bool $fresh = false): ?array
    {
        if (! $this->isEnabled()) {
            return null;
        }

        $cacheKey = 'imobsys.search.shared.v4.'.hash('sha256', json_encode([
            config('services.partner_api.base_url'), $from, $to, $guests, $propertyId,
        ], JSON_THROW_ON_ERROR));

        $fetch = function () use ($from, $to, $guests, $propertyId, $fresh): ?array {
            $url = rtrim((string) config('services.partner_api.base_url'), '/').'/v1/offers';

            try {
                $offers = [];
                $page = 1;
                $hasMore = true;
                while ($hasMore && $page <= self::MAX_OFFERS_PAGES) {
                    $response = null;
                    for ($attempt = 0; $attempt < 2; $attempt++) {
                        try {
                            $response = $this->request()
                                ->connectTimeout(2)
                                ->timeout(max(2, min(75, (int) config('services.partner_api.timeout', 75))))
                                ->get($url, [
                                    'from' => $from,
                                    'to' => $to,
                                    'guests' => $guests,
                                    'page' => $page,
                                    'pageSize' => self::OFFERS_PAGE_SIZE,
                                    ...($propertyId === null ? [] : ['propertyId' => $propertyId]),
                                ]);
                        } catch (ConnectionException) {
                            if ($attempt === 0) {
                                usleep(150_000);

                                continue;
                            }

                            return null;
                        }

                        if (($response->serverError() || $response->status() === 429) && $attempt === 0) {
                            usleep(150_000);

                            continue;
                        }

                        break;
                    }

                    if (! $response?->successful()) {
                        return null;
                    }

                    $payload = $response->json();
                    $pageOffers = is_array($payload) ? ($payload['offers'] ?? null) : null;
                    $pagination = is_array($payload) ? ($payload['pagination'] ?? null) : null;
                    if (! is_array($pageOffers) || ! array_is_list($pageOffers)
                        || ! is_array($pagination)
                        || ($payload['success'] ?? null) !== true
                        || ($payload['from'] ?? null) !== $from
                        || ($payload['to'] ?? null) !== $to
                        || (int) ($payload['guests'] ?? 0) !== $guests
                        || (int) ($pagination['page'] ?? 0) !== $page
                        || (int) ($pagination['pageSize'] ?? 0) !== self::OFFERS_PAGE_SIZE
                        || ! is_bool($pagination['hasMore'] ?? null)) {
                        return null;
                    }

                    $observedAt = $payload['observedAt'] ?? null;
                    if ($pageOffers !== [] && (! is_string($observedAt) || strtotime($observedAt) === false || strtotime($observedAt) > now()->addSeconds(5)->timestamp)) {
                        return null;
                    }
                    if ($fresh && (! is_string($observedAt) || strtotime($observedAt) === false || strtotime($observedAt) < now()->subSeconds(30)->timestamp || strtotime($observedAt) > now()->addSeconds(5)->timestamp)) {
                        return null;
                    }
                    $supplierExpiresAt = $payload['expiresAt'] ?? null;
                    if ($fresh && (! is_string($supplierExpiresAt) || strtotime($supplierExpiresAt) === false || strtotime($supplierExpiresAt) <= now()->timestamp || strtotime($supplierExpiresAt) <= strtotime($observedAt))) {
                        return null;
                    }
                    if (($supplierExpiresAt !== null || $pageOffers !== []) && (! is_string($supplierExpiresAt) || strtotime($supplierExpiresAt) === false || strtotime($supplierExpiresAt) <= now()->timestamp)) {
                        return null;
                    }
                    if ($pageOffers !== [] && strtotime($supplierExpiresAt) <= strtotime($observedAt)) {
                        return null;
                    }
                    if (! is_string($observedAt) || strtotime($observedAt) === false) {
                        $observedAt = now()->toIso8601String();
                    }
                    $guestCountVerified = ($payload['guestCountVerified'] ?? null) === true;
                    $supplierExpiryTimestamp = is_string($supplierExpiresAt) ? strtotime($supplierExpiresAt) : null;
                    $offers = [...$offers, ...array_map(static fn (mixed $offer): mixed => is_array($offer) ? [...$offer, '_crcnObservedAt' => $observedAt, '_crcnGuestCountVerified' => $guestCountVerified, '_crcnSupplierExpiresAt' => $supplierExpiryTimestamp] : $offer, $pageOffers)];
                    if ($propertyId !== null && collect($pageOffers)->contains(fn (mixed $offer): bool => is_array($offer) && ($offer['id'] ?? null) === $propertyId)) {
                        $hasMore = false;
                        break;
                    }
                    $hasMore = $pagination['hasMore'];
                    $page++;
                }
                if ($hasMore) {
                    return null;
                }
            } catch (ConnectionException) {
                return null;
            }

            $expiresAt = now()->addSeconds(max(1, min(60, (int) config('services.partner_api.cache_ttl', 25))))->getTimestamp();

            return array_map(static fn (mixed $offer): mixed => is_array($offer) ? [...$offer, '_crcnExpiresAt' => is_int($offer['_crcnSupplierExpiresAt'] ?? null) ? min($expiresAt, $offer['_crcnSupplierExpiresAt']) : $expiresAt] : $offer, $offers);
        };
        $cacheSeconds = max(1, min(60, (int) config('services.partner_api.cache_ttl', 25)));
        $offers = $fresh ? $fetch() : Cache::get($cacheKey);
        if (! $fresh && ! is_array($offers)) {
            $offers = $fetch();
            if (is_array($offers)) {
                Cache::put($cacheKey, $offers, $cacheSeconds);
            }
        }

        if (! $fresh && is_array($offers) && collect($offers)->contains(static fn (mixed $offer): bool => is_array($offer) && is_int($offer['_crcnExpiresAt'] ?? null) && $offer['_crcnExpiresAt'] <= now()->timestamp)) {
            Cache::forget($cacheKey);
            $offers = $fetch();
            if (is_array($offers)) {
                Cache::put($cacheKey, $offers, $cacheSeconds);
            }
        }

        // The Diogo API may be unavailable while the supplier's public price
        // query is still responding. In that case, use the same read-only
        // date quote endpoint observed on the supplier's site. Never interpret
        // a listed price as confirmed stock or as permission to check out.
        $knownPropertyWithoutDestination = $destination === ''
            && $propertyId !== null
            && $this->observedProperty($propertyId) !== null;
        if ($offers === null || ($offers === [] && ($destination !== '' || $knownPropertyWithoutDestination))) {
            $offers = $this->publicOffers($from, $to, $guests, $destination, $propertyId);
        }

        if ($offers === null || collect($offers)->contains(static fn (mixed $offer): bool => is_array($offer) && is_int($offer['_crcnExpiresAt'] ?? null) && $offer['_crcnExpiresAt'] <= now()->timestamp)) {
            return null;
        }

        $normalizedDestination = $this->normalize($destination);

        return collect($offers)
            ->filter(function (mixed $offer) use ($normalizedDestination, $guests, $from, $to, $propertyId): bool {
                if (! is_array($offer)
                    || ($offer['from'] ?? null) !== $from
                    || ($offer['to'] ?? null) !== $to
                    || ! is_string($offer['id'] ?? null)
                    || preg_match('/^imobsys-crcn-[1-9]\d*-[1-9]\d*$/', $offer['id']) !== 1
                    || ($propertyId !== null && $offer['id'] !== $propertyId)
                    || ! is_int($offer['totalCents'] ?? null)
                    || $offer['totalCents'] < 1
                    || ! is_int($offer['capacity'] ?? null)
                    || $offer['capacity'] < $guests
                    || (int) ($offer['guests'] ?? 0) !== $guests
                    || ($offer['currency'] ?? null) !== 'BRL'
                    || ! is_int($offer['nights'] ?? null)
                    || $offer['nights'] < 1
                    || ! is_bool($offer['availabilityConfirmed'] ?? null)
                    || ($offer['reservationGuaranteed'] ?? null) !== false
                    || ($offer['status'] ?? null) !== 'offer_observed') {
                    return false;
                }

                $normalizedCondominium = $this->normalize((string) ($offer['condominiumName'] ?? ''));

                return $normalizedDestination === ''
                    || $this->matchesNormalizedDestination($normalizedCondominium, $normalizedDestination);
            })
            ->values()
            ->all();
    }

    /** @return list<array<string, mixed>>|null */
    private function publicOffers(string $from, string $to, int $guests, string $destination, ?string $propertyId): ?array
    {
        if ($destination === '' && $propertyId !== null) {
            $property = $this->observedProperty($propertyId);
            $destination = is_string($property['complexName'] ?? null) ? $property['complexName'] : '';
        }

        $catalog = $this->observedCatalog($destination, $guests);
        if ($propertyId !== null) {
            $catalog = array_values(array_filter($catalog, static fn (array $property): bool => ($property['id'] ?? null) === $propertyId));
        }
        if ($catalog === []) {
            return null;
        }

        $body = [
            'Ajax' => 'Ajax', 'Controller' => 'precos', 'action' => 'listaprecos',
            'periodo' => date('d-m-Y', strtotime($from)).','.date('d-m-Y', strtotime($to)),
            'condominio' => '', 'maxOcupantes' => '', 'minPax' => '1', 'addCrianca' => '0',
        ];
        $cacheKey = 'imobsys.public-offers.v1.'.hash('sha256', json_encode([$from, $to, $guests, $destination, $propertyId], JSON_THROW_ON_ERROR));

        $cachedOffers = Cache::get($cacheKey);
        if (is_array($cachedOffers)) {
            return $cachedOffers;
        }

        $offers = (function () use ($body, $catalog, $from, $to, $guests): ?array {
            $response = null;
            for ($attempt = 0; $attempt < 2; $attempt++) {
                try {
                    $response = Http::asForm()->accept('text/html')->connectTimeout(2)->timeout(12)->withoutRedirecting()
                        ->post('https://reservascrcn.com.br/', $body);
                } catch (ConnectionException) {
                    if ($attempt === 0) {
                        usleep(150_000);

                        continue;
                    }

                    return null;
                }

                if (($response->serverError() || $response->status() === 429) && $attempt === 0) {
                    usleep(150_000);

                    continue;
                }

                break;
            }
            if (! $response?->successful() || strlen($response->body()) > 3_000_000) {
                return null;
            }

            $html = $response->body();
            if (preg_match('/Fatal error|Uncaught|Stack trace:/i', strip_tags($html)) === 1) {
                return null;
            }
            $catalogById = collect($catalog)->keyBy('id');
            $offers = [];
            foreach (preg_match_all('/<tr\\b([^>]*)>([\\s\\S]*?)<\\/tr>/i', $html, $rows, PREG_SET_ORDER) ? $rows : [] as $row) {
                preg_match_all('/<td\\b[^>]*>([\\s\\S]*?)<\\/td>/i', $row[2], $cells);
                if (count($cells[1] ?? []) < 4) {
                    continue;
                }
                if (preg_match_all("~href=[\"']([^\"']+)[\"']~i", $cells[1][3], $links) < 1) {
                    continue;
                }
                $match = null;
                $matchingHref = null;
                foreach ($links[1] as $href) {
                    $url = parse_url(html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                    if (($url['scheme'] ?? null) !== 'https' || ($url['host'] ?? null) !== 'reservascrcn.com.br'
                        || preg_match('~^/parceiro/([1-9]\\d{0,8})/([1-9]\\d{0,11})/?$~', $url['path'] ?? '', $identity) !== 1) {
                        continue;
                    }
                    $id = 'imobsys-crcn-'.$identity[1].'-'.$identity[2];
                    if (isset($catalogById[$id])) {
                        $match = $catalogById[$id];
                        $matchingHref = $href;
                        break;
                    }
                }
                if (! is_array($match)) {
                    continue;
                }
                $query = parse_url(html_entity_decode((string) $matchingHref, ENT_QUOTES | ENT_HTML5, 'UTF-8'), PHP_URL_QUERY) ?: '';
                $expectedPeriod = date('d-m-Y', strtotime($from)).','.date('d-m-Y', strtotime($to));
                if (! str_starts_with($query, $expectedPeriod)) {
                    continue;
                }
                $priceCell = html_entity_decode(strip_tags($cells[1][2]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if (preg_match('/R\\$\\s*([\\d.]+(?:,\\d{2})?)\\s*no\\s+PIX/i', $priceCell, $price) !== 1) {
                    continue;
                }
                $amount = str_replace('.', '', $price[1]);
                $amount = str_replace(',', '.', $amount);
                if (! is_numeric($amount) || (float) $amount <= 0) {
                    continue;
                }
                $cents = (int) round((float) $amount * 100);
                $nights = (int) ((strtotime($to) - strtotime($from)) / 86400);
                if ($nights < 1 || isset($offers[$match['id']])) {
                    continue;
                }
                $offers[$match['id']] = [
                    'id' => $match['id'], 'condominiumName' => $match['complexName'] ?? $match['subtitle'] ?? '', 'unit' => $match['sourceUnit'] ?? '',
                    'title' => $match['title'], 'description' => $match['description'] ?? '',
                    'capacity' => $match['maxGuests'], 'from' => $from, 'to' => $to,
                    'guests' => $guests, 'nights' => $nights, 'totalCents' => $cents, 'currency' => 'BRL',
                    'status' => 'offer_observed', 'availabilityConfirmed' => false, 'reservationGuaranteed' => false,
                    'images' => $match['images'] ?? [], '_crcnObservedAt' => now()->toIso8601String(),
                    '_crcnGuestCountVerified' => false, '_crcnExpiresAt' => now()->addSeconds(20)->getTimestamp(),
                ];
            }

            if ($offers === []) {
                $plainText = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if (preg_match('/NÃO\s+HÁ\s+DISPONÍVEIS\s+NESTE\s+PERÍODO/iu', $plainText) === 1) {
                    return [];
                }

                return null;
            }

            return array_values($offers);
        })();

        if (is_array($offers)) {
            Cache::put($cacheKey, $offers, 20);
        }

        return $offers;
    }

    public function isEnabled(): bool
    {
        $baseUrl = (string) config('services.partner_api.base_url');

        return (bool) config('services.partner_api.search_fallback_enabled')
            && filter_var($baseUrl, FILTER_VALIDATE_URL) !== false
            && (parse_url($baseUrl, PHP_URL_SCHEME) === 'https' || app()->environment(['local', 'testing']))
            && parse_url($baseUrl, PHP_URL_USER) === null
            && parse_url($baseUrl, PHP_URL_QUERY) === null
            && parse_url($baseUrl, PHP_URL_FRAGMENT) === null
            && trim((string) config('services.partner_api.key')) !== '';
    }

    /**
     * @param  Collection<int, array{id: string, name: string}>  $resorts
     * @return Collection<int, array{id: string, name: string}>
     */
    public function appendCrosswalkResorts(Collection $resorts): Collection
    {
        $crosswalk = json_decode((string) @file_get_contents(base_path('integrations/imobsys/condominium-crosswalk.json')), true);
        $normalize = static fn (string $name): string => mb_strtolower(Str::ascii(trim((string) preg_replace('/^CRCN\s*[-–]\s*/iu', '', $name))));
        $existingNames = $resorts->map(fn (array $item): string => $normalize($item['name']))->all();
        $existingIds = $resorts->pluck('id')->all();
        foreach ($crosswalk['verified'] ?? [] as $item) {
            if (($item['imobsysStatus'] ?? null) !== 'active'
                || ! str_starts_with((string) ($item['matchStatus'] ?? ''), 'verified_')
                || in_array($item['staysPropertyId'] ?? null, $existingIds, true)
                || ! is_string($item['imobsysName'] ?? null) || ! is_string($item['imobsysProviderId'] ?? null)
                || trim($item['imobsysName']) === '' || ! ctype_digit($item['imobsysProviderId'])
                || in_array($normalize($item['imobsysName']), $existingNames, true)) {
                continue;
            }
            $resorts->push(['id' => 'imobsys-condo-'.$item['imobsysProviderId'], 'name' => $item['imobsysName']]);
            $existingNames[] = $normalize($item['imobsysName']);
        }
        foreach ($crosswalk['unmatched'] ?? [] as $item) {
            if (($item['source'] ?? null) !== 'imobsys' || ($item['providerStatus'] ?? null) !== 'active'
                || ! is_string($item['name'] ?? null) || ! is_string($item['providerId'] ?? null)
                || trim($item['name']) === '' || ! ctype_digit($item['providerId'])
                || in_array($normalize($item['name']), $existingNames, true)) {
                continue;
            }
            $resorts->push(['id' => 'imobsys-condo-'.$item['providerId'], 'name' => $item['name']]);
            $existingNames[] = $normalize($item['name']);
        }

        return $resorts->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();
    }

    public function verifiedStaysPropertyId(string $destination): ?string
    {
        $normalized = $this->normalize($destination);
        if ($normalized === '') {
            return null;
        }
        $path = base_path('integrations/imobsys/condominium-crosswalk.json');
        $contents = is_file($path) ? file_get_contents($path) : false;
        if (! is_string($contents)) {
            return null;
        }
        try {
            $crosswalk = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        $matches = [];
        foreach (($crosswalk['verified'] ?? []) as $mapping) {
            if (! is_array($mapping)
                || ! str_starts_with((string) ($mapping['matchStatus'] ?? ''), 'verified_')
                || ($mapping['staysStatus'] ?? null) !== 'active'
                || ($mapping['imobsysStatus'] ?? null) !== 'active'
                || ! is_string($mapping['staysPropertyId'] ?? null)
                || trim($mapping['staysPropertyId']) === '') {
                continue;
            }
            foreach (['canonicalName', 'staysName', 'imobsysName'] as $field) {
                if (is_string($mapping[$field] ?? null) && $this->normalize($mapping[$field]) === $normalized) {
                    $matches[$mapping['staysPropertyId']] = true;
                }
            }
        }

        return count($matches) === 1 ? (string) array_key_first($matches) : null;
    }

    public function verifiedCondominiumName(string $staysPropertyId): ?string
    {
        if (trim($staysPropertyId) === '') {
            return null;
        }

        $cacheKey = 'imobsys.crosswalk.'.hash('sha256', $staysPropertyId);

        $name = Cache::remember($cacheKey, 60, function () use ($staysPropertyId): string {
            $path = base_path('integrations/imobsys/condominium-crosswalk.json');
            $contents = is_file($path) ? file_get_contents($path) : false;
            if (! is_string($contents)) {
                return '';
            }

            try {
                $crosswalk = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return '';
            }

            $mappings = is_array($crosswalk) ? ($crosswalk['verified'] ?? null) : null;
            if (! is_array($mappings) || ! array_is_list($mappings)) {
                return '';
            }

            foreach ($mappings as $mapping) {
                if (! is_array($mapping)
                    || ($mapping['staysPropertyId'] ?? null) !== $staysPropertyId
                    || ! str_starts_with((string) ($mapping['matchStatus'] ?? ''), 'verified_')
                    || ($mapping['staysStatus'] ?? null) !== 'active'
                    || ($mapping['imobsysStatus'] ?? null) !== 'active'
                    || ! is_string($mapping['imobsysName'] ?? null)
                    || trim($mapping['imobsysName']) === '') {
                    continue;
                }

                return trim($mapping['imobsysName']);
            }

            return '';
        });

        return $name !== '' ? $name : null;
    }

    /** @param list<array<string, mixed>> $offers
     * @return list<array<string, mixed>>
     */
    public function mapOffers(array $offers, string $from, string $to): array
    {
        $nights = (int) ((strtotime($to) - strtotime($from)) / 86400);
        if ($nights < 1) {
            return [];
        }

        return array_map(function (array $offer) use ($from, $to, $nights): array {
            $observedProperty = $this->observedProperty((string) $offer['id']);
            $condominium = trim((string) ($offer['condominiumName'] ?? ''));
            $unit = trim((string) ($offer['unit'] ?? ''));
            $title = trim((string) ($offer['title'] ?? ''));
            if ($title === '') {
                $title = trim($condominium.($unit === '' ? '' : ' | Apto '.$unit));
            }
            $description = trim((string) ($offer['description'] ?? ''));
            if ($description === '') {
                $description = (string) ($observedProperty['description'] ?? '');
            }
            $images = $this->validImages($offer['images'] ?? null);
            if ($images === [] && is_array($observedProperty['images'] ?? null)) {
                $images = $observedProperty['images'];
            }

            return [
                'id' => $offer['id'],
                'dataSource' => 'imobsys-live',
                'capacityConfirmed' => ($offer['_crcnGuestCountVerified'] ?? false) === true,
                'imobsysOffer' => [
                    'from' => $from,
                    'to' => $to,
                    'nights' => $nights,
                    'totalAmount' => $offer['totalCents'] / 100,
                    'currency' => 'BRL',
                    'observedAt' => is_string($offer['_crcnObservedAt'] ?? null) ? $offer['_crcnObservedAt'] : now()->toIso8601String(),
                    'availabilityConfirmed' => false,
                    'expiresAt' => ((int) ($offer['_crcnExpiresAt'] ?? now()->addSeconds(max(1, min(60, (int) config('services.partner_api.cache_ttl', 25))))->getTimestamp())) * 1000,
                ],
                'title' => $title !== '' ? $title : trim($condominium.' '.$unit),
                'subtitle' => $condominium,
                'description' => $description,
                'category' => 'accommodation',
                'propertyType' => 'entire_place',
                'location' => [
                    'city' => 'Caldas Novas', 'state' => 'GO', 'country' => 'Brasil',
                    'neighborhood' => $condominium, 'address' => '', 'lat' => 0, 'lng' => 0,
                ],
                'pricePerNight' => 0,
                'cleaningFee' => 0,
                'serviceFeeRate' => 0,
                'rating' => 0,
                'reviewCount' => 0,
                'isSuperhost' => false,
                'isGuestFavorite' => false,
                'instantBook' => false,
                'images' => $images,
                'bedrooms' => 0,
                'beds' => 0,
                'bathrooms' => 0,
                'maxGuests' => $offer['capacity'],
                'amenities' => [],
                'highlights' => [],
                'sleepingArrangements' => [],
                'rules' => [],
                'host' => [
                    'name' => '', 'avatar' => '', 'joinedYear' => 0, 'isSuperhost' => false,
                    'responseTime' => '', 'responseRate' => '', 'bio' => '',
                ],
                'reviews' => [],
            ];
        }, $offers);
    }

    /** @return list<array<string, mixed>> */
    public function observedCatalog(string $destination, int $guests): array
    {
        if ($guests < 1) {
            return [];
        }

        $staysPropertyId = $this->verifiedStaysPropertyId($destination);
        $condominium = $staysPropertyId !== null
            ? ($this->verifiedCondominiumName($staysPropertyId) ?? $destination)
            : $destination;
        $normalizedDestination = $this->normalize($condominium);
        if ($normalizedDestination !== '' && strlen($normalizedDestination) < 3) {
            return [];
        }

        $path = base_path('integrations/imobsys/observed-property-catalog.json');
        $catalogVersion = is_file($path) ? (string) filemtime($path) : 'missing';
        $catalog = Cache::remember('imobsys.observed-catalog.v2.'.$catalogVersion, 3600, function () use ($path): array {
            $contents = is_file($path) ? file_get_contents($path) : false;
            if (! is_string($contents)) {
                return [];
            }

            try {
                $snapshot = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return [];
            }

            if (! is_array($snapshot)
                || ($snapshot['schemaVersion'] ?? null) !== 1
                || ($snapshot['catalogueComplete'] ?? null) !== false
                || ($snapshot['activeStatusConfirmed'] ?? null) !== false
                || ($snapshot['availabilityConfirmed'] ?? null) !== false
                || ($snapshot['pricingIncluded'] ?? null) !== false
                || ! is_array($snapshot['properties'] ?? null)
                || ! array_is_list($snapshot['properties'])) {
                return [];
            }

            return $snapshot['properties'];
        });

        return collect($catalog)
            ->filter(function (mixed $property) use ($normalizedDestination, $guests): bool {
                if (! is_array($property)
                    || ! in_array((string) ($property['base'] ?? ''), ['1', '31'], true)
                    || ! is_string($property['id'] ?? null)
                    || preg_match('/^imobsys-crcn-(?:1|31)-[1-9]\d{0,11}$/', $property['id']) !== 1
                    || ! is_string($property['title'] ?? null)
                    || trim($property['title']) === ''
                    || ! is_string($property['condominium'] ?? null)
                    || trim($property['condominium']) === ''
                    || ! is_string($property['unit'] ?? null)
                    || trim($property['unit']) === ''
                    || ! is_int($property['advertisedCapacity'] ?? null)
                    || $property['advertisedCapacity'] < $guests) {
                    return false;
                }

                $normalizedCondominium = $this->normalize($property['condominium']);

                return $normalizedDestination === ''
                    || $this->matchesNormalizedDestination($normalizedCondominium, $normalizedDestination);
            })
            ->map(function (array $property): array {
                $condominium = trim($property['condominium']);
                $base = (string) $property['base'];
                $reference = (string) $property['reference'];

                return [
                    'id' => $property['id'],
                    'dataSource' => 'imobsys-live',
                    'capacityConfirmed' => false,
                    'title' => trim($property['title']),
                    'subtitle' => $condominium,
                    'complexName' => $condominium,
                    'sourceUnit' => trim($property['unit']),
                    'description' => is_string($property['description'] ?? null) ? trim($property['description']) : '',
                    'category' => 'accommodation',
                    'propertyType' => 'entire_place',
                    'location' => [
                        'city' => 'Caldas Novas',
                        'state' => 'GO',
                        'country' => 'Brasil',
                        'neighborhood' => $condominium,
                        'address' => '',
                        'lat' => 0,
                        'lng' => 0,
                    ],
                    'pricePerNight' => 0,
                    'cleaningFee' => 0,
                    'serviceFeeRate' => 0,
                    'rating' => 0,
                    'reviewCount' => 0,
                    'isSuperhost' => false,
                    'isGuestFavorite' => false,
                    'instantBook' => false,
                    'images' => $this->validImages($property['images'] ?? null),
                    'bedrooms' => 0,
                    'beds' => 0,
                    'bathrooms' => 0,
                    'maxGuests' => $property['advertisedCapacity'],
                    'amenities' => [],
                    'highlights' => [],
                    'sleepingArrangements' => [],
                    'rules' => [],
                    'host' => [
                        'name' => '', 'avatar' => '', 'joinedYear' => 0, 'isSuperhost' => false,
                        'responseTime' => '', 'responseRate' => '', 'bio' => '',
                    ],
                    'reviews' => [],
                    'publicPagePath' => '/parceiro/'.$base.'/'.$reference,
                ];
            })
            ->values()
            ->all();
    }

    /** @return array<string, mixed>|null */
    public function observedProperty(string $id): ?array
    {
        // A direct property link may load without a live offer. This returns
        // observed metadata only; price and availability remain unconfirmed.
        if (preg_match('/^imobsys-crcn-(?:1|31)-[1-9]\d{0,11}$/', $id) !== 1) {
            return null;
        }

        $path = base_path('integrations/imobsys/observed-property-catalog.json');
        $contents = is_file($path) ? file_get_contents($path) : false;
        if (! is_string($contents)) {
            return null;
        }

        try {
            $snapshot = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        $entry = is_array($snapshot) && is_array($snapshot['properties'] ?? null)
            ? collect($snapshot['properties'])->first(static fn (mixed $item): bool => is_array($item) && ($item['id'] ?? null) === $id)
            : null;
        if (! is_array($entry) || ! is_string($entry['condominium'] ?? null) || trim($entry['condominium']) === '') {
            return null;
        }

        return collect($this->observedCatalog($entry['condominium'], 1))
            ->first(static fn (array $property): bool => ($property['id'] ?? null) === $id);
    }

    /** @return list<string>|null */
    public function propertyImages(string $id): ?array
    {
        return $this->propertyContent($id)['images'] ?? null;
    }

    /** @return array{images: list<string>, description: ?string}|null */
    public function propertyContent(string $id): ?array
    {
        if (preg_match('/^imobsys-crcn-[1-9]\d{0,8}-[1-9]\d{0,11}$/', $id) !== 1) {
            return null;
        }

        $cacheKey = 'imobsys.content.v5.'.hash('sha256', $id);

        return Cache::remember($cacheKey, 21600, function () use ($id): ?array {
            preg_match('/^imobsys-crcn-([1-9]\d{0,8})-([1-9]\d{0,11})$/', $id, $identity);
            $origin = 'https://reservascrcn.com.br';
            $url = $origin.'/parceiro/'.$identity[1].'/'.$identity[2];

            try {
                $response = Http::accept('text/html')
                    ->connectTimeout(2)
                    ->timeout(10)
                    ->withoutRedirecting()
                    ->get($url);
            } catch (ConnectionException) {
                return null;
            }

            if (! $response->successful()) {
                return null;
            }

            $html = $response->body();
            if ($this->publicPageInput($html, 'ImovRef') !== $identity[2]
                || $this->publicPageInput($html, 'BaseConsulta') !== $identity[1]) {
                return null;
            }

            preg_match_all('/\b(?:src|href|data-src)\s*=\s*(["\'])(.*?)\1/is', $html, $matches);
            $images = collect($matches[2] ?? [])
                ->map(function (string $candidate) use ($origin): ?string {
                    $candidate = html_entity_decode(trim($candidate), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    if ($candidate === '') {
                        return null;
                    }
                    $url = str_starts_with($candidate, '//')
                        ? 'https:'.$candidate
                        : (str_starts_with($candidate, '/') ? $origin.$candidate : $candidate);
                    $parts = parse_url($url);

                    if (($parts['scheme'] ?? null) !== 'https'
                        || ($parts['host'] ?? null) !== 'reservascrcn.com.br'
                        || isset($parts['user']) || isset($parts['pass'])
                        || preg_match('~^/fotos/[^/]+/imoveis/[^/]+/fotos/[^/?#]+\.(?:jpe?g|png|webp)$~i', $parts['path'] ?? '') !== 1) {
                        return null;
                    }

                    return $url;
                })
                ->filter()
                ->unique()
                ->take(30)
                ->values()
                ->all();

            return [
                'images' => $images,
                'description' => null,
            ];
        });
    }

    /** @param Collection<int, array<string, mixed>> $staysProperties
     * @return Collection<int, array<string, mixed>>
     */
    public function appendObservedImobSysCatalog(Collection $staysProperties, string $destination, int $guests): Collection
    {
        if ($destination === '') {
            return $staysProperties;
        }

        $partnerProperties = $this->observedCatalog($destination, $guests);
        if ($partnerProperties === []) {
            return $staysProperties;
        }

        $normalizedName = static function (string $value): string {
            $withoutPrefix = preg_replace('/^CRCN\s*[-–]\s*/iu', '', $value) ?? $value;
            $normalized = Str::ascii(mb_strtolower(trim($withoutPrefix)));

            return preg_replace('/[^a-z0-9]+/', '', $normalized) ?? '';
        };
        $staysUnits = $staysProperties->map(fn (array $property): array => [
            'condominium' => $normalizedName((string) ($property['complexName'] ?? $property['subtitle'] ?? '')),
            'title' => Str::ascii(mb_strtolower((string) ($property['title'] ?? ''))),
        ]);

        $partnerProperties = collect($partnerProperties)->reject(function (array $partner) use ($normalizedName, $staysUnits): bool {
            $condominium = $normalizedName((string) ($partner['complexName'] ?? ''));
            $unit = Str::ascii(mb_strtolower(trim((string) ($partner['sourceUnit'] ?? ''))));
            $unit = preg_replace('/[^a-z0-9]+/', '', $unit) ?? '';
            if ($condominium === '' || $unit === '') {
                return false;
            }

            return $staysUnits->contains(function (array $staysUnit) use ($condominium, $unit): bool {
                $sameCondominium = $staysUnit['condominium'] === $condominium
                    || (min(strlen($staysUnit['condominium']), strlen($condominium)) >= 8
                        && (str_contains($staysUnit['condominium'], $condominium)
                            || str_contains($condominium, $staysUnit['condominium'])));
                if (! $sameCondominium) {
                    return false;
                }

                return preg_match('/(?<![a-z0-9])'.preg_quote($unit, '/').'(?![a-z0-9])/', $staysUnit['title']) === 1;
            });
        });

        return $staysProperties->concat($partnerProperties)->values();
    }

    private function publicPageInput(string $html, string $id): ?string
    {
        preg_match_all('/<input\b[^>]*>/i', $html, $inputs);
        foreach ($inputs[0] ?? [] as $input) {
            if (preg_match('/\bid\s*=\s*(["\'])(.*?)\1/is', $input, $inputId) !== 1 || $inputId[2] !== $id) {
                continue;
            }
            if (preg_match('/\bvalue\s*=\s*(["\'])(.*?)\1/is', $input, $value) === 1) {
                return html_entity_decode($value[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }

        return null;
    }

    /** @param list<array<string, mixed>> $properties */
    public function rememberProperties(array $properties): void
    {
        foreach ($properties as $property) {
            if (is_string($property['id'] ?? null) && str_starts_with($property['id'], 'imobsys-crcn-')) {
                Cache::put('imobsys.property.'.hash('sha256', $property['id']), $property, now()->addMinutes(30));
            }
        }
    }

    /** @return array<string, mixed>|null */
    public function cachedProperty(string $id): ?array
    {
        $property = Cache::get('imobsys.property.'.hash('sha256', $id));

        return is_array($property) && ($property['id'] ?? null) === $id ? $property : null;
    }

    /** @param array<string, mixed> $property
     * @return array<string, mixed>
     */
    public function enrichWithObservedContent(array $property): array
    {
        $id = $property['id'] ?? null;
        $observedProperty = is_string($id) ? $this->observedProperty($id) : null;
        if ($observedProperty === null) {
            return $property;
        }

        if (! is_array($property['images'] ?? null) || $property['images'] === []) {
            $property['images'] = $observedProperty['images'] ?? [];
        }

        if (! is_string($property['description'] ?? null) || trim($property['description']) === '') {
            $property['description'] = $observedProperty['description'] ?? '';
        }

        return $property;
    }

    private function normalize(string $value): string
    {
        $normalized = Str::ascii(mb_strtolower($value));

        return preg_replace('/[^a-z0-9]+/', '', $normalized) ?? '';
    }

    private function matchesNormalizedDestination(string $normalizedCondominium, string $normalizedDestination): bool
    {
        if ($normalizedCondominium === '' || strlen($normalizedDestination) < 3) {
            return $normalizedCondominium === $normalizedDestination;
        }

        return str_contains($normalizedCondominium, $normalizedDestination);
    }

    private function request(): PendingRequest
    {
        return Http::acceptJson()->withToken((string) config('services.partner_api.key'))->withoutRedirecting();
    }

    /** @return list<string> */
    private function validImages(mixed $images): array
    {
        if (! is_array($images) || ! array_is_list($images)) {
            return [];
        }

        return array_values(array_filter($images, static function (mixed $image): bool {
            if (! is_string($image) || filter_var($image, FILTER_VALIDATE_URL) === false) {
                return false;
            }

            $url = parse_url($image);

            return ($url['scheme'] ?? null) === 'https'
                && ($url['host'] ?? null) === 'reservascrcn.com.br'
                && preg_match('~^/fotos/[^/]+/imoveis/[^/]+/fotos/~', $url['path'] ?? '') === 1;
        }));
    }
}
