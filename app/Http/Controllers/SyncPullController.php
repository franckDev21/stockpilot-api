<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Reception;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\Transfer;
use App\Models\Warehouse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Ce que le serveur a a dire a un poste (bouton « Synchroniser » et synchro
 * automatique).
 *
 * Pendant SyncPushController fait monter les donnees d'un poste, celui-ci les
 * fait redescendre sur l'autre. Les deux ensemble suffisent a remettre deux
 * postes d'accord sans qu'aucun n'ait a se connecter.
 *
 * `withTrashed` partout, volontairement : c'est le SEUL moyen pour qu'un poste
 * apprenne qu'une ligne a ete supprimee sur l'autre. Sans les tombstones, une
 * suppression resterait prisonniere du poste qui l'a faite et la ligne
 * « reviendrait » a la synchro suivante.
 *
 * Une entite a la fois (`?entity=products`) : une base avec des photos produit
 * pese plusieurs dizaines de Mo, et tout charger d'un coup passait mal sur une
 * liaison lente. Le poste demande dans l'ordre des dependances et voit sa
 * progression avancer.
 */
class SyncPullController extends Controller
{
    private const ENTITES = [
        'warehouses',
        'suppliers',
        'customers',
        'products',
        'purchase_orders',
        'receptions',
        'transfers',
        'sales',
    ];

    public function pull(Request $request): JsonResponse
    {
        $demandees = $request->query('entity');
        $entites = $demandees === null
            ? self::ENTITES
            : array_values(array_intersect(self::ENTITES, explode(',', (string) $demandees)));

        if ($entites === []) {
            return response()->json([
                'error' => 'Entite inconnue. Attendu : '.implode(', ', self::ENTITES),
            ], 422);
        }

        $bundle = [];
        foreach ($entites as $entite) {
            $bundle[$entite] = $this->charger($entite);
        }

        return response()->json($bundle);
    }

    private function charger(string $entite): mixed
    {
        return match ($entite) {
            'warehouses' => Warehouse::withTrashed()->get(),
            'suppliers' => Supplier::withTrashed()->get(),
            'customers' => Customer::withTrashed()->get(),
            'products' => Product::withTrashed()->get(),
            'purchase_orders' => PurchaseOrder::withTrashed()
                ->with(['items.sizeCompositions', 'payments'])->get(),
            'receptions' => Reception::withTrashed()->with('items')->get(),
            'transfers' => Transfer::withTrashed()->with('items')->get(),
            'sales' => Sale::withTrashed()->with(['items', 'payments'])->get(),
        };
    }
}
