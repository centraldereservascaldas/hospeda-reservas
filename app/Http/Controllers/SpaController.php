<?php

namespace App\Http\Controllers;

use App\Services\LegalPageRegistry;
use App\Services\PropertyMetadataResolver;
use App\Services\PublicPageRegistry;
use App\Services\StaysAccommodationCatalog;
use App\Services\StaysDiscoveryCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class SpaController extends Controller
{
    private const PROPERTY_PATH_PATTERN = '~^(?:(?:[a-z]{2}/)?(?:apartamento|apartment))/[a-zA-Z0-9_-]+(?:/.*)?$~i';

    private const NON_INDEXABLE_PATH_PATTERN = '~^(?:(?:checkout|reservar)/[a-zA-Z0-9_-]+(?:/.*)?|(?:[a-z]{2}/)?(?:apartamento|apartment)/[a-zA-Z0-9_-]+(?:/.*)?)$~i';

    public function __construct(
        private PropertyMetadataResolver $metadataResolver,
        private LegalPageRegistry $legalPages,
        private PublicPageRegistry $publicPages,
        private StaysAccommodationCatalog $accommodationCatalog,
        private StaysDiscoveryCatalog $discoveryCatalog,
    ) {}

    public function condominiums(): Response
    {
        $snapshot = $this->discoveryCatalog->snapshot();
        $properties = array_values(array_filter(
            $snapshot['properties'] ?? [],
            fn (array $property): bool => ($property['listingIds'] ?? []) !== [],
        ));
        usort($properties, fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

        $indexPath = public_path('index.html');
        if (! is_file($indexPath)) {
            abort_if($snapshot === null, 503, 'Estamos atualizando os empreendimentos. Tente novamente em instantes.');

            return $this->condominiumsFallbackResponse($properties);
        }

        $html = file_get_contents($indexPath);
        if ($html === false) {
            return response('Aplicação indisponível.', 503)->header('X-Robots-Tag', 'noindex, nofollow');
        }

        $title = 'Condomínios em Caldas Novas e região | CRCN';
        $description = 'Conheça os condomínios de Caldas Novas, compare localização e estrutura e encontre acomodações para a sua viagem.';
        $canonical = e($this->publicPages->origin().'/condominios');
        $indexable = $properties !== [];
        $itemList = array_map(
            fn (array $property, int $index): array => [
                '@type' => 'ListItem',
                'position' => $index + 1,
                'name' => $property['name'],
                'url' => $this->publicPages->origin().$this->discoveryCatalog->propertyPath($property),
            ],
            $properties,
            array_keys($properties),
        );
        $entities = $itemList === [] ? [] : [[
            '@type' => 'ItemList',
            'name' => $title,
            'itemListElement' => $itemList,
        ]];
        $schema = $this->publicPages->schemaJson('/condominios', $title, $entities);
        $metadata = '<title>'.e($title).'</title>'."\n".
            '<meta name="description" content="'.e($description).'" />'."\n".
            '<meta name="robots" content="'.($indexable ? 'index, follow' : 'noindex, follow').'" />'."\n".
            '<link rel="canonical" href="'.$canonical.'" />'."\n".
            '<meta property="og:title" content="'.e($title).'" />'."\n".
            '<meta property="og:description" content="'.e($description).'" />'."\n".
            '<meta property="og:url" content="'.$canonical.'" />'."\n".
            '<meta property="og:type" content="website" />'."\n".
            '<meta property="og:locale" content="pt_BR" />'."\n".
            '<link rel="stylesheet" href="/seo.css" />'."\n".
            '<link rel="stylesheet" href="/discovery.css" />'."\n".
            '<script id="public-condominiums-schema" type="application/ld+json">'.$schema.'</script>';
        $html = $this->removeGenericMetadata($html);
        $html = Str::replaceFirst('</head>', $metadata."\n</head>", $html);
        $html = Str::replaceFirst('</head>', '<meta name="public-site-origin" content="'.e($this->publicPages->origin()).'" />'."\n</head>", $html);
        $loadingShell = view('seo.home-loading-shell')->render();
        $directory = view('seo.condominiums-noscript', [
            'properties' => $properties,
            'catalog' => $this->discoveryCatalog,
        ])->render();
        $html = Str::replaceFirst(
            '<div id="root"></div>',
            '<div id="root">'.$loadingShell.'</div><noscript>'.$directory.'</noscript>',
            $html,
        );
        $response = response($html)->header('Content-Type', 'text/html; charset=utf-8');
        if (! $indexable) {
            $response->header('X-Robots-Tag', 'noindex, follow');
        }

        return $response;
    }

    /** @param list<array<string, mixed>> $properties */
    private function condominiumsFallbackResponse(array $properties): Response
    {
        $title = 'Condomínios em Caldas Novas e região | CRCN';
        $description = 'Conheça os condomínios de Caldas Novas, compare localização e estrutura e encontre acomodações para a sua viagem.';
        $path = '/condominios';
        $indexable = $properties !== [];
        $response = response()->view('seo.condominiums', [
            'properties' => $properties,
            'catalog' => $this->discoveryCatalog,
            'title' => $title,
            'description' => $description,
            'canonical' => $this->publicPages->origin().$path,
            'indexable' => $indexable,
            'schema' => $this->publicPages->schemaJson($path, $title),
        ])->header('Content-Type', 'text/html; charset=utf-8');
        if (! $indexable) {
            $response->header('X-Robots-Tag', 'noindex, follow');
        }

        return $response;
    }

    public function __invoke(Request $request, ?string $path = null): Response
    {
        $legacyDestination = $this->legacyDestination($request, $path);
        if ($legacyDestination !== null) {
            return redirect()->to($legacyDestination, Response::HTTP_MOVED_PERMANENTLY);
        }

        $legalSlug = $this->legalSlugFromPath($path);
        $legalPage = $legalSlug === null ? null : $this->legalPages->find($legalSlug);
        if ($legalSlug !== null && $legalPage === null) {
            return response('Página indisponível.', 404)
                ->header('X-Robots-Tag', 'noindex, nofollow');
        }

        $indexPath = public_path('index.html');
        if (! is_file($indexPath) && trim((string) $path, '/') === '' && app()->environment('local')) {
            $frontendUrl = rtrim((string) config('services.frontend_dev_url', 'http://localhost:3000'), '/');
            $queryString = $request->getQueryString();

            return redirect()->to($frontendUrl.'/'.($queryString !== null && $queryString !== '' ? '?'.$queryString : ''));
        }

        if (! is_file($indexPath)) {
            return response('Aplicação indisponível.', 503)->header('X-Robots-Tag', 'noindex, nofollow');
        }

        $html = file_get_contents($indexPath);
        if ($html === false) {
            return response('Aplicação indisponível.', 503)->header('X-Robots-Tag', 'noindex, nofollow');
        }

        $html = Str::replaceFirst('</head>', '<meta name="public-site-origin" content="'.e($this->publicPages->origin()).'" />'."\n</head>", $html);

        if ($legalPage !== null) {
            return $this->legalPageResponse($legalPage, $html);
        }

        if (preg_match('~^admin(?:/(?:reservas|financeiro|propriedades|proprietarios|afiliados|avaliacoes|equipe|auditoria))?$~D', trim((string) $path, '/')) === 1) {
            return $this->noindexResponse($html)->header('Cache-Control', 'private, no-store');
        }

        $propertyId = $this->propertyIdFromPath($path);
        if ($propertyId !== null) {
            $metadata = $this->metadataResolver->resolve($propertyId);
            $listing = $this->discoveryCatalog->listing($propertyId);
            if ($metadata !== null && $listing !== null && $listing['id'] === $propertyId && str_starts_with((string) $path, 'apartamento/')) {
                $canonicalPath = $this->discoveryCatalog->listingPath($listing);
                if ('/'.trim((string) $path, '/') !== $canonicalPath) {
                    $query = request()->server('QUERY_STRING', '');
                    abort_if(! is_string($query) || preg_match('/[\r\n]/', $query) === 1, 400);

                    return redirect($metadata['canonicalUrl'].($query !== '' ? '?'.$query : ''), 301);
                }
            }

            return $this->propertyResponse($propertyId, $html);
        }

        if ($this->isNonIndexablePath($path)) {
            return $this->noindexResponse($html);
        }

        if (trim((string) $path, '/') === '') {
            return $this->homeResponse($html, $request);
        }

        if (trim((string) $path, '/') === 'programa-de-afiliados') {
            $title = 'Programa de Afiliados | Central de Reservas Caldas Novas';
            $description = 'Indique hospedagens em Caldas Novas e região. Crie links de afiliado e acompanhe suas indicações e comissões no portal da Central de Reservas.';
            $origin = $this->publicPages->origin();
            $canonical = e($origin.'/programa-de-afiliados');
            $metadata = '<title>'.e($title).'</title>'."\n".
                '<meta name="description" content="'.e($description).'" />'."\n".
                '<link rel="canonical" href="'.$canonical.'" />'."\n".
                '<meta property="og:title" content="'.e($title).'" />'."\n".
                '<meta property="og:description" content="'.e($description).'" />'."\n".
                '<meta property="og:url" content="'.$canonical.'" />';

            return response(Str::replaceFirst('</head>', $metadata.'</head>', $this->removeGenericMetadata($html)))
                ->header('Content-Type', 'text/html; charset=utf-8');
        }

        if (preg_match('~^(?:[a-z]{2}(?:/search)?|search|(?:pt/)?wishlist|s/homes|auth/confirm|auth/email-confirmacao|afiliados(?:/(?:entrar|cadastro|recuperar-senha|links|reservas|comissoes|escola|perfil|administracao))?|checkout-preview/cielo|favoritos/[a-f0-9]{64})$~D', trim((string) $path, '/')) === 1) {
            return $this->noindexResponse($html);
        }

        $html = preg_replace('~<meta\b(?=[^>]*\bname\s*=\s*(["\'])robots\1)[^>]*>\s*~i', '', $html) ?? $html;
        $html = Str::replaceFirst('</head>', '<meta name="robots" content="noindex, nofollow" /></head>', $html);

        return response($html, Response::HTTP_NOT_FOUND)
            ->header('Content-Type', 'text/html; charset=utf-8')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    private function legacyDestination(Request $request, ?string $path): ?string
    {
        $normalizedPath = trim((string) $path, '/');
        $legacyPaths = config('legacy_redirects.paths', []);
        $destinationPath = is_array($legacyPaths) ? ($legacyPaths[$normalizedPath] ?? null) : null;
        if (! is_string($destinationPath)) {
            return null;
        }

        return $this->appendQueryString($destinationPath, $request->getQueryString());
    }

    private function appendQueryString(string $destination, ?string $queryString): string
    {
        if (! is_string($queryString) || $queryString === '') {
            return $destination;
        }

        $destination .= str_contains($destination, '?') ? '&' : '?';

        return $destination.$queryString;
    }

    private function homeResponse(string $html, Request $request): Response
    {
        $origin = $this->publicPages->origin();
        $canonical = e($origin.'/');
        $graph = $this->publicPages->schemaJson('/', 'Hospedagens em Caldas Novas e região');
        $imagePreload = $request->query() === [] ? $this->initialImagePreload() : '';
        $head = '<link rel="canonical" href="'.$canonical.'" />'."\n".
            '<meta property="og:url" content="'.$canonical.'" />'."\n".
            '<meta property="og:locale" content="pt_BR" />'."\n".
            '<style id="home-loading-critical">'.view('seo.home-loading-critical-style')->render().'</style>'."\n".
            $imagePreload.'<script id="public-page-schema" type="application/ld+json">'.$graph.'</script>';
        $html = Str::replaceFirst('</head>', $head."\n</head>", $html);
        $content = view('seo.introduction', ['pages' => $this->publicPages->all()])->render();
        $loadingShell = view('seo.home-loading-shell')->render();
        $noscriptStyle = '<style>#root > .home-loading { display: none; }</style>';
        $rootContent = '<div id="root">'.$loadingShell.'</div><noscript>'.$noscriptStyle.'<link rel="stylesheet" href="/seo.css" />'.$content.'</noscript>';
        $html = Str::replaceFirst('<div id="root"></div>', $rootContent, $html);

        return response($html)->header('Content-Type', 'text/html; charset=utf-8');
    }

    private function initialImagePreload(): string
    {
        $catalog = $this->accommodationCatalog->cached();
        $listing = collect($catalog['data'] ?? [])->first(function (mixed $item): bool {
            if (! is_array($item)) {
                return false;
            }

            $image = $item['images'][0] ?? null;

            return is_string($item['id'] ?? null)
                && trim($item['id']) !== ''
                && is_string($item['title'] ?? null)
                && trim($item['title']) !== ''
                && is_string($item['publicPagePath'] ?? null)
                && str_starts_with($item['publicPagePath'], '/apartamento/')
                && is_string($image)
                && filter_var($image, FILTER_VALIDATE_URL) !== false
                && str_starts_with(mb_strtolower($image), 'https://');
        });
        if (! is_array($listing)) {
            return '';
        }

        $sources = $this->initialHighlightImageSources((string) $listing['images'][0]);
        $attributes = ' href="'.e($sources['src']).'"';
        if (isset($sources['srcSet'], $sources['sizes'])) {
            $attributes .= ' imagesrcset="'.e($sources['srcSet']).'" imagesizes="'.e($sources['sizes']).'"';
        }

        return '<link rel="preload" as="image"'.$attributes.' fetchpriority="high" />'."\n";
    }

    /**
     * @return array{src: string, srcSet?: string, sizes?: string, width?: int, height?: int}
     */
    private function initialHighlightImageSources(string $image): array
    {
        $parts = parse_url($image);
        if (! is_array($parts)
            || ($parts['scheme'] ?? '') !== 'https'
            || ($parts['host'] ?? '') !== 'crcn.stays.net'
            || array_intersect(['port', 'user', 'pass', 'query', 'fragment'], array_keys($parts)) !== []
            || preg_match('~^/image/[a-f0-9]{24}$~', (string) ($parts['path'] ?? '')) !== 1
        ) {
            return ['src' => $image];
        }

        $variant = static function (int $width) use ($image): string {
            return $image.'?width='.$width.'&height='.(int) ($width * 3 / 4);
        };
        $widths = [320, 480, 640, 960, 1280];

        return [
            'src' => $variant(640),
            'srcSet' => implode(', ', array_map(fn (int $width): string => $variant($width).' '.$width.'w', $widths)),
            'sizes' => '(min-width: 1280px) 266px, (min-width: 1024px) calc((100vw - 216px) / 4), (min-width: 768px) calc((100vw - 156px) / 3), (min-width: 640px) calc((100vw - 112px) / 2), calc(100vw - 48px)',
            'width' => 640,
            'height' => 480,
        ];
    }

    /**
     * @param  array{slug: string, path: string, title: string, version: string, publishedAt: string, sections: list<array{title: string, content: string}>}  $page
     */
    private function legalPageResponse(array $page, string $html): Response
    {
        $title = e($page['title']);
        $canonicalUrl = e(rtrim((string) config('app.url'), '/').$page['path']);
        $metadata = <<<HTML
<title>{$title} | CRCN</title>
<meta name="description" content="{$title}" />
<link rel="canonical" href="{$canonicalUrl}" />
HTML;
        $html = $this->removeGenericMetadata($html);
        $html = Str::replaceFirst('</head>', $metadata."\n</head>", $html);

        return response($html)->header('Content-Type', 'text/html; charset=utf-8');
    }

    private function legalSlugFromPath(?string $path): ?string
    {
        return match (rtrim((string) $path, '/')) {
            'privacidade' => 'privacidade',
            'termos' => 'termos',
            'cancelamento' => 'cancelamento',
            'contrato' => 'contrato',
            default => null,
        };
    }

    private function propertyResponse(string $propertyId, string $html): Response
    {
        $metadata = $this->metadataResolver->resolve($propertyId);
        if ($metadata === null) {
            return $this->noindexResponse($html);
        }

        $content = $this->discoveryCatalog->listing($propertyId);
        $snapshot = $this->discoveryCatalog->snapshot();
        $condominium = $snapshot['properties'][$content['propertyId'] ?? ''] ?? null;
        $condominiumPath = $condominium && $condominium['listingIds'] !== [] ? $this->discoveryCatalog->propertyPath($condominium) : null;
        $summary = view('seo.property-summary', [
            'metadata' => $metadata, 'content' => $content, 'condominium' => $condominium,
            'condominiumPath' => $condominiumPath,
        ])->render();
        $html = Str::replaceFirst('<div id="root"></div>', '<div id="root">'.$summary.'</div>', $html);
        $entities = [];
        if ($content !== null) {
            $entity = [
                '@type' => 'Accommodation', '@id' => $metadata['canonicalUrl'].'#accommodation',
                'name' => $content['name'], 'description' => $content['description'],
                'url' => $metadata['canonicalUrl'], 'image' => $content['images'],
                'address' => ['@type' => 'PostalAddress', 'addressLocality' => $content['city'], 'addressRegion' => $content['state']],
                'amenityFeature' => array_map(fn (string $name): array => ['@type' => 'LocationFeatureSpecification', 'name' => $name, 'value' => true], $content['amenities']),
            ];
            if ($content['maxGuests'] !== null) {
                $entity['occupancy'] = ['@type' => 'QuantitativeValue', 'maxValue' => $content['maxGuests']];
            }
            if ($condominiumPath !== null) {
                $entity['containedInPlace'] = ['@type' => 'Place', 'name' => $condominium['name'], 'url' => $this->publicPages->origin().$condominiumPath];
            }
            $entities[] = $entity;
        }
        $schema = $this->publicPages->schemaJson(parse_url($metadata['canonicalUrl'], PHP_URL_PATH) ?: '/apartamento/'.$propertyId, $metadata['title'], $entities);
        $html = Str::replaceFirst('</head>', '<link rel="stylesheet" href="/seo.css" />'."\n".'<script id="public-property-schema" data-property-id="'.e($propertyId).'" type="application/ld+json">'.$schema.'</script>'."\n</head>", $html);

        $title = e($metadata['title']);
        $description = e($metadata['description']);
        $canonical = e($metadata['canonicalUrl']);
        $imageUrl = $metadata['imageUrl'];
        $twitterCard = $imageUrl === null ? 'summary' : 'summary_large_image';
        $imageMetadata = $imageUrl === null
            ? ''
            : '<meta property="og:image" content="'.e($imageUrl).'" />'."\n".'<meta name="twitter:image" content="'.e($imageUrl).'" />'."\n";
        $metadata = <<<HTML
<title>{$title}</title>
<meta name="description" content="{$description}" />
<link rel="canonical" href="{$canonical}" />
<meta property="og:title" content="{$title}" />
<meta property="og:description" content="{$description}" />
<meta property="og:url" content="{$canonical}" />
<meta property="og:type" content="website" />
{$imageMetadata}<meta name="twitter:card" content="{$twitterCard}" />
<meta name="twitter:title" content="{$title}" />
<meta name="twitter:description" content="{$description}" />
HTML;

        $html = $this->removeGenericMetadata($html);
        $html = Str::replaceFirst('</head>', $metadata."\n</head>", $html);

        return response($html)->header('Content-Type', 'text/html; charset=utf-8');
    }

    private function noindexResponse(string $html): Response
    {
        $html = preg_replace('~<meta\b(?=[^>]*\bname\s*=\s*(["\'])robots\1)[^>]*>\s*~i', '', $html) ?? $html;
        $html = Str::replaceFirst('</head>', '<meta name="robots" content="noindex, nofollow" /></head>', $html);

        return response($html)
            ->header('Content-Type', 'text/html; charset=utf-8')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    private function removeGenericMetadata(string $html): string
    {
        $html = preg_replace('~<title\b[^>]*>.*?</title\s*>\s*~is', '', $html) ?? $html;
        $html = preg_replace_callback('~<meta\b[^>]*>\s*~i', function (array $matches): string {
            $tag = $matches[0];
            if (preg_match('~\b(?:name|property)\s*=\s*(["\'])([^"\']+)\1~i', $tag, $attribute) !== 1) {
                return $tag;
            }

            return in_array(mb_strtolower($attribute[2]), [
                'description',
                'og:title',
                'og:description',
                'og:url',
                'og:type',
                'og:image',
                'twitter:image',
                'twitter:card',
                'twitter:title',
                'twitter:description',
            ], true) ? '' : $tag;
        }, $html) ?? $html;
        $html = preg_replace_callback('~<link\b[^>]*>\s*~i', function (array $matches): string {
            return preg_match('~\brel\s*=\s*(["\'])canonical\1~i', $matches[0]) === 1 ? '' : $matches[0];
        }, $html) ?? $html;

        return $html;
    }

    private function propertyIdFromPath(?string $path): ?string
    {
        if (! is_string($path) || preg_match(self::PROPERTY_PATH_PATTERN, $path) !== 1) {
            return null;
        }

        return preg_match('~^(?:[a-z]{2}/)?(?:apartamento|apartment)/([a-zA-Z0-9_-]+)(?:/.*)?$~i', $path, $matches) === 1
            ? $matches[1]
            : null;
    }

    private function isNonIndexablePath(?string $path): bool
    {
        return is_string($path) && preg_match(self::NON_INDEXABLE_PATH_PATTERN, $path) === 1;
    }
}
