<?php

namespace App\Filament\Widgets;

use App\Models\AccountingSetting;
use App\Services\ActivityReportService;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Filament\Facades\Filament;
use App\Support\DateHelper;

class VatSummaryWidget extends BaseWidget
{
    protected static ?string $pollingInterval = null;
    protected static ?int $sort = 5;
    
    // Rendre le widget collapsible
    protected int | string | array $columnSpan = 'full';

    protected function getStats(): array
    {
        $companyId = Filament::getTenant()?->id;
        $currency = Filament::getTenant()->currency ?? 'XOF';
        
        // Vérifier si l'entreprise est en franchise de TVA
        $isVatFranchise = AccountingSetting::isVatFranchise($companyId);
        
        if ($isVatFranchise) {
            // Mode Exonération TVA : afficher un seul bloc informatif
            return [
                Stat::make('Régime fiscal', 'Exonéré de TVA')
                    ->description('Entreprise exonérée de TVA')
                    ->descriptionIcon('heroicon-m-check-badge')
                    ->color('success')
                    ->extraAttributes([
                        'class' => 'border-2 border-green-500/30',
                    ]),
                
                Stat::make('TVA Collectée', '0 ' . $currency)
                    ->description('Non applicable')
                    ->descriptionIcon('heroicon-m-minus-circle')
                    ->color('gray'),
                
                Stat::make('TVA à reverser', '0 ' . $currency)
                    ->description('Aucune déclaration TVA requise')
                    ->descriptionIcon('heroicon-m-check-circle')
                    ->color('gray'),
            ];
        }
        
        // Mode normal : calculs TVA habituels
        // Période du mois en cours
        $startOfMonth = DateHelper::now()->startOfMonth();
        $endOfMonth = DateHelper::now()->endOfMonth();
        
        // Avoirs déduits ; mêmes calculs que « Rapports & TVA »
        $thisMonth = new ActivityReportService((int) $companyId, $startOfMonth->toDateString(), $endOfMonth->toDateString());
        $vatCollectedThisMonth = $thisMonth->salesTotals()['total_tva'];
        $vatDeductibleThisMonth = $thisMonth->purchasesTotals()['total_tva'];
        
        // TVA à payer ou crédit de TVA
        $vatBalance = $vatCollectedThisMonth - $vatDeductibleThisMonth;
        
        // Tendance vs mois précédent
        $lastMonth = new ActivityReportService(
            (int) $companyId,
            DateHelper::now()->subMonthNoOverflow()->startOfMonth()->toDateString(),
            DateHelper::now()->subMonthNoOverflow()->endOfMonth()->toDateString(),
        );
        $vatCollectedLastMonth = $lastMonth->salesTotals()['total_tva'];
        $vatDeductibleLastMonth = $lastMonth->purchasesTotals()['total_tva'];
        
        // Calculer les variations
        $collectedChange = $vatCollectedLastMonth > 0 
            ? (($vatCollectedThisMonth - $vatCollectedLastMonth) / $vatCollectedLastMonth) * 100 
            : 0;
        $deductibleChange = $vatDeductibleLastMonth > 0 
            ? (($vatDeductibleThisMonth - $vatDeductibleLastMonth) / $vatDeductibleLastMonth) * 100 
            : 0;

        return [
            Stat::make('TVA Collectée (ventes)', number_format($vatCollectedThisMonth, 2, ',', ' ') . ' ' . $currency)
                ->description($this->formatChange($collectedChange) . ' vs mois dernier')
                ->descriptionIcon($collectedChange >= 0 ? 'heroicon-m-arrow-trending-up' : 'heroicon-m-arrow-trending-down')
                ->color($collectedChange >= 0 ? 'success' : 'danger')
                ->chart([7, 3, 4, 5, 6, 3, 5, 3])
                ->extraAttributes([
                    'class' => 'cursor-pointer',
                    'wire:click' => '$dispatch("openVatDetail", {"type": "collected"})',
                ]),
            
            Stat::make('TVA Déductible (achats)', number_format($vatDeductibleThisMonth, 2, ',', ' ') . ' ' . $currency)
                ->description($this->formatChange($deductibleChange) . ' vs mois dernier')
                ->descriptionIcon($deductibleChange >= 0 ? 'heroicon-m-arrow-trending-up' : 'heroicon-m-arrow-trending-down')
                ->color('info')
                ->chart([3, 2, 5, 4, 6, 2, 3, 5]),
            
            Stat::make(
                $vatBalance >= 0 ? 'TVA à reverser' : 'Crédit de TVA', 
                number_format(abs($vatBalance), 2, ',', ' ') . ' ' . $currency
            )
                ->description('Solde du mois de ' . DateHelper::now()->translatedFormat('F'))
                ->descriptionIcon($vatBalance >= 0 ? 'heroicon-m-banknotes' : 'heroicon-m-receipt-refund')
                ->color($vatBalance >= 0 ? 'warning' : 'success'),
        ];
    }

    protected function formatChange(float $change): string
    {
        $sign = $change >= 0 ? '+' : '';
        return $sign . number_format($change, 1, ',', ' ') . '%';
    }

    public static function canView(): bool
    {
        $tenant = Filament::getTenant();
        if (!$tenant) {
            return false;
        }
        return $tenant->isModuleEnabled('accounting');
    }

    public function getHeading(): ?string
    {
        return '📊 Récapitulatif TVA - ' . DateHelper::now()->translatedFormat('F Y');
    }
}
