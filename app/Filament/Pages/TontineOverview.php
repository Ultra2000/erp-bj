<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\HasTontineActions;
use App\Models\Customer;
use App\Models\SavingsTransaction;
use App\Models\User;
use App\Support\Tontine;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;

class TontineOverview extends Page
{
    use HasTontineActions;

    protected static ?string $navigationIcon = 'heroicon-o-wallet';

    protected static ?string $navigationGroup = 'Tontine';

    protected static ?string $navigationLabel = 'Vue d\'ensemble';

    protected static ?string $title = 'Tontine — Vue d\'ensemble';

    protected static string $view = 'filament.pages.tontine-overview';

    public ?string $start_date = null;

    public ?string $end_date = null;

    public static function canAccess(): bool
    {
        if (! \App\Support\Modules::opens(static::class)) {
            return false;
        }

        // Vue d'ensemble globale : réservée au bureau (pas aux tontiniers de terrain).
        return Tontine::canManage();
    }

    public function mount(): void
    {
        $this->start_date = now()->startOfMonth()->toDateString();
        $this->end_date = now()->toDateString();
    }

    public function getCompanyId(): ?int
    {
        return Filament::getTenant()?->id;
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->tontineDepositAction(),
            $this->tontineWithdrawAction(),

            Action::make('exportPdf')
                ->label('Export PDF')
                ->icon('heroicon-o-document-arrow-down')
                ->color('danger')
                ->url(fn () => route('tontine.export', [
                    'company' => $this->getCompanyId(),
                    'from' => $this->start_date,
                    'until' => $this->end_date,
                ]))
                ->openUrlInNewTab(),
        ];
    }

    /**
     * Modale (lecture seule) affichant les derniers mouvements d'épargne
     * d'un client, déclenchée depuis la liste « Top épargnants ».
     */
    public function viewMovementsAction(): Action
    {
        return Action::make('viewMovements')
            ->modalHeading(fn (array $arguments) => 'Mouvements — ' . (Customer::find($arguments['customer'] ?? null)?->name ?? 'Client'))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Fermer')
            ->modalWidth('2xl')
            ->modalContent(function (array $arguments) {
                $customer = Customer::withoutGlobalScopes()->find($arguments['customer'] ?? null);

                if (! $customer) {
                    return null;
                }

                $movements = SavingsTransaction::withoutGlobalScopes()
                    ->where('customer_id', $customer->id)
                    ->latest('id')
                    ->limit(15)
                    ->get();

                return view('filament.pages.tontine-customer-movements', [
                    'customer' => $customer,
                    'movements' => $movements,
                    'currency' => Filament::getTenant()->currency ?? 'FCFA',
                ]);
            });
    }

    protected function getViewData(): array
    {
        return array_merge(
            static::buildData($this->getCompanyId(), $this->start_date, $this->end_date),
            ['currency' => Filament::getTenant()->currency ?? 'FCFA'],
        );
    }

    /**
     * Données de synthèse de la tontine pour une entreprise (page + export PDF).
     * Les métriques de flux (mouvements, top tontiniers) suivent la période ;
     * les métriques de stock (total épargné, épargnants, frais cumulés) sont
     * au temps présent.
     */
    public static function buildData(int $companyId, ?string $startDate = null, ?string $endDate = null): array
    {
        $start = $startDate ? Carbon::parse($startDate)->startOfDay() : now()->startOfMonth();
        $end = $endDate ? Carbon::parse($endDate)->endOfDay() : now()->endOfDay();

        $total = (int) Customer::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('savings_balance', '>', 0)
            ->sum('savings_balance');

        $savers = (int) Customer::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('savings_balance', '>', 0)
            ->count();

        $sumByType = function (string $type) use ($companyId, $start, $end) {
            return (int) abs((int) SavingsTransaction::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('type', $type)
                ->whereNull('reversed_at')
                ->whereBetween('created_at', [$start, $end])
                ->sum('amount'));
        };

        $topSavers = Customer::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('savings_balance', '>', 0)
            ->orderByDesc('savings_balance')
            ->limit(15)
            ->get(['id', 'name', 'phone', 'savings_balance']);

        $recent = SavingsTransaction::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->with('customer:id,name')
            ->latest('id')
            ->limit(20)
            ->get();

        // Top tontiniers : collecte (dépôts) du mois, par agent.
        $tontinierIds = User::query()
            ->tontiniersOf($companyId)
            ->pluck('id');

        $depRows = SavingsTransaction::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('type', 'deposit')
            ->whereNull('reversed_at')
            ->whereBetween('created_at', [$start, $end])
            ->whereIn('created_by', $tontinierIds)
            ->selectRaw('created_by, COALESCE(SUM(amount), 0) as total, COUNT(*) as nb')
            ->groupBy('created_by')
            ->orderByDesc('total')
            ->limit(10)
            ->get();

        $agentNames = User::whereIn('id', $depRows->pluck('created_by'))->pluck('name', 'id');

        $topTontiniers = $depRows->map(fn ($r) => [
            'name' => $agentNames[$r->created_by] ?? ('Agent #' . $r->created_by),
            'total' => (int) $r->total,
            'nb' => (int) $r->nb,
        ])->values()->all();

        // Frais de tenue de compte encaissés (revenu entreprise, hors épargne).
        $totalFees = (int) SavingsTransaction::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('type', 'fee')
            ->sum('amount');

        $feesCount = (int) SavingsTransaction::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('type', 'fee')
            ->count();

        return [
            'total' => $total,
            'savers' => $savers,
            'average' => $savers > 0 ? (int) round($total / $savers) : 0,
            'deposits_month' => $sumByType('deposit'),
            'withdrawals_month' => $sumByType('withdrawal'),
            'used_month' => $sumByType('purchase') - $sumByType('refund'), // net des avoirs
            'topSavers' => $topSavers,
            'topTontiniers' => $topTontiniers,
            'total_fees' => $totalFees,
            'fees_count' => $feesCount,
            'recent' => $recent,
            'month' => 'du ' . $start->format('d/m/Y') . ' au ' . $end->format('d/m/Y'),
        ];
    }
}
