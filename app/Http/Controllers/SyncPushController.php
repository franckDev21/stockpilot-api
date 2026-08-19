<?php

namespace App\Http\Controllers;

use App\Models\CartonSizeComposition;
use App\Models\Customer;
use App\Models\OrderPayment;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Reception;
use App\Models\ReceptionItem;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\Transfer;
use App\Models\TransferItem;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Ingestion en masse des donnees d'un poste (bouton « Envoyer mes donnees »).
 *
 * Pourquoi un point d'entree dedie plutot que la synchro entite par entite :
 *
 * 1. La synchro periodique commence par LIRE toute l'API pour savoir quoi
 *    pousser. Un poste qui n'a jamais ete configure n'a pas de jeton de lecture,
 *    et lui en embarquer un reviendrait a diffuser les donnees du client dans un
 *    executable public. Ici le poste envoie sans jamais rien lire.
 * 2. Un poste avec 500 ventes fait 500 requetes en synchro classique. Sur une
 *    liaison lente, l'envoi n'arrivait jamais au bout.
 *
 * Regles d'ingestion :
 * - cle = l'UUID du poste. Ligne absente -> creee ; ligne presente -> ecrasee
 *   seulement si le `updated_at` recu est plus recent (derniere ecriture gagne).
 * - les horodatages du poste sont conserves tels quels : les remplacer par
 *   `now()` ferait croire au poste que le serveur est plus recent que lui, et il
 *   re-tirerait ses propres donnees au pull suivant.
 * - chaque ligne (avec ses enfants) est ecrite dans SA PROPRE transaction : une
 *   ligne refusee — reference en double, dependance manquante — ne doit pas
 *   emporter les milliers d'autres. Les refus sont rendus au poste, pas caches.
 * - les mouvements de stock ne sont jamais transportes : ils sont REJOUES ici a
 *   partir de la reception / du transfert / de la vente, comme le poste les
 *   aurait generes, et seulement si cette reference n'en a pas deja (idempotent,
 *   donc renvoyer deux fois le meme lot ne double pas le stock).
 */
class SyncPushController extends Controller
{
    /** Refus detailles renvoyes au poste ; au-dela on ne garde que le compte. */
    private const MAX_REJECTED_DETAILS = 60;

    /** @var array<int, array{entity: string, id: string, reason: string}> */
    private array $rejected = [];

    private int $rejectedCount = 0;

    /** @var array<string, array{created: int, updated: int, unchanged: int}> */
    private array $counts = [];

    public function push(Request $request): JsonResponse
    {
        $request->validate([
            'warehouses' => 'sometimes|array',
            'suppliers' => 'sometimes|array',
            'customers' => 'sometimes|array',
            'products' => 'sometimes|array',
            'purchase_orders' => 'sometimes|array',
            'receptions' => 'sometimes|array',
            'transfers' => 'sometimes|array',
            'sales' => 'sometimes|array',
        ]);

        // Ordre impose par les cles etrangeres. Le poste envoie par lots dans ce
        // meme ordre ; le respecter ici aussi rend un lot melange inoffensif.
        $this->ingestWarehouses($request->input('warehouses', []));
        $this->ingestSuppliers($request->input('suppliers', []));
        $this->ingestCustomers($request->input('customers', []));
        $this->ingestProducts($request->input('products', []));
        $this->ingestPurchaseOrders($request->input('purchase_orders', []));
        $this->ingestReceptions($request->input('receptions', []));
        $this->ingestTransfers($request->input('transfers', []));
        $this->ingestSales($request->input('sales', []));

        return response()->json([
            'success' => $this->rejectedCount === 0,
            'counts' => $this->counts,
            'rejected_count' => $this->rejectedCount,
            'rejected' => $this->rejected,
        ]);
    }

    // ─── Entites simples ──────────────────────────────────────────────────────

    private function ingestWarehouses(array $rows): void
    {
        foreach ($rows as $row) {
            $this->upsert('warehouses', Warehouse::class, $row, [
                'name', 'type', 'address', 'is_default',
            ]);
        }
    }

    private function ingestSuppliers(array $rows): void
    {
        foreach ($rows as $row) {
            $this->upsert('suppliers', Supplier::class, $row, [
                'name', 'country', 'city', 'phone', 'email', 'whatsapp', 'address', 'notes',
            ]);
        }
    }

    private function ingestCustomers(array $rows): void
    {
        foreach ($rows as $row) {
            $this->upsert('customers', Customer::class, $row, [
                'name', 'phone', 'email', 'whatsapp', 'address', 'type', 'notes',
            ]);
        }
    }

