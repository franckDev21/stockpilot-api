<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Le bouton « Envoyer mes donnees » et la synchronisation automatique reposent
 * entierement sur ces deux points d'entree. Ce qui est verifie ici :
 *
 * - un poste depose ses donnees sans jamais se connecter ;
 * - renvoyer deux fois le meme lot ne cree pas de doublon et NE DOUBLE PAS LE
 *   STOCK (le piege le plus couteux : chaque poste genere ses propres lignes de
 *   mouvement pour un meme evenement reel) ;
 * - le serveur ne se laisse ecraser que par plus recent que lui ;
 * - une ligne refusee n'emporte pas le lot ;
 * - le jeton embarque dans l'executable ne peut RIEN faire d'autre.
 */
class SyncPushTest extends TestCase
{
    use RefreshDatabase;

    private function token(array $abilities = ['sync:push', 'sync:pull']): array
    {
        $user = User::factory()->create();
        $plain = $user->createToken('poste', $abilities)->plainTextToken;

        return ['Authorization' => "Bearer {$plain}", 'Accept' => 'application/json'];
    }

    /** Un jeu de donnees minimal mais complet : entrepot -> produit -> vente. */
    private function jeu(array $ids, string $updatedAt = '2026-08-18 10:00:00'): array
    {
        return [
            'warehouses' => [[
                'id' => $ids['warehouse'], 'name' => 'Depot A', 'type' => 'warehouse',
                'address' => null, 'is_default' => true,
                'created_at' => $updatedAt, 'updated_at' => $updatedAt, 'deleted_at' => null,
            ]],
            'products' => [[
                'id' => $ids['product'], 'reference' => 'REF-001', 'name' => 'Gucci 42',
                'brand' => null, 'category' => null, 'description' => null, 'image_data' => null,
                'pairs_per_carton' => 12, 'alert_threshold' => 2, 'selling_price_per_carton' => 120000,
                'created_at' => $updatedAt, 'updated_at' => $updatedAt, 'deleted_at' => null,
            ]],
            'sales' => [[
                'id' => $ids['sale'], 'reference' => 'VTE-001', 'customer_id' => null,
                'warehouse_id' => $ids['warehouse'], 'sale_date' => '2026-08-18',
                'sale_type' => 'retail', 'total_amount_fcfa' => 30000, 'paid_amount_fcfa' => 30000,
                'status' => 'paid', 'notes' => null,
                'created_at' => $updatedAt, 'updated_at' => $updatedAt, 'deleted_at' => null,
                'items' => [[
                    'id' => $ids['saleItem'], 'product_id' => $ids['product'], 'size' => '42',
                    'quantity' => 3, 'unit_price_fcfa' => 10000,
                    'created_at' => $updatedAt, 'updated_at' => $updatedAt,
                ]],
                'payments' => [[
                    'id' => $ids['salePayment'], 'amount_fcfa' => 30000,
                    'payment_date' => '2026-08-18', 'notes' => null,
                    'created_at' => $updatedAt, 'updated_at' => $updatedAt,
                ]],
            ]],
        ];
    }

    private function ids(): array
    {
        return [
            'warehouse' => (string) Str::uuid(),
            'product' => (string) Str::uuid(),
            'sale' => (string) Str::uuid(),
            'saleItem' => (string) Str::uuid(),
            'salePayment' => (string) Str::uuid(),
        ];
    }

    public function test_un_poste_depose_ses_donnees_sans_se_connecter(): void
    {
        $ids = $this->ids();

        $res = $this->postJson('/api/v1/sync/push', $this->jeu($ids), $this->token())
            ->assertOk();

        $this->assertTrue($res->json('success'));
        $this->assertSame(0, $res->json('rejectedCount'));
        $this->assertSame(1, $res->json('counts.warehouses.created'));
        $this->assertSame(1, $res->json('counts.sales.created'));

        $this->assertDatabaseHas('sales', ['id' => $ids['sale'], 'reference' => 'VTE-001']);
        $this->assertDatabaseHas('sale_items', ['id' => $ids['saleItem'], 'quantity' => 3]);
        $this->assertDatabaseHas('sale_payments', ['id' => $ids['salePayment'], 'amount_fcfa' => 30000]);

        // La vente sort le stock, exactement comme le poste l'aurait fait.
        $this->assertDatabaseHas('stock_movements', [
            'reference_id' => $ids['sale'], 'movement_type' => 'sale', 'quantity' => -3,
        ]);
    }

    public function test_les_horodatages_du_poste_sont_conserves(): void
    {
        $ids = $this->ids();
        $this->postJson('/api/v1/sync/push', $this->jeu($ids), $this->token())->assertOk();

        // Remplacer updated_at par now() ferait croire au poste que le serveur est
        // plus recent que lui : il re-tirerait ses propres donnees au pull suivant.
        $this->assertSame(
            '2026-08-18 10:00:00',
            Sale::find($ids['sale'])->updated_at->format('Y-m-d H:i:s')
        );
    }

    public function test_renvoyer_le_meme_lot_ne_double_pas_le_stock(): void
    {
        $ids = $this->ids();
        $jeu = $this->jeu($ids);

        $this->postJson('/api/v1/sync/push', $jeu, $this->token())->assertOk();
        $res = $this->postJson('/api/v1/sync/push', $jeu, $this->token())->assertOk();

        $this->assertSame(1, $res->json('counts.sales.unchanged'));
        $this->assertSame(1, Sale::count());
        $this->assertSame(1, StockMovement::where('reference_id', $ids['sale'])->count());
        $this->assertSame(-3, (int) StockMovement::where('reference_id', $ids['sale'])->sum('quantity'));
    }

