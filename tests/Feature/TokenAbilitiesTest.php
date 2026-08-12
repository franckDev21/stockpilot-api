<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TokenAbilitiesTest extends TestCase
{
    use RefreshDatabase;

    private function tokenFor(array $abilities): string
    {
        $user = User::factory()->create();

        return $user->createToken('test', $abilities)->plainTextToken;
    }

    private function auth(string $token): array
    {
        return ['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'];
    }

    public function test_a_read_only_token_can_read(): void
    {
        $this->getJson('/api/v1/warehouses', $this->auth($this->tokenFor(['read'])))
            ->assertOk();
    }

    public function test_a_read_only_token_cannot_write(): void
    {
        $token = $this->tokenFor(['read']);

        // Targets an existing row on purpose: route model binding resolves before
        // this middleware, so a random UUID would 404 and prove nothing.
        $warehouse = Warehouse::create(['name' => 'Entrepot Intact', 'type' => 'warehouse']);

        // A 403 rather than a 422 also proves the request died before validation
        // and never reached the controller.
        $this->postJson('/api/v1/warehouses', ['name' => 'Pwned', 'type' => 'boutique'], $this->auth($token))
            ->assertForbidden();

        $this->putJson("/api/v1/warehouses/{$warehouse->id}", ['name' => 'Pwned'], $this->auth($token))
            ->assertForbidden();

        $this->deleteJson("/api/v1/warehouses/{$warehouse->id}", [], $this->auth($token))
            ->assertForbidden();

        $this->assertDatabaseMissing('warehouses', ['name' => 'Pwned']);
        $this->assertDatabaseHas('warehouses', ['id' => $warehouse->id, 'name' => 'Entrepot Intact']);
    }

    public function test_a_full_access_token_is_unaffected(): void
    {
        // ['*'] is what AuthController::login mints, so the app's own front-end
        // must keep writing exactly as before — 422 means it reached validation.
        $this->postJson('/api/v1/warehouses', [], $this->auth($this->tokenFor(['*'])))
            ->assertStatus(422);

        $this->postJson('/api/v1/warehouses', ['name' => 'Boutique Test', 'type' => 'boutique'], $this->auth($this->tokenFor(['*'])))
            ->assertSuccessful();

        $this->assertDatabaseHas('warehouses', ['name' => 'Boutique Test']);
    }

    public function test_an_unauthenticated_request_is_still_rejected(): void
    {
        $this->getJson('/api/v1/warehouses')->assertUnauthorized();
    }
}