    private function ingestProducts(array $rows): void
    {
        foreach ($rows as $row) {
            $this->upsert('products', Product::class, $row, [
                'reference', 'name', 'brand', 'category', 'description', 'image_data',
                'pairs_per_carton', 'alert_threshold', 'selling_price_per_carton',
            ]);
        }
    }

    // ─── Commandes fournisseur (+ lignes, tailles, reglements) ───────────────

    private function ingestPurchaseOrders(array $rows): void
    {
        foreach ($rows as $row) {
            $this->upsert('purchase_orders', PurchaseOrder::class, $row, [
                'reference', 'supplier_id', 'order_date', 'expected_delivery_date', 'status',
                'product_cost_fcfa', 'freight_cost_fcfa', 'customs_cost_fcfa', 'other_costs_fcfa',
                'total_cost_fcfa', 'simulated_sale_price_per_carton_fcfa', 'notes',
            ], function (PurchaseOrder $order, bool $gagne) use ($row): void {
                // Les lignes d'une commande NE SONT PAS immuables : l'ecran de
                // modification en ajoute, en retire, et recree TOUTES les
                // pointures avec de nouveaux UUID. Se contenter d'inserer ce qui
                // manque (le comportement d'avant le 19/08) laissait le serveur
                // -- et donc l'autre poste -- sur le detail d'origine : la
                // commande arrivait sans ses details.
                $champsLigne = ['product_id', 'cartons_ordered', 'pairs_per_carton', 'unit_cost_per_carton_fcfa', 'notes'];
                $envoyees = [];

                foreach ($row['items'] ?? [] as $item) {
                    if (! is_array($item) || ! isset($item['id']) || ! is_string($item['id'])) {
                        continue;
                    }
                    $envoyees[] = $item['id'];

                    if ($gagne) {
                        $this->upsertChild(PurchaseOrderItem::class, $item, ['order_id' => $order->id], $champsLigne);
                    } else {
                        $this->insertChild(PurchaseOrderItem::class, $item, ['order_id' => $order->id], $champsLigne);
                    }

                    // Les pointures n'ont pas d'identite stable : on les remplace
                    // en bloc, comme le fait le poste. Seulement si le poste les a
                    // effectivement envoyees -- une cle absente veut dire « je n'en
                    // sais rien », pas « il n'y en a plus ».
                    if ($gagne && array_key_exists('size_compositions', $item)) {
                        CartonSizeComposition::where('order_item_id', $item['id'])->delete();
                    }

                    // Poste qui n'a pas gagne : ses pointures portent d'autres
                    // UUID que celles deja en place et viendraient S'AJOUTER --
                    // une ligne se retrouverait avec deux jeux de pointures, donc
                    // un stock double a la reception. On ne les accepte que si la
                    // ligne n'en a aucune (rattrapage d'un detail jamais monte).
                    if (! $gagne && CartonSizeComposition::where('order_item_id', $item['id'])->exists()) {
                        continue;
                    }

                    foreach ($item['size_compositions'] ?? [] as $size) {
                        $this->insertChild(CartonSizeComposition::class, $size, [
                            'order_item_id' => $item['id'],
                        ], ['size', 'pairs_count'], withTimestamps: false);
                    }
                }

                if ($gagne && array_key_exists('items', $row)) {
                    $retirees = PurchaseOrderItem::where('order_id', $order->id)
                        ->whereNotIn('id', $envoyees)->get();

                    foreach ($retirees as $ligne) {
                        // Une ligne deja receptionnee ici porte le stock : la
                        // supprimer casserait la cle etrangere et l'historique.
                        if (ReceptionItem::where('order_item_id', $ligne->id)->exists()) {
                            $this->reject('purchase_orders', $order->id,
                                "ligne {$ligne->id} retiree sur le poste mais deja receptionnee ici - conservee");

                            continue;
                        }
                        CartonSizeComposition::where('order_item_id', $ligne->id)->delete();
                        $ligne->delete();
                    }
                }

                foreach ($row['payments'] ?? [] as $payment) {
                    $this->insertChild(OrderPayment::class, $payment, [
                        'order_id' => $order->id,
                    ], ['amount_fcfa', 'payment_date', 'type', 'notes', 'payment_group_id']);
                }
            });
        }
    }

    // ─── Receptions (+ lignes) — rejouent les entrees de stock ───────────────

