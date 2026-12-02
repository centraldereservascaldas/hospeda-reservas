<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\SearchAccommodationsRequest;
use App\Http\Resources\AccommodationSearchResource;
use App\Services\ImobSysSearchClient;
use App\Services\StaysAccommodationCatalog;
use App\Services\StaysAccommodationMapper;
use App\Services\StaysCalendarService;
use App\Services\StaysContentRateLimited;
use App\Services\StaysContentReadCache;
use App\Services\StaysExternalApiClient;
use App\Services\StaysOfferWarmup;
use App\Services\StaysSearchAvailabilityService;
use App\Services\StaysSimulator;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class AccommodationController extends Controller
{
    public function __construct(private readonly StaysExternalApiClient $stays, private readonly StaysAccommodationMapper $mapper, private readonly StaysAccommodationCatalog $accommodationCatalog, private readonly StaysContentReadCache $contentReads) {}

    public function resorts(StaysSimulator $simulator, ImobSysSearchClient $imobSys): JsonResponse
    {
        if ($simulator->enabled()) {
            $resorts = collect($simulator->catalog())->map(fn (array $item): array => [
                'id' => (string) ($item['complexName'] ?? $item['id'] ?? ''),
                'name' => trim((string) ($item['complexName'] ?? $item['title'] ?? '')),
            ])->filter(fn (array $item): bool => $item['id'] !== '' && $item['name'] !== '')
                ->unique('id')->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();

            return response()->json(['success' => true, 'source' => 'stays-simulated', 'total' => $resorts->count(), 'data' => $resorts]);
        }

        try {
            $properties = $this->contentReads->get('/content/properties', ['status' => 'active', 'limit' => 100, 'skip' => 0]);
        } catch (StaysContentRateLimited) {
            $properties = null;
        }
        if ($properties === null) {
            return response()->json(['success' => false, 'source' => 'unavailable', 'data' => []], 503);
        }

        $resorts = collect($properties)->map(fn (array $item): array => [
            'id' => (string) ($item['_id'] ?? $item['id'] ?? ''),
            'name' => $this->mapper->localized($item['_mstitle'] ?? null) ?: ($item['internalName'] ?? ''),
        ])->filter(fn (array $item): bool => $item['id'] !== '' && trim($item['name']) !== '')
            ->unique('id')->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();

        if ($imobSys->isEnabled()) {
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
            $resorts = $resorts->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();
        }

        return response()->json(['success' => true, 'source' => 'stays-live', 'total' => $resorts->count(), 'data' => $resorts]);
    }

    public function index(StaysSimulator $simulator): JsonResponse
    {
        if ($simulator->enabled()) {
            $listings = $simulator->catalog();

            return response()->json(['success' => true, 'source' => 'stays-simulated', 'count' => count($listings), 'data' => $listings]);
        }

        $fallback = $this->catalog();
        if (! $this->stays->isConfigured()) {
            if (app()->isProduction()) {
                return response()->json(['success' => false, 'source' => 'unavailable', 'count' => 0, 'data' => []], 503);
            }

            return response()->json(['success' => true, 'source' => 'local-catalog', 'count' => count($fallback), 'data' => $fallback]);
        }

        $catalog = $this->accommodationCatalog->get();
        if ($catalog === null) {
            return response()->json([
                'success' => false,
                'source' => 'unavailable',
                'message' => 'Não foi possível atualizar as acomodações na Stays agora.',
                'count' => 0,
                'data' => [],
            ], 503);
        }

        return response()->json($catalog);
    }

    public function media(string $id, ImobSysSearchClient $imobSys): JsonResponse
    {
        if ($imobSys->cachedProperty($id) === null && $imobSys->observedProperty($id) === null) {
            return response()->json(['success' => false, 'message' => 'Pesquise novamente este imóvel para carregar as fotos.'], 404);
        }

        $content = $imobSys->propertyContent($id);
        if ($content === null) {
            return response()->json(['success' => false, 'message' => 'Não foi possível carregar as fotos deste imóvel agora.'], 503);
        }

        return response()->json([
            'success' => true,
            'source' => 'imobsys-live',
            'data' => ['propertyId' => $id, 'images' => $content['images'], 'description' => $content['description']],
        ]);
    }

    public function show(string $id, StaysSimulator $simulator, ImobSysSearchClient $imobSys): JsonResponse
    {
        if (str_starts_with($id, 'imobsys-crcn-')) {
            $property = $imobSys->cachedProperty($id);
            $property = $property !== null
                ? $imobSys->enrichWithObservedContent($property)
                : $imobSys->observedProperty($id);

            return $property
                ? response()->json(['success' => true, 'data' => $property, 'source' => 'imobsys-live'])
                : response()->json(['success' => false, 'message' => 'A oferta ImobSys precisa ser pesquisada novamente.'], 404);
        }

        if ($simulator->enabled()) {
            $property = $simulator->find($id);

            return $property
                ? response()->json(['success' => true, 'data' => $property, 'source' => 'stays-simulated'])
                : response()->json(['success' => false, 'message' => 'Acomodação não encontrada na base simulada.'], 404);
        }

        $fallback = $this->catalog();
        $existing = collect($fallback)->first(fn (array $item): bool => ($item['id'] ?? null) === $id || ($item['staysListingId'] ?? null) === $id);
        $detailResponse = $this->stays->request('GET', '/content/listings/'.rawurlencode($id));
        $detail = $detailResponse?->successful() ? $detailResponse->json() : null;
        $detailId = is_array($detail) && ! array_is_list($detail)
            ? ($detail['id'] ?? $detail['code'] ?? $detail['_id'] ?? null)
            : null;
        $hasValidDetail = is_string($detailId) && trim($detailId) !== '';
        if ($detailResponse?->status() === 404 && app()->isProduction()) {
            return response()->json(['success' => false, 'message' => 'Acomodação não encontrada na base Stays.'], 404);
        }
        if ($hasValidDetail) {
            $existing = $this->mapper->map($detail, $fallback);
        } elseif (app()->isProduction()) {
            return response()->json(['success' => false, 'message' => 'Acomodação indisponível na Stays.'], 503);
        }
        if ($existing === null) {
            return response()->json(['success' => false, 'message' => 'Acomodação não encontrada na base Stays.'], 404);
        }

        $rooms = $this->stays->get('/content/listing-rooms/'.rawurlencode((string) ($existing['staysListingId'] ?? $id)));
        if (is_array($rooms)) {
            $existing['sleepingArrangements'] = array_map(fn (array $room, int $index): array => [
                'roomName' => $room['name'] ?? 'Quarto '.($index + 1),
                'bedType' => collect($room['beds'] ?? [])->map(fn (array $bed): string => ($bed['count'] ?? 1).' '.($bed['type'] ?? 'cama'))->implode(', ') ?: '1 cama de casal',
                'icon' => 'BedDouble',
            ], $rooms, array_keys($rooms));
        }

        return response()->json(['success' => true, 'data' => $existing]);
    }

    public function search(SearchAccommodationsRequest $request, StaysSimulator $simulator, StaysSearchAvailabilityService $availabilityService, StaysOfferWarmup $warmup, ImobSysSearchClient $imobSys): JsonResponse
    {
        $input = $request->validated();
        $from = $input['from'] ?? null;
        $to = $input['to'] ?? null;
        $guests = (int) ($input['guests'] ?? 1);
        $limit = (int) ($input['limit'] ?? 20);
        $skip = (int) ($input['skip'] ?? 0);
        if ($from && $to && $to <= $from) {
            return response()->json(['success' => false, 'code' => 'invalid_search_dates', 'message' => 'Informe um período válido.'], 422);
        }
        if ($simulator->enabled()) {
            $matches = collect($simulator->catalog())->filter(function (array $property) use ($input, $guests): bool {
                if (($property['maxGuests'] ?? 0) < $guests) {
                    return false;
                }
                if (isset($input['propertyId']) && ($property['staysPropertyId'] ?? null) !== $input['propertyId']) {
                    return false;
                }
                if (! empty($input['destination'])) {
                    $haystack = mb_strtolower(implode(' ', [$property['title'] ?? '', $property['subtitle'] ?? '', $property['description'] ?? '', $property['category'] ?? '', $property['complexName'] ?? '']));
                    if (! str_contains($haystack, mb_strtolower($input['destination']))) {
                        return false;
                    }
                }
                if (! empty($input['cities'])) {
                    return in_array($property['location']['city'] ?? '', $input['cities'], true);
                }

                return true;
            })->values();
            $data = $matches->all();
            if ($from && $to) {
                $data = collect($data)->map(function (array $property) use ($simulator, $from, $to, $guests): ?array {
                    $result = $simulator->quote((string) ($property['staysListingId'] ?? $property['id']), $from, $to, $guests);

                    return ($result['available'] ?? false) ? $result['property'] : null;
                })->filter()->values()->all();
            }
            $total = count($data);
            $data = array_slice($data, $skip, $limit);

            return response()->json(['success' => true, 'total' => $total, 'from' => $from, 'to' => $to, 'guests' => $guests, 'data' => $data, 'source' => 'stays-simulated']);
        }
        if ($from && $to) {
            $destination = trim((string) ($input['destination'] ?? ''));
            $verifiedPropertyId = ! empty($input['propertyId']) ? (string) $input['propertyId'] : $imobSys->verifiedStaysPropertyId($destination);
            $canUseImobSys = $imobSys->isEnabled() && ($input['purpose'] ?? 'search') !== 'discovery';
            $scanPriority = $canUseImobSys
                && ($destination !== '' || $verifiedPropertyId !== null);
            $combinedSearchKey = 'imobsys.mixed-search.v1.'.hash('sha256', json_encode([
                config('services.partner_api.base_url'), $from, $to, $guests, $destination,
                $input['propertyId'] ?? null, $input['cities'] ?? [],
            ], JSON_THROW_ON_ERROR));
            $knownStaysTotal = $canUseImobSys && ! $scanPriority ? Cache::get($combinedSearchKey) : null;
            $searchInput = $input;
            if ($verifiedPropertyId !== null) {
                $searchInput['propertyId'] = $verifiedPropertyId;
            }
            if ($scanPriority) {
                $searchInput['limit'] = 100;
                $searchInput['skip'] = 0;
            } elseif (is_int($knownStaysTotal) && $skip >= $knownStaysTotal) {
                $searchInput['limit'] = $limit;
                $searchInput['skip'] = $knownStaysTotal;
            } else {
                $searchInput['limit'] = $limit;
                $searchInput['skip'] = $skip;
            }
            $partnerOnlyPage = $canUseImobSys && ! $scanPriority && is_int($knownStaysTotal) && $skip >= $knownStaysTotal;
            $resolved = $partnerOnlyPage ? [
                'items' => [], 'unquotedCount' => 0, 'receivedCount' => 0,
                'meta' => [
                    'fetchedAt' => now()->toIso8601String(),
                    'expiresAt' => now()->addSeconds(max(1, min(60, (int) config('services.partner_api.cache_ttl', 25))))->toIso8601String(),
                ],
            ] : $availabilityService->search($searchInput);
            if ($resolved === null) {
                return response()->json(['success' => false, 'code' => 'availability_unavailable', 'message' => 'Não foi possível confirmar a disponibilidade agora. Tente novamente.'], 503);
            }

            $catalog = $partnerOnlyPage ? [] : $this->catalog();
            $allItems = $resolved['items'];
            $allUnquoted = $resolved['unquotedCount'];
            $meta = $resolved['meta'];
            if ($scanPriority) {
                $received = $resolved['receivedCount'];
                $pages = 1;
                while ($received === 100 && $pages < 5) {
                    $searchInput['skip'] = $pages * 100;
                    $next = $availabilityService->search($searchInput);
                    if ($next === null) {
                        return response()->json(['success' => false, 'code' => 'availability_unavailable', 'message' => 'Não foi possível consultar todas as opções da Stays. Tente novamente.'], 503);
                    }
                    $allItems = [...$allItems, ...$next['items']];
                    $allUnquoted += $next['unquotedCount'];
                    $received = $next['receivedCount'];
                    $pages++;
                    if (strtotime($next['meta']['expiresAt']) < strtotime($meta['expiresAt'])) {
                        $meta = $next['meta'];
                    }
                }
                if ($received === 100) {
                    return response()->json(['success' => false, 'code' => 'availability_incomplete', 'message' => 'A consulta da Stays não pôde ser concluída. Tente refinar a busca.'], 503);
                }
            }
            $mapped = array_map(function (array $listing) use ($catalog): array {
                $property = $this->mapper->map($listing, $catalog);
                $property['calculatedPrice'] = $listing['calculatedPrice'];
                $property['pricePerNight'] = $listing['calculatedPrice']['dailyRate'];

                return $property;
            }, $allItems);
            if ($destination !== '' && $verifiedPropertyId === null) {
                $normalizedDestination = mb_strtolower(Str::ascii($destination));
                $mapped = array_values(array_filter($mapped, static function (array $property) use ($normalizedDestination): bool {
                    $haystack = mb_strtolower(Str::ascii(implode(' ', array_filter([
                        $property['title'] ?? null,
                        $property['subtitle'] ?? null,
                        $property['description'] ?? null,
                        $property['complexName'] ?? null,
                        $property['location']['city'] ?? null,
                        $property['location']['neighborhood'] ?? null,
                    ], 'is_string'))));

                    return str_contains($haystack, $normalizedDestination);
                }));
            }

            $verifiedImobsysDestination = $verifiedPropertyId !== null
                ? $imobSys->verifiedCondominiumName($verifiedPropertyId)
                : null;
            $canAppendPartnerOffers = $canUseImobSys
                && (empty($input['propertyId']) || $verifiedImobsysDestination !== null);
            $staysPageEnded = $canUseImobSys && ! $scanPriority && $resolved['receivedCount'] < $limit;
            if ($staysPageEnded && ! $partnerOnlyPage) {
                $knownStaysTotal = $skip + $resolved['receivedCount'];
                Cache::put($combinedSearchKey, $knownStaysTotal, now()->addMinutes(10));
            }
            $partnerUnavailable = false;
            if ($canAppendPartnerOffers && ($scanPriority || $partnerOnlyPage || $staysPageEnded)) {
                $imobsysDestination = $verifiedImobsysDestination ?? $destination;

                $offers = $imobSys->offers($from, $to, $guests, $imobsysDestination);
                $partnerUnavailable = $offers === null;
                if ($offers === null) {
                    $observedResults = $this->appendObservedImobSysCatalog(
                        collect($mapped),
                        $imobsysDestination,
                        $guests,
                        $imobSys,
                    )->all();

                    if (count($observedResults) > count($mapped)) {
                        $imobSys->rememberProperties(array_values(array_filter(
                            $observedResults,
                            fn (array $item): bool => ($item['dataSource'] ?? null) === 'imobsys-live',
                        )));
                        $pageItems = array_slice($observedResults, $skip, $limit);
                        $receivedCount = count($pageItems);

                        return (new AccommodationSearchResource([
                            'source' => $mapped === [] ? 'imobsys-live' : 'stays-live',
                            'data' => $pageItems,
                            'from' => $from,
                            'to' => $to,
                            'guests' => $guests,
                            'unquotedCount' => $allUnquoted,
                            'meta' => $meta,
                            'pagination' => [
                                'receivedCount' => $receivedCount,
                                'nextSkip' => $skip + $receivedCount,
                                'hasMore' => $skip + $receivedCount < count($observedResults),
                            ],
                        ]))->response();
                    }

                    if ($scanPriority ? count($mapped) <= $skip : $mapped === []) {
                        return response()->json(['success' => false, 'code' => 'partner_unavailable', 'message' => 'Não foi possível consultar as opções do parceiro agora. Tente novamente.'], 503);
                    }
                }
                if ($offers !== null) {
                    $mappedOffers = $imobSys->mapOffers($offers, $from, $to);
                    $imobSys->rememberProperties($mappedOffers);
                    $staysCount = $scanPriority ? count($mapped) : (int) ($knownStaysTotal ?? $skip);
                    $partnerOffset = $scanPriority ? 0 : max(0, $skip + $resolved['receivedCount'] - $staysCount);
                    $partnerSlots = $scanPriority ? count($mappedOffers) : max(0, $limit - $resolved['receivedCount']);
                    $pageOffers = array_slice($mappedOffers, $partnerOffset, $partnerSlots);
                    $fetchedAt = now();
                    $expiresAt = $fetchedAt->copy()->addSeconds(max(1, min(60, (int) config('services.partner_api.cache_ttl', 25))));
                    foreach ($offers as $offer) {
                        if (is_int($offer['_crcnExpiresAt'] ?? null)) {
                            $expiresAt = $expiresAt->min(Carbon::createFromTimestamp($offer['_crcnExpiresAt']));
                        }
                    }

                    $combined = $scanPriority
                        ? [...$mapped, ...$mappedOffers]
                        : [...$mapped, ...$pageOffers];
                    $pageItems = $scanPriority ? array_slice($combined, $skip, $limit) : $combined;
                    $receivedCount = $scanPriority
                        ? count($pageItems)
                        : $resolved['receivedCount'] + count($pageOffers);
                    $hasMore = $scanPriority
                        ? count($combined) > $skip + $limit
                        : ($partnerOnlyPage || $staysPageEnded)
                            && $partnerOffset + count($pageOffers) < count($mappedOffers);
                    $responseMeta = $meta;
                    if ($offers !== [] && strtotime($expiresAt->toIso8601String()) < strtotime($meta['expiresAt'])) {
                        $responseMeta['expiresAt'] = $expiresAt->toIso8601String();
                    }

                    return (new AccommodationSearchResource([
                        'source' => $mapped === [] && $pageItems !== [] ? 'imobsys-live' : 'stays-live',
                        'data' => $pageItems,
                        'from' => $from,
                        'to' => $to,
                        'guests' => $guests,
                        'unquotedCount' => $allUnquoted,
                        'meta' => $responseMeta,
                        'pagination' => [
                            'receivedCount' => $receivedCount,
                            'nextSkip' => $skip + $receivedCount,
                            'hasMore' => $hasMore,
                        ],
                    ]))->response();
                }
            }

            if ($allUnquoted === 0) {
                $warmup->remember($input);
            }

            $pageItems = $scanPriority ? array_slice($mapped, $skip, $limit) : $mapped;
            $receivedCount = $scanPriority ? count($pageItems) : $resolved['receivedCount'];

            return (new AccommodationSearchResource([
                'data' => $pageItems,
                'from' => $from,
                'to' => $to,
                'guests' => $guests,
                'meta' => $meta,
                'unquotedCount' => $allUnquoted,
                'pagination' => [
                    'receivedCount' => $receivedCount,
                    'nextSkip' => $skip + $receivedCount,
                    'hasMore' => $scanPriority ? count($mapped) > $skip + $limit || $partnerUnavailable : $resolved['receivedCount'] === $limit || $partnerUnavailable,
                ],
            ]))->response();
        }

        if (app()->isProduction()) {
            $catalogResponse = $this->index($simulator);
            if ($catalogResponse->getStatusCode() !== 200) {
                return response()->json(['success' => false, 'source' => 'unavailable', 'data' => []], 503);
            }

            $catalog = $catalogResponse->getData(true)['data'] ?? [];
            $results = collect($catalog)->filter(function (array $item) use ($input, $guests): bool {
                if (($item['maxGuests'] ?? 0) < $guests || (isset($input['propertyId']) && ($item['staysPropertyId'] ?? null) !== $input['propertyId'])) {
                    return false;
                }
                if (! empty($input['destination'])) {
                    $haystack = mb_strtolower(implode(' ', [$item['title'] ?? '', $item['subtitle'] ?? '', $item['description'] ?? '', $item['category'] ?? '', $item['complexName'] ?? '']));
                    if (! str_contains($haystack, mb_strtolower($input['destination']))) {
                        return false;
                    }
                }
                if (! empty($input['cities']) && ! in_array($item['location']['city'] ?? '', $input['cities'], true)) {
                    return false;
                }

                return true;
            })->values();

            $results = $this->appendObservedImobSysCatalog(
                $results,
                trim((string) ($input['destination'] ?? '')),
                $guests,
                $imobSys,
            );
            $total = $results->count();
            $data = $results->slice($skip, $limit)->values();
            $imobSys->rememberProperties($data->filter(fn (array $item): bool => ($item['dataSource'] ?? null) === 'imobsys-live')->all());

            return response()->json([
                'success' => true,
                'total' => $total,
                'from' => null,
                'to' => null,
                'guests' => $guests,
                'data' => $data,
                'source' => 'stays-live',
                'pagination' => [
                    'receivedCount' => $data->count(),
                    'nextSkip' => $skip + $data->count(),
                    'hasMore' => $skip + $data->count() < $total,
                ],
            ]);
        }

        $results = collect($this->catalog())->filter(function (array $item) use ($input, $guests): bool {
            if (($item['maxGuests'] ?? 0) < $guests || (isset($input['propertyId']) && ($item['staysPropertyId'] ?? null) !== $input['propertyId'])) {
                return false;
            }
            if (! empty($input['destination'])) {
                $haystack = mb_strtolower(implode(' ', [$item['title'] ?? '', $item['subtitle'] ?? '', $item['description'] ?? '', $item['category'] ?? '', $item['complexName'] ?? '']));
                if (! str_contains($haystack, mb_strtolower($input['destination']))) {
                    return false;
                }
            }

            return true;
        })->values();
        $results = $this->appendObservedImobSysCatalog(
            $results,
            trim((string) ($input['destination'] ?? '')),
            $guests,
            $imobSys,
        );
        $nights = 1;
        if (isset($from, $to)) {
            $nights = max(1, now()->parse($from)->diffInDays(now()->parse($to)));
        }
        $data = $results->slice($skip, $limit)->map(function (array $item) use ($nights): array {
            $subtotal = ($item['pricePerNight'] ?? 0) * $nights;
            $cleaning = $item['cleaningFee'] ?? 0;
            $service = (int) round($subtotal * ($item['serviceFeeRate'] ?? 0));
            $item['calculatedPrice'] = ['nights' => $nights, 'dailyRate' => $item['pricePerNight'] ?? 0, 'basePrice' => $subtotal, 'cleaningFee' => $cleaning, 'serviceFee' => $service, 'totalAmount' => $subtotal + $cleaning + $service, 'currency' => 'BRL'];

            return $item;
        })->values();

        $total = $results->count();
        $imobSys->rememberProperties($data->filter(fn (array $item): bool => ($item['dataSource'] ?? null) === 'imobsys-live')->all());

        return response()->json([
            'success' => true,
            'total' => $total,
            'from' => null,
            'to' => null,
            'guests' => $guests,
            'data' => $data,
            'source' => 'stays-live',
            'pagination' => [
                'receivedCount' => $data->count(),
                'nextSkip' => $skip + $data->count(),
                'hasMore' => $skip + $data->count() < $total,
            ],
        ]);
    }

    /** @param Collection<int, array<string, mixed>> $staysProperties
     * @return Collection<int, array<string, mixed>>
     */
    private function appendObservedImobSysCatalog(Collection $staysProperties, string $destination, int $guests, ImobSysSearchClient $imobSys): Collection
    {
        if ($destination === '') {
            return $staysProperties;
        }

        $partnerProperties = $imobSys->observedCatalog($destination, $guests);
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

    public function calendar(Request $request, string $id, StaysSimulator $simulator, StaysCalendarService $calendarService): JsonResponse
    {
        $input = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d']]);
        $from = $input['from'] ?? now()->toDateString();
        $to = $input['to'] ?? now()->addDays(89)->toDateString();
        if ($to <= $from) {
            return response()->json(['success' => false, 'code' => 'invalid_calendar_range', 'message' => 'Período do calendário inválido.'], 400);
        }
        if ($simulator->enabled()) {
            $property = $simulator->find($id);
            if ($property === null) {
                return response()->json(['success' => false, 'message' => 'Acomodação não encontrada na base simulada.'], 404);
            }
            $listingId = (string) ($property['id'] ?? $id);

            return response()->json([
                'success' => true,
                'listingId' => $property['id'],
                'staysListingId' => $property['staysListingId'] ?? null,
                'currency' => 'BRL',
                'data' => $simulator->calendar($listingId, $from, $to),
                'source' => 'stays-simulated',
            ]);
        }
        $property = collect($this->catalog())->first(fn (array $item): bool => ($item['id'] ?? null) === $id || ($item['staysListingId'] ?? null) === $id);
        if ($property === null) {
            $detail = $this->stays->get('/content/listings/'.rawurlencode($id));
            $property = $detail ? $this->mapper->map($detail, $this->catalog()) : null;
        }
        if ($property === null) {
            return response()->json(['success' => false, 'message' => 'Acomodação não encontrada.'], 404);
        }
        $calendar = $calendarService->get((string) ($property['staysListingId'] ?? $id), $from, $to);
        if (! is_array($calendar)) {
            return response()->json(['success' => false, 'code' => 'calendar_unavailable', 'message' => 'Não foi possível carregar a disponibilidade atualizada.'], 503);
        }

        return response()->json(['success' => true, 'listingId' => $property['id'], 'staysListingId' => $property['staysListingId'] ?? null, 'currency' => 'BRL', 'data' => $calendar['data'], 'meta' => $calendar['meta'], 'source' => 'stays-live'])->header('Cache-Control', 'no-store');
    }

    public function staysListings(): JsonResponse
    {
        $catalog = $this->catalog();
        $live = $this->stays->get('/content/listings', ['limit' => 50, 'skip' => 0, 'status' => 'active']);
        if (is_array($live) && $live !== []) {
            return response()->json(array_map(fn (array $item): array => $this->listingPayload($this->mapper->map($item, $catalog)), $live));
        }

        if (app()->isProduction()) {
            return is_array($live) ? response()->json([]) : response()->json(['error' => 'Catálogo Stays indisponível'], 503);
        }

        return response()->json(array_map(fn (array $item): array => $this->listingPayload($item), $catalog));
    }

    public function staysListing(string $id): JsonResponse
    {
        $catalog = $this->catalog();
        $item = collect($catalog)->first(fn (array $property): bool => ($property['id'] ?? null) === $id || ($property['staysListingId'] ?? null) === $id);
        $detail = $this->stays->get('/content/listings/'.rawurlencode($id));
        if (is_array($detail)) {
            $item = $this->mapper->map($detail, $catalog);
        } elseif (app()->isProduction()) {
            return response()->json(['error' => 'Anúncio Stays indisponível'], 503);
        }

        return $item ? response()->json($this->listingPayload($item)) : response()->json(['error' => 'Listing not found in Stays'], 404);
    }

    public function rooms(string $id): JsonResponse
    {
        $item = collect($this->catalog())->first(fn (array $property): bool => ($property['id'] ?? null) === $id || ($property['staysListingId'] ?? null) === $id);
        if (! $item) {
            return response()->json(['error' => 'Rooms not found'], 404);
        }

        return response()->json(array_map(fn (array $room, int $index): array => ['_id' => 'room-'.($index + 1), 'name' => $room['roomName'], 'bedDescription' => $room['bedType'], 'beds' => [['type' => $room['bedType'], 'count' => 1]], 'icon' => $room['icon']], $item['sleepingArrangements'] ?? [], array_keys($item['sleepingArrangements'] ?? [])));
    }

    public function amenities(bool $property): JsonResponse
    {
        $items = $property ? [
            ['thermal_pools', 'Piscinas termais 24h'], ['water_park', 'Parque aquático'], ['parking', 'Estacionamento privativo'], ['reception_24h', 'Recepção 24h'], ['wet_bar', 'Bar molhado'], ['sauna', 'Sauna a vapor'], ['restaurant', 'Restaurante e lanchonete'],
        ] : [
            ['air_conditioning', 'Ar-condicionado'], ['wifi', 'Wi-Fi'], ['kitchen', 'Cozinha'], ['refrigerator', 'Geladeira'], ['microwave', 'Micro-ondas'], ['tv', 'TV'], ['dishes_silverware', 'Louças e talheres'], ['bed_linens', 'Roupa de cama e banho'],
        ];

        return response()->json(array_map(fn (array $item): array => ['code' => $item[0], 'name' => $item[1]], $items));
    }

    public function listingAmenities(): JsonResponse
    {
        return $this->amenities(false);
    }

    public function propertyAmenities(): JsonResponse
    {
        return $this->amenities(true);
    }

    public function searchListings(Request $request): JsonResponse
    {
        $input = $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'], 'guests' => ['nullable'], 'limit' => ['nullable', 'integer', 'min:1', 'max:100'], 'skip' => ['nullable', 'integer', 'min:0']]);
        $guestCount = max(1, (int) ($input['guests'] ?? 1));
        $nights = isset($input['from'], $input['to']) ? max(1, now()->parse($input['from'])->diffInDays(now()->parse($input['to']))) : 1;
        $items = collect($this->catalog())->filter(fn (array $item): bool => ($item['maxGuests'] ?? 0) >= $guestCount)->slice((int) ($input['skip'] ?? 0), (int) ($input['limit'] ?? 20));

        $live = $this->stays->post('/booking/search-listings', array_filter(['from' => $input['from'] ?? null, 'to' => $input['to'] ?? null, 'guests' => $guestCount, 'limit' => (int) ($input['limit'] ?? 20), 'skip' => (int) ($input['skip'] ?? 0)], fn ($value): bool => $value !== null));
        if (is_array($live)) {
            return response()->json($live);
        }

        return response()->json($items->map(function (array $item) use ($nights): array {
            $item = $this->listingPayload($item);
            $item['bookingPrice'] = ($item['bookingPrice'] ?? 0) * $nights + ($item['cleaningFee'] ?? 0);
            $item['dailyRate'] = $item['dailyRate'] ?? 0;
            $item['nights'] = $nights;

            return $item;
        })->values());
    }

    public function legacyCalendar(): JsonResponse
    {
        return response()->json(['error' => 'This local compatibility endpoint does not contain authoritative availability.'], 410);
    }

    private function catalog(): array
    {
        return $this->accommodationCatalog->fallback();
    }

    private function listingPayload(array $property): array
    {
        return [
            '_id' => $property['id'], 'code' => $property['staysListingId'] ?? $property['id'], '_mstitle' => ['pt_BR' => $property['title']], '_msdesc' => ['pt_BR' => $property['description']],
            '_i_maxGuests' => $property['maxGuests'], '_i_rooms' => $property['bedrooms'], '_i_beds' => $property['beds'], '_f_bathrooms' => $property['bathrooms'],
            'address' => ['street' => $property['location']['address'], 'neighborhood' => $property['location']['neighborhood'], 'city' => $property['location']['city'], 'state' => $property['location']['state'], 'country' => $property['location']['country']],
            'latLng' => ['lat' => $property['location']['lat'], 'lng' => $property['location']['lng']], 'instantBooking' => $property['instantBook'], 'bookingPrice' => $property['pricePerNight'],
            'cleaningFee' => $property['cleaningFee'], '_t_mainImageMeta' => ['url' => $property['images'][0] ?? null], 'images' => $property['images'], 'amenities' => $property['amenities'] ?? [],
            'listingAmenities' => $property['listingAmenities'] ?? [], 'propertyAmenities' => $property['propertyAmenities'] ?? [], 'sleepingArrangements' => $property['sleepingArrangements'] ?? [],
        ];
    }
}
