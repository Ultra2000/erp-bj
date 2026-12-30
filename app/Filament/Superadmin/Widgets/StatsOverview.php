<?php

namespace App\Filament\Superadmin\Widgets;

use App\Filament\Superadmin\Pages\Backups;
use App\Filament\Superadmin\Pages\FeaturesManagement;
use App\Models\Company;
use App\Models\User;
use App\Models\Sale;
use App\Support\Modules;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class StatsOverview extends BaseWidget
{
    protected function getStats(): array
    {
        $modules = Modules::all();
        $enabledModules = collect($modules)->keys()->filter(fn (string $key) => Company::isFeatureEnabledGlobally($key))->count();

        $activeCompanies = Company::where('is_active', true)->count();
        $totalCompanies = Company::count();

        // Stats e-MCeF
        $emcefEnabledCompanies = Company::where('emcef_enabled', true)->count();
        $emcefProductionCompanies = Company::where('emcef_enabled', true)
            ->where('emcef_sandbox', false)
            ->count();
        $totalCertifiedInvoices = Sale::withoutGlobalScopes()->where('emcef_status', 'certified')->count();

        return [
            Stat::make('Entreprises', $activeCompanies . ' / ' . $totalCompanies)
                ->description('Actives / total')
                ->descriptionIcon('heroicon-m-building-office-2')
                ->color('primary'),

            Stat::make('Utilisateurs', User::count())
                ->description(User::where('is_super_admin', true)->count() . ' super admins')
                ->descriptionIcon('heroicon-m-users')
                ->color('success'),

            Stat::make('e-MCeF Activé', $emcefEnabledCompanies . ' / ' . $totalCompanies)
                ->description($emcefProductionCompanies . ' en production')
                ->descriptionIcon('heroicon-m-shield-check')
                ->color($emcefEnabledCompanies > 0 ? 'success' : 'gray'),

            Stat::make('Factures Certifiées', number_format($totalCertifiedInvoices, 0, ',', ' '))
                ->description('Total certifiées DGI')
                ->descriptionIcon('heroicon-m-document-check')
                ->color('info'),

            Stat::make('Modules', $enabledModules . ' / ' . count($modules))
                ->description('Allumés pour toutes les entreprises')
                ->descriptionIcon('heroicon-m-puzzle-piece')
                ->color($enabledModules === count($modules) ? 'success' : 'warning')
                ->url(FeaturesManagement::getUrl()),

            Stat::make('Sauvegardes', Backups::alert() ? 'À vérifier' : 'À jour')
                ->description(Backups::alert() ?? 'La dernière bonne sauvegarde est récente')
                ->descriptionIcon('heroicon-m-circle-stack')
                ->color(Backups::alert() ? 'danger' : 'success')
                ->url(Backups::getUrl()),
        ];
    }
}