    private function ingestReceptions(array $rows): void
    {
        foreach ($rows as $row) {
            $this->upsert('receptions', Reception::class, $row, [
                'order_id', 'warehouse_id', 'reception_date', 'notes',
            ], function (Reception $reception, bool $gagne) use ($row): void {
                // Un arrivage est modifiable depuis la v1.3.0, et ses lignes
                // pilotent le stock. Comme pour les commandes, il faut
                // reconcilier -- pas seulement completer -- sinon le serveur
                // garde les quantites d'avant la correction, et les rejoue.
                $detailChange = false;

                if ($gagne && array_key_exists('items', $row)) {
                    $envoyees = [];
                    foreach ($row['items'] as $item) {
                        if (is_array($item) && isset($item['id']) && is_string($item['id'])) {
                            $envoyees[] = $item['id'];
                        }
                    }

                    foreach (ReceptionItem::where('reception_id', $reception->id)->get() as $ligne) {
                        if (in_array($ligne->id, $envoyees, true)) {
                            continue;
                        }
                        $ligne->delete();
                        $detailChange = true;
                    }
                }

                foreach ($row['items'] ?? [] as $item) {
                    $avant = is_array($item) && isset($item['id']) && is_string($item['id'])
                        ? ReceptionItem::find($item['id'])
                        : null;

                    if ($avant === null
                        || (int) $avant->cartons_received !== (int) ($item['cartons_received'] ?? 0)
                        || $avant->order_item_id !== ($item['order_item_id'] ?? null)) {
                        $detailChange = true;
                    }

                    if ($gagne) {
                        $this->upsertChild(ReceptionItem::class, $item, [
                            'reception_id' => $reception->id,
                        ], ['order_item_id', 'cartons_received']);
                    } else {
                        $this->insertChild(ReceptionItem::class, $item, [
                            'reception_id' => $reception->id,
                        ], ['order_item_id', 'cartons_received']);
                    }
                }

                // Les mouvements ne voyagent jamais, ils sont rejoues ici. Si le
                // detail a change, ceux d'avant ne valent plus rien : on les
                // efface pour les recalculer, sinon le stock reste celui de la
                // premiere version de l'arrivage.
                if ($gagne && $detailChange) {
                    StockMovement::where('reference_type', 'reception')
                        ->where('reference_id', $reception->id)->delete();
                }

                $replay = ! $reception->deleted_at && ! $this->hasMovements($reception->id);

                foreach ($row['items'] ?? [] as $item) {
                    if (! $replay) {
                        continue;
                    }

                    $orderItem = PurchaseOrderItem::find($item['order_item_id'] ?? null);
                    if ($orderItem === null) {
                        continue;
                    }

                    $unitCostFcfa = $orderItem->pairs_per_carton > 0
                        ? (int) round($orderItem->unit_cost_per_carton_fcfa / $orderItem->pairs_per_carton)
                        : 0;

                    foreach (CartonSizeComposition::where('order_item_id', $orderItem->id)->get() as $size) {
                        StockMovement::create([
                            'product_id' => $orderItem->product_id,
                            'warehouse_id' => $reception->warehouse_id,
                            'size' => $size->size,
                            'quantity' => $size->pairs_count * (int) $item['cartons_received'],
                            'movement_type' => 'reception',
                            'reference_id' => $reception->id,
                            'reference_type' => 'reception',
                            'unit_cost_fcfa' => $unitCostFcfa,
                            'movement_date' => $reception->reception_date,
                        ]);
                    }
                }
            });
        }
    }

    // ─── Transferts (+ lignes) — sortie puis entree ──────────────────────────

    private function ingestTransfers(array $rows): void
    {
        foreach ($rows as $row) {
            $this->upsert('transfers', Transfer::class, $row, [
                'from_warehouse_id', 'to_warehouse_id', 'transfer_date', 'notes',
            ], function (Transfer $transfer) use ($row): void {
                $replay = ! $transfer->deleted_at && ! $this->hasMovements($transfer->id);

                foreach ($row['items'] ?? [] as $item) {
                    $this->insertChild(TransferItem::class, $item, [
                        'transfer_id' => $transfer->id,
                    ], ['product_id', 'size', 'pairs_count']);

                    if (! $replay) {
                        continue;
                    }

                    foreach ([
                        [$transfer->from_warehouse_id, -(int) $item['pairs_count'], 'transfer_out'],
                        [$transfer->to_warehouse_id, (int) $item['pairs_count'], 'transfer_in'],
                    ] as [$warehouseId, $quantity, $type]) {
                        StockMovement::create([
                            'product_id' => $item['product_id'],
                            'warehouse_id' => $warehouseId,
                            'size' => $item['size'],
                            'quantity' => $quantity,
                            'movement_type' => $type,
                            'reference_id' => $transfer->id,
                            'reference_type' => 'transfer',
                            'movement_date' => $transfer->transfer_date,
                        ]);
                    }
                }
            });
        }
    }

