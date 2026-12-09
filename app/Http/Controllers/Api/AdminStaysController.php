<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\AdminBrowseRequest;
use App\Services\HospedaAdminAccess;
use App\Services\StaysCalendarService;
use App\Services\StaysDiscoveryCatalog;
use App\Services\StaysExternalApiClient;
use App\Services\StaysPublicContentMapper;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AdminStaysController extends Controller
{
    public function __construct(
        private readonly StaysExternalApiClient $stays,
        private readonly StaysPublicContentMapper $mapper,
        private readonly HospedaAdminAccess $access,
    ) {}

    public function catalog(StaysDiscoveryCatalog $catalog): JsonResponse
    {
        $snapshot = $catalog->snapshot();
        abort_if($snapshot === null, 503, 'O catálogo da Stays está indisponível. Tente novamente após a próxima sincronização.');
        $properties = array_map(fn (array $item): array => [
            'id' => $item['id'], 'name' => $item['name'], 'city' => $item['city'], 'listingIds' => $item['listingIds'],
        ], array_values($snapshot['properties']));
        $listings = array_map(fn (array $item): array => [
            'id' => $item['id'], 'name' => $item['name'], 'propertyId' => $item['propertyId'], 'city' => $item['city'],
            'maxGuests' => $item['maxGuests'], 'bedrooms' => $item['bedrooms'],
        ], array_values($snapshot['listings']));

        return response()->json(['properties' => $properties, 'listings' => $listings, 'syncedAt' => $snapshot['syncedAt']]);
    }

    public function content(string $kind, string $identifier): JsonResponse
    {
        $path = $this->path($kind, $identifier);
        $current = $this->readContent($path, $identifier);

        return response()->json(['item' => $this->mapContent($current, $kind)]);
    }

    public function updateContent(Request $request, string $kind, string $identifier): JsonResponse
    {
        $input = $request->validate([
            'version' => ['required', 'regex:/^[a-f0-9]{64}$/'],
            'title' => ['required_without:image', 'string', 'max:200'],
            'description' => ['present_with:title', 'nullable', 'string', 'max:12000'],
            'image' => ['sometimes', 'file', 'image', 'mimes:jpeg,png,webp', 'max:5120'],
            'cover' => ['sometimes', 'boolean'],
        ]);
        $path = $this->path($kind, $identifier);

        try {
            return Cache::lock('hospeda-admin-content:'.hash('sha256', config('services.stays.base_url').':'.$path), 60)
                ->block(2, function () use ($request, $input, $kind, $identifier, $path): JsonResponse {
                    $current = $this->readContent($path, $identifier);
                    $before = $this->mapContent($current, $kind);
                    abort_unless(hash_equals($before['version'], $input['version']), 409, 'O conteúdo mudou na Stays. Recarregue antes de publicar.');
                    $descriptionField = $this->descriptionField($kind);
                    $payload = [];
                    if (array_key_exists('title', $input)) {
                        $payload['_mstitle'] = array_replace(is_array($current['_mstitle'] ?? null) ? $current['_mstitle'] : [], ['pt_BR' => e($input['title'])]);
                        $payload[$descriptionField] = array_replace(is_array($current[$descriptionField] ?? null) ? $current[$descriptionField] : [], ['pt_BR' => nl2br(e($input['description'] ?? ''), false)]);
                    }
                    $imageId = null;
                    if ($request->file('image')) {
                        $existing = $this->imageReferences($current);
                        $uploaded = $this->stays->uploadImage($request->file('image'));
                        $result = $uploaded?->json();
                        $imageId = is_array($result) && count($result) === 1 ? $this->mapper->identifier($result[0] ?? null) : '';
                        abort_if(! $uploaded?->successful() || $imageId === '', 502, 'A Stays não confirmou o upload da imagem.');
                        $this->access->record($request->user(), 'stays_foto_enviada', mb_substr($identifier.':'.$imageId, 0, 100));
                        $latest = $this->mapContent($this->readContent($path, $identifier), $kind);
                        abort_unless(hash_equals($before['version'], $latest['version']), 409, 'A foto foi enviada, mas a galeria mudou antes da associação. Recarregue o cadastro.');

                        $payload['images'] = [...$existing, ['_id' => $imageId]];
                        if (($input['cover'] ?? false) || empty($current['_idmainImage'])) {
                            $payload['_idmainImage'] = $imageId;
                        }
                    }

                    $saved = $this->stays->request('PATCH', $path, payload: $payload, timeout: 10);
                    abort_unless($saved?->successful(), 502, 'A Stays não confirmou a atualização. Recarregue o anúncio para conferir antes de tentar novamente.');
                    $confirmed = $this->readContent($path, $identifier);
                    $after = $this->mapContent($confirmed, $kind);
                    if ($imageId !== null) {
                        $confirmedIds = array_column($this->imageReferences($confirmed), '_id');
                        abort_unless(array_diff(array_column($payload['images'], '_id'), $confirmedIds) === [], 502, 'A galeria atualizada ainda não foi confirmada na Stays.');
                        abort_if(isset($payload['_idmainImage']) && ($confirmed['_idmainImage'] ?? null) !== $imageId, 502, 'A Stays ainda não confirmou a foto de capa.');
                    }
                    abort_if(isset($input['title']) && ($after['title'] !== $this->mapper->text(e($input['title']))
                        || $after['description'] !== $this->mapper->text(nl2br(e($input['description'] ?? ''), false))), 502, 'A versão atual na Stays ainda não confirma o texto enviado.');
                    $this->access->record($request->user(), 'stays_conteudo_confirmado', $identifier);

                    return response()->json(['item' => $after]);
                });
        } catch (LockTimeoutException) {
            return response()->json(['message' => 'Outra atualização está em andamento. Recarregue e tente novamente.'], 409);
        }
    }

    public function calendar(AdminBrowseRequest $request, string $identifier, StaysCalendarService $calendar): JsonResponse
    {
        [$from, $to] = $this->dateRange($request);
        $result = $calendar->get($identifier, $from, $to);
        abort_if($result === null, 503, 'O calendário da Stays está indisponível.');

        return response()->json($result);
    }

    public function reservations(AdminBrowseRequest $request, string $identifier): JsonResponse
    {
        [$from, $to] = $this->dateRange($request);
        $page = (int) ($request->validated('page') ?? 1);
        $records = $this->stays->get('/booking/reservations', [
            'listingId' => $identifier, 'from' => $from, 'to' => $to, 'dateType' => 'included',
            'skip' => ($page - 1) * 20, 'limit' => 20,
        ], timeout: 8);
        abort_if(! is_array($records) || ! array_is_list($records), 503, 'As reservas da Stays estão indisponíveis.');
        $items = array_values(array_filter(array_map(function (mixed $item): ?array {
            if (! is_array($item) || ($id = $this->mapper->identifier($item['id'] ?? $item['_id'] ?? null)) === '') {
                return null;
            }

            return [
                'id' => $id,
                'reservationKey' => $this->mapper->identifier($item['_id'] ?? null) ?: $id,
                'checkIn' => $item['checkInDate'] ?? null,
                'checkOut' => $item['checkOutDate'] ?? null,
                'status' => $item['type'] ?? null,
            ];
        }, $records)));

        $references = array_unique([...array_column($items, 'id'), ...array_column($items, 'reservationKey')]);
        $known = DB::table('direct_booking_orders')->whereIn('stays_reservation_id', $references)->orderBy('created_at')
            ->pluck('reservation_status', 'stays_reservation_id');

        return response()->json(['items' => array_map(function (array $item) use ($known): array {
            $item['localStatus'] = $known[$item['reservationKey']] ?? $known[$item['id']] ?? null;
            unset($item['reservationKey']);

            return $item;
        }, $items), 'hasMore' => count($records) === 20]);
    }

    /** @return array{string, string} */
    private function dateRange(AdminBrowseRequest $request): array
    {
        $today = now('America/Sao_Paulo')->startOfDay();
        $from = $request->validated('from') ?? $today->toDateString();
        $to = $request->validated('to') ?? $today->copy()->addDays(13)->toDateString();
        if (Carbon::parse($from)->diffInDays(Carbon::parse($to)) > 62) {
            throw ValidationException::withMessages(['to' => 'Selecione um intervalo de até 63 dias.']);
        }

        return [$from, $to];
    }

    private function path(string $kind, string $identifier): string
    {
        return '/content/'.$kind.'/'.rawurlencode($identifier);
    }

    /** @return array<string, mixed> */
    private function readContent(string $path, string $identifier): array
    {
        $current = $this->stays->get($path, timeout: 8);
        abort_if(! is_array($current) || ! in_array($identifier, [$current['_id'] ?? null, $current['id'] ?? null], true), 502, 'Não foi possível conferir este registro na Stays.');

        return $current;
    }

    private function descriptionField(string $kind): string
    {
        return $kind === 'properties' ? '_msdesc' : '_mssummary';
    }

    /** @param array<string, mixed> $current
     * @return array<string, mixed>
     */
    private function mapContent(array $current, string $kind): array
    {
        $field = $this->descriptionField($kind);
        $images = collect(is_array($current['_t_imagesMeta'] ?? null) ? $current['_t_imagesMeta'] : [])
            ->filter(fn (mixed $photo): bool => is_array($photo) && $this->mapper->image($photo['url'] ?? null) !== null)
            ->map(fn (array $photo): array => ['id' => $this->mapper->identifier($photo['_id'] ?? null), 'url' => $photo['url']])
            ->values();
        $version = hash('sha256', json_encode([$current['_mstitle'] ?? null, $current[$field] ?? null,
            $current['images'] ?? $current['_t_imagesMeta'] ?? null, $current['_idmainImage'] ?? null], JSON_THROW_ON_ERROR));

        return [
            'title' => $this->mapper->text($current['_mstitle'] ?? null),
            'description' => $this->mapper->text($current[$field] ?? null),
            'status' => $current['status'] ?? null,
            'cover' => $current['_idmainImage'] ?? null,
            'images' => $images,
            'version' => $version,
        ];
    }

    /** @param array<string, mixed> $current
     * @return list<array<string, mixed>>
     */
    private function imageReferences(array $current): array
    {
        $raw = $current['images'] ?? $current['_t_imagesMeta'] ?? null;
        abort_unless(is_array($raw) && array_is_list($raw), 409, 'A galeria atual não pôde ser confirmada. Recarregue antes de anexar fotos.');
        $references = [];
        foreach ($raw as $photo) {
            $id = is_array($photo) ? $this->mapper->identifier($photo['_id'] ?? null) : '';
            abort_if($id === '', 409, 'A galeria atual tem uma imagem sem referência verificável.');
            $references[] = ['_id' => $id, ...isset($photo['tags']) && is_array($photo['tags']) ? ['tags' => $photo['tags']] : []];
        }

        return $references;
    }
}
