<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * L'etat de reference du serveur, en leger : de quoi repondre a « est-ce que mon
 * poste et le serveur disent exactement la meme chose ? ».
 *
 * Ne renvoie que des identifiants, des horodatages et des COMPTES d'enfants --
 * jamais le contenu. Un inventaire complet pese quelques dizaines de Ko la ou le
 * bundle de `/sync/pull` en pese plusieurs Mo (les photos produit), ce qui permet
 * de le demander a chaque verification sans y penser.
 *
 * Les comptes d'enfants sont la pour une raison precise : le defaut du 19/08
 * faisait arriver une commande AVEC son en-tete et SANS son detail. Comparer les
 * seuls identifiants aurait dit « tout est la » alors que le tableau du poste
 * etait incomplet. C'est exactement ce que le client decrivait.
 */
class SyncInventoryController extends Controller
{
    public function inventory(): JsonResponse
    {
        return response()->json([
            'warehouses' => $this->simple('warehouses'),
            'suppliers' => $this->simple('suppliers'),
            'customers' => $this->simple('customers'),
            'products' => $this->simple('products'),
            'purchase_orders' => $this->avecEnfants('purchase_orders', [
                'items' => ['purchase_order_items', 'order_id'],
                'payments' => ['order_payments', 'order_id'],
            ], sizes: true),
            'receptions' => $this->avecEnfants('receptions', [
                'items' => ['reception_items', 'reception_id'],
            ]),
            'transfers' => $this->avecEnfants('transfers', [
                'items' => ['transfer_items', 'transfer_id'],
            ]),
            'sales' => $this->avecEnfants('sales', [
                'items' => ['sale_items', 'sale_id'],
                'payments' => ['sale_payments', 'sale_id'],
            ]),
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    private function simple(string $table): array
    {
        return DB::table($table)
            ->select('id', 'updated_at', 'deleted_at')
            ->get()
            ->map(fn ($r) => (array) $r)
            ->all();
    }

    /**
     * @param  array<string, array{0: string, 1: string}>  $enfants  cle => [table, colonne]
     * @return array<int, array<string, mixed>>
     */
    private function avecEnfants(string $table, array $enfants, bool $sizes = false): array
    {
        $lignes = $this->simple($table);
        if ($lignes === []) {
            return [];
        }

        $ids = array_column($lignes, 'id');

        $comptes = [];
        foreach ($enfants as $cle => [$tableEnfant, $colonne]) {
            $comptes[$cle] = DB::table($tableEnfant)
                ->select($colonne.' as parent', DB::raw('count(*) as n'))
                ->whereIn($colonne, $ids)
                ->groupBy($colonne)
                ->pluck('n', 'parent');
        }

        // Les pointures pendent d'une LIGNE de commande, pas de la commande : sans
        // ce total, une commande dont les pointures ont ete perdues passerait pour
        // identique -- or c'est d'elles que le stock d'un arrivage est deduit.
        $pointures = collect();
        if ($sizes) {
            $pointures = DB::table('carton_size_compositions')
                ->join('purchase_order_items', 'purchase_order_items.id', '=', 'carton_size_compositions.order_item_id')
                ->select('purchase_order_items.order_id as parent', DB::raw('count(*) as n'))
                ->whereIn('purchase_order_items.order_id', $ids)
                ->groupBy('purchase_order_items.order_id')
                ->pluck('n', 'parent');
        }

        foreach ($lignes as &$ligne) {
            foreach ($enfants as $cle => $_) {
                $ligne[$cle] = (int) ($comptes[$cle][$ligne['id']] ?? 0);
            }
            if ($sizes) {
                $ligne['sizes'] = (int) ($pointures[$ligne['id']] ?? 0);
            }
        }

        return $lignes;
    }
}
