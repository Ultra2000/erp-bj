<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Services\StockValuation;
use App\Support\DateHelper;
use App\Support\Num;
use App\Support\Pdf\ReportList;
use App\Support\Pdf\ReportPdf;
use Filament\Facades\Filament;
use Illuminate\Http\Request;

class StockReportController extends Controller
{
    /**
     * Générer le rapport d'état des stocks PDF
     */
    public function stockStatus(Request $request, $companyId = null)
    {
        return ReportPdf::make('reports.stock-status', $this->stockStatusData($request, $companyId), 'landscape')
            ->download('etat-stocks-' . DateHelper::now()->format('Y-m-d-His') . '.pdf');
    }

    /**
     * Prévisualiser le rapport d'état des stocks
     */
    public function stockStatusPreview(Request $request, $companyId = null)
    {
        return view('reports.stock-status', $this->stockStatusData($request, $companyId));
    }

    protected function stockStatusData(Request $request, $companyId): array
    {
        $company = $this->company($request, $companyId);
        $warehouse = $this->warehouse($request, $company);
        $lowStockOnly = $request->boolean('low_stock_only');

        $products = StockValuation::rows($company->id, $warehouse?->id);
        if ($lowStockOnly) {
            $products = $products->filter(fn ($p) => $p['status'] !== 'OK')->values();
        }

        $rows = [];
        foreach ($products->groupBy(fn ($p) => $p['supplier'] ?? 'Sans fournisseur') as $supplier => $items) {
            $rows[] = $supplier . ' (' . $items->count() . ' produit' . ($items->count() > 1 ? 's' : '') . ')';
            foreach ($items as $p) {
                $tone = ['RUPTURE' => 'neg', 'BAS' => 'warn', 'OK' => 'pos'][$p['status']];
                $rows[] = [
                    $p['code'] ?: '—',
                    $p['barcode'] ?: '—',
                    $p['name'],
                    $warehouse ? $warehouse->name : $p['warehouse'],
                    ['text' => Num::qty($p['stock']), 'tone' => $tone, 'bold' => true],
                    Num::qty($p['min']),
                    Num::amount($p['cost_ht']),
                    Num::amount($p['price_ttc']),
                    Num::amount($p['value_cost']),
                    ['text' => $p['status'], 'tone' => $tone, 'bold' => $p['status'] !== 'OK'],
                ];
            }
        }

        $stats = [
            'total_products' => $products->count(),
            'total_value' => (float) $products->sum('value_cost'),
            'total_sell_value' => (float) $products->sum('value_sale'),
            'low_stock_count' => $products->where('status', 'BAS')->count(),
            'out_of_stock_count' => $products->where('status', 'RUPTURE')->count(),
        ];

        return [
            'company' => $company,
            'warehouse' => $warehouse,
            'lowStockOnly' => $lowStockOnly,
            'stats' => $stats,
            'lists' => [new ReportList('Produits par fournisseur (prix en ' . Num::currency($company->currency) . ')', [
                ['label' => 'Référence', 'width' => 10],
                ['label' => 'Code-barres', 'width' => 11],
                ['label' => 'Désignation', 'width' => 21],
                ['label' => 'Entrepôt', 'width' => 16],
                ['label' => 'Stock', 'width' => 7, 'align' => 'right'],
                ['label' => 'Min.', 'width' => 6, 'align' => 'right'],
                ['label' => 'P. achat HT', 'width' => 8, 'align' => 'right'],
                ['label' => 'P. vente TTC', 'width' => 8, 'align' => 'right'],
                ['label' => 'Valeur achat HT', 'width' => 9, 'align' => 'right'],
                ['label' => 'Statut', 'width' => 7, 'align' => 'center'],
            ], $rows, [
                'TOTAL', '', '', '', '', '', '', '', Num::amount($stats['total_value']), '',
            ], $lowStockOnly ? 'Aucun produit en stock bas ou en rupture.' : 'Aucun produit.')],
            'generatedAt' => now(),
        ];
    }

