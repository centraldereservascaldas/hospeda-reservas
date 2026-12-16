<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class StaysWishlistReader
{
    private const string SOURCE_URL = 'https://crcn.stays.net/pt/wishlist';

    /** @return list<string> */
    public function getApartmentIds(string $short): array
    {
        return Cache::remember('stays-public-wishlist:'.$short, now()->addMinutes(5), function () use ($short): array {
            try {
                $response = Http::accept('text/html')
                    ->withUserAgent('HospedaReservas/1.0')
                    ->withoutRedirecting()
                    ->connectTimeout(3)
                    ->timeout(10)
                    ->get(self::SOURCE_URL, ['short' => $short]);
            } catch (ConnectionException $exception) {
                throw new RuntimeException('Wishlist Stays indisponível.', previous: $exception);
            }

            if ($response->notFound()) {
                return [];
            }

            if (! $response->successful() || ! str_contains((string) $response->header('Content-Type'), 'text/html')) {
                throw new RuntimeException('Wishlist Stays indisponível.');
            }

            $html = $response->body();
            if (strlen($html) > 3_000_000) {
                throw new RuntimeException('Resposta da wishlist Stays excedeu o limite esperado.');
            }

            $document = new \DOMDocument;
            $previousErrorMode = libxml_use_internal_errors(true);
            $loaded = $document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrorMode);
            if (! $loaded) {
                throw new RuntimeException('Resposta inválida da wishlist Stays.');
            }

            $xpath = new \DOMXPath($document);
            $cards = $xpath->query("//*[contains(concat(' ', normalize-space(@class), ' '), ' resultcard ') and @data-aptid]");
            if ($cards === false) {
                throw new RuntimeException('Não foi possível ler os imóveis da wishlist Stays.');
            }

            $apartmentIds = [];
            foreach ($cards as $card) {
                $apartmentIds[] = trim($card->getAttribute('data-aptid'));
            }
            $apartmentIds = array_values(array_unique(array_filter(
                $apartmentIds,
                static fn (string $id): bool => preg_match('/\A[A-Za-z0-9_-]{1,80}\z/', $id) === 1,
            )));

            if (count($apartmentIds) > 100) {
                throw new RuntimeException('Wishlist Stays excedeu o limite de imóveis esperado.');
            }

            return $apartmentIds;
        });
    }
}
