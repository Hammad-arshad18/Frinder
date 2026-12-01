<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LegalAndSeedTest extends TestCase
{
    use RefreshDatabase;

    public function test_legal_documents_are_public(): void
    {
        foreach (['terms', 'privacy', 'guidelines', 'safety'] as $doc) {
            $this->getJson("/api/legal/{$doc}")->assertOk()->assertJsonStructure(['title', 'version', 'body']);
        }

        $this->getJson('/api/legal/nope')->assertNotFound();
    }

    public function test_demo_seed_produces_a_usable_deck(): void
    {
        $this->seed(DemoSeeder::class);

        $demo = User::firstWhere('email', 'demo@frinder.test');
        Sanctum::actingAs($demo);

        $deck = $this->getJson('/api/discover?limit=50')->assertOk()->json('data');
        $this->assertNotEmpty($deck);
        $this->assertTrue($deck[0]['super_liked_you']);
        foreach ($deck as $card) {
            $this->assertLessThanOrEqual(80, $card['distance_km']);
        }

        $this->getJson('/api/conversations')->assertOk()->assertJsonCount(2, 'data');
    }
}
