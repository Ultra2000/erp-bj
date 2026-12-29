<?php

namespace App\Http\Controllers;

use App\Models\CashSession;
use App\Models\Sale;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Support\Pdf\ReportPdf;

class CashReportController extends Controller
{
    /**
     * Récupérer les données du rapport de session
     */
    public function getSessionReport(Request $request)
    {
        $sessionId = $request->query('session_id');
        $companyId = $request->header('X-Company-Id');

        if (!$companyId) {
            return response()->json(['error' => 'Company ID required'], 400);
        }

        // Si pas de session_id, récupérer la session ouverte
        if (!$sessionId) {
            $session = CashSession::where('company_id', $companyId)
                ->where('user_id', auth()->id())
                ->whereNull('closed_at')
                ->first();
        } else {
            $session = CashSession::where('company_id', $companyId)
                ->where('id', $sessionId)
                ->first();
        }

        if (!$session) {
            return response()->json(['error' => 'Session not found'], 404);
        }

        // Clôture aveugle : pas de montants avant le comptage
        if ($session->amountsHiddenFrom(auth()->user())) {
            return response()->json(['error' => 'Rapport disponible après la clôture de la caisse'], 403);
        }

        $session->recalculate();

        // Récupérer les ventes détaillées
        $sales = Sale::withoutGlobalScopes()
            ->with(['items.product', 'customer', 'payments'])
            ->countedIn($session)
            ->orderBy('created_at', 'desc')
            ->get();

        // Encaissements (paiements sur factures d'autres sessions)
        $collectionPayments = $session->getCollectionPayments($sales->pluck('id')->toArray());
        $collectionPaymentsWithSale = $collectionPayments;

        // Statistiques par mode de paiement (depuis la table payments pour tout inclure)
        $allPayments = $session->getCountedPayments();
        $creditedIds = $session->creditedSaleIds();

        $totalSalesAmount = floatval($session->total_sales);

        $getPaymentStat = function ($method) use ($allPayments, $creditedIds, $totalSalesAmount) {
            $methodPayments = $allPayments->where('payment_method', $method);
            $count = $methodPayments->where('amount', '>', 0)->whereNotIn('payable_id', $creditedIds)->count();
            $total = floatval($methodPayments->sum('amount'));
            $percentage = $totalSalesAmount > 0 ? ($total / $totalSalesAmount) * 100 : 0;
            return [
                'count' => $count,
                'total' => $total,
                'percentage' => round($percentage, 1),
            ];
        };

        // Produits les plus vendus, sans les ventes annulées par un avoir
        $topProducts = $this->topProducts($sales->except($creditedIds->all()));

        $isSqlite = DB::connection()->getDriverName() === 'sqlite';
        $hourSql = $isSqlite ? "strftime('%H', created_at)" : "HOUR(created_at)";

        // Ventes par heure
        $salesByHour = Sale::withoutGlobalScopes()
            ->countedIn($session)
            ->whereNotIn('id', $creditedIds)
            ->select(
                DB::raw("$hourSql as hour"),
                DB::raw('COUNT(*) as count'),
                DB::raw('SUM(total) as total')
            )
            ->groupBy(DB::raw($hourSql))
            ->orderBy('hour')
            ->get();

        return response()->json([
            'success' => true,
            'session' => [
                'id' => $session->id,
                'opened_at' => $session->opened_at->toISOString(),
                'closed_at' => $session->closed_at ? $session->closed_at->toISOString() : null,
                'opening_amount' => floatval($session->opening_amount),
                'closing_amount' => floatval($session->closing_amount),
                'expected_amount' => floatval($session->expected_amount),
                'difference' => floatval($session->difference ?? 0),
                'total_sales' => floatval($session->total_sales),
                'total_cash' => floatval($session->total_cash),
                'total_card' => floatval($session->total_card),
                'total_mobile' => floatval($session->total_mobile),
                'total_other' => floatval($session->total_other ?? 0),
                'sales_count' => $session->sales_count,
                'user' => $session->user->name ?? 'N/A',
                'status' => $session->closed_at ? 'closed' : 'open',
            ],
            'summary' => [
                'total_sales' => floatval($session->total_sales),
                'sales_count' => $session->sales_count,
                'average_sale' => $session->sales_count > 0 ? round($session->total_sales / $session->sales_count, 2) : 0,
                'cash_in_drawer' => floatval($session->opening_amount) + floatval($session->total_cash),
            ],
            'payment_stats' => [
                'cash' => $getPaymentStat('cash'),
                'card' => $getPaymentStat('card'),
                'mobile' => $getPaymentStat('mobile'),
                'mixed' => $getPaymentStat('mixed'),
            ],
            'top_products' => $topProducts->map(function ($product) {
                return [
                    'name' => $product->name,
                    'quantity' => intval($product->total_quantity),
                    'total' => floatval($product->total_amount),
                ];
            }),
            'sales_by_hour' => $salesByHour,
            'sales' => $sales->map(function ($sale) use ($creditedIds) {
                return [
                    'id' => $sale->id,
                    'invoice_number' => $sale->invoice_number,
                    'total' => floatval($sale->total),
                    'credited' => $creditedIds->contains($sale->id),
                    'payment_method' => $sale->payment_method,
                    'payment_label' => $sale->payment_label,
                    'items_count' => $sale->items->sum('quantity'),
                    'created_at' => $sale->created_at->toISOString(),
                ];
            }),
            'refunds_total' => abs((float) $session->getRefundPayments()->sum('amount')),
            'collections' => $collectionPaymentsWithSale->map(function ($payment) {
                $sale = $payment->payable;
                return [
                    'id' => $payment->id,
                    'invoice_number' => $sale?->invoice_number ?? '-',
                    'customer_name' => $sale?->customer?->name ?? 'Client comptoir',
                    'amount' => floatval($payment->amount),
                    'payment_method' => $payment->payment_method,
                    'payment_label' => Sale::paymentMethodLabel($payment->payment_method),
                    'created_at' => $payment->created_at->toISOString(),
                ];
            })->values(),
        ]);
    }

