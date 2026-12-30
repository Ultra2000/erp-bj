<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class Company extends Model
{
    protected $fillable = [
        'name',
        'slug',
        'email',
        'phone',
        'address',
        'city',
        'zip_code',
        'website',
        'logo_path',
        'tax_number',
        'registration_number',
        'siret',
        'footer_text',
        'settings',
        'currency',
        'tontine_fee',
        'country_code',
        'is_active',
        // e-MCeF (Bénin)
        'emcef_nim',
        'emcef_token',
        'emcef_token_expires_at',
        'emcef_enabled',
        'emcef_sandbox',
        // AIB (Acompte sur Impôt Bénéfices)
        'aib_mode',
        'aib_exempt_retail',
    ];

    protected $casts = [
        'settings' => 'array',
        'is_active' => 'boolean',
        'emcef_enabled' => 'boolean',
        'emcef_sandbox' => 'boolean',
        'emcef_token_expires_at' => 'datetime',
        'aib_exempt_retail' => 'boolean',
        'tontine_fee' => 'integer',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($company) {
            if (empty($company->slug)) {
                $company->slug = Str::slug($company->name);
            }
            // Si aucune devise n'est configurée, détecter par IP
            if (empty($company->currency)) {
                $geoService = new \App\Services\GeoLocationService();
                $location = $geoService->getLocationByIp();
                $company->currency = $location['currency'] ?? 'EUR';
                $company->country_code = $location['country_code'];
            }
        });

        // Invalider le cache lors de la mise à jour
        static::updated(function ($company) {
            $company->clearCache();
        });

        static::deleted(function ($company) {
            $company->clearCache();
        });
    }

    /** Tout part ensemble, ou rien : voir CompanyObserver pour ce que la base n'efface pas seule. */
    public function delete(): ?bool
    {
        return DB::transaction(fn () => parent::delete());
    }

    /**
     * Réinitialise l'entreprise : supprime TOUTES ses données métier
     * (produits, ventes, achats, clients, fournisseurs, stock, factures,
     * caisse, épargne, dépenses, comptabilité...) tout en conservant l'entreprise
     * elle-même, ses utilisateurs, ses rôles, ses entrepôts et ses employés. N'affecte aucune autre
     * entreprise. Suppression dans un ordre respectant les clés étrangères.
     */
    public function resetBusinessData(): void
    {
        $id = $this->id;

        DB::transaction(function () use ($id) {
            $wipe = function (string $table) use ($id) {
                if (Schema::hasTable($table) && Schema::hasColumn($table, 'company_id')) {
                    DB::table($table)->where('company_id', $id)->delete();
                }
            };

            // 1. Tables aux FK RESTRICT vers products/warehouses (à vider en premier)
            $wipe('stock_movements');

            // 2. Parents qui cascadent vers leurs lignes (référencent products en RESTRICT)
            $wipe('inventories');       // -> inventory_items (cascade)
            $wipe('stock_transfers');   // -> stock_transfer_items (cascade)

            // 3. Paiements (relations morph / sans cascade automatique)
            $wipe('payments');
            $wipe('purchase_payments');

            // 4. Documents commerciaux (cascadent vers leurs lignes)
            $wipe('sales');
            $wipe('purchases');
            $wipe('quotes');
            $wipe('delivery_notes');
            $wipe('recurring_orders');

            // Tontine et dépenses (sans clé étrangère : rien ne les efface en cascade)
            $wipe('savings_transactions');
            DB::table('tontinier_zone')->whereIn('zone_id', DB::table('zones')->where('company_id', $id)->select('id'))->delete();
            $wipe('zones');
            $wipe('expenses');

            // 5. Caisse
            $wipe('cash_sessions');

            // 6. Comptabilité / banque
            $wipe('accounting_entries');
            $wipe('bank_transactions');
            $wipe('bank_accounts');

            // 7. Stock produit (pivot) + produits
            if (Schema::hasTable('product_warehouse') && Schema::hasColumn('product_warehouse', 'company_id')) {
                DB::table('product_warehouse')->where('company_id', $id)->delete();
            }
            $wipe('products');

            // 8. Tiers
            $wipe('customers');
            $wipe('suppliers');
        });

        $this->clearCache();
    }

    /**
     * Récupère les settings avec mise en cache
     */
    public function getCachedSettings(): array
    {
        return Cache::remember(
            "company.{$this->id}.settings",
            now()->addHours(24),
            fn() => $this->settings ?? []
        );
    }

    /**
     * Invalide tous les caches de cette entreprise
     */
    public function clearCache(): void
    {
        Cache::forget("company.{$this->id}.settings");
        Cache::forget("company.{$this->id}.modules");
        Cache::forget("company.{$this->id}.stats");
    }

    /**
     * Récupère les statistiques de base avec mise en cache
     */
    public function getCachedStats(): array
    {
        return Cache::remember(
            "company.{$this->id}.stats",
            now()->addMinutes(15),
            fn() => [
                'products_count' => $this->products()->count(),
                'customers_count' => $this->customers()->count(),
                'suppliers_count' => $this->suppliers()->count(),
                'sales_count' => $this->sales()->where('status', 'completed')->count(),
                'purchases_count' => $this->purchases()->whereIn('status', ['completed', 'received'])->count(),
            ]
        );
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class);
    }

    public function roles(): HasMany
    {
        return $this->hasMany(Role::class);
    }

    /**
     * Vérifie si une fonctionnalité est activée globalement
     */
    public static function isFeatureEnabledGlobally(string $feature): bool
    {
        return SystemSetting::read('global_features_settings')[$feature] ?? true;
    }

    /**
     * Vérifie si un module est activé pour l'entreprise
     */
    public function isModuleEnabled(string $module): bool
    {
        // Les modules d'administration et de base sont toujours actifs
        if (in_array($module, ['users', 'roles', 'settings', 'admin'])) {
            return true;
        }

        // Vérifier d'abord si la fonctionnalité est activée globalement
        if (!self::isFeatureEnabledGlobally($module)) {
            return false;
        }

        // Par défaut, tout est activé si rien n'est configuré
        if (empty($this->settings) || !isset($this->settings['modules'])) {
            return true;
        }

        // Si le module n'est pas présent dans la config, il est actif par défaut
        return $this->settings['modules'][$module] ?? true;
    }

    /**
     * Récupère la liste des modules activés pour cette entreprise
     */
    public function getEnabledModules(): array
    {
        $allFeatures = \App\Filament\Superadmin\Pages\FeaturesManagement::getAvailableFeatures();
        $enabled = [];

        foreach ($allFeatures as $key => $feature) {
            if ($this->isModuleEnabled($key)) {
                $enabled[$key] = $feature;
            }
        }

        return $enabled;
    }

    /**
     * Récupère la liste des modules désactivés pour cette entreprise
     */
    public function getDisabledModules(): array
    {
        $allFeatures = \App\Filament\Superadmin\Pages\FeaturesManagement::getAvailableFeatures();
        $disabled = [];

        foreach ($allFeatures as $key => $feature) {
            if (!$this->isModuleEnabled($key)) {
                $disabled[$key] = $feature;
            }
        }

        return $disabled;
    }

    /**
     * Récupère toutes les permissions disponibles (globales)
     * Note: Les permissions ne sont pas liées aux companies
     */
    public function getAvailablePermissions(): \Illuminate\Database\Eloquent\Collection
    {
        return Permission::all();
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(Invitation::class);
    }

    // Core Business Relations
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function customers(): HasMany
    {
        return $this->hasMany(Customer::class);
    }

    public function zones(): HasMany
    {
        return $this->hasMany(Zone::class);
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    public function expenseCategories(): HasMany
    {
        return $this->hasMany(ExpenseCategory::class);
    }

    public function suppliers(): HasMany
    {
        return $this->hasMany(Supplier::class);
    }

    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }

    public function purchases(): HasMany
    {
        return $this->hasMany(Purchase::class);
    }

    public function cashSessions(): HasMany
    {
        return $this->hasMany(CashSession::class);
    }

    // HR Relations
    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class);
    }

    public function attendances(): HasMany
    {
        return $this->hasMany(Attendance::class);
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(Schedule::class);
    }

    public function commissions(): HasMany
    {
        return $this->hasMany(Commission::class);
    }

    public function leaveRequests(): HasMany
    {
        return $this->hasMany(LeaveRequest::class);
    }

    public function customRoles(): HasMany
    {
        return $this->hasMany(CustomRole::class);
    }

    // Sales/Orders Relations
    public function quotes(): HasMany
    {
        return $this->hasMany(Quote::class);
    }

    public function deliveryNotes(): HasMany
    {
        return $this->hasMany(DeliveryNote::class);
    }

    public function recurringOrders(): HasMany
    {
        return $this->hasMany(RecurringOrder::class);
    }

    // Warehouse Relations
    public function warehouses(): HasMany
    {
        return $this->hasMany(Warehouse::class);
    }

    public function stockTransfers(): HasMany
    {
        return $this->hasMany(StockTransfer::class);
    }

    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    public function inventories(): HasMany
    {
        return $this->hasMany(Inventory::class);
    }

    // Accounting Relations
    public function bankAccounts(): HasMany
    {
        return $this->hasMany(BankAccount::class);
    }

    public function accountingCategories(): HasMany
    {
        return $this->hasMany(AccountingCategory::class);
    }

    public function accountingRules(): HasMany
    {
        return $this->hasMany(AccountingRule::class);
    }

    public function accountingSettings(): HasMany
    {
        return $this->hasMany(AccountingSetting::class);
    }

    public function bankTransactions(): HasMany
    {
        return $this->hasMany(BankTransaction::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function accountingEntries(): HasMany
    {
        return $this->hasMany(AccountingEntry::class);
    }

    public function integrations(): HasMany
    {
        return $this->hasMany(CompanyIntegration::class);
    }

    public function getFilamentName(): string
    {
        return $this->name;
    }

    // ============================================
    // MÉTHODES LIÉES AU PAYS ET À LA LOCALISATION
    // ============================================

    /**
     * Récupère la configuration complète du pays de l'entreprise
     */
    public function getCountryConfig(): ?array
    {
        return \App\Services\CountryConfigService::getCountryConfig($this->country_code ?? 'BJ');
    }

    /**
     * Récupère les taux de TVA disponibles pour le pays
     */
    public function getVatRates(): array
    {
        return \App\Services\CountryConfigService::getVatRates($this->country_code ?? 'BJ');
    }

    /**
     * Récupère le taux de TVA par défaut du pays
     */
    public function getDefaultVatRate(): float
    {
        return \App\Services\CountryConfigService::getDefaultVatRate($this->country_code ?? 'BJ');
    }

    /**
     * Récupère les taux de TVA formatés pour un select
     */
    public function getVatRatesForSelect(): array
    {
        return \App\Services\CountryConfigService::getVatRatesForSelect($this->country_code ?? 'BJ');
    }

    /**
     * Formate un montant selon les conventions du pays
     */
    public function formatMoney(float $amount): string
    {
        return \App\Services\CountryConfigService::formatMoney($amount, $this->country_code ?? 'BJ');
    }

    /**
     * Récupère le label du numéro d'identification fiscale (IFU au Bénin)
     */
    public function getTaxIdLabel(): string
    {
        return \App\Services\CountryConfigService::getTaxIdLabel($this->country_code ?? 'BJ');
    }

    /**
     * Récupère le nom du pays
     */
    public function getCountryName(): string
    {
        $config = $this->getCountryConfig();
        return $config['name'] ?? 'Bénin';
    }

    /**
     * Récupère le symbole de devise
     */
    public function getCurrencySymbol(): string
    {
        $config = $this->getCountryConfig();
        return $config['currency_symbol'] ?? 'FCFA';
    }
}
