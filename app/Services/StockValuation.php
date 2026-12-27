<?php

namespace App\Services;

use App\Models\Product;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Stock réel et sa valeur : source unique de l'état des stocks, du CSV
 * d'inventaire et de la synthèse d'activité.
 *
 * Le stock réel est dans product_warehouse ; products.stock n'est que le stock
 * de départ et ne suit ni les ventes ni les achats (il ne sert que si le produit
 * n'est rangé dans aucun entrepôt).
 */
class StockValuation
{
    /**
     * @return Collection<int, array{code: ?string, barcode: ?string, name: string, supplier: ?string, warehouse: string, stock: float, min: float, cost_ht: float, price_ttc: float, value_cost: float, value_sale: float, status: string}>
     */
    public static function rows(int $companyId, ?int $warehouseId = null): Collection
    {
        $places = DB::table('product_warehouse')
            ->join('warehouses', 'warehouses.id', '=', 'product_warehouse.warehouse_id')
            ->where('warehouses.company_id', $companyId)
            ->when($warehouseId, fn ($q) => $q->where('warehouses.id', $warehouseId))
            ->groupBy('product_warehouse.product_id', 'warehouses.id', 'warehouses.name')
            ->orderBy('warehouses.name')
            ->selectRaw('product_warehouse.product_id, warehouses.name, SUM(product_warehouse.quantity) as quantity')
            ->get()
            ->groupBy('product_id');

        return Product::where('company_id', $companyId)
            ->when($warehouseId, fn ($q) => $q->whereHas('warehouses', fn ($w) => $w->where('warehouses.id', $warehouseId)))
            ->with('supplier:id,name')
            ->orderBy('name')
            ->get()
            ->map(function (Product $product) use ($places, $warehouseId) {
                $rows = $places->get($product->id);
                $stock = $rows ? (float) $rows->sum('quantity') : ($warehouseId ? 0.0 : (float) $product->stock);
                $min = (float) ($product->min_stock ?? 0);
                $cost = (float) $product->purchase_price_ht;
                $price = (float) ($product->prices_include_vat ? $product->price : $product->sale_price_ttc);

                return [
                    'code' => $product->code,
                    'barcode' => $product->barcode,
                    'name' => $product->name,
                    'supplier' => $product->supplier?->name,
                    'warehouse' => self::warehouseLabel($rows),
                    'stock' => $stock,
                    'min' => $min,
                    'cost_ht' => $cost,
                    'price_ttc' => $price,
                    'value_cost' => round($stock * $cost),
                    'value_sale' => round($stock * $price),
                    'status' => $stock <= 0 ? 'RUPTURE' : ($stock <= $min ? 'BAS' : 'OK'),
                ];
            })
            ->toBase();
    }

    /** @return array{achat: float, vente: float} */
    public static function totals(int $companyId): array
    {
        $rows = self::rows($companyId);

        return ['achat' => (float) $rows->sum('value_cost'), 'vente' => (float) $rows->sum('value_sale')];
    }

    /** Où se trouve le produit : l'entrepôt, ou la répartition s'il est à plusieurs endroits. */
    private static function warehouseLabel(?Collection $rows): string
    {
        if (! $rows) {
            return '—';
        }

        $stocked = $rows->filter(fn ($row) => (float) $row->quantity != 0.0);
        if ($stocked->count() > 1) {
            return $stocked->map(fn ($row) => $row->name . ' (' . \App\Support\Num::qty($row->quantity) . ')')->implode(', ');
        }

        return ($stocked->first() ?? $rows->first())->name;
    }
}
