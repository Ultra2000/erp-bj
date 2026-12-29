<?php

namespace App\Http\Controllers;

use App\Filament\Pages\CustomersRanking;
use App\Filament\Pages\SellersRanking;
use App\Models\Company;
use App\Models\Sale;
use App\Services\ActivityReportService;
use App\Services\StockValuation;
use App\Support\DateHelper;
use App\Support\Num;
use App\Support\Pdf\ReportList;
use App\Support\Pdf\ReportPdf;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class AccountingReportController extends Controller
{
    /**
     * Synthèse d'activité : ventes nettes des avoirs, achats, dépenses et TVA.
     * Ce n'est pas un bilan comptable (ni actif, ni passif).
     */
    public function financialReport(Request $request, $companyId = null)
    {
        $data = $this->financialReportData($request, $companyId);

        return ReportPdf::make('reports.financial-report', $data)
            ->download('synthese-activite-' . $data['startDate'] . '-' . $data['endDate'] . '.pdf');
    }

    /**
     * Prévisualisation de la synthèse d'activité
     */
    public function financialReportPreview(Request $request, $companyId = null)
    {
        return view('reports.financial-report', $this->financialReportData($request, $companyId));
    }

    protected function financialReportData(Request $request, $companyId): array
    {
        $company = $this->company($request, $companyId);
        [$startDate, $endDate] = $this->period($request, DateHelper::now()->startOfYear());

        $report = new ActivityReportService($company->id, $startDate, $endDate);

        $sales = $report->salesTotals();
        $purchases = $report->purchasesTotals();
        $otherExpenses = $report->expensesTotal();

        $revenue = $sales['total_ht'];
        // Même calcul que le rapport de rentabilité : ventes − coût des articles vendus
        $products = collect($report->profitByProduct());
        $cost = round($products->sum('cost'));
        $grossProfit = $revenue - $cost;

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
            'stockValue' => StockValuation::totals($company->id),
            'summary' => [
                'revenue' => $revenue,
                'cost' => $cost,
                'missing_cost' => $products->contains('no_cost', true),
                'gross_profit' => $grossProfit,
                'margin_percent' => $revenue > 0 ? round(($grossProfit / $revenue) * 100, 2) : 0,
                'other_expenses' => $otherExpenses,
                'net_result' => $grossProfit - $otherExpenses,
                'sales_minus_purchases' => $revenue - $purchases['total_ht'],
                'tva_collected' => $sales['total_tva'],
                'tva_deductible' => $purchases['total_tva'],
                'tva_to_pay' => $sales['total_tva'] - $purchases['total_tva'],
                'total_aib' => $sales['total_aib'],
            ],
            'generatedAt' => now(),
        ];
    }

    /**
     * Journal des ventes : les avoirs sont listés en négatif et se déduisent.
     */
    public function salesJournal(Request $request, $companyId = null)
    {
        $company = $this->company($request, $companyId);
        [$startDate, $endDate] = $this->period($request);

        $report = new ActivityReportService($company->id, $startDate, $endDate);
        $totals = $report->salesTotals();

        // Taxe spécifique et AIB : une colonne seulement si la période en contient
        $withSpecific = $totals['has_specific'];
        $withAib = $totals['has_aib'];
        $keep = fn (array $cells) => array_values(array_filter($cells, fn ($cell) => $cell !== null));

        $columns = $keep([
            ['label' => 'Date', 'width' => 10],
            ['label' => 'N° facture', 'width' => 16],
            ['label' => 'Client', 'width' => 20],
            ['label' => 'Paiement', 'width' => 12],
            ['label' => 'HT', 'width' => 11, 'align' => 'right'],
            ['label' => 'TVA', 'width' => 10, 'align' => 'right'],
            $withSpecific ? ['label' => 'Taxe spéc.', 'width' => 9, 'align' => 'right'] : null,
            $withAib ? ['label' => 'AIB', 'width' => 9, 'align' => 'right'] : null,
            ['label' => 'TTC', 'width' => 12, 'align' => 'right'],
            ['label' => 'Articles', 'width' => 13, 'align' => 'right'],
        ]);

        $rows = $report->salesJournal()->map(fn ($sale) => $keep([
            DateHelper::fmt($sale->created_at, 'd/m/Y'),
            [
                'text' => $sale->invoice_number . ($sale->is_credit_note ? ' (avoir)' : ''),
                'bold' => true,
                'tone' => $sale->is_credit_note ? 'neg' : null,
            ],
            $sale->customer ?? 'Client comptoir',
            Sale::paymentMethodLabel($sale->payment_method),
            Num::amount($sale->ht),
            Num::amount($sale->vat),
            $withSpecific ? Num::amount($sale->specific_tax) : null,
            $withAib ? Num::amount($sale->aib) : null,
            ['text' => Num::amount($sale->ttc), 'bold' => true],
            $sale->items_count . ' art. (' . Num::qty($sale->items_qty) . ' u.)',
        ]));

        $total = $keep([
            'TOTAUX', '', '', '',
            Num::amount($totals['total_ht']),
            Num::amount($totals['total_tva']),
            $withSpecific ? Num::amount($totals['total_specific']) : null,
            $withAib ? Num::amount($totals['total_aib']) : null,
            Num::amount($totals['total_ttc']),
            '',
        ]);

        return ReportPdf::make('reports.sales-journal', [
            'company' => $company,
            'totals' => $totals,
            'startDate' => $startDate,
            'endDate' => $endDate,
            'lists' => [new ReportList(
                'Factures et avoirs (montants en ' . Num::currency($company->currency) . ')',
                $columns, $rows, $total, 'Aucune vente sur cette période.',
            )],
        ])->download('journal-ventes-' . $startDate . '-' . $endDate . '.pdf');
    }

    /**
     * Journal des achats
     */
    public function purchasesJournal(Request $request, $companyId = null)
    {
        $company = $this->company($request, $companyId);
        [$startDate, $endDate] = $this->period($request);

        $report = new ActivityReportService($company->id, $startDate, $endDate);
        $totals = $report->purchasesTotals();

        $rows = $report->purchasesJournal()->map(fn ($purchase) => [
            DateHelper::fmt($purchase->created_at, 'd/m/Y'),
            ['text' => $purchase->invoice_number, 'bold' => true],
            $purchase->supplier ?? 'Fournisseur inconnu',
            ['received' => 'Reçu', 'completed' => 'Terminé', 'paid' => 'Payé'][$purchase->status] ?? $purchase->status,
            Num::amount($purchase->ht),
            Num::amount($purchase->vat),
            ['text' => Num::amount($purchase->ttc), 'bold' => true],
            $purchase->items_count . ' art. (' . Num::qty($purchase->items_qty) . ' u.)',
        ]);

        return ReportPdf::make('reports.purchases-journal', [
            'company' => $company,
            'totals' => $totals,
            'startDate' => $startDate,
            'endDate' => $endDate,
            'lists' => [new ReportList('Achats (montants en ' . Num::currency($company->currency) . ')', [
                ['label' => 'Date', 'width' => 10],
                ['label' => 'N° achat', 'width' => 14],
                ['label' => 'Fournisseur', 'width' => 22],
                ['label' => 'Statut', 'width' => 10],
                ['label' => 'HT', 'width' => 12, 'align' => 'right'],
                ['label' => 'TVA', 'width' => 11, 'align' => 'right'],
                ['label' => 'TTC', 'width' => 12, 'align' => 'right'],
                ['label' => 'Articles', 'width' => 14, 'align' => 'right'],
            ], $rows, [
                'TOTAUX', '', '', '',
                Num::amount($totals['total_ht']), Num::amount($totals['total_tva']), Num::amount($totals['total_ttc']), '',
            ], 'Aucun achat sur cette période.')],
        ])->download('journal-achats-' . $startDate . '-' . $endDate . '.pdf');
    }

    /**
     * Rapport de TVA détaillé par taux
     */
    public function vatReport(Request $request, $companyId = null)
    {
        $company = $this->company($request, $companyId);
        [$startDate, $endDate] = $this->period($request);

        return ReportPdf::make('reports.vat-report', self::vatReportData($company, $startDate, $endDate))
            ->download('rapport-tva-' . $startDate . '-' . $endDate . '.pdf');
    }

    /** Données du rapport TVA, nettes des avoirs et des remises globales (aussi pour « Rapports & TVA »). */
    public static function vatReportData(Company $company, string $startDate, string $endDate): array
    {
        $report = new ActivityReportService($company->id, $startDate, $endDate);
        $sales = $report->salesTotals();
        $purchases = $report->purchasesTotals();

        return [
            'company' => $company,
            'startDate' => $startDate,
            'endDate' => $endDate,
            'report' => [
                'vat_collected' => $sales['total_tva'],
                'vat_deductible' => $purchases['total_tva'],
                'vat_to_pay' => $sales['total_tva'] - $purchases['total_tva'],
                'sales_ht' => $sales['total_ht'],
                'purchases_ht' => $purchases['total_ht'],
            ],
            'collected' => $report->vatCollected(),
            'deductible' => $report->vatDeductible(),
        ];
    }

    /**
     * Classement des vendeurs sur une période (PDF).
     */
    public function sellersRanking(Request $request, $companyId = null)
    {
        $company = $this->company($request, $companyId, 'company');
        $data = SellersRanking::buildData($company->id, $request->query('start_date'), $request->query('end_date'));

        return ReportPdf::make('reports.sellers-ranking', $data + ['company' => $company, 'currency' => $company->currency])
            ->download('classement-vendeurs-' . $data['start']->toDateString() . '-' . $data['end']->toDateString() . '.pdf');
    }

    /**
     * Export PDF du classement des clients sur une période.
     */
    public function customersRanking(Request $request, $companyId = null)
    {
        $company = $this->company($request, $companyId, 'company');
        $data = CustomersRanking::buildData($company->id, $request->query('start_date'), $request->query('end_date'));

        return ReportPdf::make('reports.customers-ranking', $data + ['company' => $company, 'currency' => $company->currency])
            ->download('classement-clients-' . $data['start']->toDateString() . '-' . $data['end']->toDateString() . '.pdf');
    }

    /**
     * Rapport de rentabilité des ventes (bénéfice brut sur une période).
     *
     * Bénéfice brut = prix de vente réel (HT, après remise globale) − coût d'achat
     * (prix d'achat HT du produit), sans les dépenses. Le coût provient du produit
     * (aucun coût figé n'est stocké par ligne de vente) : c'est une estimation au
     * prix d'achat courant.
     */
    public function profitReport(Request $request, $companyId = null)
    {
        $company = $this->company($request, $companyId);
        [$startDate, $endDate] = $this->period($request);

        $report = new ActivityReportService($company->id, $startDate, $endDate);

        // Produits entièrement annulés par des avoirs : rien à afficher
        $all = collect($report->profitByProduct());
        $products = $all->filter(fn ($p) => abs($p['qty']) > 0.0001 || abs($p['revenue']) >= 1)->values();
        $lossProducts = $products->filter(fn ($p) => $p['profit'] < 0)->sortBy('profit')->values();

        // Le CA est celui des factures, comme dans la synthèse et le journal des ventes
        $sales = $report->salesTotals();
        $salesCount = $sales['count'];
        $revenue = $sales['total_ht'];
        $cost = round($all->sum('cost'));
        $profit = $revenue - $cost;

        $totals = [
            'sales_count' => $salesCount,
            'qty' => (float) $all->sum('qty'),
            'revenue' => round($revenue),                       // CA HT net de remise
            'gross' => round($all->sum('gross')),               // CA HT avant remise
            'discount' => round($all->sum('gross') - $all->sum('revenue')), // remises accordées (HT)
            'cost' => round($cost),
            'profit' => round($profit),
            'taux_marge' => self::rate($profit, $cost),         // bénéfice / coût d'achat
            'taux_marque' => self::rate($profit, $revenue),     // bénéfice / prix de vente
            'avg_basket' => $salesCount > 0 ? round($revenue / $salesCount) : 0,
        ];

        $columns = [
            ['label' => 'Produit', 'width' => 30],
            ['label' => 'Qté', 'width' => 9, 'align' => 'right'],
            ['label' => 'CA HT net', 'width' => 13, 'align' => 'right'],
            ['label' => 'Coût HT', 'width' => 13, 'align' => 'right'],
            ['label' => 'Bénéfice brut', 'width' => 13, 'align' => 'right'],
            ['label' => 'Taux de marge', 'width' => 11, 'align' => 'right'],
            ['label' => 'Taux de marque', 'width' => 11, 'align' => 'right'],
        ];
        $row = function (array $p) {
            $tone = $p['profit'] >= 0 ? 'pos' : 'neg';

            return [
                $p['name'] . ($p['no_cost'] ? ' *' : ''),
                Num::qty($p['qty']),
                Num::amount($p['revenue']),
                Num::amount($p['cost']),
                ['text' => Num::amount($p['profit']), 'tone' => $tone, 'bold' => true],
                $p['no_cost'] ? '—' : Num::percent(self::rate($p['profit'], $p['cost'])),
                Num::percent(self::rate($p['profit'], $p['revenue'])),
            ];
        };

        $lists = [new ReportList('Rentabilité par produit (' . $products->count() . ')', $columns, $products->map($row), [
            'TOTAL', Num::qty($totals['qty']), Num::amount($revenue), Num::amount($cost), Num::amount($profit),
            Num::percent($totals['taux_marge']), Num::percent($totals['taux_marque']),
        ], 'Aucune vente sur la période.')];

        if ($lossProducts->isNotEmpty()) {
            $lists[] = new ReportList('Produits vendus à perte (' . $lossProducts->count() . ')', $columns, $lossProducts->map($row), danger: true);
        }

        return ReportPdf::make('reports.sales-profit', [
            'company' => $company,
            'totals' => $totals,
            'missingCost' => $products->contains('no_cost', true),
            'startDate' => $startDate,
            'endDate' => $endDate,
            'lists' => $lists,
        ])->download('rapport-benefices-' . $startDate . '-' . $endDate . '.pdf');
    }

    private static function rate(float $part, float $whole): float
    {
        return $whole > 0 ? round($part / $whole * 100, 1) : 0.0;
    }

    private function company(Request $request, $companyId, string $key = 'company_id'): Company
    {
        $companyId = $companyId ?? $request->query($key) ?? Filament::getTenant()?->id;

        if (! $companyId) {
            abort(400, 'Company ID required');
        }

        return Company::findOrFail($companyId);
    }

    /**
     * Période demandée (Y-m-d) ; par défaut, du début du mois à aujourd'hui, à l'heure locale.
     *
     * @return array{0: string, 1: string}
     */
    private function period(Request $request, ?Carbon $defaultStart = null): array
    {
        return array_map(
            fn (Carbon $day) => $day->toDateString(),
            DateHelper::days($request->query('start_date'), $request->query('end_date'), $defaultStart),
        );
    }
}
