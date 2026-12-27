<?php

namespace App\Http\Controllers;

use App\Filament\Pages\TontineOverview;
use App\Filament\Pages\TontineReports;
use App\Models\Company;
use App\Models\Customer;
use App\Models\SavingsTransaction;
use App\Support\DateHelper;
use App\Support\Num;
use App\Support\Pdf\ReportList;
use App\Support\Pdf\ReportPdf;
use App\Support\Reports;
use App\Support\SavingsStatement;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class TontineReportController extends Controller
{
    public function export(Request $request, $company = null)
    {
        $companyId = $company ?? $request->query('company') ?? Filament::getTenant()?->id;

        if (! $companyId) {
            abort(400, 'Company ID required');
        }

        $companyModel = Company::findOrFail($companyId);
        if ($companyModel) {
            Filament::setTenant($companyModel);
        }

        $data = TontineOverview::buildData((int) $companyId, $request->query('from'), $request->query('until'));

        $pdf = ReportPdf::make('reports.tontine', array_merge($data, [
            'company' => $companyModel,
            'currency' => $companyModel->currency ?? 'FCFA',
            'generatedAt' => now(),
        ]));

        return $pdf->download('tontine-' . now()->format('Y-m-d') . '.pdf');
    }

    /**
     * Relevé de compte d'épargne d'un client sur une période (solde d'ouverture,
     * mouvements avec solde cumulé, totaux, solde de clôture).
     */
    public function statement(Request $request, int $customer)
    {
        $cust = Customer::withoutGlobalScopes()->findOrFail($customer);
        abort_unless(Reports::canViewStatement($cust), 403, 'Votre rôle ne donne pas accès à ce relevé.');

        $company = Company::find($cust->company_id);

        $start = $request->query('start')
            ? Carbon::parse($request->query('start'))->startOfDay()
            : now()->startOfYear();
        $end = $request->query('end')
            ? Carbon::parse($request->query('end'))->endOfDay()
            : now()->endOfDay();

        $pdf = ReportPdf::make('reports.savings-statement', SavingsStatement::build($cust, $start, $end) + [
            'company' => $company,
            'customer' => $cust,
            'start' => $start,
            'end' => $end,
            'currency' => $company->currency ?? 'FCFA',
            'generatedAt' => now(),
        ]);

        return $pdf->stream('releve-epargne-' . $cust->id . '-' . now()->format('Y-m-d') . '.pdf');
    }

    /**
     * Export PDF des mouvements d'épargne d'une entreprise sur une période
     * (tous clients), filtrable par type.
     */
    public function movements(Request $request, $company = null)
    {
        $companyId = $company ?? $request->query('company') ?? Filament::getTenant()?->id;

        if (! $companyId) {
            abort(400, 'Company ID required');
        }

        $companyModel = Company::findOrFail($companyId);

        $user = auth()->user();
        if (! $user->is_super_admin && ! $user->companies()->where('companies.id', $companyModel->id)->exists()) {
            abort(403);
        }

        $from = $request->query('from')
            ? Carbon::parse($request->query('from'))->startOfDay()
            : now()->startOfMonth();
        $until = $request->query('until')
            ? Carbon::parse($request->query('until'))->endOfDay()
            : now()->endOfDay();
        $type = $request->query('type');

        $movements = SavingsTransaction::withoutGlobalScopes()
            ->where('company_id', $companyModel->id)
            ->whereBetween('created_at', [$from, $until])
            ->when($type, fn ($q) => $q->where('type', $type))
            ->with(['customer:id,name', 'createdBy:id,name'])
            ->orderByDesc('id')
            ->get();

        // Un mouvement annulé reste dans la liste, mais ne compte pas.
        $sumType = fn (string $t) => (int) abs((int) $movements->where('type', $t)->whereNull('reversed_at')->sum('amount'));

        $pdf = ReportPdf::make('reports.savings-movements', [
            'company' => $companyModel,
            'lists' => [new ReportList('Détail', [
                ['label' => 'Date', 'width' => 15],
                ['label' => 'Client', 'width' => 24],
                ['label' => 'Opération', 'width' => 18],
                ['label' => 'Montant', 'width' => 14, 'align' => 'right'],
                ['label' => 'Solde après', 'width' => 14, 'align' => 'right'],
                ['label' => 'Opérateur', 'width' => 15],
            ], $movements->map(fn (SavingsTransaction $t) => [
                DateHelper::fmt($t->created_at, 'd/m/Y H:i'),
                $t->customer?->name ?? '—',
                $t->history_label,
                [
                    'text' => ($t->amount >= 0 ? '+' : '') . Num::amount($t->amount),
                    'tone' => $t->reversed_at ? 'void' : ($t->amount >= 0 ? 'pos' : 'neg'),
                    'bold' => true,
                ],
                Num::amount($t->balance_after),
                $t->createdBy?->name ?? '—',
            ]), null, 'Aucun mouvement sur cette période.')],
            'from' => $from,
            'until' => $until,
            'typeLabel' => $type ? (SavingsTransaction::TYPES[$type] ?? $type) : null,
            'deposits' => $sumType('deposit'),
            'withdrawals' => $sumType('withdrawal'),
            'purchases' => $sumType('purchase') - $sumType('refund'), // net des avoirs
            'count' => $movements->count(),
            'currency' => $companyModel->currency ?? 'FCFA',
            'generatedAt' => now(),
        ]);

        return $pdf->stream('mouvements-epargne-' . now()->format('Y-m-d') . '.pdf');
    }

    /**
     * Synthèse tontine sur une période (totaux + collecte par zone/tontinier).
     */
    public function summary(Request $request, $company = null)
    {
        $companyId = $company ?? $request->query('company') ?? Filament::getTenant()?->id;

        if (! $companyId) {
            abort(400, 'Company ID required');
        }

        $companyModel = Company::findOrFail($companyId);

        $user = auth()->user();
        if (! $user->is_super_admin && ! $user->companies()->where('companies.id', $companyModel->id)->exists()) {
            abort(403);
        }

        $data = TontineReports::buildData(
            (int) $companyId,
            $request->query('from'),
            $request->query('until'),
        );

        $pdf = ReportPdf::make('reports.tontine-summary', array_merge($data, [
            'company' => $companyModel,
            'currency' => $companyModel->currency ?? 'FCFA',
            'generatedAt' => now(),
        ]));

        return $pdf->stream('synthese-tontine-' . now()->format('Y-m-d') . '.pdf');
    }
}
