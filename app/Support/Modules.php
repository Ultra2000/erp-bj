<?php

namespace App\Support;

use App\Filament\Pages;
use App\Filament\Resources;
use Filament\Facades\Filament;

/**
 * Les modules que le super admin peut couper, et les écrans que chacun ferme.
 *
 * Un module sans écran serait une case sans effet : tout écran ajouté ici doit
 * appeler Modules::opens() dans son canAccess() (vérifié par SystemPanelTest).
 */
class Modules
{
    public static function all(): array
    {
        return [
            'sales' => ['label' => 'Ventes', 'description' => 'Factures, avoirs et créances clients', 'icon' => 'heroicon-o-shopping-cart', 'category' => 'core',
                'screens' => [Resources\SaleResource::class, Pages\CreancesClients::class]],
            'quotes' => ['label' => 'Devis', 'description' => 'Création et suivi des devis', 'icon' => 'heroicon-o-document-text', 'category' => 'core',
                'screens' => [Resources\QuoteResource::class]],
            'delivery_notes' => ['label' => 'Bons de livraison', 'description' => 'Préparation et suivi des livraisons', 'icon' => 'heroicon-o-truck', 'category' => 'core',
                'screens' => [Resources\DeliveryNoteResource::class]],
            'recurring_orders' => ['label' => 'Commandes récurrentes', 'description' => 'Commandes qui reviennent à date fixe', 'icon' => 'heroicon-o-arrow-path', 'category' => 'core',
                'screens' => [Resources\RecurringOrderResource::class]],
            'customers' => ['label' => 'Clients', 'description' => 'Fiches clients et classement', 'icon' => 'heroicon-o-user-group', 'category' => 'core',
                'screens' => [Resources\CustomerResource::class, Pages\CustomersRanking::class]],
            'pos' => ['label' => 'Caisse', 'description' => 'Vente au comptoir et historique des sessions', 'icon' => 'heroicon-o-calculator', 'category' => 'core',
                'screens' => [Pages\Cashier\CashRegisterPage::class, Pages\Cashier\CashSessionsHistory::class]],

            'products' => ['label' => 'Produits', 'description' => 'Catalogue et import Excel', 'icon' => 'heroicon-o-cube', 'category' => 'stock',
                'screens' => [Resources\ProductResource::class, Pages\ImportProducts::class]],
            'stock' => ['label' => 'Entrepôts et stock', 'description' => 'Entrepôts, transferts, inventaires et stock consolidé', 'icon' => 'heroicon-o-building-storefront', 'category' => 'stock',
                'screens' => [Resources\WarehouseResource::class, Resources\StockTransferResource::class, Resources\InventoryResource::class, Pages\ImportProducts::class, Pages\Warehouse\ConsolidatedStock::class, Pages\WarehouseComparison::class]],
            'purchases' => ['label' => 'Achats', 'description' => 'Achats aux fournisseurs', 'icon' => 'heroicon-o-shopping-bag', 'category' => 'stock',
                'screens' => [Resources\PurchaseResource::class]],
            'suppliers' => ['label' => 'Fournisseurs', 'description' => 'Fiches fournisseurs', 'icon' => 'heroicon-o-building-office', 'category' => 'stock',
                'screens' => [Resources\SupplierResource::class]],

            'tontine' => ['label' => 'Tontine', 'description' => 'Épargnants, collecte, zones et tontiniers', 'icon' => 'heroicon-o-banknotes', 'category' => 'money',
                'screens' => [Resources\SaverResource::class, Resources\SavingsTransactionResource::class, Resources\ZoneResource::class, Pages\TontineOverview::class, Pages\TontineReports::class, Pages\CollecteParZone::class]],
            'expenses' => ['label' => 'Dépenses', 'description' => 'Dépenses et leurs catégories', 'icon' => 'heroicon-o-receipt-percent', 'category' => 'money',
                'screens' => [Resources\ExpenseResource::class, Resources\ExpenseCategoryResource::class]],
            'accounting' => ['label' => 'Rapports et comptabilité', 'description' => 'Centre de rapports, rapports comptables, catégories et règles', 'icon' => 'heroicon-o-chart-bar', 'category' => 'money',
                'screens' => [Pages\ReportsCenter::class, Pages\AccountingReports::class, Resources\AccountingCategoryResource::class, Resources\AccountingRuleResource::class]],

            'hr' => ['label' => 'Ressources humaines', 'description' => 'Employés, planning, pointage, congés et commissions', 'icon' => 'heroicon-o-identification', 'category' => 'team',
                'screens' => [Resources\EmployeeResource::class, Resources\LeaveRequestResource::class, Resources\ScheduleResource::class, Resources\AttendanceLogResource::class, Resources\CommissionResource::class,
                    Pages\HR\AttendanceQrDisplay::class, Pages\HR\EmployeeClockIn::class, Pages\HR\TimeTrackingPage::class, Pages\SchedulePlanning::class]],
            'invitations' => ['label' => 'Invitations', 'description' => 'Inviter une personne par e-mail', 'icon' => 'heroicon-o-envelope', 'category' => 'team',
                'screens' => [Resources\InvitationResource::class]],
        ];
    }

    public static function categories(): array
    {
        return [
            'core' => ['label' => 'Ventes et caisse', 'icon' => 'heroicon-o-shopping-cart'],
            'stock' => ['label' => 'Stock et achats', 'icon' => 'heroicon-o-cube'],
            'money' => ['label' => 'Argent et rapports', 'icon' => 'heroicon-o-banknotes'],
            'team' => ['label' => 'Équipe', 'icon' => 'heroicon-o-users'],
        ];
    }

    /** L'écran est-il ouvert dans l'entreprise affichée ? Il ferme dès qu'un de ses modules est coupé. */
    public static function opens(string $screen): bool
    {
        $company = Filament::getTenant();
        if (! $company) {
            return true;
        }

        foreach (static::all() as $key => $module) {
            if (in_array($screen, $module['screens'], true) && ! $company->isModuleEnabled($key)) {
                return false;
            }
        }

        return true;
    }
}
