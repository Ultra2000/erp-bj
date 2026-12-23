<?php

namespace App\Services;

use App\Models\Expense;
use App\Models\Purchase;
use App\Models\Sale;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Source unique des chiffres des rapports (ventes, achats, dépenses, TVA).
 *
 * Règles communes à tous les rapports :
 *  - un avoir est stocké avec des montants positifs : il se DÉDUIT des ventes ;
 *  - la remise globale s'applique aussi au détail par taux de TVA ;
 *  - tous les modes de paiement comptent dans le total des ventes.
 */
class ActivityReportService
{
    /** Statuts d'achat pris en compte dans les rapports. */
    public const PURCHASE_STATUSES = ['completed', 'received', 'paid'];

    private string $from;

    private string $to;

    /**
     * @param string $startDate Y-m-d
     * @param string $endDate   Y-m-d (jour inclus)
     */
    public function __construct(
        private int $companyId,
        private string $startDate,
        private string $endDate,
    ) {
        $this->from = $startDate . ' 00:00:00';
        $this->to = $endDate . ' 23:59:59';
    }

    /** Factures ET avoirs terminés de la période. */
    public function sales(): Builder
    {
        return Sale::withoutGlobalScopes()
            ->where('sales.company_id', $this->companyId)
            ->where('sales.status', 'completed')
            ->whereBetween('sales.created_at', [$this->from, $this->to]);
    }

    public function purchases(): Builder
    {
        return Purchase::withoutGlobalScopes()
            ->where('purchases.company_id', $this->companyId)
            ->whereIn('purchases.status', self::PURCHASE_STATUSES)
            ->whereBetween('purchases.created_at', [$this->from, $this->to]);
    }

    public function expenses(): Builder
    {
        return Expense::withoutGlobalScopes()
            ->where('company_id', $this->companyId)
            ->whereDate('spent_at', '>=', $this->startDate)
            ->whereDate('spent_at', '<=', $this->endDate);
    }

