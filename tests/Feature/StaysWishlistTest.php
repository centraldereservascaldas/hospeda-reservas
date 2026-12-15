<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class StaysWishlistTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_short_link_is_read_from_the_crcn_stays_host_and_property_ids_are_returned(): void
    {
        Http::fake([
            'https://crcn.stays.net/pt/wishlist*' => Http::response(
                '<div class="resultcard" data-aptid="APT123"></div><div class="resultcard" data-aptid="APT456"></div>',
                200,
                ['Content-Type' => 'text/html; charset=UTF-8'],
            ),
        ]);

        $this->getJson('/api/public/stays-wishlists/6b1984caa5a1b03b4114fbbb')
            ->assertOk()
            ->assertJsonPath('data.property_ids', ['APT123', 'APT456']);

        Http::assertSent(fn ($request): bool => $request->url() === 'https://crcn.stays.net/pt/wishlist?short=6b1984caa5a1b03b4114fbbb');
    }

    public function test_unknown_or_invalid_stays_wishlist_is_not_exposed(): void
    {
        Http::fake([
            'https://crcn.stays.net/pt/wishlist*' => Http::response(
                '<html><body>Minha Lista</body></html>',
                200,
                ['Content-Type' => 'text/html'],
            ),
        ]);

        $this->getJson('/api/public/stays-wishlists/6b1984caa5a1b03b4114fbbb')->assertNotFound();
        $this->getJson('/api/public/stays-wishlists/not-a-short')->assertNotFound();
    }
}
