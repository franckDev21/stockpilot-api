<?php

namespace Tests\Feature;

use App\Models\DatabaseBackup;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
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

    // ── Jeton etroit embarque dans l'app de bureau ───────────────────────────
    // Il voyage dans l'executable distribue : ce qu'il NE peut PAS faire compte
    // autant que ce qu'il peut faire.

    public function test_an_upload_token_can_deposit_a_database(): void
    {
        Storage::fake('local');

        $reponse = $this->postJson('/api/v1/backups', [
            'poste_label' => 'bureau',
            'app_version' => '1.6.0',
            'database'    => UploadedFile::fake()->createWithContent(
                'bureau.db', "SQLite format 3\0" . str_repeat('x', 512),
            ),
        ], $this->auth($this->tokenFor(['backups:upload'])));

        $reponse->assertCreated();
        $this->assertDatabaseHas('database_backups', ['poste_label' => 'bureau']);
    }

    public function test_an_upload_token_cannot_write_anything_else(): void
    {
        $token = $this->tokenFor(['backups:upload']);
        $warehouse = Warehouse::create(['name' => 'Entrepot Intact 2', 'type' => 'warehouse']);

        $this->postJson('/api/v1/warehouses', ['name' => 'Pwned', 'type' => 'boutique'], $this->auth($token))
            ->assertForbidden();
        $this->postJson('/api/v1/products', ['name' => 'Pwned'], $this->auth($token))
            ->assertForbidden();
        $this->deleteJson("/api/v1/warehouses/{$warehouse->id}", [], $this->auth($token))
            ->assertForbidden();

        $this->assertDatabaseMissing('warehouses', ['name' => 'Pwned']);
    }

    public function test_an_upload_token_cannot_read_or_delete_deposited_databases(): void
    {
        // Le point sensible : les bases deposees contiennent les donnees des
        // autres postes. Le jeton d'envoi ne doit pas pouvoir les lister,
        // les telecharger ni les effacer.
        $token = $this->tokenFor(['backups:upload']);

        // Une VRAIE ligne, comme plus haut : le route model binding s'execute
        // avant ce middleware, donc un UUID au hasard donnerait 404 et ne
        // prouverait rien.
        $depot = DatabaseBackup::create([
            'id'          => (string) Str::uuid(),
            'poste_label' => 'poste-voisin',
            'stored_path' => 'backups/poste-voisin.db',
            'size_bytes'  => 1024,
            'sha256'      => str_repeat('a', 64),
        ]);

        $this->getJson('/api/v1/backups', $this->auth($token))->assertForbidden();
        $this->getJson("/api/v1/backups/{$depot->id}/download", $this->auth($token))->assertForbidden();
        $this->deleteJson("/api/v1/backups/{$depot->id}", [], $this->auth($token))->assertForbidden();

        $this->assertDatabaseHas('database_backups', ['id' => $depot->id]);
    }

    public function test_an_unauthenticated_request_is_still_rejected(): void
    {
        $this->getJson('/api/v1/warehouses')->assertUnauthorized();
    }
}