    /**
     * Rapport des mouvements de stock sur une période
     */
    public function stockMovements(Request $request, $companyId = null)
    {
        $company = $this->company($request, $companyId);
        $warehouse = $this->warehouse($request, $company);
        [$startDate, $endDate] = array_map(
            fn ($day) => $day->toDateString(),
            DateHelper::days($request->query('start_date'), $request->query('end_date')),
        );

        $movements = StockMovement::where('company_id', $company->id)
            ->when($warehouse, fn ($q) => $q->where('warehouse_id', $warehouse->id))
            ->whereBetween('created_at', DateHelper::utcBounds($startDate, $endDate))
            ->with(['product:id,name', 'warehouse:id,name', 'user:id,name'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        // Un rangement dans un emplacement ne change pas le stock
        $counted = $movements->where('type', '!=', 'placement');
        $isTransfer = fn (StockMovement $m) => in_array($m->type, ['transfer_in', 'transfer_out'], true);
        $transfers = $counted->filter($isTransfer);
        $others = $counted->reject($isTransfer);
        $in = $others->filter(fn ($m) => $m->quantity > 0);
        $out = $others->filter(fn ($m) => $m->quantity < 0);

        $rows = (function () use ($movements) {
            $day = null;
            foreach ($movements as $m) {
                $date = DateHelper::fmt($m->created_at, 'd/m/Y');
                if ($date !== $day) {
                    yield $day = $date;
                }
                $quantity = (float) $m->quantity;
                $neutral = $m->type === 'placement';
                yield [
                    DateHelper::fmt($m->created_at, 'H:i'),
                    $m->product?->name ?? 'Produit supprimé',
                    $m->type_label,
                    $m->warehouse?->name ?? '—',
                    [
                        'text' => ($quantity > 0 && ! $neutral ? '+' : '') . Num::qty($quantity),
                        'tone' => $neutral ? 'muted' : ($quantity < 0 ? 'neg' : 'pos'),
                        'bold' => true,
                    ],
                    $neutral ? '' : Num::qty($m->quantity_after),
                    ['text' => $m->reason ?: ($m->reference ?: '—'), 'tone' => 'muted'],
                    $m->user?->name ?? '—',
                ];
            }
        })();

        return ReportPdf::make('reports.stock-movements', [
            'company' => $company,
            'warehouse' => $warehouse,
            'startDate' => $startDate,
            'endDate' => $endDate,
            'stats' => [
                'count' => $movements->count(),
                'in' => (float) $in->sum('quantity'),
                'in_count' => $in->count(),
                'out' => (float) $out->sum('quantity'),
                'out_count' => $out->count(),
                'transfer_in' => (float) $transfers->where('quantity', '>', 0)->sum('quantity'),
                'transfer_out' => (float) $transfers->where('quantity', '<', 0)->sum('quantity'),
            ],
            'lists' => [new ReportList('Mouvements jour par jour', [
                ['label' => 'Heure', 'width' => 6],
                ['label' => 'Produit', 'width' => 22],
                ['label' => 'Mouvement', 'width' => 14],
                ['label' => 'Entrepôt', 'width' => 14],
                ['label' => 'Quantité', 'width' => 9, 'align' => 'right'],
                ['label' => 'Stock après', 'width' => 9, 'align' => 'right'],
                ['label' => 'Motif', 'width' => 16],
                ['label' => 'Par', 'width' => 10],
            ], $rows, null, 'Aucun mouvement de stock sur cette période.')],
        ])->download('mouvements-stock-' . $startDate . '-' . $endDate . '.pdf');
    }

    /**
     * Export inventaire Excel/CSV
     */
    public function exportInventory(Request $request, $companyId = null)
    {
        $company = $this->company($request, $companyId);
        $warehouse = $this->warehouse($request, $company);
        $products = StockValuation::rows($company->id, $warehouse?->id);

        $callback = function () use ($products, $warehouse) {
            $file = fopen('php://output', 'w');

            // BOM UTF-8 pour Excel
            fprintf($file, chr(0xEF) . chr(0xBB) . chr(0xBF));

            fputcsv($file, [
                'Référence',
                'Code-barres',
                'Désignation',
                'Fournisseur',
                'Entrepôt',
                'Stock actuel',
                'Stock minimum',
                'Prix achat HT',
                'Prix vente TTC',
                'Valeur stock (achat HT)',
                'Valeur stock (vente TTC)',
                'Statut',
            ], ';');

            // Sans séparateur de milliers : Excel lit alors un nombre
            $number = fn (float $value) => str_replace(' ', '', Num::qty($value));

            foreach ($products as $p) {
                fputcsv($file, [
                    $p['code'] ?? '-',
                    $p['barcode'] ?? '-',
                    $p['name'],
                    $p['supplier'] ?? '-',
                    $warehouse ? $warehouse->name : $p['warehouse'],
                    $number($p['stock']),
                    $number($p['min']),
                    number_format($p['cost_ht'], 2, ',', ''),
                    number_format($p['price_ttc'], 2, ',', ''),
                    number_format($p['value_cost'], 2, ',', ''),
                    number_format($p['value_sale'], 2, ',', ''),
                    $p['status'],
                ], ';');
            }

            fclose($file);
        };

        return response()->stream($callback, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="inventaire-' . DateHelper::now()->format('Y-m-d') . '.csv"',
        ]);
    }

    private function company(Request $request, $companyId): Company
    {
        $companyId = $companyId ?? $request->query('company_id') ?? Filament::getTenant()?->id;

        if (! $companyId) {
            abort(400, 'Company ID required');
        }

        return Company::findOrFail($companyId);
    }

    /** Entrepôt demandé, seulement s'il appartient à l'entreprise. */
    private function warehouse(Request $request, Company $company): ?Warehouse
    {
        $id = $request->query('warehouse_id');

        return $id ? Warehouse::withoutGlobalScopes()->where('company_id', $company->id)->findOrFail($id) : null;
    }
}