    // ─── Ventes (+ lignes, reglements) — sortent le stock ────────────────────

    private function ingestSales(array $rows): void
    {
        foreach ($rows as $row) {
            $this->upsert('sales', Sale::class, $row, [
                'reference', 'customer_id', 'warehouse_id', 'sale_date', 'sale_type',
                'total_amount_fcfa', 'paid_amount_fcfa', 'status', 'notes',
            ], function (Sale $sale) use ($row): void {
                $replay = ! $sale->deleted_at && ! $this->hasMovements($sale->id);

                foreach ($row['items'] ?? [] as $item) {
                    $this->insertChild(SaleItem::class, $item, [
                        'sale_id' => $sale->id,
                    ], ['product_id', 'size', 'quantity', 'unit_price_fcfa']);

                    if (! $replay) {
                        continue;
                    }

                    StockMovement::create([
                        'product_id' => $item['product_id'],
                        'warehouse_id' => $sale->warehouse_id,
                        'size' => $item['size'],
                        'quantity' => -(int) $item['quantity'],
                        'movement_type' => 'sale',
                        'reference_id' => $sale->id,
                        'reference_type' => 'sale',
                        'movement_date' => $sale->sale_date,
                    ]);
                }

                foreach ($row['payments'] ?? [] as $payment) {
                    $this->insertChild(SalePayment::class, $payment, [
                        'sale_id' => $sale->id,
                    ], ['amount_fcfa', 'payment_date', 'notes']);
                }
            });
        }
    }

    // ─── Mecanique commune ────────────────────────────────────────────────────

    /**
     * Cree ou met a jour une ligne racine, puis ses enfants, dans une transaction
     * qui lui est propre.
     *
     * @param  array<int, string>  $fields
     * @param  callable(Model): void|null  $children
     */
    private function upsert(string $entity, string $modelClass, mixed $row, array $fields, ?callable $children = null): void
    {
        if (! is_array($row) || ! isset($row['id']) || ! is_string($row['id'])) {
            $this->reject($entity, '?', 'ligne sans identifiant');

            return;
        }

        try {
            DB::transaction(function () use ($entity, $modelClass, $row, $fields, $children): void {
                /** @var Model|null $existing */
                $existing = $modelClass::withoutGlobalScopes()->find($row['id']);

                if ($existing !== null && ! $this->isNewer($row, $existing)) {
                    // Le serveur a deja une version au moins aussi recente. Les
                    // enfants sont quand meme rejoues : ils s'inserent seulement
                    // s'ils manquent, et un reglement ajoute apres coup au poste
                    // ne bouge pas l'en-tete de la vente.
                    $this->tally($entity, 'unchanged');
                    if ($children !== null) {
                        // false : ce poste n'a PAS gagne l'arbitrage. Ses enfants
                        // completent ce qui manque, mais ne remplacent rien --
                        // sinon un poste en retard effacerait le detail qu'un
                        // poste plus recent vient de deposer.
                        $children($existing, false);
                    }

                    return;
                }

                $model = $existing ?? new $modelClass();
                $created = $existing === null;

                foreach ($fields as $field) {
                    if (array_key_exists($field, $row)) {
                        $model->{$field} = $row[$field];
                    }
                }

                if ($created) {
                    $model->id = $row['id'];
                    $model->created_at = $row['created_at'] ?? now();
                }
                $model->updated_at = $row['updated_at'] ?? now();
                if ($this->softDeletes($model)) {
                    $model->deleted_at = $row['deleted_at'] ?? null;
                }

                $model->timestamps = false;
                $model->save();

                $this->tally($entity, $created ? 'created' : 'updated');

                if ($children !== null) {
                    $children($model, true);
                }
            });
        } catch (Throwable $e) {
            $this->reject($entity, $row['id'], $this->explain($e));
        }
    }

    /**
     * Insere un enfant, ou le met a jour s'il existe deja.
     *
     * Reserve aux enfants d'un parent dont ce poste vient de gagner l'arbitrage
     * (voir `upsert()`) : lignes de commande, lignes d'arrivage. Ces lignes-la
     * sont modifiables dans l'application, et les traiter comme immuables
     * figeait le detail au premier envoi.
     *
     * @param  array<string, mixed>  $forced
     * @param  array<int, string>  $fields
     */
    private function upsertChild(string $modelClass, mixed $row, array $forced, array $fields): void
    {
        if (! is_array($row) || ! isset($row['id']) || ! is_string($row['id'])) {
            return;
        }

        $model = $modelClass::withoutGlobalScopes()->find($row['id']);
        if ($model === null) {
            $this->insertChild($modelClass, $row, $forced, $fields);

            return;
        }

        foreach ($fields as $field) {
            if (array_key_exists($field, $row)) {
                $model->{$field} = $row[$field];
            }
        }
        foreach ($forced as $field => $value) {
            $model->{$field} = $value;
        }

        $model->updated_at = $row['updated_at'] ?? now();
        $model->timestamps = false;
        $model->save();
    }

