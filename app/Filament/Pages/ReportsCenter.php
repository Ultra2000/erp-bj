<?php

namespace App\Filament\Pages;

use Filament\Pages\Page;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Facades\Filament;
use App\Models\Warehouse;
use App\Support\DateHelper;
use App\Support\Reports;

class ReportsCenter extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-document-chart-bar';
    protected static ?string $navigationLabel = 'Centre de Rapports';
    protected static ?string $title = 'Centre de Rapports PDF';
    protected static ?string $navigationGroup = 'Comptabilité';
    protected static ?int $navigationSort = 100;

    protected static string $view = 'filament.pages.reports-center';

    protected static function isCashierUser(): bool
    {
        $user = auth()->user();
        return $user && !$user->is_super_admin && !$user->isAdmin() && ($user->isTillStaff() || $user->isTontinier());
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public static function canAccess(): bool
    {
        if (! \App\Support\Modules::opens(static::class)) {
            return false;
        }

        // Les cartes affichées dépendent ensuite du droit (voir la vue)
        if (static::isCashierUser() || ! Reports::canViewStock()) {
            return false;
        }
        $company = Filament::getTenant();
        if (!$company) return true;
        return $company->isModuleEnabled('accounting');
    }

    // Formulaire état des stocks
    public ?string $stock_warehouse_id = null;
    public bool $stock_low_only = false;

    // Formulaire mouvements de stock
    public ?string $movements_warehouse_id = null;
    public ?string $movements_start_date = null;
    public ?string $movements_end_date = null;

    // Formulaire synthèse d'activité
    public ?string $financial_start_date = null;
    public ?string $financial_end_date = null;

    // Formulaire journal ventes
    public ?string $sales_start_date = null;
    public ?string $sales_end_date = null;

    // Formulaire journal achats
    public ?string $purchases_start_date = null;
    public ?string $purchases_end_date = null;

    // Formulaire rapport TVA
    public ?string $vat_start_date = null;
    public ?string $vat_end_date = null;

    // Formulaire rapport de rentabilité (bénéfices)
    public ?string $profit_start_date = null;
    public ?string $profit_end_date = null;

    public function mount(): void
    {
        // À l'heure locale : le 1er à minuit passé, on propose bien le nouveau mois
        $today = DateHelper::now()->toDateString();
        $month = DateHelper::now()->startOfMonth()->toDateString();

        $this->financial_start_date = DateHelper::now()->startOfYear()->toDateString();
        $this->financial_end_date = $today;
        $this->sales_start_date = $this->purchases_start_date = $this->vat_start_date = $this->profit_start_date = $this->movements_start_date = $month;
        $this->sales_end_date = $this->purchases_end_date = $this->vat_end_date = $this->profit_end_date = $this->movements_end_date = $today;
    }

    public function getCompanyId(): ?int
    {
        return Filament::getTenant()?->id;
    }

    public function downloadStockStatus(): void
    {
        $params = [
            'warehouse_id' => $this->stock_warehouse_id,
            'low_stock_only' => $this->stock_low_only ? '1' : '0',
        ];
        
        $url = route('reports.stock-status', ['companyId' => $this->getCompanyId()]) . '?' . http_build_query($params);
        
        $this->js("window.open('{$url}', '_blank')");
    }

    public function downloadInventoryCsv(): void
    {
        $url = route('reports.inventory-export', ['companyId' => $this->getCompanyId()]) . '?' . http_build_query([
            'warehouse_id' => $this->stock_warehouse_id,
        ]);

        $this->js("window.open('{$url}', '_blank')");
    }

    public function downloadStockMovements(): void
    {
        $url = route('reports.stock-movements', ['companyId' => $this->getCompanyId()]) . '?' . http_build_query([
            'warehouse_id' => $this->movements_warehouse_id,
            'start_date' => $this->movements_start_date,
            'end_date' => $this->movements_end_date,
        ]);

        $this->js("window.open('{$url}', '_blank')");
    }

    public function downloadFinancialReport(): void
    {
        $params = [
            'start_date' => $this->financial_start_date,
            'end_date' => $this->financial_end_date,
        ];
        
        $url = route('reports.financial', ['companyId' => $this->getCompanyId()]) . '?' . http_build_query($params);
        
        $this->js("window.open('{$url}', '_blank')");
    }

    public function downloadSalesJournal(): void
    {
        $params = [
            'start_date' => $this->sales_start_date,
            'end_date' => $this->sales_end_date,
        ];
        
        $url = route('reports.sales-journal', ['companyId' => $this->getCompanyId()]) . '?' . http_build_query($params);
        
        $this->js("window.open('{$url}', '_blank')");
    }

    public function downloadPurchasesJournal(): void
    {
        $params = [
            'start_date' => $this->purchases_start_date,
            'end_date' => $this->purchases_end_date,
        ];
        
        $url = route('reports.purchases-journal', ['companyId' => $this->getCompanyId()]) . '?' . http_build_query($params);
        
        $this->js("window.open('{$url}', '_blank')");
    }

    public function downloadVatReport(): void
    {
        $params = [
            'start_date' => $this->vat_start_date,
            'end_date' => $this->vat_end_date,
        ];
        
        $url = route('reports.vat-report', ['companyId' => $this->getCompanyId()]) . '?' . http_build_query($params);
        
        $this->js("window.open('{$url}', '_blank')");
    }

    public function downloadProfitReport(): void
    {
        $params = [
            'start_date' => $this->profit_start_date,
            'end_date' => $this->profit_end_date,
        ];

        $url = route('reports.profit', ['companyId' => $this->getCompanyId()]) . '?' . http_build_query($params);

        $this->js("window.open('{$url}', '_blank')");
    }

    public function getWarehouses(): array
    {
        return Warehouse::where('company_id', $this->getCompanyId())
            ->pluck('name', 'id')
            ->toArray();
    }
}
