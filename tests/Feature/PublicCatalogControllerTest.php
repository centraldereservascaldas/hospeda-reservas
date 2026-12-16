<?php

namespace Tests\Feature;

use App\Mail\ContactMessageReceived;
use App\Services\StaysDiscoveryCatalog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PublicCatalogControllerTest extends TestCase
{
    private function catalog(array $listings): void
    {
        config([
            'app.url' => 'https://centraldereservascaldas.com',
            'services.stays.content_cache_store' => 'array',
            'property_metadata.listings' => [],
        ]);
        $catalog = app(StaysDiscoveryCatalog::class);
        Cache::store('array')->put($catalog->key(), ['listings' => $listings, 'properties' => []], 3600);
    }

    private function listing(string $id, string $name, bool $indexable = true): array
    {
        return [
            'id' => $id, 'objectId' => 'object-'.$id, 'name' => $name, 'slug' => strtolower($id),
            'city' => 'Caldas Novas', 'description' => str_repeat('Descrição da acomodação. ', 8),
            'images' => ['https://example.test/apartment.jpg'], 'maxGuests' => 4, 'bedrooms' => 1,
            'indexable' => $indexable,
        ];
    }

    public function test_catalog_paginates_public_listings_and_exposes_canonical_links(): void
    {
        $listings = [];
        for ($i = 1; $i <= 6; $i++) {
            $id = 'LG0'.$i.'J';
            $listings[$id] = $this->listing($id, 'Apartamento '.$i);
        }
        $listings['DRAFT'] = $this->listing('DRAFT', 'Rascunho', false);
        $this->catalog($listings);

        $this->get('/pt/apartments/0')->assertOk()
            ->assertSee('https://centraldereservascaldas.com/pt/apartments/0', false)
            ->assertSee('href="/pt/apartments/1"', false)
            ->assertSee('href="/apartamento/LG01J/lg01j"', false)
            ->assertDontSee('Rascunho');
        $this->get('/pt/apartments/1')->assertOk()->assertSee('Apartamento 6')
            ->assertSee('href="/pt/apartments/0"', false);
        $this->get('/pt/apartments/2')->assertNotFound();
        $this->get('/sitemap.xml')->assertOk()
            ->assertSee('https://centraldereservascaldas.com/pt/apartments/1', false)
            ->assertDontSee('https://centraldereservascaldas.com/pt/apartments/2', false);
    }

    public function test_legacy_apartment_redirects_to_the_matching_public_listing(): void
    {
        $this->catalog([
            'LG02J' => $this->listing('LG02J', 'Aquarius Flat'),
            'DRAFT' => $this->listing('DRAFT', 'Rascunho', false),
        ]);

        $this->get('/pt/apartment/LG02J?utm_source=google')->assertStatus(301)
            ->assertRedirect('https://centraldereservascaldas.com/apartamento/LG02J/lg02j?utm_source=google');
        $this->get('/pt/apartment/LG02J/aquarius-flat')->assertStatus(301)
            ->assertRedirect('https://centraldereservascaldas.com/apartamento/LG02J/lg02j');
        $this->get('/pt/apartment/DRAFT')->assertNotFound();
        $this->get('/pt/apartment/UNKNOWN')->assertNotFound();
    }

    public function test_missing_catalog_returns_service_unavailable(): void
    {
        config(['services.stays.content_cache_store' => 'array']);
        Cache::store('array')->forget(app(StaysDiscoveryCatalog::class)->key());

        $this->get('/pt/apartments/0')->assertStatus(503);
        $this->get('/pt/apartment/LG02J')->assertStatus(503);
    }

    public function test_contact_has_public_channels_and_legacy_redirect(): void
    {
        config([
            'app.url' => 'https://centraldereservascaldas.com',
            'direct-booking.support_email' => 'contato@example.test',
            'direct-booking.support_whatsapp' => '5564999999999',
        ]);

        $this->get('/contato')->assertOk()->assertSee('mailto:contato@example.test', false)
            ->assertSee('https://wa.me/5564999999999', false);
        $this->get('/pt/contact')->assertStatus(301)
            ->assertRedirect('https://centraldereservascaldas.com/contato');
    }

    public function test_unpublished_legal_pages_do_not_redirect_to_missing_documents(): void
    {
        config(['legal_pages.pages.termos.status' => 'draft', 'legal_pages.pages.privacidade.status' => 'draft']);

        $this->get('/pt/terms-and-conditions')->assertStatus(503);
        $this->get('/pt/politica-de-privacidade')->assertStatus(503);
    }

    public function test_contact_form_validates_and_queues_a_message_to_the_support_address(): void
    {
        Mail::fake();
        config(['direct-booking.support_email' => 'suporte@example.test']);

        $this->from('/contato')->post('/contato', [
            'name' => 'Ana', 'email' => 'invalid', 'subject' => 'Hospedagem', 'message' => 'Curta',
        ])->assertSessionHasErrors(['email', 'message']);
        Mail::assertNothingQueued();

        $this->post('/contato', [
            'name' => 'Ana', 'email' => 'ana@example.test', 'phone' => '64999999999',
            'subject' => 'Hospedagem', 'message' => 'Gostaria de consultar uma hospedagem.',
        ])->assertRedirect('/contato')->assertSessionHas('contact_sent', true);
        Mail::assertQueued(ContactMessageReceived::class, fn (ContactMessageReceived $mail): bool => $mail->hasTo('suporte@example.test') && $mail->messageData['email'] === 'ana@example.test'
        );
    }

    public function test_about_page_is_public_and_unknown_legacy_content_is_not_redirected(): void
    {
        $this->get('/sobre')->assertOk()->assertSee('Conheça a Central de Reservas Caldas Novas');
        $this->get('/pt/page/6a19b3f70041957cc73f00ce')->assertNotFound();
        $this->get('/pt/page/6a19b3f70041957cc73f00ce', ['Host' => 'www.centraldereservascaldas.com.br'])
            ->assertNotFound();
    }

    public function test_old_domain_redirects_public_pages_directly_to_their_canonical_urls(): void
    {
        $this->catalog(['LG02J' => $this->listing('LG02J', 'Aquarius Flat')]);
        $catalog = app(StaysDiscoveryCatalog::class);
        Cache::store('array')->put($catalog->key(), [
            'listings' => ['LG02J' => $this->listing('LG02J', 'Aquarius Flat')],
            'properties' => ['property-1' => [
                'id' => 'property-1', 'shortId' => 'LG01J', 'slug' => 'aquarius-flat',
                'indexable' => true, 'listingIds' => ['LG02J'],
            ]],
        ], 3600);
        $host = ['Host' => 'www.centraldereservascaldas.com.br'];

        $this->get('/pt/apartment/LG02J?utm_source=google', $host)->assertStatus(301)
            ->assertRedirect('https://centraldereservascaldas.com/apartamento/LG02J/lg02j?utm_source=google');
        $this->get('/pt/apartment/LI17J/thermas-place-apto-410', $host)->assertNotFound();
        $this->get('/pt/apartment/LG02J/aquarius-flat', $host)->assertStatus(301)
            ->assertRedirect('https://centraldereservascaldas.com/apartamento/LG02J/lg02j');
        $this->get('/pt/building/LG01J', $host)->assertStatus(301)
            ->assertRedirect('https://centraldereservascaldas.com/pt/building/LG01J/aquarius-flat');
        $this->get('/pt/contact', $host)->assertStatus(301)
            ->assertRedirect('https://centraldereservascaldas.com/contato');
        $this->get('/pt/apartment/UNKNOWN', $host)->assertNotFound();
    }
}