    /** Ventes nettes des avoirs. */
    public function salesTotals(): array
    {
        $isCredit = Sale::isCreditNoteSql();

        $row = $this->sales()->toBase()->selectRaw("
            SUM(CASE WHEN {$isCredit} THEN 0 ELSE 1 END) as invoices,
            SUM(CASE WHEN {$isCredit} THEN 1 ELSE 0 END) as credit_notes,
            SUM(CASE WHEN {$isCredit} THEN ABS(sales.total) ELSE 0 END) as credit_notes_ttc,
            SUM(" . Sale::signedSql('sales.total') . ') as total_ttc,
            SUM(' . Sale::signedSql('COALESCE(sales.total_ht, sales.total)') . ') as total_ht,
            SUM(' . Sale::signedSql('sales.total_vat') . ') as total_tva,
            SUM(' . Sale::signedSql('sales.aib_amount') . ') as total_aib
        ')->first();

        return [
            'count' => (int) $row->invoices,
            'credit_notes_count' => (int) $row->credit_notes,
            'credit_notes_ttc' => (float) $row->credit_notes_ttc,
            'total_ttc' => (float) $row->total_ttc,
            'total_ht' => (float) $row->total_ht,
            'total_tva' => (float) $row->total_tva,
            'total_aib' => (float) $row->total_aib,
        ];
    }

    public function purchasesTotals(): array
    {
        $row = $this->purchases()->toBase()->selectRaw('
            COUNT(*) as count,
            SUM(total) as total_ttc,
            SUM(COALESCE(total_ht, total)) as total_ht,
            SUM(COALESCE(total_vat, 0)) as total_tva
        ')->first();

        return [
            'count' => (int) $row->count,
            'total_ttc' => (float) $row->total_ttc,
            'total_ht' => (float) $row->total_ht,
            'total_tva' => (float) $row->total_tva,
        ];
    }

    public function expensesTotal(): float
    {
        return (float) $this->expenses()->sum('amount');
    }

    /** Ventes nettes par mode de paiement (les deux codes Mobile Money sont regroupés). */
    public function salesByPayment(): Collection
    {
        return $this->sales()->toBase()
            ->selectRaw('sales.payment_method, SUM(CASE WHEN ' . Sale::isCreditNoteSql() . ' THEN 0 ELSE 1 END) as count, SUM(' . Sale::signedSql('sales.total') . ') as total')
            ->groupBy('sales.payment_method')
            ->get()
            ->groupBy(fn ($row) => $row->payment_method === 'mobile' ? 'mobile_money' : (string) $row->payment_method)
            ->map(fn (Collection $rows, string $method) => (object) [
                'payment_method' => $method,
                'label' => Sale::paymentMethodLabel($method),
                'count' => (int) $rows->sum('count'),
                'total' => (float) $rows->sum('total'),
            ])
            ->sortByDesc('total')
            ->values();
    }

    /**
     * Ventes, achats et dépenses mois par mois (TTC).
     *
     * @return array<string, array{year:int, month:int, sales_count:int, sales_total:float, purchases_count:int, purchases_total:float, expenses_total:float}>
     */
    public function byMonth(): array
    {
        $months = [];
        $add = function ($rows, array $map) use (&$months) {
            foreach ($rows as $row) {
                $months[$row->ym] ??= [
                    'year' => (int) substr($row->ym, 0, 4),
                    'month' => (int) substr($row->ym, 5, 2),
                    'sales_count' => 0, 'sales_total' => 0.0,
                    'purchases_count' => 0, 'purchases_total' => 0.0,
                    'expenses_total' => 0.0,
                ];
                foreach ($map as $key => $column) {
                    $months[$row->ym][$key] = str_ends_with($key, '_count') ? (int) $row->$column : (float) $row->$column;
                }
            }
        };

        $add($this->sales()->toBase()
            ->selectRaw($this->yearMonthSql('sales.created_at') . ' as ym, SUM(CASE WHEN ' . Sale::isCreditNoteSql() . ' THEN 0 ELSE 1 END) as count, SUM(' . Sale::signedSql('sales.total') . ') as total')
            ->groupBy('ym')->get(), ['sales_count' => 'count', 'sales_total' => 'total']);

        $add($this->purchases()->toBase()
            ->selectRaw($this->yearMonthSql('purchases.created_at') . ' as ym, COUNT(*) as count, SUM(total) as total')
            ->groupBy('ym')->get(), ['purchases_count' => 'count', 'purchases_total' => 'total']);

        $add($this->expenses()->toBase()
            ->selectRaw($this->yearMonthSql('spent_at') . ' as ym, SUM(amount) as total')
            ->groupBy('ym')->get(), ['expenses_total' => 'total']);

        ksort($months);

        return $months;
    }

    /** Meilleurs clients, avoirs déduits. */
    public function topCustomers(int $limit = 10): Collection
    {
        return $this->sales()->toBase()
            ->join('customers', 'sales.customer_id', '=', 'customers.id')
            ->selectRaw('customers.name, SUM(CASE WHEN ' . Sale::isCreditNoteSql() . ' THEN 0 ELSE 1 END) as orders_count, SUM(' . Sale::signedSql('sales.total') . ') as total_amount')
            ->groupBy('customers.id', 'customers.name')
            ->orderByDesc('total_amount')
            ->limit($limit)
            ->get()
            ->filter(fn ($row) => $row->total_amount > 0)
            ->values();
    }

    public function topSuppliers(int $limit = 10): Collection
    {
        return $this->purchases()->toBase()
            ->join('suppliers', 'purchases.supplier_id', '=', 'suppliers.id')
            ->selectRaw('suppliers.name, COUNT(*) as orders_count, SUM(purchases.total) as total_amount')
            ->groupBy('suppliers.id', 'suppliers.name')
            ->orderByDesc('total_amount')
            ->limit($limit)
            ->get();
    }

    /**
     * TVA collectée par taux et catégorie, remise globale et avoirs déduits.
     *
     * @return array<int, array{rate:float, category:string, base:float, amount:float}>
     */
    public function vatCollected(): array
    {
        $category = "COALESCE(sale_items.vat_category, 'S')";

        $rows = $this->sales()->toBase()
            ->join('sale_items', 'sale_items.sale_id', '=', 'sales.id')
            ->selectRaw("sale_items.vat_rate as rate, {$category} as category,
                SUM(" . Sale::signedSql('sale_items.total_price_ht * ' . $this->discountSql('sales')) . ') as base,
                SUM(' . Sale::signedSql('sale_items.vat_amount * ' . $this->discountSql('sales')) . ') as amount')
            ->groupBy('sale_items.vat_rate', DB::raw($category))
            ->orderByDesc('sale_items.vat_rate')
            ->get();

        $totals = $this->salesTotals();

        return $this->roundedRows($rows, $totals['total_ht'], $totals['total_tva'], $totals['count'] + $totals['credit_notes_count']);
    }

    /** TVA déductible par taux, remise globale déduite. */
    public function vatDeductible(): array
    {
        $rows = $this->purchases()->toBase()
            ->join('purchase_items', 'purchase_items.purchase_id', '=', 'purchases.id')
            ->selectRaw('purchase_items.vat_rate as rate,
                SUM(purchase_items.total_price_ht * ' . $this->discountSql('purchases') . ') as base,
                SUM(purchase_items.vat_amount * ' . $this->discountSql('purchases') . ') as amount')
            ->groupBy('purchase_items.vat_rate')
            ->orderByDesc('purchase_items.vat_rate')
            ->get();

        $totals = $this->purchasesTotals();

        return $this->roundedRows($rows, $totals['total_ht'], $totals['total_tva'], $totals['count']);
    }

    private function discountSql(string $table): string
    {
        return "(1 - COALESCE({$table}.discount_percent, 0) / 100.0)";
    }

    private function yearMonthSql(string $column): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "strftime('%Y-%m', {$column})"
            : "DATE_FORMAT({$column}, '%Y-%m')";
    }

    /**
     * Arrondit au franc. Chaque facture est arrondie séparément : le détail peut
     * donc différer du total d'un franc au plus par facture. Cet écart d'arrondi
     * (et lui seul) est porté sur la plus grosse ligne pour que détail = total.
     */
    private function roundedRows(Collection $rows, float $totalHt, float $totalVat, int $documents): array
    {
        $result = $rows->map(fn ($row) => [
            'rate' => (float) $row->rate,
            'category' => $row->category ?? 'S',
            'base' => round((float) $row->base),
            'amount' => round((float) $row->amount),
        ])->all();

        foreach (['base' => $totalHt, 'amount' => $totalVat] as $key => $total) {
            $values = array_map('abs', array_column($result, $key));
            $gap = $total - array_sum(array_column($result, $key));

            if ($values !== [] && $gap != 0.0 && abs($gap) <= $documents + count($values)) {
                $result[array_search(max($values), $values)][$key] += $gap;
            }
        }

        return $result;
    }
}
