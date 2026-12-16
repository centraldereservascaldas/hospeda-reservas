<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreContactMessageRequest;
use App\Mail\ContactMessageReceived;
use App\Services\LegalPageRegistry;
use App\Services\PropertyMetadataResolver;
use App\Services\PublicPageRegistry;
use App\Services\StaysDiscoveryCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Mail;

class PublicCatalogController extends Controller
{
    public const PAGE_SIZE = 5;

    public function __construct(private StaysDiscoveryCatalog $catalog, private PublicPageRegistry $pages) {}

    public function index(int $page): Response
    {
        $listings = $this->indexableListings();
        $pageCount = (int) ceil(count($listings) / self::PAGE_SIZE);
        abort_if($page < 0 || $page >= $pageCount, 404);

        $path = '/pt/apartments/'.$page;
        $title = 'Aluguel de temporada em Caldas Novas, página '.($page + 1).' | CRCN';
        $description = 'Compare apartamentos para aluguel de temporada em Caldas Novas e região. Consulte fotos, capacidade e disponibilidade para suas datas.';

        return response()->view('seo.catalog', [
            'title' => $title, 'description' => $description, 'canonical' => $this->pages->origin().$path,
            'indexable' => true, 'schema' => $this->pages->schemaJson($path, $title),
            'listings' => array_slice($listings, $page * self::PAGE_SIZE, self::PAGE_SIZE),
            'page' => $page, 'pageCount' => $pageCount, 'catalog' => $this->catalog,
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function indexableListings(): array
    {
        $snapshot = $this->catalog->snapshot();
        abort_if($snapshot === null, 503, 'O catálogo está temporariamente indisponível.');

        $listings = array_values(array_filter($snapshot['listings'], fn (array $listing): bool => $listing['indexable']));
        usort($listings, fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']) ?: strcmp($a['id'], $b['id']));

        return $listings;
    }

    public function contact(): Response
    {
        $title = 'Contato | Central de Reservas Caldas Novas';
        $email = config('direct-booking.support_email') ?: 'centraldereservascn@gmail.com';
        $whatsapp = preg_replace('/\D/', '', (string) config('direct-booking.support_whatsapp'));

        return response()->view('seo.contact', [
            'title' => $title,
            'description' => 'Entre em contato com a Central de Reservas Caldas Novas para tirar dúvidas sobre hospedagens e reservas.',
            'canonical' => $this->pages->origin().'/contato', 'indexable' => true,
            'schema' => $this->pages->schemaJson('/contato', $title), 'email' => $email,
            'whatsapp' => preg_match('/^55\d{10,11}$/D', $whatsapp) === 1 ? $whatsapp : null,
            'subjects' => StoreContactMessageRequest::SUBJECTS,
        ]);
    }

    public function about(): Response
    {
        $title = 'Sobre a Central de Reservas Caldas Novas';

        return response()->view('seo.about', [
            'title' => $title,
            'description' => 'Conheça a Central de Reservas Caldas Novas e consulte hospedagens e canais de atendimento.',
            'canonical' => $this->pages->origin().'/sobre', 'indexable' => true,
            'schema' => $this->pages->schemaJson('/sobre', $title),
        ]);
    }

    public function storeContact(StoreContactMessageRequest $request): RedirectResponse
    {
        $recipient = config('direct-booking.support_email') ?: 'centraldereservascn@gmail.com';
        Mail::to($recipient)->queue(new ContactMessageReceived($request->validated()));

        return redirect('/contato')->with('contact_sent', true);
    }

    public function legacySearch(Request $request): RedirectResponse
    {
        return $this->redirectTo('/s/homes', $request, 302);
    }

    public function legacyHome(Request $request): RedirectResponse
    {
        return $this->redirectTo('/', $request);
    }

    public function legacyContact(Request $request): RedirectResponse
    {
        return $this->redirectTo('/contato', $request);
    }

    public function legacyApartment(string $code, Request $request, PropertyMetadataResolver $metadata, ?string $slug = null): RedirectResponse
    {
        abort_if($this->catalog->snapshot() === null, 503, 'O catálogo está temporariamente indisponível.');
        $listing = $this->catalog->listing($code);
        abort_if($listing === null || ! $listing['indexable'] || $metadata->resolve($listing['id']) === null, 404);

        return $this->redirectTo($this->catalog->listingPath($listing), $request);
    }

    public function legacyLegal(string $slug, Request $request, LegalPageRegistry $legal): RedirectResponse
    {
        $page = $legal->find($slug);
        abort_if($page === null, 503, 'O documento está em revisão.');

        return $this->redirectTo($page['path'], $request);
    }

    private function redirectTo(string $path, Request $request, int $status = 301): RedirectResponse
    {
        $query = $request->server('QUERY_STRING');
        abort_if($query !== null && (! is_string($query) || preg_match('/[\r\n]/', $query) === 1), 400);

        return redirect($this->pages->origin().$path.($query !== null && $query !== '' ? '?'.$query : ''), $status);
    }
}
