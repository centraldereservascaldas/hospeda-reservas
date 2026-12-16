<?php

namespace Tests\Feature;

use App\Services\StaysDiscoveryCatalog;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class LegacyPublicRedirectTest extends TestCase
{
    private function catalog(): void
    {
        config([
            'app.url' => 'https://centraldereservascaldas.com',
            'services.stays.content_cache_store' => 'array',
            'legacy_redirects.operational_origin' => null,
            'property_metadata.listings' => [],
        ]);
        $catalog = app(StaysDiscoveryCatalog::class);
        Cache::store('array')->put($catalog->key(), [
            'listings' => ['LG02J' => [
                'id' => 'LG02J', 'objectId' => '6a342af590173252d13ea614', 'slug' => 'lg02j', 'indexable' => true,
                'name' => 'Aquarius Flat', 'city' => 'Caldas Novas', 'description' => 'Descrição pública.', 'images' => [],
            ]],
            'properties' => ['property-1' => [
                'id' => 'property-1', 'shortId' => 'LG10J', 'slug' => 'ecologic-ville',
                'canonicalSlug' => 'ecologic-ville', 'aliases' => ['crcn-ecologic-ville'],
                'indexable' => true, 'listingIds' => ['LG02J'],
            ]],
        ], 3600);
    }

    public function test_legacy_root_and_building_go_directly_to_canonical_urls(): void
    {
        $this->catalog();
        $host = 'https://www.centraldereservascaldas.com.br';

        foreach (['/pt', '/pt/'] as $path) {
            $this->get($host.$path.'?utm_source=google')->assertStatus(301)
                ->assertRedirect('https://centraldereservascaldas.com/?utm_source=google');
        }
        $this->get($host.'/pt/building/LG10J/crcn-ecologic-ville')->assertStatus(301)
            ->assertRedirect('https://centraldereservascaldas.com/pt/building/LG10J/ecologic-ville');
        $this->get('/pt/building/LG10J/crcn-ecologic-ville')->assertStatus(301)
            ->assertRedirect('https://centraldereservascaldas.com/pt/building/LG10J/ecologic-ville');
        $this->get('https://centraldereservascaldas.com/apartamento/6a342af590173252d13ea614?utm_source=google')->assertStatus(301)
            ->assertRedirect('https://centraldereservascaldas.com/apartamento/LG02J/lg02j?utm_source=google');
        $this->get('/pt', ['Host' => 'centraldereservascaldas.com'])->assertStatus(301)
            ->assertRedirect('https://centraldereservascaldas.com/');
    }

    public function test_unknown_or_unindexable_legacy_pages_are_not_redirected_to_unrelated_pages(): void
    {
        $this->catalog();
        $host = 'https://centraldereservascaldas.com.br';
        $this->get($host.'/pt/apartment/UNKNOWN')->assertNotFound();
        $this->get($host.'/pt/building/UNKNOWN')->assertNotFound();
        $this->get($host.'/pt/apartments/12')->assertNotFound();
        $this->get($host.'/pt/page/unknown')->assertNotFound();
        $this->get($host.'/pt/apartment/LG02J/old-name')->assertStatus(301)
            ->assertRedirect('https://centraldereservascaldas.com/apartamento/LG02J/lg02j');
    }

    public function test_legacy_search_preserves_filters_without_a_permanent_redirect(): void
    {
        $this->catalog();
        $this->get('https://centraldereservascaldas.com.br/pt/search?destination=Diroma&utm_source=google')
            ->assertStatus(302)
            ->assertRedirect('https://centraldereservascaldas.com/s/homes?destination=Diroma&utm_source=google');
        $this->get('https://centraldereservascaldas.com/pt/search?destination=Diroma')
            ->assertStatus(302)->assertRedirect('https://centraldereservascaldas.com/s/homes?destination=Diroma');
    }

    public function test_partner_aliases_preserve_the_partner_identifier(): void
    {
        $this->catalog();
        foreach (['https://centraldereservascaldas.com.br', 'https://centraldereservascaldas.com'] as $origin) {
            $this->get($origin.'/apartamento/parceiro-crcn-1-698?from=2026-12-01')->assertStatus(302)
                ->assertRedirect('https://centraldereservascaldas.com/apartamento/imobsys-crcn-1-698?from=2026-12-01');
        }
    }

    public function test_editorially_blocked_listings_are_not_permanently_redirected(): void
    {
        $this->catalog();
        config(['property_metadata.listings.LG02J' => ['approved' => false, 'indexable' => false]]);
        $this->get('https://centraldereservascaldas.com.br/pt/apartment/LG02J')->assertNotFound();
        $this->get('https://centraldereservascaldas.com/pt/apartment/LG02J')->assertNotFound();
    }

    public function test_misconfigured_canonical_origin_cannot_redirect_the_legacy_domain(): void
    {
        config(['app.url' => 'http://localhost:8000']);
        $this->get('https://centraldereservascaldas.com.br/')->assertStatus(503);
    }

    public function test_missing_catalog_returns_unavailable_instead_of_a_permanent_redirect(): void
    {
        config(['services.stays.content_cache_store' => 'array']);
        Cache::store('array')->flush();
        $this->get('https://centraldereservascaldas.com.br/pt/apartment/LG02J')->assertStatus(503);
    }

    public function test_operational_links_require_a_verified_stays_origin(): void
    {
        $this->catalog();
        $host = 'https://centraldereservascaldas.com.br';
        $this->get($host.'/pt/reservation-find')->assertStatus(503)->assertHeader('Retry-After', '300');
        config(['legacy_redirects.operational_origin' => 'https://untrusted.example']);
        $this->get($host.'/pt/paymentlink-example')->assertStatus(503);
        config(['legacy_redirects.operational_origin' => 'https://crcn.stays.net']);
        $this->get($host.'/pt/reservation-find?reference=example')->assertStatus(302)
            ->assertRedirect('https://crcn.stays.net/pt/reservation-find?reference=example')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->post($host.'/customer/pt/reservation/ABC123/details')->assertStatus(307)
            ->assertRedirect('https://crcn.stays.net/customer/pt/reservation/ABC123/details');
        $this->get($host.'/admin')->assertStatus(503);
        $this->post($host.'/unknown')->assertStatus(503);
    }
}
