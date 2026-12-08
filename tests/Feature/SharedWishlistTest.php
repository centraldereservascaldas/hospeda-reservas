<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SharedWishlistTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_can_create_and_read_an_immutable_snapshot(): void
    {
        $response = $this->postJson('/api/shared-wishlists', ['property_ids' => ['JQ08G', 'imobsys-crcn-1-123']]);
        $response->assertCreated();
        $token = $response->json('data.token');
        $this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $token);
        $this->getJson('/api/shared-wishlists/'.$token)->assertOk()->assertJsonPath('data.property_ids', ['JQ08G', 'imobsys-crcn-1-123']);
        $this->putJson('/api/shared-wishlists/'.$token, ['property_ids' => ['other']])->assertStatus(405);
        $this->getJson('/api/shared-wishlists/'.$token)->assertJsonPath('data.property_ids.0', 'JQ08G');
    }

    public function test_invalid_lists_are_rejected_and_unknown_links_are_not_found(): void
    {
        foreach ([[], ['bad/id'], ['repeat', 'repeat'], array_fill(0, 51, 'a')] as $ids) {
            $this->postJson('/api/shared-wishlists', ['property_ids' => $ids])->assertUnprocessable();
        }
        $this->getJson('/api/shared-wishlists/'.str_repeat('a', 64))->assertNotFound();
        $this->assertDatabaseCount('shared_wishlists', 0);
    }
}