    /**
     * Insere un enfant s'il manque. Sert aux enfants qui ne changent jamais
     * (lignes de vente, reglements) et a ceux d'un parent dont ce poste n'a PAS
     * gagne l'arbitrage : completer ce qui manque est sans danger, remplacer ne
     * l'est pas.
     *
     * @param  array<string, mixed>  $forced
     * @param  array<int, string>  $fields
     */
    private function insertChild(string $modelClass, mixed $row, array $forced, array $fields, bool $withTimestamps = true): void
    {
        if (! is_array($row) || ! isset($row['id']) || ! is_string($row['id'])) {
            return;
        }
        // withoutGlobalScopes : un enfant supprime logiquement existe toujours,
        // et le reinserer violerait la cle primaire.
        if ($modelClass::withoutGlobalScopes()->find($row['id']) !== null) {
            return;
        }

        $model = new $modelClass();
        foreach ($fields as $field) {
            if (array_key_exists($field, $row)) {
                $model->{$field} = $row[$field];
            }
        }
        foreach ($forced as $field => $value) {
            $model->{$field} = $value;
        }
        $model->id = $row['id'];

        if ($withTimestamps) {
            $model->created_at = $row['created_at'] ?? now();
            $model->updated_at = $row['updated_at'] ?? now();
            $model->timestamps = false;
        }

        $model->save();
    }

    /** Le serveur ne se laisse ecraser que par plus recent que lui. */
    private function isNewer(array $row, Model $existing): bool
    {
        $incoming = $this->toEpoch($row['updated_at'] ?? null);
        $current = $existing->updated_at?->getTimestamp() ?? 0;

        return $incoming > $current;
    }

    /**
     * Le poste stocke ses horodatages en « YYYY-MM-DD HH:MM:SS » UTC sans fuseau ;
     * les lire tels quels ferait dependre la comparaison du fuseau du serveur.
     */
    private function toEpoch(mixed $value): int
    {
        if (! is_string($value) || $value === '') {
            return 0;
        }

        $normalized = preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value) === 1
            ? str_replace(' ', 'T', $value).'Z'
            : $value;

        $timestamp = strtotime($normalized);

        return $timestamp === false ? 0 : $timestamp;
    }

    private function softDeletes(Model $model): bool
    {
        return in_array(
            \Illuminate\Database\Eloquent\SoftDeletes::class,
            class_uses_recursive($model),
            true
        );
    }

    private function hasMovements(string $referenceId): bool
    {
        return StockMovement::where('reference_id', $referenceId)->exists();
    }

    private function tally(string $entity, string $key): void
    {
        $this->counts[$entity] ??= ['created' => 0, 'updated' => 0, 'unchanged' => 0];
        $this->counts[$entity][$key]++;
    }

    private function reject(string $entity, string $id, string $reason): void
    {
        $this->rejectedCount++;
        if (count($this->rejected) < self::MAX_REJECTED_DETAILS) {
            $this->rejected[] = ['entity' => $entity, 'id' => $id, 'reason' => $reason];
        }
    }

    /**
     * Un message lisible par Franck plutot qu'une trace SQL. Les deux seuls refus
     * attendus en vrai sont la reference deja prise par un AUTRE identifiant (les
     * deux postes ont cree « CMD-003 » chacun de leur cote) et la dependance
     * absente (une vente dont le produit n'a pas encore ete envoye).
     */
    private function explain(Throwable $e): string
    {
        $message = $e->getMessage();

        if (str_contains($message, 'Unique violation') || str_contains($message, 'duplicate key')) {
            return 'reference deja utilisee sur le serveur par une autre ligne';
        }
        if (str_contains($message, 'Foreign key violation') || str_contains($message, 'violates foreign key')) {
            return 'depend d\'une ligne absente du serveur';
        }
        if (str_contains($message, 'Not null violation') || str_contains($message, 'null value in column')) {
            return 'champ obligatoire manquant';
        }

        return mb_substr($message, 0, 200);
    }
}
