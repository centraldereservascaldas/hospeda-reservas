<?php

namespace App\Services;

use App\Http\Controllers\PublicCatalogController;

class LegacyPublicUrlResolver
{
    public function __construct(
        private StaysDiscoveryCatalog $catalog,
        private LegalPageRegistry $legal,
        private PublicPageRegistry $pages,
        private PropertyMetadataResolver $metadata,
    ) {}

    public function destination(string $path): string
    {
        $normalized = rtrim($path, '/') ?: '/';
        if (in_array($normalized, ['/', '/pt'], true)) {
            return '/';
        }

        $partnerPath = $this->partnerPath($path);
        if ($partnerPath !== null) {
            return $partnerPath;
        }

        if (in_array($normalized, ['/pt/search', '/s/homes'], true)) {
            return '/s/homes';
        }

        $aliases = [
            '/pt/contact' => '/contato',
            '/pt/terms-and-conditions' => 'termos',
            '/pt/politica-de-privacidade' => 'privacidade',
        ];
        if (isset($aliases[$normalized])) {
            $target = $aliases[$normalized];
            if ($target === '/contato') {
                return $target;
            }

            $page = $this->legal->find($target);
            abort_if($page === null, 503);

            return $page['path'];
        }

        if (preg_match('~^/pt/apartment/([a-zA-Z0-9_-]{1,80})(?:/[a-zA-Z0-9_-]{1,200})?$~D', $normalized, $matches) === 1
            || preg_match('~^/apartamento/([a-zA-Z0-9_-]{1,80})(?:/[a-zA-Z0-9_-]{1,200})?$~D', $normalized, $matches) === 1) {
            $this->requireCatalog();
            $listing = $this->catalog->listing($matches[1]);
            abort_if($listing === null || ! $listing['indexable'] || $this->metadata->resolve($listing['id']) === null, 404);

            return $this->catalog->listingPath($listing);
        }

        if (preg_match('~^/(?:pt/building|condominios)/([a-zA-Z0-9_-]{1,80})(?:/[a-zA-Z0-9_-]{1,200})?$~D', $normalized, $matches) === 1) {
            $property = $this->property($matches[1]);
            abort_if($property === null || ! $property['indexable'] || $property['listingIds'] === [], 404);

            return $this->catalog->propertyPath($property);
        }

        if (preg_match('~^/pt/apartments/(\d{1,8})$~D', $normalized, $matches) === 1) {
            $snapshot = $this->requireCatalog();
            $count = count(array_filter($snapshot['listings'], fn (array $listing): bool => $listing['indexable']));
            abort_if((int) $matches[1] >= (int) ceil($count / PublicCatalogController::PAGE_SIZE), 404);

            return '/pt/apartments/'.(int) $matches[1];
        }

        if (preg_match('~^/([a-z0-9-]+)$~D', $normalized, $matches) === 1) {
            $mapped = config('legacy_redirects.paths.'.$matches[1]);
            if (is_string($mapped) && str_starts_with($mapped, '/') && ! str_starts_with($mapped, '//')) {
                return $mapped;
            }
            $id = config('legacy_redirects.condominiums.'.$matches[1]);
            if (is_string($id)) {
                $property = $this->property($id);
                abort_if($property === null || ! $property['indexable'] || $property['listingIds'] === [], 404);

                return $this->catalog->propertyPath($property);
            }
            $legal = $this->legal->find($matches[1]);
            if ($legal !== null) {
                return $legal['path'];
            }
        }

        if (in_array($normalized, ['/contato', '/sobre', '/programa-de-afiliados', '/robots.txt', '/sitemap.xml'], true)
            || $this->pages->find($normalized) !== null) {
            return $normalized;
        }

        if ($normalized === '/condominios') {
            $snapshot = $this->requireCatalog();
            abort_if(! array_filter($snapshot['properties'], fn (array $property): bool => $property['listingIds'] !== []), 404);

            return $normalized;
        }

        if (preg_match('~^/blog/(?:[a-z0-9-]+/)*$~D', $path) === 1) {
            $manifest = public_path('blog/routes.json');
            $routes = is_file($manifest) ? json_decode(file_get_contents($manifest) ?: '', true) : [];
            abort_if(! is_array($routes) || ! in_array($path, $routes, true), 404);

            return $path;
        }

        abort(404);
    }

    public function partnerPath(string $path): ?string
    {
        if (preg_match('~^/apartamento/parceiro-crcn-([1-9][0-9]*)-([1-9][0-9]*)(/[a-z0-9-]+)?/?$~D', $path, $matches) !== 1) {
            return null;
        }

        return '/apartamento/imobsys-crcn-'.$matches[1].'-'.$matches[2].($matches[3] ?? '');
    }

    /** @return array<string, mixed>|null */
    public function property(string $id): ?array
    {
        $snapshot = $this->requireCatalog();
        if (isset($snapshot['properties'][$id])) {
            return $snapshot['properties'][$id];
        }

        $matches = array_values(array_filter($snapshot['properties'], function (array $property) use ($id): bool {
            $names = [$property['canonicalSlug'] ?? '', $property['slug'] ?? '', ...($property['aliases'] ?? []), $property['shortId'] ?? ''];

            return in_array(mb_strtolower($id), array_map('mb_strtolower', $names), true);
        }));

        return count($matches) === 1 ? $matches[0] : null;
    }

    /** @return array<string, mixed> */
    private function requireCatalog(): array
    {
        $snapshot = $this->catalog->snapshot();
        abort_if($snapshot === null, 503);

        return $snapshot;
    }
}