    public function test_le_serveur_ne_se_laisse_ecraser_que_par_plus_recent(): void
    {
        $ids = $this->ids();
        $this->postJson('/api/v1/sync/push', $this->jeu($ids, '2026-08-18 12:00:00'), $this->token())->assertOk();

        // Plus ancien : ignore.
        $ancien = $this->jeu($ids, '2026-08-18 09:00:00');
        $ancien['products'][0]['name'] = 'Nom perime';
        $this->postJson('/api/v1/sync/push', $ancien, $this->token())->assertOk();
        $this->assertSame('Gucci 42', Product::find($ids['product'])->name);

        // Plus recent : ecrase.
        $recent = $this->jeu($ids, '2026-08-18 15:00:00');
        $recent['products'][0]['name'] = 'Nom a jour';
        $res = $this->postJson('/api/v1/sync/push', $recent, $this->token())->assertOk();
        $this->assertSame(1, $res->json('counts.products.updated'));
        $this->assertSame('Nom a jour', Product::find($ids['product'])->name);
    }

    public function test_une_suppression_faite_sur_un_poste_remonte(): void
    {
        $ids = $this->ids();
        $this->postJson('/api/v1/sync/push', $this->jeu($ids), $this->token())->assertOk();

        $supprime = $this->jeu($ids, '2026-08-18 16:00:00');
        $supprime['sales'][0]['deleted_at'] = '2026-08-18 16:00:00';
        $this->postJson('/api/v1/sync/push', $supprime, $this->token())->assertOk();

        $this->assertSoftDeleted('sales', ['id' => $ids['sale']]);
    }

    public function test_une_ligne_refusee_n_emporte_pas_le_lot(): void
    {
        $ids = $this->ids();
        $this->postJson('/api/v1/sync/push', $this->jeu($ids), $this->token())->assertOk();

        // L'autre poste a cree SA propre fiche pour la meme reference produit :
        // meme 'REF-001', UUID different. C'est le seul conflit que la machine ne
        // peut pas trancher — il doit etre signale, pas avale.
        $autre = $this->ids();
        $lot = $this->jeu($autre, '2026-08-18 11:00:00');
        $lot['products'][0]['reference'] = 'REF-001';
        $lot['sales'][0]['reference'] = 'VTE-002';
        $lot['sales'][0]['items'][0]['product_id'] = $ids['product'];

        $res = $this->postJson('/api/v1/sync/push', $lot, $this->token())->assertOk();

        $this->assertFalse($res->json('success'));
        $this->assertSame(1, $res->json('rejectedCount'));
        $this->assertSame('products', $res->json('rejected.0.entity'));
        // Le reste du lot est bien passe.
        $this->assertDatabaseHas('sales', ['id' => $autre['sale']]);
        $this->assertSame(1, Product::count());
    }

    public function test_le_poste_recupere_ce_que_le_serveur_a(): void
    {
        $ids = $this->ids();
        $this->postJson('/api/v1/sync/push', $this->jeu($ids), $this->token())->assertOk();

        $res = $this->getJson('/api/v1/sync/pull', $this->token())->assertOk();

        $this->assertSame($ids['warehouse'], $res->json('warehouses.0.id'));
        $this->assertSame('VTE-001', $res->json('sales.0.reference'));
        $this->assertSame(3, $res->json('sales.0.items.0.quantity'));
        $this->assertSame(30000, $res->json('sales.0.payments.0.amountFcfa'));
    }

    public function test_le_pull_porte_les_lignes_supprimees(): void
    {
        $ids = $this->ids();
        $this->postJson('/api/v1/sync/push', $this->jeu($ids), $this->token())->assertOk();
        Sale::find($ids['sale'])->delete();

        // Sans les tombstones, la suppression resterait prisonniere du poste qui
        // l'a faite et la vente « reviendrait » a la synchro suivante.
        $res = $this->getJson('/api/v1/sync/pull?entity=sales', $this->token())->assertOk();
        $this->assertNotNull($res->json('sales.0.deletedAt'));
    }

    public function test_le_pull_peut_ne_demander_qu_une_entite(): void
    {
        $res = $this->getJson('/api/v1/sync/pull?entity=products', $this->token())->assertOk();

        $this->assertSame([], $res->json('products'));
        $this->assertNull($res->json('sales'));
    }

    // ─── Le jeton embarque ne peut rien faire d'autre ────────────────────────

    public function test_le_jeton_de_poste_ne_peut_pas_ecrire_ailleurs(): void
    {
        $this->postJson('/api/v1/warehouses', [
            'name' => 'Pirate', 'type' => 'warehouse',
        ], $this->token(['sync:push']))->assertForbidden();
    }

    public function test_le_jeton_d_envoi_ne_peut_pas_lire(): void
    {
        // 'sync:push' seul : deposer oui, consulter non — l'executable est public.
        $this->getJson('/api/v1/sync/pull', $this->token(['sync:push']))->assertForbidden();
        $this->getJson('/api/v1/products', $this->token(['sync:push']))->assertForbidden();
    }

    public function test_le_jeton_de_lecture_ne_peut_pas_ecrire(): void
    {
        $this->postJson('/api/v1/sync/push', [], $this->token(['sync:pull']))->assertForbidden();
    }

    public function test_le_jeton_de_lecture_ne_lit_que_le_bundle(): void
    {
        $this->getJson('/api/v1/sync/pull', $this->token(['sync:pull']))->assertOk();
        // Les bases deposees par les autres postes restent hors de portee.
        $this->getJson('/api/v1/backups', $this->token(['sync:pull']))->assertForbidden();
    }

    public function test_sans_jeton_rien_ne_passe(): void
    {
        $this->postJson('/api/v1/sync/push', [], ['Accept' => 'application/json'])
            ->assertUnauthorized();
    }
}
