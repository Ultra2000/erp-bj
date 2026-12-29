<?php

use App\Models\Product;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Prix d'achat HT gardé sur chaque ligne de vente : le bénéfice d'une période
 * passée ne bouge plus quand le prix d'achat du produit change.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('sale_items', 'unit_cost')) {
            Schema::table('sale_items', function (Blueprint $table) {
                $table->decimal('unit_cost', 15, 2)->nullable()->after('unit_price_ht');
            });
        }

        $this->estimatePastCosts();
    }

    public function down(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            $table->dropColumn('unit_cost');
        });
    }

    /**
     * Ventes déjà faites : prix du dernier achat terminé avant la vente, sinon
     * prix actuel de la fiche. Sans aucun prix, la ligne reste vide.
     */
    public function estimatePastCosts(): void
    {
        $productIds = DB::table('sale_items')->whereNull('unit_cost')->distinct()->pluck('product_id');

        foreach ($productIds as $productId) {
            $purchases = DB::table('purchase_items')
                ->join('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')
                ->where('purchase_items.product_id', $productId)
                ->where('purchases.status', 'completed')
                ->orderBy('purchases.created_at')->orderBy('purchase_items.id')
                ->selectRaw('purchases.created_at, COALESCE(purchase_items.unit_price_ht, purchase_items.unit_price) as price, COALESCE(purchases.discount_percent, 0) as discount')
                ->get()
                ->map(fn ($row) => ['at' => $row->created_at, 'cost' => round($row->price * (1 - $row->discount / 100))])
                ->filter(fn ($row) => $row['cost'] > 0);

            $current = (float) (Product::withoutGlobalScopes()->find($productId)?->purchase_price_ht ?? 0);

            // Une facture et son avoir gardent le même coût : l'avoir prend la date de sa facture
            $idsByCost = [];
            $lines = DB::table('sale_items')
                ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
                ->leftJoin('sales as origin', 'origin.id', '=', 'sales.parent_id')
                ->where('sale_items.product_id', $productId)
                ->whereNull('sale_items.unit_cost')
                ->selectRaw('sale_items.id, COALESCE(origin.created_at, sales.created_at) as sold_at')
                ->get();
            foreach ($lines as $line) {
                $cost = $purchases->last(fn ($row) => $row['at'] <= $line->sold_at)['cost'] ?? $current;
                if ($cost > 0) {
                    $idsByCost[(string) $cost][] = $line->id;
                }
            }

            foreach ($idsByCost as $cost => $ids) {
                foreach (array_chunk($ids, 500) as $chunk) {
                    DB::table('sale_items')->whereIn('id', $chunk)->update(['unit_cost' => $cost]);
                }
            }
        }
    }
};
