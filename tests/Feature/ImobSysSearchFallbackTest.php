<?php

namespace Tests\Feature;

use App\Services\ImobSysSearchClient;
use App\Services\StaysAccommodationCatalog;
use App\Services\StaysAccommodationMapper;
use App\Services\StaysSearchAvailabilityService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use Tests\TestCase;

class ImobSysSearchFallbackTest extends TestCase
{
    public function test_browsing_property_photos_does_not_exhaust_the_quote_limit(): void
    {
        Http::preventStrayRequests();
        $this->mock(ImobSysSearchClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('cachedProperty')->times(30)->andReturn(null);
            $mock->shouldReceive('observedProperty')->times(30)->andReturn(null);
            $mock->shouldReceive('offers')->once()->andReturn([]);
            $mock->shouldReceive('mapOffers')->once()->with([], '2027-05-18', '2027-05-20')->andReturn([]);
            $mock->shouldReceive('rememberProperties')->once()->with([]);
        });

        for ($index = 0; $index < 30; $index++) {
            $this->getJson('/api/accommodations/imobsys-crcn-1-9999999/media')->assertNotFound();
        }
        $this->getJson('/api/accommodations/imobsys-crcn-1-9999999/media')->assertTooManyRequests();
        $this->getJson('/api/imobsys/offers?from=2027-05-18&to=2027-05-20&guests=2&propertyId=imobsys-crcn-1-1038')
            ->assertOk()->assertJsonPath('total', 0);

