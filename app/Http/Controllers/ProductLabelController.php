<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\Product;
use App\Services\PosService;
use Illuminate\Http\Request;
use Barryvdh\DomPDF\Facade\Pdf;

class ProductLabelController extends Controller
{
    public function print(Request $request)
    {
        $ids = collect(explode(',', (string)$request->query('ids')))
            ->filter(fn($v) => is_numeric($v))
            ->unique()
            ->values();
        $qtyParam = $request->query('q', '');
        $quantityMap = [];
        foreach (explode(',', $qtyParam) as $pair) {
            if (str_contains($pair, ':')) {
                [$id,$q] = explode(':', $pair, 2);
                if (is_numeric($id) && is_numeric($q)) {
                    $quantityMap[(int)$id] = min(500, max(1, (int)$q));
                }
            }
        }

        $user = $request->user();
        $companies = ($user->is_super_admin ? Company::query() : $user->companies())
            ->whereIn('companies.id', Product::withoutGlobalScopes()->whereIn('id', $ids)->select('company_id'))
            ->get()
            ->filter(fn (Company $company) => $user->hasPermission('products.view', $company));
        $products = Product::whereIn('id', $ids)
            ->whereIn('company_id', $companies->pluck('id'))
            ->orderBy('name')
            ->get();
        if ($products->isEmpty()) {
            abort(404, 'Aucun produit trouvé');
        }

        $labels = [];
        foreach ($products as $p) {
            $times = $quantityMap[$p->id] ?? 1;
            for ($i=0; $i<$times; $i++) {
                $labels[] = $p;
            }
        }

        $pdf = Pdf::loadView('pdf.product-labels', [
            'labels' => $labels,
            'generatedAt' => now(),
            'columns' => min(4, max(2, $request->integer('cols', 3))),
            'prices' => $products->mapWithKeys(fn (Product $product) => [$product->id => $this->tillPrice($product, $companies->find($product->company_id))]),
            'showPrice' => (bool)$request->boolean('price', false),
        ])->setPaper('a4', 'portrait');

        return $pdf->download('etiquettes-produits.pdf');
    }

    /** Le prix de l'étiquette est celui que la caisse encaisse, taxes comprises. */
    private function tillPrice(Product $product, Company $company): string
    {
        $price = PosService::unitPrice($product, $company)['selling_price'] + (float) $product->tax_specific_amount;
        $currency = in_array($company->currency, [null, '', 'XOF', 'XAF'], true) ? 'FCFA' : $company->currency;

        return number_format($price, 0, ',', ' ') . ' ' . $currency;
    }
}
