<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\Sale;
use App\Models\Purchase;
use App\Models\Product;
use App\Services\ActivityReportService;
use Illuminate\Http\Request;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Facades\Filament;
use Carbon\Carbon;

class AccountingReportController extends Controller
{
    /**
     * Synthèse d'activité : ventes nettes des avoirs, achats, dépenses et TVA.
     * Ce n'est pas un bilan comptable (ni actif, ni passif).
     */
    public function financialReport(Request $request, $companyId = null)
    {
        $data = $this->financialReportData($request, $companyId);

        $pdf = Pdf::loadView('reports.financial-report', $data)->setPaper('a4');

        return $pdf->download('synthese-activite-' . $data['startDate'] . '-' . $data['endDate'] . '.pdf');
    }

    /**
     * Prévisualisation de la synthèse d'activité
     */
    public function financialReportPreview(Request $request, $companyId = null)
    {
        return view('reports.financial-report', $this->financialReportData($request, $companyId) + ['previewMode' => true]);
    }

    protected function financialReportData(Request $request, $companyId): array
    {
        $companyId = $companyId ?? $request->query('company_id') ?? Filament::getTenant()?->id;

        if (!$companyId) {
            abort(400, 'Company ID required');
        }

        $company = Company::findOrFail($companyId);

        $startDate = $request->query('start_date', now()->startOfYear()->toDateString());
        $endDate = $request->query('end_date', now()->toDateString());

        $report = new ActivityReportService((int) $companyId, $startDate, $endDate);

        $sales = $report->salesTotals();
        $purchases = $report->purchasesTotals();
        $otherExpenses = $report->expensesTotal();

        // Valeur du stock
        $stockValue = Product::where('company_id', $companyId)
            ->selectRaw('
                SUM(stock * COALESCE(purchase_price, 0)) as value_achat,
                SUM(stock * COALESCE(price, 0)) as value_vente
            ')
            ->first();

        $revenue = $sales['total_ht'];
        $grossProfit = $revenue - $purchases['total_ht'];

        return [
            'company' => $company,
            'startDate' => $startDate,
            'endDate' => $endDate,
            'sales' => $sales,
            'purchases' => $purchases,
            'months' => $report->byMonth(),
            'salesByPayment' => $report->salesByPayment(),
            'topCustomers' => $report->topCustomers(),
            'topSuppliers' => $report->topSuppliers(),
            'stockValue' => [
                'achat' => floatval($stockValue->value_achat ?? 0),
                'vente' => floatval($stockValue->value_vente ?? 0),
            ],
            'summary' => [
                'revenue' => $revenue,
                'expenses' => $purchases['total_ht'],
                'gross_profit' => $grossProfit,
                'margin_percent' => $revenue > 0 ? round(($grossProfit / $revenue) * 100, 2) : 0,
                'other_expenses' => $otherExpenses,
                'net_result' => $grossProfit - $otherExpenses,
                'tva_collected' => $sales['total_tva'],
                'tva_deductible' => $purchases['total_tva'],
                'tva_to_pay' => $sales['total_tva'] - $purchases['total_tva'],
                'total_aib' => $sales['total_aib'],
            ],
            'generatedAt' => now(),
        ];
    }

    /**
     * Journal des ventes
     */
    public function salesJournal(Request $request, $companyId = null)
    {
        $companyId = $companyId ?? $request->query('company_id') ?? Filament::getTenant()?->id;
        
        if (!$companyId) {
            abort(400, 'Company ID required');
        }

        $company = Company::findOrFail($companyId);
        
        $startDate = $request->query('start_date', now()->startOfMonth()->toDateString());
        $endDate = $request->query('end_date', now()->toDateString());
        
        $sales = Sale::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('status', 'completed')
            ->whereBetween('created_at', [$startDate . ' 00:00:00', $endDate . ' 23:59:59'])
            ->with(['customer', 'items.product'])
            ->orderBy('created_at')
            ->get();
        
        // Totaux nets : les avoirs sont listés en négatif et se déduisent
        $totals = (new ActivityReportService((int) $companyId, $startDate, $endDate))->salesTotals();
        
        $pdf = Pdf::loadView('reports.sales-journal', [
            'company' => $company,
            'sales' => $sales,
            'totals' => $totals,
            'startDate' => $startDate,
            'endDate' => $endDate,
            'generatedAt' => now(),
        ])->setPaper('a4');

        $filename = 'journal-ventes-' . $startDate . '-' . $endDate . '.pdf';

        return $pdf->download($filename);
    }

    /**
     * Journal des achats
     */
    public function purchasesJournal(Request $request, $companyId = null)
    {
        $companyId = $companyId ?? $request->query('company_id') ?? Filament::getTenant()?->id;
        
        if (!$companyId) {
            abort(400, 'Company ID required');
        }

        $company = Company::findOrFail($companyId);
        
        $startDate = $request->query('start_date', now()->startOfMonth()->toDateString());
        $endDate = $request->query('end_date', now()->toDateString());
        
        $purchases = Purchase::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereIn('status', ['received', 'completed', 'paid'])
            ->whereBetween('created_at', [$startDate . ' 00:00:00', $endDate . ' 23:59:59'])
            ->with(['supplier', 'items.product'])
            ->orderBy('created_at')
            ->get();
        
        $totals = [
            'count' => $purchases->count(),
            'total_ht' => $purchases->sum(fn($p) => $p->total_ht ?? $p->total),
            'total_tva' => $purchases->sum('total_vat'),
            'total_ttc' => $purchases->sum('total'),
        ];
        
        $pdf = Pdf::loadView('reports.purchases-journal', [
            'company' => $company,
            'purchases' => $purchases,
            'totals' => $totals,
            'startDate' => $startDate,
            'endDate' => $endDate,
            'generatedAt' => now(),
        ])->setPaper('a4');

        $filename = 'journal-achats-' . $startDate . '-' . $endDate . '.pdf';

        return $pdf->download($filename);
    }

    /**
     * Rapport de TVA détaillé par taux
     */
    public function vatReport(Request $request, $companyId = null)
    {
        $companyId = $companyId ?? $request->query('company_id') ?? Filament::getTenant()?->id;
        
        if (!$companyId) {
            abort(400, 'Company ID required');
        }

        $company = Company::findOrFail($companyId);
        
        $startDate = $request->query('start_date', now()->startOfMonth()->toDateString());
        $endDate = $request->query('end_date', now()->toDateString());
        
        $report = new ActivityReportService((int) $companyId, $startDate, $endDate);

        // Montants nets des avoirs et des remises globales
        $sales = $report->salesTotals();
        $purchases = $report->purchasesTotals();
        $collected = $report->vatCollected();
        $deductible = $report->vatDeductible();

        $data = [
            'company' => $company,
            'period' => [
                'start' => Carbon::parse($startDate)->format('d/m/Y'),
                'end' => Carbon::parse($endDate)->format('d/m/Y'),
            ],
            'report' => [
                'vat_collected' => $sales['total_tva'],
                'vat_deductible' => $purchases['total_tva'],
                'vat_to_pay' => $sales['total_tva'] - $purchases['total_tva'],
                'sales_ht' => $sales['total_ht'],
                'purchases_ht' => $purchases['total_ht'],
            ],
            'collected' => $collected,
            'deductible' => $deductible,
            'currency' => 'FCFA',
        ];
        
        $pdf = Pdf::loadView('reports.vat-report', $data)->setPaper('a4');

        $filename = 'rapport-tva-' . $startDate . '-' . $endDate . '.pdf';

        return $pdf->download($filename);
    }

    /**
     * Classement des vendeurs sur une période (PDF).
     */
    public function sellersRanking(Request $request, $companyId = null)
    {
        $companyId = $companyId ?? $request->query('company') ?? Filament::getTenant()?->id;

        if (! $companyId) {
            abort(400, 'Company ID required');
        }

        $company = Company::findOrFail($companyId);

        $data = \App\Filament\Pages\SellersRanking::buildData(
            (int) $companyId,
            $request->query('start_date'),
            $request->query('end_date'),
        );

        $pdf = Pdf::loadView('reports.sellers-ranking', array_merge($data, [
            'company' => $company,
            'currency' => $company->currency ?? 'FCFA',
            'generatedAt' => now(),
        ]))->setPaper('a4');

        return $pdf->download('classement-vendeurs-' . $data['start']->format('Y-m-d') . '-' . $data['end']->format('Y-m-d') . '.pdf');
    }

    /**
     * Export PDF du classement des clients sur une période.
     */
    public function customersRanking(Request $request, $companyId = null)
    {
        $companyId = $companyId ?? $request->query('company') ?? Filament::getTenant()?->id;

        if (! $companyId) {
            abort(400, 'Company ID required');
        }

        $company = Company::findOrFail($companyId);

        $data = \App\Filament\Pages\CustomersRanking::buildData(
            (int) $companyId,
            $request->query('start_date'),
            $request->query('end_date'),
        );

        $pdf = Pdf::loadView('reports.customers-ranking', array_merge($data, [
            'company' => $company,
            'currency' => $company->currency ?? 'FCFA',
            'generatedAt' => now(),
        ]))->setPaper('a4');

        return $pdf->download('classement-clients-' . $data['start']->format('Y-m-d') . '-' . $data['end']->format('Y-m-d') . '.pdf');
    }

    /**
     * Rapport de rentabilité des ventes (bénéfice sur une période).
     *
     * Bénéfice = prix de vente réel (HT, après remise globale) − coût d'achat
     * (prix d'achat HT du produit). Le coût provient du produit (aucun coût
     * figé n'est stocké par ligne de vente) : c'est une estimation au prix
     * d'achat courant.
     */
    public function profitReport(Request $request, $companyId = null)
    {
        $companyId = $companyId ?? $request->query('company_id') ?? Filament::getTenant()?->id;

        if (! $companyId) {
            abort(400, 'Company ID required');
        }

        $company = Company::findOrFail($companyId);

        $startDate = $request->query('start_date', now()->startOfMonth()->toDateString());
        $endDate = $request->query('end_date', now()->toDateString());

        $sales = Sale::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('status', 'completed')
            ->whereBetween('created_at', [$startDate . ' 00:00:00', $endDate . ' 23:59:59'])
            ->with(['items.product'])
            ->get();

        $products = [];      // agrégat par produit
        $totalRevenue = 0.0; // CA HT net de remise
        $totalGross = 0.0;   // CA HT brut (avant remise)
        $totalCost = 0.0;    // coût d'achat HT
        $totalQty = 0.0;
        $missingCost = false;

        foreach ($sales as $sale) {
            $discountMultiplier = 1 - ((float) ($sale->discount_percent ?? 0) / 100);

            // Un avoir annule la vente : quantités, CA et coût sont retirés
            $sign = $sale->reportSign();

            foreach ($sale->items as $item) {
                $qty = $sign * abs((float) $item->quantity);
                $gross = $sign * abs((float) ($item->total_price_ht ?? ($item->unit_price_ht * $item->quantity)));
                $revenue = $gross * $discountMultiplier;

                $product = $item->product;
                $unitCost = (float) ($product->purchase_price_ht ?? 0);
                if ($unitCost <= 0) {
                    $unitCost = (float) ($product->purchase_price ?? 0);
                }
                $cost = $unitCost * $qty;
                if ($unitCost <= 0) {
                    $missingCost = true;
                }

                $pid = $item->product_id ?? 0;
                if (! isset($products[$pid])) {
                    $products[$pid] = [
                        'name' => $product->name ?? 'Produit supprimé',
                        'code' => $product->code ?? '',
                        'qty' => 0.0,
                        'revenue' => 0.0,
                        'cost' => 0.0,
                        'profit' => 0.0,
                        'no_cost' => $unitCost <= 0,
                    ];
                }
                $products[$pid]['qty'] += $qty;
                $products[$pid]['revenue'] += $revenue;
                $products[$pid]['cost'] += $cost;
                $products[$pid]['profit'] += ($revenue - $cost);
                if ($unitCost <= 0) {
                    $products[$pid]['no_cost'] = true;
                }

                $totalRevenue += $revenue;
                $totalGross += $gross;
                $totalCost += $cost;
                $totalQty += $qty;
            }
        }

        // Produits entièrement annulés par des avoirs : rien à afficher
        $products = array_filter($products, fn ($p) => abs($p['qty']) > 0.0001 || abs($p['revenue']) >= 1);
        $salesCount = $sales->reject(fn (Sale $sale) => $sale->isCreditNote())->count();

        // Marge par produit + tri par bénéfice décroissant
        foreach ($products as &$p) {
            $p['margin'] = $p['revenue'] > 0 ? round($p['profit'] / $p['revenue'] * 100, 1) : 0;
        }
        unset($p);
        uasort($products, fn ($a, $b) => $b['profit'] <=> $a['profit']);

        $totalProfit = $totalRevenue - $totalCost;
        $lossProducts = array_filter($products, fn ($p) => $p['profit'] < 0);

        $totals = [
            'sales_count' => $salesCount,
            'qty' => $totalQty,
            'revenue' => round($totalRevenue),          // CA HT net
            'gross' => round($totalGross),              // CA HT brut
            'discount' => round($totalGross - $totalRevenue), // remises accordées (HT)
            'cost' => round($totalCost),
            'profit' => round($totalProfit),
            'margin' => $totalRevenue > 0 ? round($totalProfit / $totalRevenue * 100, 1) : 0,
            'markup' => $totalCost > 0 ? round($totalProfit / $totalCost * 100, 1) : 0,
            'avg_basket' => $salesCount > 0 ? round($totalRevenue / $salesCount) : 0,
        ];

        $pdf = Pdf::loadView('reports.sales-profit', [
            'company' => $company,
            'products' => $products,
            'lossProducts' => $lossProducts,
            'totals' => $totals,
            'missingCost' => $missingCost,
            'startDate' => $startDate,
            'endDate' => $endDate,
            'generatedAt' => now(),
        ])->setPaper('a4');

        return $pdf->download('rapport-benefices-' . $startDate . '-' . $endDate . '.pdf');
    }
}