    /** Dix produits les plus vendus parmi ces ventes. */
    private function topProducts(Collection $sales): \Illuminate\Support\Collection
    {
        return DB::table('sale_items')
            ->join('products', 'sale_items.product_id', '=', 'products.id')
            ->whereIn('sale_items.sale_id', $sales->modelKeys())
            ->select(
                'products.name',
                DB::raw('SUM(sale_items.quantity) as total_quantity'),
                DB::raw('SUM(sale_items.total_price) as total_amount')
            )
            ->groupBy('products.id', 'products.name')
            ->orderByDesc('total_quantity')
            ->limit(10)
            ->get();
    }

    /**
     * Exporter le rapport en PDF
     */
    public function exportPdf(Request $request, $sessionId)
    {
        $companyId = $request->header('X-Company-Id') ?? $request->query('company_id');

        $session = CashSession::with('user')
            ->where('id', $sessionId)
            ->where('company_id', $companyId)
            ->firstOrFail();

        if ($session->amountsHiddenFrom(auth()->user())) {
            abort(403, 'Rapport disponible après la clôture de la caisse.');
        }

        $session->recalculate();

        // Récupérer les ventes
        $sales = Sale::withoutGlobalScopes()
            ->with(['items.product', 'payments'])
            ->countedIn($session)
            ->orderBy('created_at')
            ->get();

        // Encaissements
        $collectionPayments = $session->getCollectionPayments($sales->pluck('id')->toArray());

        // Stats par paiement (depuis payments pour inclure encaissements)
        $allPayments = $session->getCountedPayments();
        $creditedIds = $session->creditedSaleIds();
        $paymentStats = $allPayments->groupBy('payment_method')->map(function ($group, $method) use ($creditedIds) {
            return (object) [
                'payment_method' => $method,
                'count' => $group->where('amount', '>', 0)->whereNotIn('payable_id', $creditedIds)->count(),
                'total' => $group->sum('amount'),
            ];
        });

        // Top produits, sans les ventes annulées par un avoir
        $topProducts = $this->topProducts($sales->except($creditedIds->all()));

        $company = \App\Models\Company::find($companyId);

        $pdf = ReportPdf::make('reports.cash-session', [
            'session' => $session,
            'sales' => $sales,
            'creditedIds' => $creditedIds->intersect($sales->modelKeys()),
            'collections' => $collectionPayments,
            'refunds' => $session->getRefundPayments(),
            'paymentStats' => $paymentStats,
            'topProducts' => $topProducts,
            'company' => $company,
        ]);

        $filename = 'rapport-caisse-' . $session->opened_at->format('Y-m-d') . '.pdf';

        return $pdf->download($filename);
    }