        Http::assertNothingSent();
    }

    public function test_public_period_table_does_not_turn_an_absent_unit_into_a_gateway_error(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.example.test/v1/offers*' => Http::response(['success' => false], 503),
            'https://reservascrcn.com.br/*' => Http::response('<table><tr><td>Outra unidade</td><td>18/05/2027 a 20/05/2027</td><td>R$ 500,00 no PIX</td><td><a href="https://reservascrcn.com.br/parceiro/1/9999999?18-05-2027,20-05-2027,CALDASIN,">Ver</a></td></tr></table>'),
        ]);

        $this->getJson('/api/imobsys/offers?from=2027-05-18&to=2027-05-20&guests=2&propertyId=imobsys-crcn-1-1038')
            ->assertOk()
            ->assertJsonPath('total', 0)
            ->assertJsonPath('data', []);

        Http::assertSentCount(3);
    }

    public function test_wrong_period_table_remains_a_consultation_error(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.example.test/v1/offers*' => Http::response(['success' => false], 503),
            'https://reservascrcn.com.br/*' => Http::response('<table><tr><td>Outra unidade</td><td>18/06/2027 a 20/06/2027</td><td>R$ 500,00 no PIX</td><td><a href="https://reservascrcn.com.br/parceiro/1/9999999?18-06-2027,20-06-2027,CALDASIN,">Ver</a></td></tr></table>'),
        ]);

        $this->getJson('/api/imobsys/offers?from=2027-05-18&to=2027-05-20&guests=2&propertyId=imobsys-crcn-1-1038')
            ->assertServiceUnavailable();

        Http::assertSentCount(3);
    }

    public function test_opening_different_units_reuses_the_period_quote_without_mixing_prices(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.example.test/v1/offers*' => Http::response(['success' => false], 503),
            'https://reservascrcn.com.br/*' => Http::response('<table><tr><td>AGUAS</td><td>18/05/2027 a 20/05/2027</td><td>R$ 500,00 no PIX</td><td><a href="https://reservascrcn.com.br/parceiro/1/1038?18-05-2027,20-05-2027,CALDASIN,">Ver</a></td></tr><tr><td>LAGOA</td><td>18/05/2027 a 20/05/2027</td><td>R$ 309,00 no PIX</td><td><a href="https://reservascrcn.com.br/parceiro/1/21?18-05-2027,20-05-2027,CALDASIN,">Ver</a></td></tr></table>'),
        ]);
        $client = app(ImobSysSearchClient::class);

        $first = $client->offers('2027-05-18', '2027-05-20', 2, '', 'imobsys-crcn-1-1038');
        $second = $client->offers('2027-05-18', '2027-05-20', 2, '', 'imobsys-crcn-1-21');

        $this->assertCount(1, $first);
        $this->assertSame(50000, $first[0]['totalCents']);
        $this->assertCount(1, $second);
        $this->assertSame('imobsys-crcn-1-21', $second[0]['id']);
        $this->assertSame(30900, $second[0]['totalCents']);
        Http::assertSentCount(5);
    }

    public function test_public_quote_refreshes_at_its_deadline_even_before_the_cache_entry_expires(): void
    {
        $start = now()->startOfSecond()->addMilliseconds(900);
        $this->travelTo($start);
        Http::preventStrayRequests();
        $table = '<table><tr><td>AGUAS</td><td>18/05/2027 a 20/05/2027</td><td>R$ %s no PIX</td><td><a href="https://reservascrcn.com.br/parceiro/1/1038?18-05-2027,20-05-2027,CALDASIN,">Ver</a></td></tr></table>';
        Http::fake([
            'https://api.example.test/v1/offers*' => Http::response([
                'success' => true, 'from' => '2027-05-18', 'to' => '2027-05-20', 'guests' => 2,
                'offers' => [], 'pagination' => ['page' => 1, 'pageSize' => 50, 'hasMore' => false],
            ]),
            'https://reservascrcn.com.br/*' => Http::sequence()->push(sprintf($table, '500,00'))->push(sprintf($table, '600,00')),
        ]);
        $client = app(ImobSysSearchClient::class);

        try {
            $this->assertSame(50000, $client->offers('2027-05-18', '2027-05-20', 2, '', 'imobsys-crcn-1-1038')[0]['totalCents']);
            $this->travelTo($start->copy()->addSeconds(19)->addMilliseconds(200));
            $this->assertSame(60000, $client->offers('2027-05-18', '2027-05-20', 2, '', 'imobsys-crcn-1-1038')[0]['totalCents']);
            Http::assertSentCount(3);
        } finally {
            $this->travelBack();
        }
    }

    public function test_public_quote_snapshot_keeps_dates_and_guest_counts_separate(): void
    {
        Http::preventStrayRequests();
        $table = '<table><tr><td>AGUAS</td><td>Período consultado</td><td>R$ %s no PIX</td><td><a href="https://reservascrcn.com.br/parceiro/1/1038?%s,CALDASIN,">Ver</a></td></tr></table>';
        Http::fake([
            'https://api.example.test/v1/offers*' => Http::response(['success' => false], 503),
            'https://reservascrcn.com.br/*' => Http::sequence()
                ->push(sprintf($table, '500,00', '18-05-2027,20-05-2027'))
                ->push(sprintf($table, '600,00', '18-05-2027,20-05-2027'))
                ->push(sprintf($table, '700,00', '21-05-2027,23-05-2027')),
        ]);
        $client = app(ImobSysSearchClient::class);

        $this->assertSame(50000, $client->offers('2027-05-18', '2027-05-20', 2, '', 'imobsys-crcn-1-1038')[0]['totalCents']);
        $this->assertSame(60000, $client->offers('2027-05-18', '2027-05-20', 3, '', 'imobsys-crcn-1-1038')[0]['totalCents']);
        $this->assertSame(70000, $client->offers('2027-05-21', '2027-05-23', 2, '', 'imobsys-crcn-1-1038')[0]['totalCents']);
        Http::assertSentCount(9);
    }

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'cache.default' => 'array',
            'services.stays.base_url' => 'https://stays.test/external/v1',
            'services.stays.client_id' => 'client',
            'services.stays.client_secret' => 'secret',
            'services.stays.search_cache_store' => 'array',
            'services.stays.content_cache_store' => 'array',
            'services.stays.search_cache_ttl' => 45,
            'services.partner_api.base_url' => 'https://api.example.test',
            'services.partner_api.key' => 'test-api-key',
            'services.partner_api.search_fallback_enabled' => true,
            'services.partner_api.cache_ttl' => 25,
        ]);
    }

    public function test_fresh_supplier_lookup_does_not_reuse_site_cache(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://api.example.test/v1/offers*' => Http::response([
            'success' => true,
            'from' => '2027-01-10',
            'to' => '2027-01-12',
            'guests' => 2,
            'observedAt' => now()->toIso8601String(),
            'expiresAt' => now()->addSeconds(20)->toIso8601String(),
            'offers' => [],
            'pagination' => ['page' => 1, 'pageSize' => 50, 'hasMore' => false],
        ])]);
        $client = app(ImobSysSearchClient::class);
        $client->offers('2027-01-10', '2027-01-12', 2, '', 'imobsys-crcn-2-663');
        $client->offers('2027-01-10', '2027-01-12', 2, '', 'imobsys-crcn-2-663');
        $client->offers('2027-01-10', '2027-01-12', 2, '', 'imobsys-crcn-2-663', true);
        Http::assertSentCount(2);
    }

    public function test_transient_partner_api_failure_is_not_cached_as_an_empty_result(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.example.test/v1/offers*' => Http::sequence()
                ->push(['success' => false], 503)
                ->push(['success' => false], 503)
                ->push([
                    'success' => true,
                    'from' => '2027-05-18',
                    'to' => '2027-05-20',
                    'guests' => 2,
                    'observedAt' => now()->toIso8601String(),
                    'expiresAt' => now()->addSeconds(20)->toIso8601String(),
                    'offers' => [[
                        'id' => 'imobsys-crcn-1-1038',
                        'condominiumName' => 'AGUAS DA FONTE',
                        'capacity' => 5,
                        'from' => '2027-05-18',
                        'to' => '2027-05-20',
                        'guests' => 2,
                        'nights' => 2,
                        'totalCents' => 50000,
                        'currency' => 'BRL',
                        'status' => 'offer_observed',
                        'availabilityConfirmed' => false,
                        'reservationGuaranteed' => false,
                    ]],
                    'pagination' => ['page' => 1, 'pageSize' => 50, 'hasMore' => false],
                ]),
            'https://reservascrcn.com.br/*' => Http::sequence()
                ->push('temporarily unavailable', 503)
                ->push('temporarily unavailable', 503),
        ]);

        $client = app(ImobSysSearchClient::class);
        $this->assertNull($client->offers('2027-05-18', '2027-05-20', 2, ''));
        $offers = $client->offers('2027-05-18', '2027-05-20', 2, '');

        $this->assertCount(1, $offers);
        $this->assertSame(50000, $offers[0]['totalCents']);
        Http::assertSentCount(5);
    }

    public function test_transient_public_quote_failure_is_not_cached_and_can_recover(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.example.test/v1/offers*' => Http::response([
                'success' => true,
                'from' => '2027-05-18',
                'to' => '2027-05-20',
                'guests' => 2,
                'observedAt' => now()->toIso8601String(),
                'expiresAt' => now()->addSeconds(20)->toIso8601String(),
                'offers' => [],
                'pagination' => ['page' => 1, 'pageSize' => 50, 'hasMore' => false],
            ]),
            'https://reservascrcn.com.br/*' => Http::sequence()
                ->push('temporarily unavailable', 503)
                ->push('temporarily unavailable', 503)
                ->push('<table><tr><td><b>AGUAS DA FONTE | B0205</b><div>01 quarto, até 5 pessoas</div></td><td>18/05/2027 a 20/05/2027</td><td>R$ 500,00 no PIX</td><td><a href="https://reservascrcn.com.br/parceiro/1/1038?18-05-2027,20-05-2027,CALDASIN,&adultos=2">Ver</a></td></tr></table>'),
        ]);

        $client = app(ImobSysSearchClient::class);
        $this->assertNull($client->offers('2027-05-18', '2027-05-20', 2, 'AGUAS'));
        $offers = $client->offers('2027-05-18', '2027-05-20', 2, 'AGUAS');

        $this->assertCount(1, $offers);
        $this->assertSame(50000, $offers[0]['totalCents']);
        Http::assertSentCount(4);
    }

    public function test_public_quote_fallback_can_fill_a_broad_dated_search_when_partner_api_is_unavailable(): void
    {
        Http::preventStrayRequests();
        Cache::flush();
        Http::fake([
            'https://api.example.test/v1/offers*' => Http::response(['success' => false], 503),
            'https://reservascrcn.com.br/*' => Http::response('<table><tr><td><b>AGUAS DA FONTE | B0205</b><div>01 quarto, até 5 pessoas</div></td><td>18/05/2027 a 20/05/2027</td><td>R$ 500,00 no PIX</td><td><a href="https://reservascrcn.com.br/parceiro/1/1038?18-05-2027,20-05-2027,CALDASIN,&adultos=2">Ver</a></td></tr></table>'),
        ]);

        $offers = app(ImobSysSearchClient::class)->offers('2027-05-18', '2027-05-20', 2, '');

        $this->assertCount(1, $offers);
        $this->assertSame('imobsys-crcn-1-1038', $offers[0]['id']);
        $this->assertSame(50000, $offers[0]['totalCents']);
        $this->assertFalse($offers[0]['availabilityConfirmed']);
        Http::assertSentCount(3);
    }

    public function test_search_reads_more_than_five_pages_of_live_partner_offers(): void
    {
        Http::preventStrayRequests();
        $seenPages = [];
        Http::fake(['https://api.example.test/v1/offers*' => function (Request $request) use (&$seenPages) {
            $page = (int) $request['page'];
            $seenPages[] = $page;
            $offset = ($page - 1) * 50;
            $count = min(50, 270 - $offset);
            $offers = [];

            for ($index = 0; $index < $count; $index++) {
                $reference = 1000 + $offset + $index;
                $offers[] = [
                    'id' => "imobsys-crcn-1-{$reference}",
                    'condominiumName' => 'Condomínio de teste',
                    'from' => '2027-01-10',
                    'to' => '2027-01-12',
                    'guests' => 2,
                    'nights' => 2,
                    'capacity' => 5,
                    'totalCents' => 52300,
                    'currency' => 'BRL',
                    'status' => 'offer_observed',
                    'availabilityConfirmed' => false,
                    'reservationGuaranteed' => false,
                ];
            }

            return Http::response([
                'success' => true,
                'from' => '2027-01-10',
                'to' => '2027-01-12',
                'guests' => 2,
                'observedAt' => now()->toIso8601String(),
                'expiresAt' => now()->addSeconds(20)->toIso8601String(),
                'offers' => $offers,
                'pagination' => ['page' => $page, 'pageSize' => 50, 'hasMore' => $offset + $count < 270],
            ]);
        }]);

        $offers = app(ImobSysSearchClient::class)->offers('2027-01-10', '2027-01-12', 2, '');

        $this->assertCount(270, $offers);
        $this->assertSame([1, 2, 3, 4, 5, 6], $seenPages);
        Http::assertSentCount(6);
    }

    public function test_fresh_supplier_lookup_rejects_stale_or_missing_observation_time(): void
    {
        Http::preventStrayRequests();
        $body = ['success' => true, 'from' => '2027-01-10', 'to' => '2027-01-12', 'guests' => 2, 'offers' => [], 'pagination' => ['page' => 1, 'pageSize' => 50, 'hasMore' => false]];
        Http::fakeSequence()->push([...$body, 'observedAt' => now()->subMinute()->toIso8601String()])->push($body);
        $client = app(ImobSysSearchClient::class);
        $this->assertNull($client->offers('2027-01-10', '2027-01-12', 2, '', 'imobsys-crcn-2-663', true));
        $this->assertNull($client->offers('2027-01-10', '2027-01-12', 2, '', 'imobsys-crcn-2-663', true));
        Http::assertSentCount(2);
    }

    public function test_fresh_supplier_lookup_rejects_expired_or_missing_expiry(): void
    {
        Http::preventStrayRequests();
        $body = ['success' => true, 'from' => '2027-01-10', 'to' => '2027-01-12', 'guests' => 2, 'observedAt' => now()->subSeconds(10)->toIso8601String(), 'offers' => [], 'pagination' => ['page' => 1, 'pageSize' => 50, 'hasMore' => false]];
        Http::fakeSequence()->push([...$body, 'expiresAt' => now()->subSecond()->toIso8601String()])->push($body)->push([...$body, 'expiresAt' => now()->addSeconds(20)->toIso8601String()]);
        $client = app(ImobSysSearchClient::class);
        $this->assertNull($client->offers('2027-01-10', '2027-01-12', 2, '', 'imobsys-crcn-2-663', true));
        $this->assertNull($client->offers('2027-01-10', '2027-01-12', 2, '', 'imobsys-crcn-2-663', true));
        $this->assertSame([], $client->offers('2027-01-10', '2027-01-12', 2, '', 'imobsys-crcn-2-663', true));
        Http::assertSentCount(3);
    }

    public function test_fresh_supplier_offer_never_outlives_supplier_expiry(): void
    {
        Http::preventStrayRequests();
        $expiry = now()->addSeconds(10)->startOfSecond();
        Http::fake(['https://api.example.test/v1/offers*' => Http::response(['success' => true, 'from' => '2027-01-10', 'to' => '2027-01-12', 'guests' => 2, 'observedAt' => now()->toIso8601String(), 'expiresAt' => $expiry->toIso8601String(), 'guestCountVerified' => true, 'offers' => [['id' => 'imobsys-crcn-2-663', 'capacity' => 5, 'from' => '2027-01-10', 'to' => '2027-01-12', 'guests' => 2, 'nights' => 2, 'totalCents' => 52300, 'currency' => 'BRL', 'status' => 'offer_observed', 'availabilityConfirmed' => true, 'reservationGuaranteed' => false]], 'pagination' => ['page' => 1, 'pageSize' => 50, 'hasMore' => false]])]);
        $offers = app(ImobSysSearchClient::class)->offers('2027-01-10', '2027-01-12', 2, '', 'imobsys-crcn-2-663', true);
        $this->assertCount(1, $offers);
        $this->assertSame($expiry->timestamp, $offers[0]['_crcnExpiresAt']);
    }

    public function test_cached_search_refreshes_when_supplier_offer_expires(): void
    {
        Http::preventStrayRequests();
        $observed = now()->startOfSecond();
        $offer = ['id' => 'imobsys-crcn-2-663', 'capacity' => 5, 'from' => '2027-01-10', 'to' => '2027-01-12', 'guests' => 2, 'nights' => 2, 'totalCents' => 52300, 'currency' => 'BRL', 'status' => 'offer_observed', 'availabilityConfirmed' => false, 'reservationGuaranteed' => false];
        $body = ['success' => true, 'from' => '2027-01-10', 'to' => '2027-01-12', 'guests' => 2, 'observedAt' => $observed->toIso8601String(), 'offers' => [$offer], 'pagination' => ['page' => 1, 'pageSize' => 50, 'hasMore' => false]];
        Http::fakeSequence()->push([...$body, 'expiresAt' => $observed->copy()->addSeconds(5)->toIso8601String()])->push([...$body, 'expiresAt' => $observed->copy()->addSeconds(20)->toIso8601String(), 'offers' => [[...$offer, 'totalCents' => 52400]]]);
        $client = app(ImobSysSearchClient::class);
        $this->assertSame(52300, $client->offers('2027-01-10', '2027-01-12', 2, '', 'imobsys-crcn-2-663')[0]['totalCents']);
        $this->travel(6)->seconds();
        try {
            $this->assertSame(52400, $client->offers('2027-01-10', '2027-01-12', 2, '', 'imobsys-crcn-2-663')[0]['totalCents']);
            Http::assertSentCount(2);
        } finally {
            $this->travelBack();
        }
    }

    public function test_search_never_displays_an_offer_without_a_supplier_expiry(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://api.example.test/v1/offers*' => Http::response(['success' => true, 'from' => '2027-01-10', 'to' => '2027-01-12', 'guests' => 2, 'offers' => [['id' => 'imobsys-crcn-2-663', 'capacity' => 5, 'from' => '2027-01-10', 'to' => '2027-01-12', 'guests' => 2, 'nights' => 2, 'totalCents' => 52300, 'currency' => 'BRL', 'status' => 'offer_observed', 'availabilityConfirmed' => false, 'reservationGuaranteed' => false]], 'pagination' => ['page' => 1, 'pageSize' => 50, 'hasMore' => false]])]);
        $this->assertNull(app(ImobSysSearchClient::class)->offers('2027-01-10', '2027-01-12', 2, '', 'imobsys-crcn-2-663'));
    }

    public function test_search_rejects_offer_without_valid_observation_timestamp(): void
    {
        Http::preventStrayRequests();
        $offer = ['id' => 'imobsys-crcn-2-663', 'capacity' => 5, 'from' => '2027-01-10', 'to' => '2027-01-12', 'guests' => 2, 'nights' => 2, 'totalCents' => 52300, 'currency' => 'BRL', 'status' => 'offer_observed', 'availabilityConfirmed' => false, 'reservationGuaranteed' => false];
        $body = ['success' => true, 'from' => '2027-01-10', 'to' => '2027-01-12', 'guests' => 2, 'expiresAt' => now()->addSeconds(20)->toIso8601String(), 'offers' => [$offer], 'pagination' => ['page' => 1, 'pageSize' => 50, 'hasMore' => false]];
        Http::fakeSequence()->push($body)->push([...$body, 'observedAt' => now()->addMinute()->toIso8601String()])->push([...$body, 'observedAt' => now()->addSeconds(3)->toIso8601String(), 'expiresAt' => now()->addSecond()->toIso8601String()]);
        $client = app(ImobSysSearchClient::class);
        for ($i = 0; $i < 3; $i++) {
            $this->assertNull($client->offers('2027-01-10', '2027-01-12', 2, '', 'imobsys-crcn-2-663'));
        }
        Http::assertSentCount(3);
    }

    public function test_production_partner_detail_requires_feature_flag_and_specific_property(): void
    {
        $originalEnvironment = $this->app['env'];
        $this->app['env'] = 'production';
        try {
            config(['services.partner_api.search_fallback_enabled' => false]);
            $this->getJson('/api/imobsys/offers?from=2027-01-10&to=2027-01-12&guests=1&propertyId=imobsys-crcn-1-961')->assertForbidden();
            config(['services.partner_api.search_fallback_enabled' => true]);
            $this->getJson('/api/imobsys/offers?from=2027-01-10&to=2027-01-12&guests=1')->assertUnprocessable()->assertJsonValidationErrors('propertyId');
        } finally {
            $this->app['env'] = $originalEnvironment;
        }
    }

    public function test_partner_property_link_loads_observed_details_when_no_live_offer_is_cached(): void
    {
        Http::preventStrayRequests();

        $this->getJson('/api/accommodations/imobsys-crcn-1-1038')
            ->assertOk()
            ->assertJsonPath('source', 'imobsys-live')
            ->assertJsonPath('data.id', 'imobsys-crcn-1-1038')
            ->assertJsonPath('data.publicPagePath', '/parceiro/1/1038');

        Http::assertNothingSent();
    }

    public function test_partner_quote_uses_observed_photos_and_description_when_offer_omits_them(): void
    {
        Http::preventStrayRequests();
        $from = now()->addDays(90)->toDateString();
        $to = now()->addDays(92)->toDateString();
        Http::fake(['https://api.example.test/v1/offers*' => Http::response([
            'success' => true,
            'from' => $from,
            'to' => $to,
            'guests' => 2,
            'observedAt' => now()->toIso8601String(),
            'expiresAt' => now()->addSeconds(20)->toIso8601String(),
            'offers' => [[
                'id' => 'imobsys-crcn-1-1038',
                'condominiumName' => 'AGUAS DA FONTE',
                'unit' => 'B0205',
                'title' => 'AGUAS DA FONTE | B0205',
                'capacity' => 5,
                'from' => $from,
                'to' => $to,
                'guests' => 2,
                'nights' => 2,
                'totalCents' => 50000,
                'currency' => 'BRL',
                'status' => 'offer_observed',
                'availabilityConfirmed' => false,
                'reservationGuaranteed' => false,
            ]],
            'pagination' => ['page' => 1, 'pageSize' => 50, 'hasMore' => false],
        ])]);

        $response = $this->getJson("/api/imobsys/offers?from={$from}&to={$to}&guests=2&propertyId=imobsys-crcn-1-1038");

        $response->assertOk()
            ->assertJsonPath('data.0.description', '01 quarto, banheiro, sala e cozinha Entrada 14h | Saida 10h #fogao #geladeira #piscina #tela')
            ->assertJsonPath('data.0.images.0', 'https://reservascrcn.com.br/fotos/cr/imoveis/022-B0205/fotos/022-B0205(20251004082427).jpeg')
            ->assertJsonCount(9, 'data.0.images');
    }

    public function test_cleaned_partner_photo_urls_use_https_in_offer_responses(): void
    {
        Http::preventStrayRequests();
        config([
            'app.url' => 'http://localhost',
            'imobsys_cleaned_images' => [
                '/fotos/cr/imoveis/091-B0901/fotos/091-B0901 (9)(210824121214).JPG' => '/imobsys-clean/1184-01.webp',
            ],
        ]);
        $from = now()->addDays(90)->toDateString();
        $to = now()->addDays(92)->toDateString();
        Http::fake(['https://api.example.test/v1/offers*' => Http::response([
            'success' => true,
            'from' => $from,
            'to' => $to,
            'guests' => 1,
            'observedAt' => now()->toIso8601String(),
            'expiresAt' => now()->addSeconds(20)->toIso8601String(),
            'offers' => [[
                'id' => 'imobsys-crcn-1-1184',
                'condominiumName' => 'GOLDEN DOLPHIN SUPREME',
                'unit' => 'B0901',
                'title' => 'GOLDEN DOLPHIN SUPREME | B0901',
                'capacity' => 5,
                'from' => $from,
                'to' => $to,
                'guests' => 1,
                'nights' => 2,
                'totalCents' => 50000,
                'currency' => 'BRL',
                'status' => 'offer_observed',
                'availabilityConfirmed' => false,
                'reservationGuaranteed' => false,
                'images' => ['https://reservascrcn.com.br/fotos/cr/imoveis/091-B0901/fotos/091-B0901%20(9)(210824121214).JPG'],
            ]],
            'pagination' => ['page' => 1, 'pageSize' => 50, 'hasMore' => false],
        ])]);

        $response = $this->getJson("/api/imobsys/offers?from={$from}&to={$to}&guests=1&propertyId=imobsys-crcn-1-1184");

        $response->assertOk()
            ->assertJsonPath('data.0.images.0', 'https://localhost/imobsys-clean/1184-01.webp');
    }

    public function test_lagoa_quente_flat_watermark_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/135-B0214/fotos/135-B0214 - LAGOA FLAT SERVICE - CALDAS NOVAS - caldasreservas.com (8).JPG' => '/imobsys-clean/live-2849.webp',
            '/fotos/cr/imoveis/135-B0510/fotos/LAGOA FLAT SERVICE - B0510 (3).JPG' => '/imobsys-clean/live-2913.webp',
            '/fotos/cr/imoveis/135-E0305/fotos/135-E0305 (11).JPG' => '/imobsys-clean/live-3255.webp',
            '/fotos/cr/imoveis/135-C0204/fotos/135-C0204 (3)(210820144741).JPG' => '/imobsys-clean/live-2971.webp',
            '/fotos/cr/imoveis/135-C0203/fotos/135-C0203 (6).JPG' => '/imobsys-clean/live-2968.webp',
            '/fotos/cr/imoveis/135-A0310/fotos/135-A0310 - lagoa quente flat service (5).JPG' => '/imobsys-clean/live-2778.webp',
            '/fotos/cr/imoveis/135-E0312/fotos/135-E0312 - 1 (1).JPG' => '/imobsys-clean/live-3263.webp',
            '/fotos/cr/imoveis/135-D0103/fotos/135-D0103- (4).JPG' => '/imobsys-clean/live-3114.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_eldorado_park_watermark_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/012-A0403/fotos/ELDORADO PARK - A0403 (11).JPG' => '/imobsys-clean/live-217.webp',
            '/fotos/cr/imoveis/012-B0509/fotos/ELDORADO PARK - B0509 (12).JPG' => '/imobsys-clean/live-489.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_golden_dolphin_supreme_watermark_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/091-B0507/fotos/GOLDEN SUPREME B0507 (9).JPG' => '/imobsys-clean/live-2175.webp',
            '/fotos/cr/imoveis/091-B0810/fotos/GOLDEN SUPREME - B0810 (5).JPG' => '/imobsys-clean/live-2238.webp',
            '/fotos/cr/imoveis/091-B1213/fotos/091-B1213 - GOLDEN SUPREME (9)2.JPG' => '/imobsys-clean/live-2315.webp',
            '/fotos/cr/imoveis/091-B0407/fotos/091-B0407 (7) - GOLDEN DOLPHIN SUPREME.JPG' => '/imobsys-clean/live-2152.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_golden_dolphin_supreme_b0208_gallery_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/091-B0208/fotos/091-B0208 - GOLDEN SUPREME (5).JPG' => '/imobsys-clean/live-3602.webp',
            '/fotos/cr/imoveis/091-B0208/fotos/091-B0208 - GOLDEN SUPREME (2).JPG' => '/imobsys-clean/live-3603.webp',
            '/fotos/cr/imoveis/091-B0208/fotos/091-B0208 - GOLDEN SUPREME (6).JPG' => '/imobsys-clean/live-3604.webp',
            '/fotos/cr/imoveis/091-B0208/fotos/091-B0208 - GOLDEN SUPREME (8).JPG' => '/imobsys-clean/live-3605.webp',
            '/fotos/cr/imoveis/091-B0208/fotos/091-B0208 - GOLDEN SUPREME (3).JPG' => '/imobsys-clean/live-3606.webp',
            '/fotos/cr/imoveis/091-B0208/fotos/091-B0208 - GOLDEN SUPREME (1).JPG' => '/imobsys-clean/live-3607.webp',
            '/fotos/cr/imoveis/091-B0208/fotos/091-B0208 - GOLDEN SUPREME (4).JPG' => '/imobsys-clean/live-3608.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_golden_dolphin_supreme_b0404_gallery_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/091-B0404/fotos/091-B0404 (7).JPG' => '/imobsys-clean/live-3609.webp',
            '/fotos/cr/imoveis/091-B0404/fotos/091-B0404 (3).JPG' => '/imobsys-clean/live-3610.webp',
            '/fotos/cr/imoveis/091-B0404/fotos/091-B0404 (2).JPG' => '/imobsys-clean/live-3611.webp',
            '/fotos/cr/imoveis/091-B0404/fotos/091-B0404 (1).JPG' => '/imobsys-clean/live-3612.webp',
            '/fotos/cr/imoveis/091-B0404/fotos/091-B0404 (5).JPG' => '/imobsys-clean/live-3613.webp',
            '/fotos/cr/imoveis/091-B0404/fotos/091-B0404 (8).JPG' => '/imobsys-clean/live-3614.webp',
            '/fotos/cr/imoveis/091-B0404/fotos/091-B0404 (6).JPG' => '/imobsys-clean/live-3615.webp',
            '/fotos/cr/imoveis/091-B0404/fotos/091-B0404 (4).JPG' => '/imobsys-clean/live-3616.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_golden_dolphin_supreme_b0407_gallery_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/091-B0407/fotos/091-B0407 (3) - GOLDEN DOLPHIN SUPREME.JPG' => '/imobsys-clean/live-3617.webp',
            '/fotos/cr/imoveis/091-B0407/fotos/091-B0407 (2) - GOLDEN DOLPHIN SUPREME.JPG' => '/imobsys-clean/live-3618.webp',
            '/fotos/cr/imoveis/091-B0407/fotos/091-B0407 (1) - GOLDEN DOLPHIN SUPREME.JPG' => '/imobsys-clean/live-3619.webp',
            '/fotos/cr/imoveis/091-B0407/fotos/091-B0407 (6) - GOLDEN DOLPHIN SUPREME.JPG' => '/imobsys-clean/live-3620.webp',
            '/fotos/cr/imoveis/091-B0407/fotos/091-B0407 (4) - GOLDEN DOLPHIN SUPREME.JPG' => '/imobsys-clean/live-3621.webp',
            '/fotos/cr/imoveis/091-B0407/fotos/091-B0407 (5) - GOLDEN DOLPHIN SUPREME.JPG' => '/imobsys-clean/live-3622.webp',
            '/fotos/cr/imoveis/091-B0407/fotos/091-B0407 (12) - GOLDEN DOLPHIN SUPREME.JPG' => '/imobsys-clean/live-3623.webp',
            '/fotos/cr/imoveis/091-B0407/fotos/091-B0407 (10) - GOLDEN DOLPHIN SUPREME.JPG' => '/imobsys-clean/live-3624.webp',
            '/fotos/cr/imoveis/091-B0407/fotos/091-B0407 (8) - GOLDEN DOLPHIN SUPREME.JPG' => '/imobsys-clean/live-3625.webp',
            '/fotos/cr/imoveis/091-B0407/fotos/091-B0407 (9) - GOLDEN DOLPHIN SUPREME.JPG' => '/imobsys-clean/live-3626.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_golden_dolphin_supreme_b0507_and_b0508_gallery_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/091-B0507/fotos/GOLDEN SUPREME B0507 (10).JPG' => '/imobsys-clean/live-3627.webp',
            '/fotos/cr/imoveis/091-B0507/fotos/GOLDEN SUPREME B0507 (3).JPG' => '/imobsys-clean/live-3628.webp',
            '/fotos/cr/imoveis/091-B0507/fotos/GOLDEN SUPREME B0507 (7).JPG' => '/imobsys-clean/live-3629.webp',
            '/fotos/cr/imoveis/091-B0507/fotos/GOLDEN SUPREME B0507 (5).JPG' => '/imobsys-clean/live-3630.webp',
            '/fotos/cr/imoveis/091-B0507/fotos/GOLDEN SUPREME B0507 (4).JPG' => '/imobsys-clean/live-3631.webp',
            '/fotos/cr/imoveis/091-B0507/fotos/GOLDEN SUPREME B0507 (12).JPG' => '/imobsys-clean/live-3632.webp',
            '/fotos/cr/imoveis/091-B0507/fotos/GOLDEN SUPREME B0507 (13).JPG' => '/imobsys-clean/live-3633.webp',
            '/fotos/cr/imoveis/091-B0507/fotos/GOLDEN SUPREME B0507 (8).JPG' => '/imobsys-clean/live-3634.webp',
            '/fotos/cr/imoveis/091-B0507/fotos/GOLDEN SUPREME B0507 (1).JPG' => '/imobsys-clean/live-3635.webp',
            '/fotos/cr/imoveis/091-B0507/fotos/GOLDEN SUPREME B0507 (6).JPG' => '/imobsys-clean/live-3636.webp',
            '/fotos/cr/imoveis/091-B0507/fotos/GOLDEN SUPREME B0507 (11).JPG' => '/imobsys-clean/live-3637.webp',
            '/fotos/cr/imoveis/091-B0507/fotos/GOLDEN SUPREME B0507 (2).JPG' => '/imobsys-clean/live-3638.webp',
            '/fotos/cr/imoveis/091-B0508/fotos/GOLDEN SUPREME B0508 (2).JPG' => '/imobsys-clean/live-3639.webp',
            '/fotos/cr/imoveis/091-B0508/fotos/GOLDEN SUPREME B0508 (10).JPG' => '/imobsys-clean/live-3640.webp',
            '/fotos/cr/imoveis/091-B0508/fotos/GOLDEN SUPREME B0508 (1).JPG' => '/imobsys-clean/live-3641.webp',
            '/fotos/cr/imoveis/091-B0508/fotos/GOLDEN SUPREME B0508 (4).JPG' => '/imobsys-clean/live-3642.webp',
            '/fotos/cr/imoveis/091-B0508/fotos/GOLDEN SUPREME B0508 (12).JPG' => '/imobsys-clean/live-3643.webp',
            '/fotos/cr/imoveis/091-B0508/fotos/GOLDEN SUPREME B0508 (11).JPG' => '/imobsys-clean/live-3644.webp',
            '/fotos/cr/imoveis/091-B0508/fotos/GOLDEN SUPREME B0508 (5).JPG' => '/imobsys-clean/live-3645.webp',
            '/fotos/cr/imoveis/091-B0508/fotos/GOLDEN SUPREME B0508 (3).JPG' => '/imobsys-clean/live-3646.webp',
            '/fotos/cr/imoveis/091-B0508/fotos/GOLDEN SUPREME B0508 (8).JPG' => '/imobsys-clean/live-3647.webp',
            '/fotos/cr/imoveis/091-B0508/fotos/GOLDEN SUPREME B0508 (9).JPG' => '/imobsys-clean/live-3648.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_golden_dolphin_supreme_b0802_b0808_b0810_gallery_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/091-B0802/fotos/091-B0802 (16).JPG' => '/imobsys-clean/live-3649.webp',
            '/fotos/cr/imoveis/091-B0802/fotos/091-B0802 (8).JPG' => '/imobsys-clean/live-3650.webp',
            '/fotos/cr/imoveis/091-B0802/fotos/091-B0802 (3).JPG' => '/imobsys-clean/live-3651.webp',
            '/fotos/cr/imoveis/091-B0802/fotos/091-B0802 (11).JPG' => '/imobsys-clean/live-3652.webp',
            '/fotos/cr/imoveis/091-B0802/fotos/091-B0802 (1).JPG' => '/imobsys-clean/live-3653.webp',
            '/fotos/cr/imoveis/091-B0802/fotos/091-B0802 (6).JPG' => '/imobsys-clean/live-3654.webp',
            '/fotos/cr/imoveis/091-B0802/fotos/091-B0802 (10).JPG' => '/imobsys-clean/live-3655.webp',
            '/fotos/cr/imoveis/091-B0802/fotos/091-B0802 (7).JPG' => '/imobsys-clean/live-3656.webp',
            '/fotos/cr/imoveis/091-B0802/fotos/091-B0802 (5).JPG' => '/imobsys-clean/live-3657.webp',
            '/fotos/cr/imoveis/091-B0802/fotos/091-B0802 (17).JPG' => '/imobsys-clean/live-3658.webp',
            '/fotos/cr/imoveis/091-B0802/fotos/091-B0802 (12).JPG' => '/imobsys-clean/live-3659.webp',
            '/fotos/cr/imoveis/091-B0802/fotos/091-B0802 (13).JPG' => '/imobsys-clean/live-3660.webp',
            '/fotos/cr/imoveis/091-B0802/fotos/091-B0802 (14).JPG' => '/imobsys-clean/live-3661.webp',
            '/fotos/cr/imoveis/091-B0802/fotos/091-B0802 (9).JPG' => '/imobsys-clean/live-3662.webp',
            '/fotos/cr/imoveis/091-B0802/fotos/091-B0802 (2).JPG' => '/imobsys-clean/live-3663.webp',
            '/fotos/cr/imoveis/091-B0802/fotos/091-B0802 (15).JPG' => '/imobsys-clean/live-3664.webp',
            '/fotos/cr/imoveis/091-B0808/fotos/091-B0404 (7).JPG' => '/imobsys-clean/live-3665.webp',
            '/fotos/cr/imoveis/091-B0808/fotos/091-B0404 (3).JPG' => '/imobsys-clean/live-3666.webp',
            '/fotos/cr/imoveis/091-B0808/fotos/091-B0404 (2).JPG' => '/imobsys-clean/live-3667.webp',
            '/fotos/cr/imoveis/091-B0808/fotos/091-B0404 (1).JPG' => '/imobsys-clean/live-3668.webp',
            '/fotos/cr/imoveis/091-B0808/fotos/091-B0404 (8).JPG' => '/imobsys-clean/live-3669.webp',
            '/fotos/cr/imoveis/091-B0808/fotos/091-B0404 (6).JPG' => '/imobsys-clean/live-3670.webp',
            '/fotos/cr/imoveis/091-B0808/fotos/091-B0404 (4).JPG' => '/imobsys-clean/live-3671.webp',
            '/fotos/cr/imoveis/091-B0810/fotos/GOLDEN SUPREME - B0810 (2).JPG' => '/imobsys-clean/live-3672.webp',
            '/fotos/cr/imoveis/091-B0810/fotos/GOLDEN SUPREME - B0810 (6).JPG' => '/imobsys-clean/live-3673.webp',
            '/fotos/cr/imoveis/091-B0810/fotos/GOLDEN SUPREME - B0810 (8).JPG' => '/imobsys-clean/live-3674.webp',
            '/fotos/cr/imoveis/091-B0810/fotos/GOLDEN SUPREME - B0810 (3).JPG' => '/imobsys-clean/live-3675.webp',
            '/fotos/cr/imoveis/091-B0810/fotos/GOLDEN SUPREME - B0810 (1).JPG' => '/imobsys-clean/live-3676.webp',
            '/fotos/cr/imoveis/091-B0810/fotos/GOLDEN SUPREME - B0810 (7).JPG' => '/imobsys-clean/live-3677.webp',
            '/fotos/cr/imoveis/091-B0810/fotos/GOLDEN SUPREME - B0810 (4).JPG' => '/imobsys-clean/live-3678.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_golden_dolphin_supreme_b0910_gallery_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/091-B0910/fotos/GOLDEN DOLPHIN SUPREME - B0910 (8).JPG' => '/imobsys-clean/live-3679.webp',
            '/fotos/cr/imoveis/091-B0910/fotos/GOLDEN DOLPHIN SUPREME - B0910 (6).JPG' => '/imobsys-clean/live-3680.webp',
            '/fotos/cr/imoveis/091-B0910/fotos/GOLDEN DOLPHIN SUPREME - B0910 (1).JPG' => '/imobsys-clean/live-3681.webp',
            '/fotos/cr/imoveis/091-B0910/fotos/GOLDEN DOLPHIN SUPREME - B0910 (7).JPG' => '/imobsys-clean/live-3682.webp',
            '/fotos/cr/imoveis/091-B0910/fotos/GOLDEN DOLPHIN SUPREME - B0910 (4).JPG' => '/imobsys-clean/live-3683.webp',
            '/fotos/cr/imoveis/091-B0910/fotos/GOLDEN DOLPHIN SUPREME - B0910 (9).JPG' => '/imobsys-clean/live-3684.webp',
            '/fotos/cr/imoveis/091-B0910/fotos/GOLDEN DOLPHIN SUPREME - B0910 (5).JPG' => '/imobsys-clean/live-3685.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_fiore_prime_watermark_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/055-B0702/fotos/Fiori Prime - B0702 (10).JPG' => '/imobsys-clean/live-1553.webp',
            '/fotos/cr/imoveis/055-B0702/fotos/Fiori Prime - B0702 (12).JPG' => '/imobsys-clean/live-3563.webp',
            '/fotos/cr/imoveis/055-B0702/fotos/Fiori Prime - B0702 (5).JPG' => '/imobsys-clean/live-3564.webp',
            '/fotos/cr/imoveis/055-B0702/fotos/Fiori Prime - B0702 (3).JPG' => '/imobsys-clean/live-3565.webp',
            '/fotos/cr/imoveis/055-B0702/fotos/Fiori Prime - B0702 (9).JPG' => '/imobsys-clean/live-3566.webp',
            '/fotos/cr/imoveis/055-B0702/fotos/Fiori Prime - B0702 (6).JPG' => '/imobsys-clean/live-3567.webp',
            '/fotos/cr/imoveis/055-B0702/fotos/Fiori Prime - B0702 (1).JPG' => '/imobsys-clean/live-3568.webp',
            '/fotos/cr/imoveis/055-B0702/fotos/Fiori Prime - B0702 (4).JPG' => '/imobsys-clean/live-3569.webp',
            '/fotos/cr/imoveis/055-B0702/fotos/Fiori Prime - B0702 (2).JPG' => '/imobsys-clean/live-3570.webp',
            '/fotos/cr/imoveis/055-B0702/fotos/Fiori Prime - B0702 (13).JPG' => '/imobsys-clean/live-3571.webp',
            '/fotos/cr/imoveis/055-B0702/fotos/Fiori Prime - B0702 (11).JPG' => '/imobsys-clean/live-3572.webp',
            '/fotos/cr/imoveis/055-B0702/fotos/Fiori Prime - B0702 (8).JPG' => '/imobsys-clean/live-3573.webp',
            '/fotos/cr/imoveis/055-B0702/fotos/Fiori Prime - B0702 (7).JPG' => '/imobsys-clean/live-3574.webp',
            '/fotos/cr/imoveis/055-B0605/fotos/055-B0605 - fiore prime - caldas novas (20).JPG' => '/imobsys-clean/live-1543.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_rio_caldas_watermark_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/039-00201/fotos/THERMAS RIO CALDAS - 201 (4).JPG' => '/imobsys-clean/live-1087.webp',
            '/fotos/cr/imoveis/039-00201/fotos/THERMAS RIO CALDAS - 201 (11).JPG' => '/imobsys-clean/live-1079.webp',
            '/fotos/cr/imoveis/039-00201/fotos/THERMAS RIO CALDAS - 201 (8).JPG' => '/imobsys-clean/live-1091.webp',
            '/fotos/cr/imoveis/039-00201/fotos/THERMAS RIO CALDAS - 201 (14).JPG' => '/imobsys-clean/live-1082.webp',
            '/fotos/cr/imoveis/039-00201/fotos/THERMAS RIO CALDAS - 201 (13).JPG' => '/imobsys-clean/live-1081.webp',
            '/fotos/cr/imoveis/039-00201/fotos/THERMAS RIO CALDAS - 201 (10).JPG' => '/imobsys-clean/live-1078.webp',
            '/fotos/cr/imoveis/039-00201/fotos/THERMAS RIO CALDAS - 201 (3).JPG' => '/imobsys-clean/live-1086.webp',
            '/fotos/cr/imoveis/039-00201/fotos/THERMAS RIO CALDAS - 201 (5).JPG' => '/imobsys-clean/live-1088.webp',
            '/fotos/cr/imoveis/039-00201/fotos/THERMAS RIO CALDAS - 201 (15).JPG' => '/imobsys-clean/live-1083.webp',
            '/fotos/cr/imoveis/039-00201/fotos/THERMAS RIO CALDAS - 201 (1).JPG' => '/imobsys-clean/live-1077.webp',
            '/fotos/cr/imoveis/039-00201/fotos/THERMAS RIO CALDAS - 201 (12).JPG' => '/imobsys-clean/live-1080.webp',
            '/fotos/cr/imoveis/039-00201/fotos/THERMAS RIO CALDAS - 201 (16).JPG' => '/imobsys-clean/live-1084.webp',
            '/fotos/cr/imoveis/039-00201/fotos/THERMAS RIO CALDAS - 201 (9).JPG' => '/imobsys-clean/live-1092.webp',
            '/fotos/cr/imoveis/039-00201/fotos/THERMAS RIO CALDAS - 201 (6).JPG' => '/imobsys-clean/live-1089.webp',
            '/fotos/cr/imoveis/039-00201/fotos/THERMAS RIO CALDAS - 201 (2).JPG' => '/imobsys-clean/live-1085.webp',
            '/fotos/cr/imoveis/039-00201/fotos/THERMAS RIO CALDAS - 201 (7).JPG' => '/imobsys-clean/live-1090.webp',
            '/fotos/cr/imoveis/039-00607/fotos/139-00607 (6).JPG' => '/imobsys-clean/live-1178.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_thermas_das_caldas_b0705_watermark_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/043-B0705/fotos/043-B0705 - thermas das caldas (8).JPG' => '/imobsys-clean/live-1281.webp',
            '/fotos/cr/imoveis/043-B0705/fotos/043-B0705 - thermas das caldas (5).JPG' => '/imobsys-clean/live-3501.webp',
            '/fotos/cr/imoveis/043-B0705/fotos/043-B0705 - thermas das caldas (11).JPG' => '/imobsys-clean/live-3502.webp',
            '/fotos/cr/imoveis/043-B0705/fotos/043-B0705 - thermas das caldas (4).JPG' => '/imobsys-clean/live-3503.webp',
            '/fotos/cr/imoveis/043-B0705/fotos/043-B0705 - thermas das caldas (7).JPG' => '/imobsys-clean/live-3504.webp',
            '/fotos/cr/imoveis/043-B0705/fotos/043-B0705 - thermas das caldas (13).JPG' => '/imobsys-clean/live-3505.webp',
            '/fotos/cr/imoveis/043-B0705/fotos/043-B0705 - thermas das caldas (10).JPG' => '/imobsys-clean/live-3506.webp',
            '/fotos/cr/imoveis/043-B0705/fotos/043-B0705 - thermas das caldas (2).JPG' => '/imobsys-clean/live-3507.webp',
            '/fotos/cr/imoveis/043-B0705/fotos/043-B0705 - thermas das caldas (3).JPG' => '/imobsys-clean/live-3508.webp',
            '/fotos/cr/imoveis/043-B0705/fotos/043-B0705 - thermas das caldas (6).JPG' => '/imobsys-clean/live-3509.webp',
            '/fotos/cr/imoveis/043-B0705/fotos/043-B0705 - thermas das caldas (12).JPG' => '/imobsys-clean/live-3510.webp',
            '/fotos/cr/imoveis/043-B0705/fotos/043-B0705 - thermas das caldas (9).JPG' => '/imobsys-clean/live-3511.webp',
            '/fotos/cr/imoveis/043-B0705/fotos/043-B0705 - thermas das caldas (14).JPG' => '/imobsys-clean/live-3512.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_eldorado_park_a0306_watermark_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/012-A0306/fotos/ELDORADO PARK - A0306 (4).JPG' => '/imobsys-clean/live-3513.webp',
            '/fotos/cr/imoveis/012-A0306/fotos/ELDORADO PARK - A0306 (14).JPG' => '/imobsys-clean/live-3514.webp',
            '/fotos/cr/imoveis/012-A0306/fotos/ELDORADO PARK - A0306 (1).JPG' => '/imobsys-clean/live-3515.webp',
            '/fotos/cr/imoveis/012-A0306/fotos/ELDORADO PARK - A0306 (11).JPG' => '/imobsys-clean/live-3516.webp',
            '/fotos/cr/imoveis/012-A0306/fotos/ELDORADO PARK - A0306 (8).JPG' => '/imobsys-clean/live-3517.webp',
            '/fotos/cr/imoveis/012-A0306/fotos/ELDORADO PARK - A0306 (7).JPG' => '/imobsys-clean/live-3518.webp',
            '/fotos/cr/imoveis/012-A0306/fotos/ELDORADO PARK - A0306 (12).JPG' => '/imobsys-clean/live-3519.webp',
            '/fotos/cr/imoveis/012-A0306/fotos/ELDORADO PARK - A0306 (10).JPG' => '/imobsys-clean/live-3520.webp',
            '/fotos/cr/imoveis/012-A0306/fotos/ELDORADO PARK - A0306 (6).JPG' => '/imobsys-clean/live-3521.webp',
            '/fotos/cr/imoveis/012-A0306/fotos/ELDORADO PARK - A0306 (13).JPG' => '/imobsys-clean/live-3522.webp',
            '/fotos/cr/imoveis/012-A0306/fotos/ELDORADO PARK - A0306 (2).JPG' => '/imobsys-clean/live-3523.webp',
            '/fotos/cr/imoveis/012-A0306/fotos/ELDORADO PARK - A0306 (5).JPG' => '/imobsys-clean/live-3524.webp',
            '/fotos/cr/imoveis/012-A0306/fotos/ELDORADO PARK - A0306 (9).JPG' => '/imobsys-clean/live-3525.webp',
            '/fotos/cr/imoveis/012-A0306/fotos/ELDORADO PARK - A0306 (3).JPG' => '/imobsys-clean/live-3526.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_eldorado_park_a0403_watermark_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/012-A0403/fotos/ELDORADO PARK - A0403 (5).JPG' => '/imobsys-clean/live-3528.webp',
            '/fotos/cr/imoveis/012-A0403/fotos/ELDORADO PARK - A0403 (1).JPG' => '/imobsys-clean/live-3529.webp',
            '/fotos/cr/imoveis/012-A0403/fotos/ELDORADO PARK - A0403 (6).JPG' => '/imobsys-clean/live-3530.webp',
            '/fotos/cr/imoveis/012-A0403/fotos/ELDORADO PARK - A0403 (8).JPG' => '/imobsys-clean/live-3531.webp',
            '/fotos/cr/imoveis/012-A0403/fotos/ELDORADO PARK - A0403 (7).JPG' => '/imobsys-clean/live-3532.webp',
            '/fotos/cr/imoveis/012-A0403/fotos/ELDORADO PARK - A0403 (2).JPG' => '/imobsys-clean/live-3533.webp',
            '/fotos/cr/imoveis/012-A0403/fotos/ELDORADO PARK - A0403 (12).JPG' => '/imobsys-clean/live-3534.webp',
            '/fotos/cr/imoveis/012-A0403/fotos/ELDORADO PARK - A0403 (9).JPG' => '/imobsys-clean/live-3535.webp',
            '/fotos/cr/imoveis/012-A0403/fotos/ELDORADO PARK - A0403 (4).JPG' => '/imobsys-clean/live-3536.webp',
            '/fotos/cr/imoveis/012-A0403/fotos/ELDORADO PARK - A0403 (10).JPG' => '/imobsys-clean/live-3537.webp',
            '/fotos/cr/imoveis/012-A0403/fotos/ELDORADO PARK - A0403 (13).JPG' => '/imobsys-clean/live-3538.webp',
            '/fotos/cr/imoveis/012-A0403/fotos/ELDORADO PARK - A0403 (3).JPG' => '/imobsys-clean/live-3539.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_eldorado_park_a0510_watermark_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/012-A0510/fotos/012-A0510(6).JPG' => '/imobsys-clean/live-3540.webp',
            '/fotos/cr/imoveis/012-A0510/fotos/012-A0510(8).JPG' => '/imobsys-clean/live-3541.webp',
            '/fotos/cr/imoveis/012-A0510/fotos/012-A0510(11).JPG' => '/imobsys-clean/live-3542.webp',
            '/fotos/cr/imoveis/012-A0510/fotos/012-A0510(10).JPG' => '/imobsys-clean/live-3543.webp',
            '/fotos/cr/imoveis/012-A0510/fotos/012-A0510(5).JPG' => '/imobsys-clean/live-3544.webp',
            '/fotos/cr/imoveis/012-A0510/fotos/012-A0510(4).JPG' => '/imobsys-clean/live-3545.webp',
            '/fotos/cr/imoveis/012-A0510/fotos/012-A0510(3).JPG' => '/imobsys-clean/live-3546.webp',
            '/fotos/cr/imoveis/012-A0510/fotos/012-A0510(2).JPG' => '/imobsys-clean/live-3547.webp',
            '/fotos/cr/imoveis/012-A0510/fotos/012-A0510(1).JPG' => '/imobsys-clean/live-3548.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_eldorado_park_b0509_watermark_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/012-B0509/fotos/ELDORADO PARK - B0509 (7).JPG' => '/imobsys-clean/live-3549.webp',
            '/fotos/cr/imoveis/012-B0509/fotos/ELDORADO PARK - B0509 (13).JPG' => '/imobsys-clean/live-3550.webp',
            '/fotos/cr/imoveis/012-B0509/fotos/ELDORADO PARK - B0509 (14).JPG' => '/imobsys-clean/live-3551.webp',
            '/fotos/cr/imoveis/012-B0509/fotos/ELDORADO PARK - B0509 (1).JPG' => '/imobsys-clean/live-3552.webp',
            '/fotos/cr/imoveis/012-B0509/fotos/ELDORADO PARK - B0509 (10).JPG' => '/imobsys-clean/live-3553.webp',
            '/fotos/cr/imoveis/012-B0509/fotos/ELDORADO PARK - B0509 (6).JPG' => '/imobsys-clean/live-3554.webp',
            '/fotos/cr/imoveis/012-B0509/fotos/ELDORADO PARK - B0509 (8).JPG' => '/imobsys-clean/live-3555.webp',
            '/fotos/cr/imoveis/012-B0509/fotos/ELDORADO PARK - B0509 (5).JPG' => '/imobsys-clean/live-3556.webp',
            '/fotos/cr/imoveis/012-B0509/fotos/ELDORADO PARK - B0509 (3).JPG' => '/imobsys-clean/live-3557.webp',
            '/fotos/cr/imoveis/012-B0509/fotos/ELDORADO PARK - B0509 (4).JPG' => '/imobsys-clean/live-3558.webp',
            '/fotos/cr/imoveis/012-B0509/fotos/ELDORADO PARK - B0509 (2).JPG' => '/imobsys-clean/live-3559.webp',
            '/fotos/cr/imoveis/012-B0509/fotos/ELDORADO PARK - B0509 (9).JPG' => '/imobsys-clean/live-3560.webp',
            '/fotos/cr/imoveis/012-B0509/fotos/ELDORADO PARK - B0509 (11).JPG' => '/imobsys-clean/live-3561.webp',
            '/fotos/cr/imoveis/012-B0509/fotos/ELDORADO PARK - B0509 (15).JPG' => '/imobsys-clean/live-3562.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_lagoa_quente_hotel_watermark_replacement_has_public_asset(): void
    {
        $source = '/fotos/cr/imoveis/133-10434/fotos/F0434 - lagoa quente flat hotel - caldas novas goias (110).JPG';
        $replacement = '/imobsys-clean/live-2709.webp';
        $configured = config('imobsys_cleaned_images');

        $this->assertSame($replacement, $configured[$source] ?? null);
        $this->assertFileExists(public_path($replacement));
    }

    public function test_thermas_do_bandeirante_watermark_replacement_has_public_asset(): void
    {
        $source = '/fotos/cr/imoveis/106-C0402/fotos/BANDEIRANTES C0403 ALUGUEL TEMPORADA (6).JPG';
        $replacement = '/imobsys-clean/live-2608.webp';
        $configured = config('imobsys_cleaned_images');

        $this->assertSame($replacement, $configured[$source] ?? null);
        $this->assertFileExists(public_path($replacement));
    }

    public function test_le_jardin_watermark_replacement_has_public_asset(): void
    {
        $source = '/fotos/cr/imoveis/009-01027/fotos/009-01027 (5)(211214112357).JPG';
        $replacement = '/imobsys-clean/live-173.webp';
        $configured = config('imobsys_cleaned_images');

        $this->assertSame($replacement, $configured[$source] ?? null);
        $this->assertFileExists(public_path($replacement));
    }

    public function test_splendor_thermas_watermark_replacement_has_public_asset(): void
    {
        $source = '/fotos/cr/imoveis/045-00606/fotos/045-00606 (6).JPG';
        $replacement = '/imobsys-clean/live-1339.webp';
        $configured = config('imobsys_cleaned_images');

        $this->assertSame($replacement, $configured[$source] ?? null);
        $this->assertFileExists(public_path($replacement));
    }

    public function test_golden_dolphin_g_hotel_h0207_gallery_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/089-H0207/fotos/089-H0207 (8).JPG' => '/imobsys-clean/live-2065.webp',
            '/fotos/cr/imoveis/089-H0207/fotos/089-H0207 (1).JPG' => '/imobsys-clean/live-3585.webp',
            '/fotos/cr/imoveis/089-H0207/fotos/089-H0207 (7).JPG' => '/imobsys-clean/live-3586.webp',
            '/fotos/cr/imoveis/089-H0207/fotos/089-H0207 (4).JPG' => '/imobsys-clean/live-3587.webp',
            '/fotos/cr/imoveis/089-H0207/fotos/089-H0207 (5).JPG' => '/imobsys-clean/live-3588.webp',
            '/fotos/cr/imoveis/089-H0207/fotos/089-H0207 (2).JPG' => '/imobsys-clean/live-3589.webp',
            '/fotos/cr/imoveis/089-H0207/fotos/089-H0207 (3).JPG' => '/imobsys-clean/live-3590.webp',
            '/fotos/cr/imoveis/089-H0207/fotos/089-H0207 (6).JPG' => '/imobsys-clean/live-3591.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_golden_dolphin_g_hotel_f0670_gallery_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/089-F0670/fotos/089-F0670 (9).JPG' => '/imobsys-clean/live-2057.webp',
            '/fotos/cr/imoveis/089-F0670/fotos/089-F0670 (3).JPG' => '/imobsys-clean/live-3575.webp',
            '/fotos/cr/imoveis/089-F0670/fotos/089-F0670 (2).JPG' => '/imobsys-clean/live-3576.webp',
            '/fotos/cr/imoveis/089-F0670/fotos/089-F0670 (1).JPG' => '/imobsys-clean/live-3577.webp',
            '/fotos/cr/imoveis/089-F0670/fotos/089-F0670 (4).JPG' => '/imobsys-clean/live-3578.webp',
            '/fotos/cr/imoveis/089-F0670/fotos/089-F0670 (8).JPG' => '/imobsys-clean/live-3579.webp',
            '/fotos/cr/imoveis/089-F0670/fotos/089-F0670 (11).JPG' => '/imobsys-clean/live-3580.webp',
            '/fotos/cr/imoveis/089-F0670/fotos/089-F0670 (6).JPG' => '/imobsys-clean/live-3581.webp',
            '/fotos/cr/imoveis/089-F0670/fotos/089-F0670 (7).JPG' => '/imobsys-clean/live-3582.webp',
            '/fotos/cr/imoveis/089-F0670/fotos/089-F0670 (5).JPG' => '/imobsys-clean/live-3583.webp',
            '/fotos/cr/imoveis/089-F0670/fotos/089-F0670 (10).JPG' => '/imobsys-clean/live-3584.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_golden_dolphin_g_hotel_h0428_gallery_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/089-H0428/fotos/IMG_4712.JPG' => '/imobsys-clean/live-2070.webp',
            '/fotos/cr/imoveis/089-H0428/fotos/IMG_4705.JPG' => '/imobsys-clean/live-3592.webp',
            '/fotos/cr/imoveis/089-H0428/fotos/IMG_4713.JPG' => '/imobsys-clean/live-3593.webp',
            '/fotos/cr/imoveis/089-H0428/fotos/IMG_4703.JPG' => '/imobsys-clean/live-3594.webp',
            '/fotos/cr/imoveis/089-H0428/fotos/IMG_4714.JPG' => '/imobsys-clean/live-3595.webp',
            '/fotos/cr/imoveis/089-H0428/fotos/IMG_4707.JPG' => '/imobsys-clean/live-3596.webp',
            '/fotos/cr/imoveis/089-H0428/fotos/IMG_4708.JPG' => '/imobsys-clean/live-3597.webp',
            '/fotos/cr/imoveis/089-H0428/fotos/IMG_4716.JPG' => '/imobsys-clean/live-3598.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_golden_dolphin_g_hotel_h0522_gallery_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/089-H0522/fotos/089-F0617 (3).JPG' => '/imobsys-clean/live-2075.webp',
            '/fotos/cr/imoveis/089-H0522/fotos/089-F0617 (5).JPG' => '/imobsys-clean/live-3599.webp',
            '/fotos/cr/imoveis/089-H0522/fotos/089-F0617 (2).JPG' => '/imobsys-clean/live-3600.webp',
            '/fotos/cr/imoveis/089-H0522/fotos/089-F0617 (4).JPG' => '/imobsys-clean/live-3601.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_property_quote_uses_public_supplier_fallback_when_destination_is_omitted(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.example.test/v1/offers*' => Http::response(['success' => false], 503),
            'https://reservascrcn.com.br/*' => Http::response('<table><tr><td><b>AGUAS DA FONTE | B0205</b><div>01 quarto, até 5 pessoas</div></td><td>18/05/2027 a 20/05/2027</td><td>R$ 500,00 no PIX</td><td><a href="https://reservascrcn.com.br/parceiro/1/1038?18-05-2027,20-05-2027,CALDASIN,&adultos=2">Ver</a></td></tr></table>'),
        ]);

        $this->getJson('/api/imobsys/offers?from=2027-05-18&to=2027-05-20&guests=2&propertyId=imobsys-crcn-1-1038')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.0.id', 'imobsys-crcn-1-1038')
            ->assertJsonPath('data.0.imobsysOffer.totalAmount', 500)
            ->assertJsonPath('data.0.imobsysOffer.availabilityConfirmed', false);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://reservascrcn.com.br/');
    }

    public function test_partner_search_fails_closed_when_the_server_key_is_missing(): void
    {
        config(['services.partner_api.key' => '']);
        Http::preventStrayRequests();

        $this->getJson('/api/imobsys/offers?from=2027-01-10&to=2027-01-12&guests=1&propertyId=imobsys-crcn-1-961')
            ->assertServiceUnavailable();

        Http::assertNothingSent();
    }

    public function test_partner_search_rejects_unsafe_base_urls_and_redirects(): void
    {
        Http::preventStrayRequests();
        foreach (['https://user:password@api.example.test', 'https://api.example.test?destination=elsewhere', 'https://api.example.test#fragment'] as $url) {
            config(['services.partner_api.base_url' => $url]);
            $this->assertNull(app(ImobSysSearchClient::class)->offers('2027-01-10', '2027-01-12', 2, ''));
        }
        Http::assertNothingSent();
        config(['services.partner_api.base_url' => 'https://api.example.test']);
        Http::fake([
            'https://api.example.test/v1/offers*' => Http::response('', 302, ['Location' => 'https://other.example.test/offers']),
            'https://reservascrcn.com.br/*' => Http::response('temporarily unavailable', 503),
        ]);
        $this->assertNull(app(ImobSysSearchClient::class)->offers('2027-01-10', '2027-01-12', 2, ''));
        Http::assertSentCount(3);
    }

    public function test_partner_detail_passes_one_guest_without_changing_the_requested_occupancy(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://api.example.test/v1/offers*' => Http::response([
            'observedAt' => now()->toIso8601String(),
            'expiresAt' => now()->addSeconds(20)->toIso8601String(),
            'success' => true, 'source' => 'imobsys-live', 'from' => '2027-01-10', 'to' => '2027-01-12', 'guests' => 1,
            'offers' => [[
                'id' => 'imobsys-crcn-1-961', 'condominiumName' => 'Piazza', 'unit' => '204', 'capacity' => 4,
                'from' => '2027-01-10', 'to' => '2027-01-12', 'guests' => 1, 'nights' => 2,
                'totalCents' => 52300, 'currency' => 'BRL', 'status' => 'offer_observed',
                'availabilityConfirmed' => false, 'reservationGuaranteed' => false,
            ]], 'pagination' => ['page' => 1, 'pageSize' => 50, 'hasMore' => false],
        ])]);
        $this->getJson('/api/imobsys/offers?from=2027-01-10&to=2027-01-12&guests=1&propertyId=imobsys-crcn-1-961')
            ->assertOk()->assertJsonPath('data.0.id', 'imobsys-crcn-1-961');
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/v1/offers')
            && (int) $request['guests'] === 1
            && $request['propertyId'] === 'imobsys-crcn-1-961'
            && $request->hasHeader('Authorization', 'Bearer test-api-key'));
    }

    public function test_resorts_include_active_unmatched_imobsys_condominiums(): void
    {
        Http::preventStrayRequests();
        Http::fake(['*content/properties*' => Http::response([['_id' => 'stays-1', '_mstitle' => ['pt_BR' => 'Termas']]])]);

        $this->getJson('/api/resorts')->assertOk()
            ->assertJsonFragment(['id' => 'stays-1', 'name' => 'Termas'])
            ->assertJsonFragment(['id' => 'imobsys-condo-22', 'name' => 'AGUAS DA FONTE']);
    }

    public function test_does_not_fall_back_when_a_later_stays_page_cannot_be_checked(): void
    {
        Http::preventStrayRequests();
        $this->mock(StaysSearchAvailabilityService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('search')->once()->withArgs(fn (array $input): bool => $input['limit'] === 100 && $input['skip'] === 0)
                ->andReturn(['items' => [], 'unquotedCount' => 0, 'receivedCount' => 100, 'meta' => [
                    'fetchedAt' => now()->toIso8601String(), 'expiresAt' => now()->addSeconds(45)->toIso8601String(),
                ]]);
            $mock->shouldReceive('search')->once()->withArgs(fn (array $input): bool => $input['skip'] === 100)->andReturnNull();
        });

        $this->postJson('/api/search', [
            'from' => '2027-01-10', 'to' => '2027-01-12', 'guests' => 2, 'destination' => 'Lacqua', 'limit' => 12,
        ])->assertStatus(503)->assertJsonPath('code', 'availability_unavailable');
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'api.example.test'));
    }

    public function test_individual_preview_stops_after_finding_the_requested_property(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://api.example.test/v1/offers*' => Http::response([
            'observedAt' => now()->toIso8601String(),
            'expiresAt' => now()->addSeconds(20)->toIso8601String(),
            'success' => true, 'source' => 'imobsys-live', 'from' => '2027-01-10', 'to' => '2027-01-12', 'guests' => 2,
            'offers' => [[
                'id' => 'imobsys-crcn-2-663', 'condominiumName' => 'Termas', 'unit' => '101',
                'description' => 'Apartamento', 'capacity' => 4, 'from' => '2027-01-10', 'to' => '2027-01-12',
                'guests' => 2, 'nights' => 2, 'totalCents' => 52300, 'currency' => 'BRL',
                'status' => 'offer_observed', 'availabilityConfirmed' => false, 'reservationGuaranteed' => false,
            ]],
            'pagination' => ['page' => 1, 'pageSize' => 50, 'hasMore' => true],
        ])]);

        $this->getJson('/api/imobsys/offers?from=2027-01-10&to=2027-01-12&guests=2&propertyId=imobsys-crcn-2-663')
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', 'imobsys-crcn-2-663');
        Http::assertSentCount(1);
    }

    public function test_uses_imobsys_when_stays_has_no_results_for_the_requested_condominium(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://stays.test/external/v1/booking/search-listings' => Http::response([]),
            'https://api.example.test/v1/offers*' => Http::response([
                'expiresAt' => now()->addSeconds(20)->toIso8601String(),
                'success' => true,
                'source' => 'imobsys-live',
                'from' => '2027-01-10',
                'to' => '2027-01-12',
                'guests' => 2,
                'observedAt' => '2026-11-20T12:00:00Z',
                'offers' => [[
                    'id' => 'imobsys-crcn-2-663',
                    'condominiumId' => 'imobsys-crcn-condo-86',
                    'condominiumName' => "L'Ácqua",
                    'unit' => '101',
                    'description' => 'Permitido 4 pessoas',
                    'capacity' => 4,
                    'from' => '2027-01-10',
                    'to' => '2027-01-12',
                    'guests' => 2,
                    'nights' => 2,
                    'totalCents' => 52300,
                    'currency' => 'BRL',
                    'status' => 'offer_observed',
                    'availabilityConfirmed' => false,
                    'reservationGuaranteed' => false,
                    'images' => [],
                ], [
                    'id' => 'imobsys-crcn-2-664',
                    'condominiumId' => null,
                    'condominiumName' => 'Lacqua II',
                    'unit' => '202',
                    'description' => 'Permitido 4 pessoas',
                    'capacity' => 4,
                    'from' => '2027-01-10',
                    'to' => '2027-01-12',
                    'guests' => 2,
                    'nights' => 2,
                    'totalCents' => 60000,
                    'currency' => 'BRL',
                    'status' => 'offer_observed',
                    'availabilityConfirmed' => false,
                    'reservationGuaranteed' => false,
                    'images' => [],
                ]],
                'pagination' => ['page' => 1, 'pageSize' => 50, 'totalObserved' => 2, 'hasMore' => false],
            ]),
        ]);

        $response = $this->postJson('/api/search', [
            'from' => '2027-01-10',
            'to' => '2027-01-12',
            'guests' => 2,
            'destination' => 'Lacqua',
            'limit' => 12,
            'skip' => 0,
        ]);
        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://api.example.test/v1/offers')
            && $request['from'] === '2027-01-10'
            && $request['to'] === '2027-01-12'
            && $request['guests'] === 2
            && $request->hasHeader('Authorization', 'Bearer test-api-key'));

        $response->assertOk()
            ->assertJsonPath('source', 'imobsys-live')
            ->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.id', 'imobsys-crcn-2-663')
            ->assertJsonPath('data.0.dataSource', 'imobsys-live')
            ->assertJsonPath('data.0.imobsysOffer.totalAmount', 523)
            ->assertJsonPath('data.1.id', 'imobsys-crcn-2-664')
            ->assertJsonPath('data.0.imobsysOffer.observedAt', '2026-11-20T12:00:00Z')
            ->assertJsonPath('data.0.imobsysOffer.availabilityConfirmed', false)
            ->assertJsonPath('pagination.hasMore', false);

        $secondResponse = $this->postJson('/api/search', [
            'from' => '2027-01-10', 'to' => '2027-01-12', 'guests' => 2,
            'destination' => 'Lacqua II', 'limit' => 12, 'skip' => 0,
        ]);
        $secondResponse->assertOk()->assertJsonPath('data.0.id', 'imobsys-crcn-2-664');
        $this->assertSame($response->json('meta.expiresAt'), $secondResponse->json('meta.expiresAt'));
        $this->assertCount(1, Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/v1/offers')));

    }

    public function test_appends_imobsys_offers_after_stays_properties_in_the_same_search_list(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://api.example.test/v1/offers*' => Http::response([
            'expiresAt' => now()->addSeconds(20)->toIso8601String(),
            'success' => true,
            'from' => '2027-01-10',
            'to' => '2027-01-12',
            'guests' => 2,
            'observedAt' => '2026-11-20T12:00:00Z',
            'offers' => [[
                'id' => 'imobsys-crcn-2-663',
                'condominiumName' => 'Lacqua',
                'unit' => '101',
                'capacity' => 4,
                'from' => '2027-01-10',
                'to' => '2027-01-12',
                'guests' => 2,
                'nights' => 2,
                'totalCents' => 52300,
                'currency' => 'BRL',
                'status' => 'offer_observed',
                'availabilityConfirmed' => false,
                'reservationGuaranteed' => false,
            ]],
            'pagination' => ['page' => 1, 'pageSize' => 50, 'hasMore' => false],
        ])]);

        $staysProperty = [
            'id' => 'stays-listing-1',
            'title' => 'Apartamento próprio Stays',
            'dataSource' => 'stays-live',
            'location' => ['city' => 'Caldas Novas', 'neighborhood' => 'Lacqua'],
        ];
        $this->mock(StaysAccommodationMapper::class)
            ->shouldReceive('map')->once()->andReturn($staysProperty);
        $this->mock(StaysSearchAvailabilityService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('search')->once()
                ->withArgs(fn (array $input): bool => $input['limit'] === 100 && $input['skip'] === 0)
                ->andReturn([
                    'items' => [[
                        'id' => 'stays-listing-1',
                        'calculatedPrice' => ['totalAmount' => 600, 'dailyRate' => 300],
                    ]],
                    'unquotedCount' => 1,
                    'receivedCount' => 1,
                    'meta' => ['fetchedAt' => now()->toIso8601String(), 'expiresAt' => now()->addSeconds(45)->toIso8601String()],
                ]);
        });

        $this->postJson('/api/search', [
            'from' => '2027-01-10', 'to' => '2027-01-12', 'guests' => 2,
            'destination' => 'Lacqua', 'limit' => 12,
        ])->assertOk()
            ->assertJsonPath('source', 'stays-live')
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', 'stays-listing-1')
            ->assertJsonPath('data.1.id', 'imobsys-crcn-2-663')
            ->assertJsonPath('data.1.dataSource', 'imobsys-live')
            ->assertJsonPath('data.1.imobsysOffer.totalAmount', 523)
            ->assertJsonPath('data.1.imobsysOffer.availabilityConfirmed', false);
    }

    public function test_filtered_destination_pages_keep_eligible_stays_first_and_do_not_skip_partner(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://api.example.test/v1/offers*' => Http::response([
            'success' => true, 'from' => '2027-01-10', 'to' => '2027-01-12', 'guests' => 2,
            'observedAt' => now()->toIso8601String(), 'expiresAt' => now()->addSeconds(20)->toIso8601String(),
            'offers' => [['id' => 'imobsys-crcn-2-663', 'condominiumName' => 'Lacqua', 'capacity' => 4,
                'from' => '2027-01-10', 'to' => '2027-01-12', 'guests' => 2, 'nights' => 2,
                'totalCents' => 52300, 'currency' => 'BRL', 'status' => 'offer_observed',
                'availabilityConfirmed' => false, 'reservationGuaranteed' => false]],
            'pagination' => ['page' => 1, 'pageSize' => 50, 'hasMore' => false],
        ])]);
        $items = array_map(fn (int $i): array => ['id' => 'stays-'.$i, 'calculatedPrice' => ['totalAmount' => 600, 'dailyRate' => 300]], range(1, 101));
        $this->mock(StaysAccommodationMapper::class)->shouldReceive('map')->times(303)->andReturnUsing(
            fn (array $listing): array => ['id' => $listing['id'], 'title' => in_array($listing['id'], ['stays-1', 'stays-3', 'stays-101'], true) ? 'Lacqua apartamento' : 'Outro local', 'location' => ['city' => 'Caldas Novas']]
        );
        $this->mock(StaysSearchAvailabilityService::class)->shouldReceive('search')->times(6)->andReturnUsing(
            fn (array $input): array => [
                'items' => array_slice($items, $input['skip'], 100), 'unquotedCount' => 0,
                'receivedCount' => count(array_slice($items, $input['skip'], 100)),
                'meta' => ['fetchedAt' => now()->toIso8601String(), 'expiresAt' => now()->addSeconds(45)->toIso8601String()],
            ]
        );
        $search = ['from' => '2027-01-10', 'to' => '2027-01-12', 'guests' => 2, 'destination' => 'Lacqua', 'limit' => 2];
        $this->postJson('/api/search', [...$search, 'skip' => 0])->assertOk()
            ->assertJsonPath('data.0.id', 'stays-1')->assertJsonPath('data.1.id', 'stays-3')
            ->assertJsonPath('pagination.nextSkip', 2)->assertJsonPath('pagination.hasMore', true);
        $this->postJson('/api/search', [...$search, 'skip' => 2])->assertOk()
            ->assertJsonPath('data.0.id', 'stays-101')->assertJsonPath('data.1.id', 'imobsys-crcn-2-663')
            ->assertJsonPath('pagination.nextSkip', 4)->assertJsonPath('pagination.hasMore', false);
        $this->postJson('/api/search', [...$search, 'skip' => 4])->assertOk()
            ->assertJsonCount(0, 'data')->assertJsonPath('pagination.hasMore', false);
    }

    public function test_filtered_search_returns_stays_but_reports_unavailable_partner_after_last_stays_page(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.example.test/v1/offers*' => Http::response([], 503),
            'https://reservascrcn.com.br/*' => Http::response('', 503),
        ]);
        $items = array_map(fn (int $i): array => ['id' => 'stays-'.$i, 'calculatedPrice' => ['totalAmount' => 600, 'dailyRate' => 300]], range(1, 2));
        $this->mock(StaysAccommodationMapper::class)->shouldReceive('map')->times(4)->andReturnUsing(
            fn (array $listing): array => ['id' => $listing['id'], 'title' => 'Lacqua apartamento', 'location' => ['city' => 'Caldas Novas']]
        );
        $this->mock(StaysSearchAvailabilityService::class)->shouldReceive('search')->twice()->andReturn([
            'items' => $items, 'unquotedCount' => 0, 'receivedCount' => 2,
            'meta' => ['fetchedAt' => now()->toIso8601String(), 'expiresAt' => now()->addSeconds(45)->toIso8601String()],
        ]);
        $search = ['from' => '2027-01-10', 'to' => '2027-01-12', 'guests' => 2, 'destination' => 'Lacqua', 'limit' => 2];
        $this->postJson('/api/search', [...$search, 'skip' => 0])->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('pagination.hasMore', true);
        $this->postJson('/api/search', [...$search, 'skip' => 2])->assertStatus(503)->assertJsonPath('code', 'partner_unavailable');
    }

    public function test_dated_search_uses_the_supplier_public_quote_when_diogo_returns_no_offers(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.example.test/v1/offers*' => Http::response([
                'success' => true,
                'from' => '2026-12-05',
                'to' => '2026-12-07',
                'guests' => 1,
                'observedAt' => now()->toIso8601String(),
                'expiresAt' => now()->addSeconds(20)->toIso8601String(),
                'offers' => [],
                'pagination' => ['page' => 1, 'pageSize' => 50, 'hasMore' => false],
            ]),
            'https://reservascrcn.com.br/*' => Http::response('<table><tr class="custonFilter"><td><b>LACQUA DIROMA | 20087</b><div>01 quarto suite, sala e cozinha Permitido 5 pessoas</div></td><td>05/12/2026 as 14h 07/12/2026 Até 18H</td><td>R$ 781 no PIX P/ alugar R$ 500.000</td><td><a href="https://reservascrcn.com.br/parceiro/1/1547?05-12-2026,07-12-2026?s1">Ver</a></td></tr></table>'),
        ]);
        $this->mock(StaysSearchAvailabilityService::class)->shouldReceive('search')->once()->andReturn([
            'items' => [],
            'unquotedCount' => 0,
            'receivedCount' => 0,
            'meta' => ['fetchedAt' => now()->toIso8601String(), 'expiresAt' => now()->addSeconds(45)->toIso8601String()],
        ]);

        $this->postJson('/api/search', [
            'from' => '2026-12-05',
            'to' => '2026-12-07',
            'guests' => 1,
            'destination' => 'LACQUA DIROMA',
            'limit' => 12,
            'skip' => 0,
        ])->assertOk()
            ->assertJsonPath('source', 'imobsys-live')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.dataSource', 'imobsys-live')
            ->assertJsonPath('data.0.imobsysOffer.totalAmount', 781)
            ->assertJsonPath('data.0.imobsysOffer.availabilityConfirmed', false)
            ->assertJsonPath('data.0.capacityConfirmed', false)
            ->assertJsonPath('data.0.pricePerNight', 0)
            ->assertJsonPath('data.0.images.0', 'https://reservascrcn.com.br/fotos/cr/imoveis/086-20087/fotos/086-20087(20251106151356).jpg')
            ->assertJsonPath('pagination.hasMore', false);
    }

    public function test_supplier_no_availability_is_a_successful_empty_quote_not_a_gateway_failure(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://api.example.test/v1/offers*' => Http::response([
                'success' => true,
                'from' => '2027-05-18',
                'to' => '2027-05-20',
                'guests' => 2,
                'observedAt' => now()->toIso8601String(),
                'expiresAt' => now()->addSeconds(20)->toIso8601String(),
                'offers' => [],
                'pagination' => ['page' => 1, 'pageSize' => 50, 'hasMore' => false],
            ]),
            'https://reservascrcn.com.br/*' => Http::response('<html><body><p>NÃO HÁ DISPONÍVEIS NESTE PERÍODO</p></body></html>'),
        ]);

        $this->getJson('/api/imobsys/offers?from=2027-05-18&to=2027-05-20&guests=2&propertyId=imobsys-crcn-1-1038')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('total', 0)
            ->assertExactJson(['success' => true, 'source' => 'imobsys-live', 'total' => 0, 'data' => []]);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://reservascrcn.com.br/');
    }

    public function test_appends_imobsys_after_the_last_stays_page_when_all_condominiums_are_searched(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://api.example.test/v1/offers*' => Http::response([
            'expiresAt' => now()->addSeconds(20)->toIso8601String(),
            'success' => true,
            'from' => '2027-01-10',
            'to' => '2027-01-12',
            'guests' => 2,
            'observedAt' => '2026-11-20T12:00:00Z',
            'offers' => [[
                'id' => 'imobsys-crcn-2-663',
                'condominiumName' => 'Lacqua',
                'unit' => '101',
                'capacity' => 4,
                'from' => '2027-01-10',
                'to' => '2027-01-12',
                'guests' => 2,
                'nights' => 2,
                'totalCents' => 52300,
                'currency' => 'BRL',
                'status' => 'offer_observed',
                'availabilityConfirmed' => false,
                'reservationGuaranteed' => false,
            ]],
            'pagination' => ['page' => 1, 'pageSize' => 50, 'hasMore' => false],
        ])]);

        $this->mock(StaysAccommodationMapper::class)
            ->shouldReceive('map')->twice()->andReturn(
                ['id' => 'stays-listing-1', 'title' => 'Stays 1', 'location' => ['city' => 'Caldas Novas']],
                ['id' => 'stays-listing-2', 'title' => 'Stays 2', 'location' => ['city' => 'Caldas Novas']],
            );
        $this->mock(StaysSearchAvailabilityService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('search')->twice()
                ->andReturn(
                    [
                        'items' => [
                            ['id' => 'stays-listing-1', 'calculatedPrice' => ['totalAmount' => 600, 'dailyRate' => 300]],
                            ['id' => 'stays-listing-2', 'calculatedPrice' => ['totalAmount' => 700, 'dailyRate' => 350]],
                        ],
                        'unquotedCount' => 0,
                        'receivedCount' => 2,
                        'meta' => ['fetchedAt' => now()->toIso8601String(), 'expiresAt' => now()->addSeconds(45)->toIso8601String()],
                    ],
                    [
                        'items' => [], 'unquotedCount' => 0, 'receivedCount' => 0,
                        'meta' => ['fetchedAt' => now()->toIso8601String(), 'expiresAt' => now()->addSeconds(45)->toIso8601String()],
                    ],
                );
        });

        $search = ['from' => '2027-01-10', 'to' => '2027-01-12', 'guests' => 2, 'limit' => 2];
        $this->postJson('/api/search', [...$search, 'skip' => 0])
            ->assertOk()->assertJsonPath('data.0.id', 'stays-listing-1')
            ->assertJsonPath('data.1.id', 'stays-listing-2')
            ->assertJsonPath('pagination.hasMore', true);

        $this->postJson('/api/search', [...$search, 'skip' => 2])
            ->assertOk()->assertJsonPath('source', 'imobsys-live')
            ->assertJsonPath('data.0.id', 'imobsys-crcn-2-663')
            ->assertJsonPath('pagination.hasMore', false);
    }

    public function test_keeps_imobsys_disabled_when_the_feature_flag_is_off(): void
    {
        config(['services.partner_api.search_fallback_enabled' => false]);
        Http::preventStrayRequests();
        Http::fake(['https://stays.test/external/v1/booking/search-listings' => Http::response([])]);

        $this->postJson('/api/search', [
            'from' => '2027-01-10',
            'to' => '2027-01-12',
            'guests' => 2,
            'destination' => 'Lacqua',
        ])->assertOk()->assertJsonPath('source', 'stays-live')->assertJsonCount(0, 'data');

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'api.example.test'));
    }

    public function test_ignores_cached_mixed_pagination_when_imobsys_is_disabled(): void
    {
        config(['services.partner_api.search_fallback_enabled' => false]);
        Http::preventStrayRequests();
        Http::fake([]);

        $from = '2027-01-10';
        $to = '2027-01-12';
        $searchKey = 'imobsys.mixed-search.v1.'.hash('sha256', json_encode([
            'https://api.example.test', $from, $to, 2, '', null, [],
        ], JSON_THROW_ON_ERROR));
        Cache::put($searchKey, 0, now()->addMinutes(10));

        $this->mock(StaysAccommodationMapper::class)
            ->shouldReceive('map')->once()->andReturn([
                'id' => 'stays-listing-1',
                'title' => 'Apartamento próprio Stays',
                'location' => ['city' => 'Caldas Novas'],
            ]);
        $this->mock(StaysSearchAvailabilityService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('search')->once()
                ->withArgs(fn (array $input): bool => $input['skip'] === 0 && $input['limit'] === 12)
                ->andReturn([
                    'items' => [[
                        'id' => 'stays-listing-1',
                        'calculatedPrice' => ['totalAmount' => 600, 'dailyRate' => 300],
                    ]],
                    'unquotedCount' => 0,
                    'receivedCount' => 1,
                    'meta' => ['fetchedAt' => now()->toIso8601String(), 'expiresAt' => now()->addSeconds(45)->toIso8601String()],
                ]);
        });

        $this->postJson('/api/search', [
            'from' => $from, 'to' => $to, 'guests' => 2, 'limit' => 12,
        ])->assertOk()
            ->assertJsonPath('source', 'stays-live')
            ->assertJsonPath('data.0.id', 'stays-listing-1');

        Http::assertNothingSent();
    }

    public function test_loads_only_safe_media_for_a_property_returned_by_search(): void
    {
        config([
            'services.partner_api.key' => '',
            'services.partner_api.search_fallback_enabled' => false,
        ]);
        Http::preventStrayRequests();
        Http::fake(['https://reservascrcn.com.br/parceiro/2/663' => Http::response(<<<'HTML'
            <input id="ImovRef" value="663">
            <input id="BaseConsulta" value="2">
            <img src="/fotos/tt/imoveis/086-10189/fotos/unit  (1).png">
            <img src="https://evil.example/fotos/tt/imoveis/086-10189/fotos/fake.png">
            <img src="/fotos/crcn/condominios/086/fotos/pool.png">
            HTML)]);

        app(ImobSysSearchClient::class)->rememberProperties([['id' => 'imobsys-crcn-2-663']]);

        $this->getJson('/api/accommodations/imobsys-crcn-2-663/media')
            ->assertOk()
            ->assertJsonPath('source', 'imobsys-live')
            ->assertJsonPath('data.propertyId', 'imobsys-crcn-2-663')
            ->assertJsonCount(1, 'data.images')
            ->assertJsonPath('data.images.0', 'https://reservascrcn.com.br/fotos/tt/imoveis/086-10189/fotos/unit  (1).png');

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://reservascrcn.com.br/parceiro/2/663');
    }

    public function test_loads_media_for_a_known_partner_property_without_a_cached_offer(): void
    {
        Http::preventStrayRequests();
        Cache::flush();
        Http::fake(['https://reservascrcn.com.br/parceiro/1/1038' => Http::response(<<<'HTML'
            <input id="ImovRef" value="1038">
            <input id="BaseConsulta" value="1">
            <img src="/fotos/cr/imoveis/022-B0205/fotos/022-B0205(20251004082427).jpeg">
            HTML)]);

        $this->getJson('/api/accommodations/imobsys-crcn-1-1038/media')
            ->assertOk()
            ->assertJsonPath('source', 'imobsys-live')
            ->assertJsonCount(1, 'data.images');

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://reservascrcn.com.br/parceiro/1/1038');
    }

    public function test_partner_detail_fills_missing_cached_media_and_description_from_observed_catalog(): void
    {
        Http::preventStrayRequests();
        app(ImobSysSearchClient::class)->rememberProperties([[
            'id' => 'imobsys-crcn-1-1038',
            'dataSource' => 'imobsys-live',
            'description' => '',
            'images' => [],
        ]]);

        $this->getJson('/api/accommodations/imobsys-crcn-1-1038')
            ->assertOk()
            ->assertJsonPath('data.description', '01 quarto, banheiro, sala e cozinha Entrada 14h | Saida 10h #fogao #geladeira #piscina #tela')
            ->assertJsonPath('data.images.0', 'https://reservascrcn.com.br/fotos/cr/imoveis/022-B0205/fotos/022-B0205(20251004082427).jpeg')
            ->assertJsonCount(9, 'data.images');

        Http::assertNothingSent();
    }

    public function test_does_not_fetch_media_for_an_imobsys_property_not_returned_by_search(): void
    {
        Http::preventStrayRequests();
        Http::fake([]);

        $this->getJson('/api/accommodations/imobsys-crcn-2-663/media')->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_partial_condominium_search_appends_observed_imobsys_units_after_own_units_without_inventing_prices(): void
    {
        config([
            'services.partner_api.key' => '',
            'services.partner_api.search_fallback_enabled' => false,
        ]);
        Http::preventStrayRequests();
        $this->mock(StaysAccommodationCatalog::class)
            ->shouldReceive('fallback')->once()->andReturn([[
                'id' => 'stays-owned-1',
                'dataSource' => 'stays-live',
                'title' => 'Apartamento próprio do condomínio',
                'subtitle' => 'Hospedagem própria',
                'description' => '',
                'complexName' => 'AGUAS DA FONTE',
                'category' => 'accommodation',
                'location' => ['city' => 'Caldas Novas', 'state' => 'GO'],
                'maxGuests' => 4,
                'pricePerNight' => 250,
                'cleaningFee' => 0,
                'serviceFeeRate' => 0,
            ]]);

        $response = $this->postJson('/api/search', [
            'destination' => 'FONTE',
            'guests' => 2,
            'limit' => 20,
            'skip' => 0,
        ]);

        $response->assertOk()
            ->assertJsonPath('data.0.id', 'stays-owned-1')
            ->assertJsonPath('data.1.id', 'imobsys-crcn-1-1038')
            ->assertJsonPath('data.1.dataSource', 'imobsys-live')
            ->assertJsonPath('data.1.capacityConfirmed', false)
            ->assertJsonPath('data.1.pricePerNight', 0)
            ->assertJsonPath('data.1.images.0', 'https://reservascrcn.com.br/fotos/cr/imoveis/022-B0205/fotos/022-B0205(20251004082427).jpeg')
            ->assertJsonPath('data.1.calculatedPrice.totalAmount', 0)
            ->assertJsonPath('pagination.hasMore', false);

        $this->assertSame(6, $response->json('total'));
        Http::assertNothingSent();
    }

    public function test_partial_condominium_search_matches_dated_imobsys_offers(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://api.example.test/v1/offers*' => Http::response([
            'success' => true,
            'from' => '2027-05-18',
            'to' => '2027-05-20',
            'guests' => 2,
            'observedAt' => now()->toIso8601String(),
            'expiresAt' => now()->addSeconds(20)->toIso8601String(),
            'offers' => [[
                'id' => 'imobsys-crcn-1-1038',
                'condominiumName' => 'AGUAS DA FONTE',
                'unit' => 'B0205',
                'capacity' => 5,
                'from' => '2027-05-18',
                'to' => '2027-05-20',
                'guests' => 2,
                'nights' => 2,
                'totalCents' => 50000,
                'currency' => 'BRL',
                'status' => 'offer_observed',
                'availabilityConfirmed' => false,
                'reservationGuaranteed' => false,
            ]],
            'pagination' => ['page' => 1, 'pageSize' => 50, 'hasMore' => false],
        ])]);
        $this->mock(StaysSearchAvailabilityService::class)->shouldReceive('search')->once()->andReturn([
            'items' => [],
            'unquotedCount' => 0,
            'receivedCount' => 0,
            'meta' => ['fetchedAt' => now()->toIso8601String(), 'expiresAt' => now()->addSeconds(45)->toIso8601String()],
        ]);

        $this->postJson('/api/search', [
            'from' => '2027-05-18',
            'to' => '2027-05-20',
            'guests' => 2,
            'destination' => 'AGUAS',
            'limit' => 12,
            'skip' => 0,
        ])->assertOk()
            ->assertJsonPath('source', 'imobsys-live')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', 'imobsys-crcn-1-1038')
            ->assertJsonPath('data.0.imobsysOffer.totalAmount', 500)
            ->assertJsonPath('pagination.hasMore', false);
    }

    public function test_search_without_a_destination_keeps_the_observed_imobsys_catalog_out_of_the_default_listing(): void
    {
        config([
            'services.partner_api.key' => '',
            'services.partner_api.search_fallback_enabled' => false,
        ]);
        Http::preventStrayRequests();
        $this->postJson('/api/search', ['guests' => 2, 'limit' => 20, 'skip' => 0])
            ->assertOk()
            ->assertJsonMissingPath('data.0.dataSource');

        Http::assertNothingSent();
    }

    public function test_uses_verified_crosswalk_when_search_has_only_a_stays_condominium_id(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://stays.test/external/v1/booking/search-listings' => Http::response([]),
            'https://api.example.test/v1/offers*' => Http::response([
                'observedAt' => now()->toIso8601String(),
                'expiresAt' => now()->addSeconds(20)->toIso8601String(),
                'success' => true,
                'source' => 'imobsys-live',
                'from' => '2027-01-10',
                'to' => '2027-01-12',
                'guests' => 2,
                'offers' => [[
                    'id' => 'imobsys-crcn-2-663',
                    'condominiumName' => 'LACQUA DIROMA',
                    'unit' => '101',
                    'capacity' => 4,
                    'from' => '2027-01-10',
                    'to' => '2027-01-12',
                    'guests' => 2,
                    'nights' => 2,
                    'totalCents' => 52300,
                    'currency' => 'BRL',
                    'status' => 'offer_observed',
                    'availabilityConfirmed' => false,
                    'reservationGuaranteed' => false,
                ]],
                'pagination' => ['page' => 1, 'pageSize' => 50, 'hasMore' => false],
            ]),
        ]);

        $response = $this->postJson('/api/search', [
            'from' => '2027-01-10',
            'to' => '2027-01-12',
            'guests' => 2,
            'propertyId' => '6a344a029a142d820bc4fd81',
        ]);

        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://api.example.test/v1/offers')
            && $request->hasHeader('Authorization', 'Bearer test-api-key'));
        $response->assertOk()
            ->assertJsonPath('source', 'imobsys-live')
            ->assertJsonPath('data.0.id', 'imobsys-crcn-2-663');
    }

    public function test_does_not_use_a_suggested_crosswalk_for_a_stays_condominium_id(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://stays.test/external/v1/booking/search-listings' => Http::response([]),
        ]);

        $this->postJson('/api/search', [
            'from' => '2027-01-10',
            'to' => '2027-01-12',
            'guests' => 2,
            'destination' => 'Lacqua',
            'propertyId' => 'stays-pending-id',
        ])->assertOk()
            ->assertJsonPath('source', 'stays-live')
            ->assertJsonCount(0, 'data');

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/v1/offers'));
    }

    public function test_golden_dolphin_supreme_b0811_watermark_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/091-B0811/fotos/091-B0811 (5).JPG' => '/imobsys-clean/live-3686.webp',
            '/fotos/cr/imoveis/091-B0811/fotos/091-B0811 (8).JPG' => '/imobsys-clean/live-3687.webp',
            '/fotos/cr/imoveis/091-B0811/fotos/091-B0811 (2).JPG' => '/imobsys-clean/live-3688.webp',
            '/fotos/cr/imoveis/091-B0811/fotos/091-B0811 (3).JPG' => '/imobsys-clean/live-3689.webp',
            '/fotos/cr/imoveis/091-B0811/fotos/091-B0811 (4).JPG' => '/imobsys-clean/live-3690.webp',
            '/fotos/cr/imoveis/091-B0811/fotos/091-B0811 (7).JPG' => '/imobsys-clean/live-3691.webp',
            '/fotos/cr/imoveis/091-B0811/fotos/091-B0811 (1).JPG' => '/imobsys-clean/live-3692.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_golden_dolphin_supreme_b1213_watermark_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/091-B1213/fotos/091-B1213 - GOLDEN SUPREME (9).JPG' => '/imobsys-clean/live-3693.webp',
            '/fotos/cr/imoveis/091-B1213/fotos/091-B1213 - GOLDEN SUPREME (8).JPG' => '/imobsys-clean/live-3694.webp',
            '/fotos/cr/imoveis/091-B1213/fotos/091-B1213 - GOLDEN SUPREME (9)1.JPG' => '/imobsys-clean/live-3695.webp',
            '/fotos/cr/imoveis/091-B1213/fotos/091-B1213 - GOLDEN SUPREME (1).JPG' => '/imobsys-clean/live-3696.webp',
            '/fotos/cr/imoveis/091-B1213/fotos/091-B1213 - GOLDEN SUPREME (7).JPG' => '/imobsys-clean/live-3697.webp',
            '/fotos/cr/imoveis/091-B1213/fotos/091-B1213 - GOLDEN SUPREME (2).JPG' => '/imobsys-clean/live-3698.webp',
            '/fotos/cr/imoveis/091-B1213/fotos/091-B1213 - GOLDEN SUPREME (5).JPG' => '/imobsys-clean/live-3699.webp',
            '/fotos/cr/imoveis/091-B1213/fotos/091-B1213 - GOLDEN SUPREME (3).JPG' => '/imobsys-clean/live-3700.webp',
            '/fotos/cr/imoveis/091-B1213/fotos/091-B1213 - GOLDEN SUPREME (4).JPG' => '/imobsys-clean/live-3701.webp',
            '/fotos/cr/imoveis/091-B1213/fotos/091-B1213 - GOLDEN SUPREME (6).JPG' => '/imobsys-clean/live-3702.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_lagoa_quente_flat_service_a0310_watermark_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/135-A0310/fotos/135-A0310 - lagoa quente flat service (3).JPG' => '/imobsys-clean/live-3703.webp',
            '/fotos/cr/imoveis/135-A0310/fotos/135-A0310 - lagoa quente flat service (1).JPG' => '/imobsys-clean/live-3704.webp',
            '/fotos/cr/imoveis/135-A0310/fotos/135-A0310 - lagoa quente flat service (10).JPG' => '/imobsys-clean/live-3705.webp',
            '/fotos/cr/imoveis/135-A0310/fotos/135-A0310 - lagoa quente flat service (9).JPG' => '/imobsys-clean/live-3706.webp',
            '/fotos/cr/imoveis/135-A0310/fotos/135-A0310 - lagoa quente flat service (4).JPG' => '/imobsys-clean/live-3707.webp',
            '/fotos/cr/imoveis/135-A0310/fotos/135-A0310 - lagoa quente flat service (2).JPG' => '/imobsys-clean/live-3708.webp',
            '/fotos/cr/imoveis/135-A0310/fotos/135-A0310 - lagoa quente flat service (8).JPG' => '/imobsys-clean/live-3709.webp',
            '/fotos/cr/imoveis/135-A0310/fotos/135-A0310 - lagoa quente flat service (12).JPG' => '/imobsys-clean/live-3710.webp',
            '/fotos/cr/imoveis/135-A0310/fotos/135-A0310 - lagoa quente flat service (11).JPG' => '/imobsys-clean/live-3711.webp',
            '/fotos/cr/imoveis/135-A0310/fotos/135-A0310 - lagoa quente flat service (6).JPG' => '/imobsys-clean/live-3712.webp',
            '/fotos/cr/imoveis/135-A0310/fotos/135-A0310 - lagoa quente flat service (7).JPG' => '/imobsys-clean/live-3713.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_lagoa_quente_flat_service_a0313_watermark_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/135-A0313/fotos/135-A0313 (8)(210902163053).JPG' => '/imobsys-clean/live-3714.webp',
            '/fotos/cr/imoveis/135-A0313/fotos/135-A0313 (9)(210902163053).JPG' => '/imobsys-clean/live-3715.webp',
            '/fotos/cr/imoveis/135-A0313/fotos/135-A0313 (1)(210902163053).JPG' => '/imobsys-clean/live-3716.webp',
            '/fotos/cr/imoveis/135-A0313/fotos/135-A0313 (11)(210902163053).JPG' => '/imobsys-clean/live-3717.webp',
            '/fotos/cr/imoveis/135-A0313/fotos/135-A0313 (7)(210902163053).JPG' => '/imobsys-clean/live-3718.webp',
            '/fotos/cr/imoveis/135-A0313/fotos/135-A0313 (6)(210902163053).JPG' => '/imobsys-clean/live-3719.webp',
            '/fotos/cr/imoveis/135-A0313/fotos/135-A0313 (2)(210902163053).JPG' => '/imobsys-clean/live-3720.webp',
            '/fotos/cr/imoveis/135-A0313/fotos/135-A0313 (4)(210902163053).JPG' => '/imobsys-clean/live-3721.webp',
            '/fotos/cr/imoveis/135-A0313/fotos/135-A0313 (12)(210902163053).JPG' => '/imobsys-clean/live-3722.webp',
            '/fotos/cr/imoveis/135-A0313/fotos/135-A0313 (16)(210902163053).JPG' => '/imobsys-clean/live-3723.webp',
            '/fotos/cr/imoveis/135-A0313/fotos/135-A0313 (10)(210902163053).JPG' => '/imobsys-clean/live-3724.webp',
            '/fotos/cr/imoveis/135-A0313/fotos/135-A0313 (13)(210902163053).JPG' => '/imobsys-clean/live-3725.webp',
            '/fotos/cr/imoveis/135-A0313/fotos/135-A0313 (5)(210902163053).JPG' => '/imobsys-clean/live-3726.webp',
            '/fotos/cr/imoveis/135-A0313/fotos/135-A0313 (15)(210902163053).JPG' => '/imobsys-clean/live-3727.webp',
            '/fotos/cr/imoveis/135-A0313/fotos/135-A0313 (3)(210902163053).JPG' => '/imobsys-clean/live-3728.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_lagoa_quente_flat_service_a0414_watermark_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/135-A0414/fotos/135-A0414 (5).JPG' => '/imobsys-clean/live-3729.webp',
            '/fotos/cr/imoveis/135-A0414/fotos/135-A0414 (10).JPG' => '/imobsys-clean/live-3730.webp',
            '/fotos/cr/imoveis/135-A0414/fotos/135-A0414 (7).JPG' => '/imobsys-clean/live-3731.webp',
            '/fotos/cr/imoveis/135-A0414/fotos/135-A0414 (14).JPG' => '/imobsys-clean/live-3732.webp',
            '/fotos/cr/imoveis/135-A0414/fotos/135-A0414 (13).JPG' => '/imobsys-clean/live-3733.webp',
            '/fotos/cr/imoveis/135-A0414/fotos/135-A0414 (8).JPG' => '/imobsys-clean/live-3734.webp',
            '/fotos/cr/imoveis/135-A0414/fotos/135-A0414 (6).JPG' => '/imobsys-clean/live-3735.webp',
            '/fotos/cr/imoveis/135-A0414/fotos/135-A0414 (4).JPG' => '/imobsys-clean/live-3736.webp',
            '/fotos/cr/imoveis/135-A0414/fotos/135-A0414 (12).JPG' => '/imobsys-clean/live-3737.webp',
            '/fotos/cr/imoveis/135-A0414/fotos/135-A0414 (3).JPG' => '/imobsys-clean/live-3738.webp',
            '/fotos/cr/imoveis/135-A0414/fotos/135-A0414 (11).JPG' => '/imobsys-clean/live-3739.webp',
            '/fotos/cr/imoveis/135-A0414/fotos/135-A0414 (9).JPG' => '/imobsys-clean/live-3740.webp',
            '/fotos/cr/imoveis/135-A0414/fotos/135-A0414 (2).JPG' => '/imobsys-clean/live-3741.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_lagoa_quente_flat_service_a0608_watermark_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/135-A0608/fotos/135-A0608 (5).JPG' => '/imobsys-clean/live-3742.webp',
            '/fotos/cr/imoveis/135-A0608/fotos/135-A0608 (11).JPG' => '/imobsys-clean/live-3743.webp',
            '/fotos/cr/imoveis/135-A0608/fotos/135-A0608 (6).JPG' => '/imobsys-clean/live-3744.webp',
            '/fotos/cr/imoveis/135-A0608/fotos/135-A0608 (1).JPG' => '/imobsys-clean/live-3745.webp',
            '/fotos/cr/imoveis/135-A0608/fotos/135-A0608 (3).JPG' => '/imobsys-clean/live-3746.webp',
            '/fotos/cr/imoveis/135-A0608/fotos/135-A0608 (8).JPG' => '/imobsys-clean/live-3747.webp',
            '/fotos/cr/imoveis/135-A0608/fotos/135-A0608 (2).JPG' => '/imobsys-clean/live-3748.webp',
            '/fotos/cr/imoveis/135-A0608/fotos/135-A0608 (15).JPG' => '/imobsys-clean/live-3749.webp',
            '/fotos/cr/imoveis/135-A0608/fotos/135-A0608 (7).JPG' => '/imobsys-clean/live-3750.webp',
            '/fotos/cr/imoveis/135-A0608/fotos/135-A0608 (14).JPG' => '/imobsys-clean/live-3751.webp',
            '/fotos/cr/imoveis/135-A0608/fotos/135-A0608 (16).JPG' => '/imobsys-clean/live-3752.webp',
            '/fotos/cr/imoveis/135-A0608/fotos/135-A0608 (4).JPG' => '/imobsys-clean/live-3753.webp',
            '/fotos/cr/imoveis/135-A0608/fotos/135-A0608 (13).JPG' => '/imobsys-clean/live-3754.webp',
            '/fotos/cr/imoveis/135-A0608/fotos/135-A0608 (9).JPG' => '/imobsys-clean/live-3755.webp',
            '/fotos/cr/imoveis/135-A0608/fotos/135-A0608 (10).JPG' => '/imobsys-clean/live-3756.webp',
            '/fotos/cr/imoveis/135-A0608/fotos/135-A0608 (17).JPG' => '/imobsys-clean/live-3757.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_piazza_diroma_00615_watermark_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/084-00615/fotos/084-00615 (3).JPG' => '/imobsys-clean/live-3758.webp',
            '/fotos/cr/imoveis/084-00615/fotos/084-00615 (1).JPG' => '/imobsys-clean/live-3759.webp',
            '/fotos/cr/imoveis/084-00615/fotos/084-00615 (7).JPG' => '/imobsys-clean/live-3760.webp',
            '/fotos/cr/imoveis/084-00615/fotos/084-00615 (6).JPG' => '/imobsys-clean/live-3761.webp',
            '/fotos/cr/imoveis/084-00615/fotos/084-00615 (8).JPG' => '/imobsys-clean/live-3762.webp',
            '/fotos/cr/imoveis/084-00615/fotos/084-00615 (11).JPG' => '/imobsys-clean/live-3763.webp',
            '/fotos/cr/imoveis/084-00615/fotos/084-00615 (4).JPG' => '/imobsys-clean/live-3764.webp',
            '/fotos/cr/imoveis/084-00615/fotos/084-00615 (5).JPG' => '/imobsys-clean/live-3765.webp',
            '/fotos/cr/imoveis/084-00615/fotos/084-00615 (9).JPG' => '/imobsys-clean/live-3766.webp',
            '/fotos/cr/imoveis/084-00615/fotos/084-00615 (10).JPG' => '/imobsys-clean/live-3767.webp',
            '/fotos/cr/imoveis/084-00615/fotos/084-00615 (2).JPG' => '/imobsys-clean/live-3768.webp',
            '/fotos/cr/imoveis/084-00615/fotos/084-00615 (12).JPG' => '/imobsys-clean/live-3769.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_golden_dolphin_supreme_b0808_watermark_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/091-B0808/fotos/091-B0404 (10).JPG' => '/imobsys-clean/live-3770.webp',
            '/fotos/cr/imoveis/091-B0808/fotos/091-B0404 (7).JPG' => '/imobsys-clean/live-3665.webp',
            '/fotos/cr/imoveis/091-B0808/fotos/091-B0404 (3).JPG' => '/imobsys-clean/live-3666.webp',
            '/fotos/cr/imoveis/091-B0808/fotos/091-B0404 (2).JPG' => '/imobsys-clean/live-3667.webp',
            '/fotos/cr/imoveis/091-B0808/fotos/091-B0404 (1).JPG' => '/imobsys-clean/live-3668.webp',
            '/fotos/cr/imoveis/091-B0808/fotos/091-B0404 (8).JPG' => '/imobsys-clean/live-3669.webp',
            '/fotos/cr/imoveis/091-B0808/fotos/091-B0404 (6).JPG' => '/imobsys-clean/live-3670.webp',
            '/fotos/cr/imoveis/091-B0808/fotos/091-B0404 (4).JPG' => '/imobsys-clean/live-3671.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_lagoa_quente_hotel_10229_watermark_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/133-10229/fotos/LAGOA QUENTE HOTE APTO 10229 (4).JPG' => '/imobsys-clean/live-3771.webp',
            '/fotos/cr/imoveis/133-10229/fotos/LAGOA QUENTE HOTE APTO 10229 (14).JPG' => '/imobsys-clean/live-3772.webp',
            '/fotos/cr/imoveis/133-10229/fotos/LAGOA QUENTE HOTE APTO 10229 (3).JPG' => '/imobsys-clean/live-3773.webp',
            '/fotos/cr/imoveis/133-10229/fotos/LAGOA QUENTE HOTE APTO 10229 (5).JPG' => '/imobsys-clean/live-3774.webp',
            '/fotos/cr/imoveis/133-10229/fotos/LAGOA QUENTE HOTE APTO 10229 (11).JPG' => '/imobsys-clean/live-3775.webp',
            '/fotos/cr/imoveis/133-10229/fotos/LAGOA QUENTE HOTE APTO 10229 (1).JPG' => '/imobsys-clean/live-3776.webp',
            '/fotos/cr/imoveis/133-10229/fotos/LAGOA QUENTE HOTE APTO 10229 (7).JPG' => '/imobsys-clean/live-3777.webp',
            '/fotos/cr/imoveis/133-10229/fotos/LAGOA QUENTE HOTE APTO 10229 (9).JPG' => '/imobsys-clean/live-3778.webp',
            '/fotos/cr/imoveis/133-10229/fotos/LAGOA QUENTE HOTE APTO 10229 (12).JPG' => '/imobsys-clean/live-3779.webp',
            '/fotos/cr/imoveis/133-10229/fotos/LAGOA QUENTE HOTE APTO 10229 (6).JPG' => '/imobsys-clean/live-3780.webp',
            '/fotos/cr/imoveis/133-10229/fotos/LAGOA QUENTE HOTE APTO 10229 (2).JPG' => '/imobsys-clean/live-3781.webp',
            '/fotos/cr/imoveis/133-10229/fotos/LAGOA QUENTE HOTE APTO 10229 (13).JPG' => '/imobsys-clean/live-3782.webp',
            '/fotos/cr/imoveis/133-10229/fotos/LAGOA QUENTE HOTE APTO 10229 (10).JPG' => '/imobsys-clean/live-3783.webp',
            '/fotos/cr/imoveis/133-10229/fotos/LAGOA QUENTE HOTE APTO 10229 (15).JPG' => '/imobsys-clean/live-3784.webp',
            '/fotos/cr/imoveis/133-10229/fotos/LAGOA QUENTE HOTE APTO 10229 (8).JPG' => '/imobsys-clean/live-3785.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_lagoa_quente_flat_service_b0213_watermark_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/135-B0213/fotos/135-B0213 (1).JPG' => '/imobsys-clean/live-3786.webp',
            '/fotos/cr/imoveis/135-B0213/fotos/135-B0213 (7).JPG' => '/imobsys-clean/live-3787.webp',
            '/fotos/cr/imoveis/135-B0213/fotos/135-B0213 (2).JPG' => '/imobsys-clean/live-3788.webp',
            '/fotos/cr/imoveis/135-B0213/fotos/135-B0213 (4).JPG' => '/imobsys-clean/live-3789.webp',
            '/fotos/cr/imoveis/135-B0213/fotos/135-B0213 (13).JPG' => '/imobsys-clean/live-3790.webp',
            '/fotos/cr/imoveis/135-B0213/fotos/135-B0213 (3).JPG' => '/imobsys-clean/live-3791.webp',
            '/fotos/cr/imoveis/135-B0213/fotos/135-B0213 (14).JPG' => '/imobsys-clean/live-3792.webp',
            '/fotos/cr/imoveis/135-B0213/fotos/135-B0213 (10).JPG' => '/imobsys-clean/live-3793.webp',
            '/fotos/cr/imoveis/135-B0213/fotos/135-B0213 (12).JPG' => '/imobsys-clean/live-3794.webp',
            '/fotos/cr/imoveis/135-B0213/fotos/135-B0213 (15).JPG' => '/imobsys-clean/live-3795.webp',
            '/fotos/cr/imoveis/135-B0213/fotos/135-B0213 (8).JPG' => '/imobsys-clean/live-3796.webp',
            '/fotos/cr/imoveis/135-B0213/fotos/135-B0213 (9).JPG' => '/imobsys-clean/live-3797.webp',
            '/fotos/cr/imoveis/135-B0213/fotos/135-B0213 (11).JPG' => '/imobsys-clean/live-3798.webp',
            '/fotos/cr/imoveis/135-B0213/fotos/135-B0213 (5).JPG' => '/imobsys-clean/live-3799.webp',
            '/fotos/cr/imoveis/135-B0213/fotos/135-B0213 (6).JPG' => '/imobsys-clean/live-3800.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_royal_park_b0102_watermark_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/096-B0102/fotos/096-B0102 (3).JPG' => '/imobsys-clean/live-3801.webp',
            '/fotos/cr/imoveis/096-B0102/fotos/096-B0102 (1).JPG' => '/imobsys-clean/live-3802.webp',
            '/fotos/cr/imoveis/096-B0102/fotos/096-B0102 (11).JPG' => '/imobsys-clean/live-3803.webp',
            '/fotos/cr/imoveis/096-B0102/fotos/096-B0102 (6).JPG' => '/imobsys-clean/live-3804.webp',
            '/fotos/cr/imoveis/096-B0102/fotos/096-B0102 (5).JPG' => '/imobsys-clean/live-3805.webp',
            '/fotos/cr/imoveis/096-B0102/fotos/096-B0102 (9).JPG' => '/imobsys-clean/live-3806.webp',
            '/fotos/cr/imoveis/096-B0102/fotos/096-B0102 (10).JPG' => '/imobsys-clean/live-3807.webp',
            '/fotos/cr/imoveis/096-B0102/fotos/096-B0102 (13).JPG' => '/imobsys-clean/live-3808.webp',
            '/fotos/cr/imoveis/096-B0102/fotos/096-B0102 (14).JPG' => '/imobsys-clean/live-3809.webp',
            '/fotos/cr/imoveis/096-B0102/fotos/096-B0102 (7).JPG' => '/imobsys-clean/live-3810.webp',
            '/fotos/cr/imoveis/096-B0102/fotos/096-B0102 (12).JPG' => '/imobsys-clean/live-3811.webp',
            '/fotos/cr/imoveis/096-B0102/fotos/096-B0102 (2).JPG' => '/imobsys-clean/live-3812.webp',
            '/fotos/cr/imoveis/096-B0102/fotos/096-B0102 (8).JPG' => '/imobsys-clean/live-3813.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_splendor_thermas_00606_watermark_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/045-00606/fotos/045-00606 (6).JPG' => '/imobsys-clean/live-1339.webp',
            '/fotos/cr/imoveis/045-00606/fotos/045-00606 (5).JPG' => '/imobsys-clean/live-3814.webp',
            '/fotos/cr/imoveis/045-00606/fotos/045-00606 (1).JPG' => '/imobsys-clean/live-3815.webp',
            '/fotos/cr/imoveis/045-00606/fotos/045-00606 (7).JPG' => '/imobsys-clean/live-3816.webp',
            '/fotos/cr/imoveis/045-00606/fotos/045-00606 (3).JPG' => '/imobsys-clean/live-3817.webp',
            '/fotos/cr/imoveis/045-00606/fotos/045-00606 (4).JPG' => '/imobsys-clean/live-3818.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_lacqua_diroma_30185_watermark_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/086-30185/fotos/086-30185 (7).JPG' => '/imobsys-clean/live-1891.webp',
            '/fotos/cr/imoveis/086-30185/fotos/086-30185 (10).JPG' => '/imobsys-clean/live-3819.webp',
            '/fotos/cr/imoveis/086-30185/fotos/086-30185 (9).JPG' => '/imobsys-clean/live-3820.webp',
            '/fotos/cr/imoveis/086-30185/fotos/086-30185 (4).JPG' => '/imobsys-clean/live-3821.webp',
            '/fotos/cr/imoveis/086-30185/fotos/086-30185 (11).JPG' => '/imobsys-clean/live-3822.webp',
            '/fotos/cr/imoveis/086-30185/fotos/086-30185 (5).JPG' => '/imobsys-clean/live-3823.webp',
            '/fotos/cr/imoveis/086-30185/fotos/086-30185 (6).JPG' => '/imobsys-clean/live-3824.webp',
            '/fotos/cr/imoveis/086-30185/fotos/086-30185 (3).JPG' => '/imobsys-clean/live-3825.webp',
            '/fotos/cr/imoveis/086-30185/fotos/086-30185 (8).JPG' => '/imobsys-clean/live-3826.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_rio_caldas_00805_watermark_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/039-00805/fotos/THERMAS RIO CALDAS - 805 (15).JPG' => '/imobsys-clean/live-3827.webp',
            '/fotos/cr/imoveis/039-00805/fotos/THERMAS RIO CALDAS - 805 (5).JPG' => '/imobsys-clean/live-3828.webp',
            '/fotos/cr/imoveis/039-00805/fotos/THERMAS RIO CALDAS - 805 (10).JPG' => '/imobsys-clean/live-3829.webp',
            '/fotos/cr/imoveis/039-00805/fotos/THERMAS RIO CALDAS - 805 (22).JPG' => '/imobsys-clean/live-3830.webp',
            '/fotos/cr/imoveis/039-00805/fotos/THERMAS RIO CALDAS - 805 (11).JPG' => '/imobsys-clean/live-3831.webp',
            '/fotos/cr/imoveis/039-00805/fotos/THERMAS RIO CALDAS - 805 (2).JPG' => '/imobsys-clean/live-3832.webp',
            '/fotos/cr/imoveis/039-00805/fotos/THERMAS RIO CALDAS - 805 (14).JPG' => '/imobsys-clean/live-3833.webp',
            '/fotos/cr/imoveis/039-00805/fotos/THERMAS RIO CALDAS - 805 (13).JPG' => '/imobsys-clean/live-3834.webp',
            '/fotos/cr/imoveis/039-00805/fotos/THERMAS RIO CALDAS - 805 (21).JPG' => '/imobsys-clean/live-3835.webp',
            '/fotos/cr/imoveis/039-00805/fotos/THERMAS RIO CALDAS - 805 (4).JPG' => '/imobsys-clean/live-3836.webp',
            '/fotos/cr/imoveis/039-00805/fotos/THERMAS RIO CALDAS - 805 (16).JPG' => '/imobsys-clean/live-3837.webp',
            '/fotos/cr/imoveis/039-00805/fotos/THERMAS RIO CALDAS - 805 (7).JPG' => '/imobsys-clean/live-3838.webp',
            '/fotos/cr/imoveis/039-00805/fotos/THERMAS RIO CALDAS - 805 (12).JPG' => '/imobsys-clean/live-3839.webp',
            '/fotos/cr/imoveis/039-00805/fotos/THERMAS RIO CALDAS - 805 (18).JPG' => '/imobsys-clean/live-3840.webp',
            '/fotos/cr/imoveis/039-00805/fotos/THERMAS RIO CALDAS - 805 (19).JPG' => '/imobsys-clean/live-3841.webp',
            '/fotos/cr/imoveis/039-00805/fotos/THERMAS RIO CALDAS - 805 (20).JPG' => '/imobsys-clean/live-3842.webp',
            '/fotos/cr/imoveis/039-00805/fotos/THERMAS RIO CALDAS - 805 (8).JPG' => '/imobsys-clean/live-3843.webp',
            '/fotos/cr/imoveis/039-00805/fotos/THERMAS RIO CALDAS - 805 (3).JPG' => '/imobsys-clean/live-3844.webp',
            '/fotos/cr/imoveis/039-00805/fotos/THERMAS RIO CALDAS - 805 (9).JPG' => '/imobsys-clean/live-3845.webp',
            '/fotos/cr/imoveis/039-00805/fotos/THERMAS RIO CALDAS - 805 (17).JPG' => '/imobsys-clean/live-3846.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_lagoa_quente_flat_service_d0612_watermark_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/135-D0612/fotos/135-D0612 (2).JPG' => '/imobsys-clean/live-3847.webp',
            '/fotos/cr/imoveis/135-D0612/fotos/135-D0612 (5).JPG' => '/imobsys-clean/live-3848.webp',
            '/fotos/cr/imoveis/135-D0612/fotos/135-D0612 (7).JPG' => '/imobsys-clean/live-3849.webp',
            '/fotos/cr/imoveis/135-D0612/fotos/135-D0612 (6).JPG' => '/imobsys-clean/live-3850.webp',
            '/fotos/cr/imoveis/135-D0612/fotos/135-D0612 (8).JPG' => '/imobsys-clean/live-3851.webp',
            '/fotos/cr/imoveis/135-D0612/fotos/135-D0612 (4).JPG' => '/imobsys-clean/live-3852.webp',
            '/fotos/cr/imoveis/135-D0612/fotos/135-D0612 (3).JPG' => '/imobsys-clean/live-3853.webp',
            '/fotos/cr/imoveis/135-D0612/fotos/135-D0612 (1).JPG' => '/imobsys-clean/live-3854.webp',
            '/fotos/cr/imoveis/135-D0612/fotos/135-D0612 (9).JPG' => '/imobsys-clean/live-3855.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_lagoa_quente_flat_service_c0313_watermark_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/135-C0313/fotos/135-C0313 (10)(241002111107).JPEG' => '/imobsys-clean/live-3856.webp',
            '/fotos/cr/imoveis/135-C0313/fotos/135-C0313 (6)(241002111107).JPEG' => '/imobsys-clean/live-3857.webp',
            '/fotos/cr/imoveis/135-C0313/fotos/135-C0313 (2)(241002111107).JPEG' => '/imobsys-clean/live-3858.webp',
            '/fotos/cr/imoveis/135-C0313/fotos/135-C0313 (7)(241002111107).JPEG' => '/imobsys-clean/live-3859.webp',
            '/fotos/cr/imoveis/135-C0313/fotos/135-C0313 (3)(241002111107).JPEG' => '/imobsys-clean/live-3860.webp',
            '/fotos/cr/imoveis/135-C0313/fotos/135-C0313 (8)(241002111107).JPEG' => '/imobsys-clean/live-3861.webp',
            '/fotos/cr/imoveis/135-C0313/fotos/135-C0313 (9)(241002111107).JPEG' => '/imobsys-clean/live-3862.webp',
            '/fotos/cr/imoveis/135-C0313/fotos/135-C0313 (4)(241002111107).JPEG' => '/imobsys-clean/live-3863.webp',
            '/fotos/cr/imoveis/135-C0313/fotos/135-C0313 (1)(241002111107).JPEG' => '/imobsys-clean/live-3864.webp',
            '/fotos/cr/imoveis/135-C0313/fotos/135-C0313 (11)(241002111107).JPEG' => '/imobsys-clean/live-3865.webp',
            '/fotos/cr/imoveis/135-C0313/fotos/135-C0313 (5)(241002111107).JPEG' => '/imobsys-clean/live-3866.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_prive_das_thermas_2_a0502_watermark_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/102-A0502/fotos/102-A0502 (16)(230427152324).JPEG' => '/imobsys-clean/live-3867.webp',
            '/fotos/cr/imoveis/102-A0502/fotos/102-A0502 (11)(230427152324).JPEG' => '/imobsys-clean/live-3868.webp',
            '/fotos/cr/imoveis/102-A0502/fotos/102-A0502 (14)(230427152324).JPEG' => '/imobsys-clean/live-3869.webp',
            '/fotos/cr/imoveis/102-A0502/fotos/102-A0502 (1)(230427152324).JPEG' => '/imobsys-clean/live-3870.webp',
            '/fotos/cr/imoveis/102-A0502/fotos/102-A0502 (6)(230427152324).JPEG' => '/imobsys-clean/live-3871.webp',
            '/fotos/cr/imoveis/102-A0502/fotos/102-A0502 (4)(230427152324).JPEG' => '/imobsys-clean/live-3872.webp',
            '/fotos/cr/imoveis/102-A0502/fotos/102-A0502 (12)(230427152324).JPEG' => '/imobsys-clean/live-3873.webp',
            '/fotos/cr/imoveis/102-A0502/fotos/102-A0502 (9)(230427152324).JPEG' => '/imobsys-clean/live-3874.webp',
            '/fotos/cr/imoveis/102-A0502/fotos/102-A0502 (10)(230427152324).JPEG' => '/imobsys-clean/live-3875.webp',
            '/fotos/cr/imoveis/102-A0502/fotos/102-A0502 (17)(230427152324).JPEG' => '/imobsys-clean/live-3876.webp',
            '/fotos/cr/imoveis/102-A0502/fotos/102-A0502 (7)(230427152324).JPEG' => '/imobsys-clean/live-3877.webp',
            '/fotos/cr/imoveis/102-A0502/fotos/102-A0502 (2)(230427152324).JPEG' => '/imobsys-clean/live-3878.webp',
            '/fotos/cr/imoveis/102-A0502/fotos/102-A0502 (8)(230427152324).JPEG' => '/imobsys-clean/live-3879.webp',
            '/fotos/cr/imoveis/102-A0502/fotos/102-A0502 (19)(230427152324).JPEG' => '/imobsys-clean/live-3880.webp',
            '/fotos/cr/imoveis/102-A0502/fotos/102-A0502 (15)(230427152324).JPEG' => '/imobsys-clean/live-3881.webp',
            '/fotos/cr/imoveis/102-A0502/fotos/102-A0502 (3)(230427152324).JPEG' => '/imobsys-clean/live-3882.webp',
            '/fotos/cr/imoveis/102-A0502/fotos/102-A0502 (13)(230427152324).JPEG' => '/imobsys-clean/live-3883.webp',
            '/fotos/cr/imoveis/102-A0502/fotos/102-A0502 (5)(230427152324).JPEG' => '/imobsys-clean/live-3884.webp',
            '/fotos/cr/imoveis/102-A0502/fotos/102-A0502 (18)(230427152324).JPEG' => '/imobsys-clean/live-3885.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_diroma_resort_00117_watermark_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/088-00117/fotos/088-00117 (9)(240904173600).JPEG' => '/imobsys-clean/live-3886.webp',
            '/fotos/cr/imoveis/088-00117/fotos/088-00117 (3)(240904173600).JPEG' => '/imobsys-clean/live-3887.webp',
            '/fotos/cr/imoveis/088-00117/fotos/088-00117 (5)(240904173600).JPEG' => '/imobsys-clean/live-3888.webp',
            '/fotos/cr/imoveis/088-00117/fotos/088-00117 (7)(240904173600).JPEG' => '/imobsys-clean/live-3889.webp',
            '/fotos/cr/imoveis/088-00117/fotos/088-00117 (1)(240904173600).JPEG' => '/imobsys-clean/live-3890.webp',
            '/fotos/cr/imoveis/088-00117/fotos/088-00117 (2)(240904173600).JPEG' => '/imobsys-clean/live-3891.webp',
            '/fotos/cr/imoveis/088-00117/fotos/088-00117 (8)(240904173600).JPEG' => '/imobsys-clean/live-3892.webp',
            '/fotos/cr/imoveis/088-00117/fotos/088-00117 (4)(240904173600).JPEG' => '/imobsys-clean/live-3893.webp',
            '/fotos/cr/imoveis/088-00117/fotos/088-00117 (6)(240904173600).JPEG' => '/imobsys-clean/live-3894.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_diroma_fiori_00182_watermark_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/087-00182/fotos/087-00182 (3)(220602171954).JPG' => '/imobsys-clean/live-3895.webp',
            '/fotos/cr/imoveis/087-00182/fotos/087-00182 (5)(220602171954).JPG' => '/imobsys-clean/live-3896.webp',
            '/fotos/cr/imoveis/087-00182/fotos/087-00182 (6)(220602171954).JPG' => '/imobsys-clean/live-3897.webp',
            '/fotos/cr/imoveis/087-00182/fotos/087-00182 (8)(220602171954).JPG' => '/imobsys-clean/live-3898.webp',
            '/fotos/cr/imoveis/087-00182/fotos/087-00182 (4)(220602171954).JPG' => '/imobsys-clean/live-3899.webp',
            '/fotos/cr/imoveis/087-00182/fotos/087-00182 (9)(220602171954).JPG' => '/imobsys-clean/live-3900.webp',
            '/fotos/cr/imoveis/087-00182/fotos/087-00182 (7)(220602171954).JPG' => '/imobsys-clean/live-3901.webp',
            '/fotos/cr/imoveis/087-00182/fotos/087-00182 (2)(220602171954).JPG' => '/imobsys-clean/live-3902.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_evian_thermas_residence_b1002_watermark_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/107-B1002/fotos/107-B1002(20251203214650).jpeg' => '/imobsys-clean/live-3903.webp',
            '/fotos/cr/imoveis/107-B1002/fotos/107-B1002(20251203214638).jpeg' => '/imobsys-clean/live-3904.webp',
            '/fotos/cr/imoveis/107-B1002/fotos/107-B1002(20251203214627).jpeg' => '/imobsys-clean/live-3905.webp',
            '/fotos/cr/imoveis/107-B1002/fotos/107-B1002(20251203214640).jpeg' => '/imobsys-clean/live-3906.webp',
            '/fotos/cr/imoveis/107-B1002/fotos/107-B1002(20251203214642).jpeg' => '/imobsys-clean/live-3907.webp',
            '/fotos/cr/imoveis/107-B1002/fotos/107-B1002(20251203214629).jpeg' => '/imobsys-clean/live-3908.webp',
            '/fotos/cr/imoveis/107-B1002/fotos/107-B1002(20251203214612).jpeg' => '/imobsys-clean/live-3909.webp',
            '/fotos/cr/imoveis/107-B1002/fotos/107-B1002(20251203214631).jpeg' => '/imobsys-clean/live-3910.webp',
            '/fotos/cr/imoveis/107-B1002/fotos/107-B1002(20251203214625).jpeg' => '/imobsys-clean/live-3911.webp',
            '/fotos/cr/imoveis/107-B1002/fotos/107-B1002(20251203214636).jpeg' => '/imobsys-clean/live-3912.webp',
            '/fotos/cr/imoveis/107-B1002/fotos/107-B1002(20251203214620).jpeg' => '/imobsys-clean/live-3913.webp',
            '/fotos/cr/imoveis/107-B1002/fotos/107-B1002(20251203214646).jpeg' => '/imobsys-clean/live-3914.webp',
            '/fotos/cr/imoveis/107-B1002/fotos/107-B1002(20251203214644).jpeg' => '/imobsys-clean/live-3915.webp',
            '/fotos/cr/imoveis/107-B1002/fotos/107-B1002(20251203214623).jpeg' => '/imobsys-clean/live-3916.webp',
            '/fotos/cr/imoveis/107-B1002/fotos/107-B1002(20251203214648).jpeg' => '/imobsys-clean/live-3917.webp',
            '/fotos/cr/imoveis/107-B1002/fotos/107-B1002(20251203214618).jpeg' => '/imobsys-clean/live-3918.webp',
            '/fotos/cr/imoveis/107-B1002/fotos/107-B1002(20251203214653).jpeg' => '/imobsys-clean/live-3919.webp',
            '/fotos/cr/imoveis/107-B1002/fotos/107-B1002(20251203214615).jpeg' => '/imobsys-clean/live-3920.webp',
            '/fotos/cr/imoveis/107-B1002/fotos/107-B1002(20251203214634).jpeg' => '/imobsys-clean/live-3921.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }

    public function test_eldorado_park_b0911_watermark_replacements_have_public_assets(): void
    {
        $expected = [
            '/fotos/cr/imoveis/012-B0911/fotos/012-B0911 (7)(230413103556).JPG' => '/imobsys-clean/live-3922.webp',
            '/fotos/cr/imoveis/012-B0911/fotos/012-B0911 (5)(230413103556).JPG' => '/imobsys-clean/live-3923.webp',
            '/fotos/cr/imoveis/012-B0911/fotos/012-B0911 (6)(230413103556).JPG' => '/imobsys-clean/live-3924.webp',
            '/fotos/cr/imoveis/012-B0911/fotos/012-B0911 (13)(230413103556).JPG' => '/imobsys-clean/live-3925.webp',
            '/fotos/cr/imoveis/012-B0911/fotos/012-B0911 (9)(230413103556).JPG' => '/imobsys-clean/live-3926.webp',
            '/fotos/cr/imoveis/012-B0911/fotos/012-B0911 (22)(230413103556).JPG' => '/imobsys-clean/live-3927.webp',
            '/fotos/cr/imoveis/012-B0911/fotos/012-B0911 (17)(230413103556).JPG' => '/imobsys-clean/live-3928.webp',
            '/fotos/cr/imoveis/012-B0911/fotos/012-B0911 (24)(230413103556).JPG' => '/imobsys-clean/live-3929.webp',
            '/fotos/cr/imoveis/012-B0911/fotos/012-B0911 (1)(230413103556).JPG' => '/imobsys-clean/live-3930.webp',
            '/fotos/cr/imoveis/012-B0911/fotos/012-B0911 (23)(230413103556).JPG' => '/imobsys-clean/live-3931.webp',
            '/fotos/cr/imoveis/012-B0911/fotos/012-B0911 (4)(230413103556).JPG' => '/imobsys-clean/live-3932.webp',
            '/fotos/cr/imoveis/012-B0911/fotos/012-B0911 (21)(230413103556).JPG' => '/imobsys-clean/live-3933.webp',
            '/fotos/cr/imoveis/012-B0911/fotos/012-B0911 (8)(230413103556).JPG' => '/imobsys-clean/live-3934.webp',
            '/fotos/cr/imoveis/012-B0911/fotos/012-B0911 (18)(230413103556).JPG' => '/imobsys-clean/live-3935.webp',
            '/fotos/cr/imoveis/012-B0911/fotos/012-B0911 (10)(230413103556).JPG' => '/imobsys-clean/live-3936.webp',
            '/fotos/cr/imoveis/012-B0911/fotos/012-B0911 (15)(230413103556).JPG' => '/imobsys-clean/live-3937.webp',
            '/fotos/cr/imoveis/012-B0911/fotos/012-B0911 (20)(230413103556).JPG' => '/imobsys-clean/live-3938.webp',
            '/fotos/cr/imoveis/012-B0911/fotos/012-B0911 (16)(230413103556).JPG' => '/imobsys-clean/live-3939.webp',
            '/fotos/cr/imoveis/012-B0911/fotos/012-B0911 (14)(230413103556).JPG' => '/imobsys-clean/live-3940.webp',
            '/fotos/cr/imoveis/012-B0911/fotos/012-B0911 (12)(230413103556).JPG' => '/imobsys-clean/live-3941.webp',
            '/fotos/cr/imoveis/012-B0911/fotos/012-B0911 (11)(230413103556).JPG' => '/imobsys-clean/live-3942.webp',
            '/fotos/cr/imoveis/012-B0911/fotos/012-B0911 (2)(230413103556).JPG' => '/imobsys-clean/live-3943.webp',
            '/fotos/cr/imoveis/012-B0911/fotos/012-B0911 (19)(230413103556).JPG' => '/imobsys-clean/live-3944.webp',
            '/fotos/cr/imoveis/012-B0911/fotos/012-B0911 (3)(230413103556).JPG' => '/imobsys-clean/live-3945.webp',
        ];
        $configured = config('imobsys_cleaned_images');

        foreach ($expected as $source => $replacement) {
            $this->assertSame($replacement, $configured[$source] ?? null);
            $this->assertFileExists(public_path($replacement));
        }
    }
}