    /**
     * Exporter le rapport en Excel/CSV
     */
    public function exportExcel(Request $request, $sessionId)
    {
        $companyId = $request->header('X-Company-Id') ?? $request->query('company_id');

        $session = CashSession::with('user')
            ->where('id', $sessionId)
            ->where('company_id', $companyId)
            ->firstOrFail();

        if ($session->amountsHiddenFrom(auth()->user())) {
            abort(403, 'Rapport disponible après la clôture de la caisse.');
        }

        $session->recalculate();

        // Récupérer les ventes avec détails
        $sales = Sale::withoutGlobalScopes()
            ->with(['items.product', 'payments'])
            ->countedIn($session)
            ->orderBy('created_at')
            ->get();

        // Encaissements
        $collectionPayments = $session->getCollectionPayments($sales->pluck('id')->toArray());

        $refunds = $session->getRefundPayments();
        $creditedIds = $session->creditedSaleIds();

        // Créer le CSV
        $filename = 'rapport-caisse-' . \App\Support\DateHelper::fmt($session->opened_at, 'Y-m-d') . '.csv';

        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"$filename\"",
        ];

        $callback = function () use ($session, $sales, $collectionPayments, $refunds, $creditedIds) {
            $file = fopen('php://output', 'w');
            
            // BOM UTF-8 pour Excel
            fprintf($file, chr(0xEF) . chr(0xBB) . chr(0xBF));

            // En-tête du rapport
            fputcsv($file, ['RAPPORT DE CAISSE'], ';');
            fputcsv($file, [''], ';');
            fputcsv($file, ['Caissier', $session->user->name ?? 'N/A'], ';');
            fputcsv($file, ['Ouverture', \App\Support\DateHelper::fmt($session->opened_at, 'd/m/Y H:i')], ';');
            fputcsv($file, ['Fermeture', $session->closed_at ? \App\Support\DateHelper::fmt($session->closed_at, 'd/m/Y H:i') : 'En cours'], ';');
            fputcsv($file, [''], ';');

            // Résumé financier
            fputcsv($file, ['RÉSUMÉ FINANCIER'], ';');
            fputcsv($file, ['Fond de caisse', number_format($session->opening_amount, 2, ',', ' ') . ' FCFA'], ';');
            fputcsv($file, ['Total ventes', number_format($session->total_sales, 2, ',', ' ') . ' FCFA'], ';');
            fputcsv($file, ['Ventes espèces', number_format($session->total_cash, 2, ',', ' ') . ' FCFA'], ';');
            if ($refunds->isNotEmpty()) {
                fputcsv($file, ['dont espèces rendues (avoirs)', number_format($refunds->where('payment_method', 'cash')->sum('amount'), 2, ',', ' ') . ' FCFA'], ';');
            }
            fputcsv($file, ['Ventes carte', number_format($session->total_card, 2, ',', ' ') . ' FCFA'], ';');
            fputcsv($file, ['Ventes mobile', number_format($session->total_mobile, 2, ',', ' ') . ' FCFA'], ';');
            fputcsv($file, ['Attendu en caisse', number_format($session->expected_amount, 2, ',', ' ') . ' FCFA'], ';');
            if ($session->closing_amount !== null) {
                fputcsv($file, ['Montant compté', number_format($session->closing_amount, 2, ',', ' ') . ' FCFA'], ';');
                fputcsv($file, ['Différence', number_format($session->difference, 2, ',', ' ') . ' FCFA'], ';');
            }
            fputcsv($file, ['Nombre de tickets', $session->sales_count], ';');
            fputcsv($file, [''], ';');

            // Liste des ventes
            fputcsv($file, ['DÉTAIL DES VENTES'], ';');
            fputcsv($file, ['N° Ticket', 'Heure', 'Mode paiement', 'Articles', 'Total'], ';');

            foreach ($sales as $sale) {
                fputcsv($file, [
                    $sale->invoice_number . ($creditedIds->contains($sale->id) ? ' (annulée par avoir)' : ''),
                    \App\Support\DateHelper::fmt($sale->created_at, 'H:i'),
                    $sale->payment_label,
                    $sale->items->sum('quantity'),
                    number_format($sale->total, 2, ',', ' ') . ' FCFA',
                ], ';');
            }

            fputcsv($file, [''], ';');

            // Détail par vente avec produits
            fputcsv($file, ['DÉTAIL PAR TICKET'], ';');
            foreach ($sales as $sale) {
                fputcsv($file, ['Ticket ' . $sale->invoice_number . ($creditedIds->contains($sale->id) ? ' (annulée par avoir)' : '') . ' - ' . \App\Support\DateHelper::fmt($sale->created_at, 'H:i')], ';');
                fputcsv($file, ['Produit', 'Qté', 'Prix unit.', 'Total'], ';');
                foreach ($sale->items as $item) {
                    fputcsv($file, [
                        $item->product->name ?? 'Produit supprimé',
                        $item->quantity,
                        number_format($item->unit_price, 2, ',', ' ') . ' FCFA',
                        number_format($item->total_price, 2, ',', ' ') . ' FCFA',
                    ], ';');
                }
                fputcsv($file, ['', '', 'Total:', number_format($sale->total, 2, ',', ' ') . ' FCFA'], ';');
                fputcsv($file, [''], ';');
            }

            // Encaissements
            if ($collectionPayments->isNotEmpty()) {
                fputcsv($file, [''], ';');
                fputcsv($file, ['ENCAISSEMENTS FACTURES'], ';');
                fputcsv($file, ['N° Facture', 'Client', 'Heure', 'Mode paiement', 'Montant'], ';');
                foreach ($collectionPayments as $payment) {
                    $sale = $payment->payable;
                    fputcsv($file, [
                        $sale?->invoice_number ?? '-',
                        $sale?->customer?->name ?? 'Client comptoir',
                        \App\Support\DateHelper::fmt($payment->created_at, 'H:i'),
                        Sale::paymentMethodLabel($payment->payment_method),
                        number_format($payment->amount, 2, ',', ' ') . ' FCFA',
                    ], ';');
                }
                fputcsv($file, ['', '', '', 'Total encaissements:', number_format($collectionPayments->sum('amount'), 2, ',', ' ') . ' FCFA'], ';');
            }

            // Remboursements
            if ($refunds->isNotEmpty()) {
                fputcsv($file, [''], ';');
                fputcsv($file, ['REMBOURSEMENTS (AVOIRS)'], ';');
                fputcsv($file, ['N° Avoir', 'Client', 'Heure', 'Mode paiement', 'Montant'], ';');
                foreach ($refunds as $payment) {
                    fputcsv($file, [
                        $payment->payable?->invoice_number ?? '-',
                        $payment->payable?->customer?->name ?? 'Client comptoir',
                        \App\Support\DateHelper::fmt($payment->created_at, 'H:i'),
                        Sale::paymentMethodLabel($payment->payment_method),
                        number_format($payment->amount, 2, ',', ' ') . ' FCFA',
                    ], ';');
                }
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Historique des sessions de caisse
     */
    public function getSessionHistory(Request $request)
    {
        $companyId = $request->header('X-Company-Id');

        if (!$companyId) {
            return response()->json(['error' => 'Company ID required'], 400);
        }

        $sessions = CashSession::with('user')
            ->where('company_id', $companyId)
            ->orderByDesc('opened_at')
            ->limit(30)
            ->get()
            ->map(function ($session) {
                $hidden = $session->amountsHiddenFrom(auth()->user());

                return [
                    'id' => $session->id,
                    'user' => $session->user->name ?? 'N/A',
                    'opened_at' => \App\Support\DateHelper::fmt($session->opened_at, 'd/m/Y H:i'),
                    'closed_at' => $session->closed_at ? \App\Support\DateHelper::fmt($session->closed_at, 'd/m/Y H:i') : null,
                    'total_sales' => $hidden ? null : floatval($session->total_sales),
                    'sales_count' => $session->sales_count,
                    'difference' => floatval($session->difference ?? 0),
                    'status' => $session->closed_at ? 'closed' : 'open',
                ];
            });

        return response()->json($sessions);
    }
}
