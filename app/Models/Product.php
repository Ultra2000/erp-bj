<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Activitylog\LogOptions;

class Product extends Model
{
    use HasFactory, BelongsToCompany, LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'code', 'price', 'cost_price', 'stock', 'min_stock'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('products')
            ->setDescriptionForEvent(fn(string $eventName) => "Produit {$eventName}")
            ->dontLogIfAttributesChangedOnly(['updated_at']);
    }

    protected $fillable = [
        'company_id',
        'name',
        'code',
        'barcode',
        'barcode_type',
        'description',
        'purchase_price',
        'purchase_price_ht',
        'vat_rate_purchase',
        'price',
        'sale_price_ht',
        'vat_rate_sale',
        'vat_category',
        'tax_specific_amount',
        'tax_specific_label',
        'prices_include_vat',
        // Prix de gros
        'wholesale_price',
        'wholesale_price_ht',
        'min_wholesale_qty',
        'stock',
        'unit',
        'min_stock',
        'supplier_id',
    ];

    protected $appends = ['total_stock', 'margin', 'margin_percent'];

    protected $casts = [
        // Montants en FCFA : pas de sous-unité, on force des entiers
        'purchase_price' => 'integer',
        'purchase_price_ht' => 'integer',
        'price' => 'integer',
        'sale_price_ht' => 'integer',
        'wholesale_price' => 'integer',
        'wholesale_price_ht' => 'integer',
        'tax_specific_amount' => 'integer',
        'min_wholesale_qty' => 'integer',
        // Taux de TVA : peuvent avoir des décimales (ex. 5,5 %)
        'vat_rate_purchase' => 'decimal:2',
        'vat_rate_sale' => 'decimal:2',
        'prices_include_vat' => 'boolean',
    ];

    protected $attributes = [
        'barcode_type' => 'code128',
    ];

    protected static function boot()
    {
        parent::boot();

        // Arrondir les montants à l'entier (FCFA sans centime) avant toute écriture
        static::saving(function ($model) {
            foreach (['purchase_price', 'purchase_price_ht', 'price', 'sale_price_ht', 'wholesale_price', 'wholesale_price_ht', 'tax_specific_amount'] as $field) {
                if (isset($model->attributes[$field]) && $model->attributes[$field] !== null && $model->attributes[$field] !== '') {
                    $model->attributes[$field] = (int) round((float) $model->attributes[$field]);
                }
            }

            $model->syncPricesHt();
            $model->syncVatGroup();
        });

        static::creating(function ($model) {
            if (empty($model->code)) {
                $model->code = self::generateInternalCode();
            }
            if (empty($model->barcode_type)) {
                $model->barcode_type = 'code128';
            }
            // Défauts fiscaux : produits non taxés (Groupe B) sauf indication contraire
            if (! isset($model->attributes['vat_rate_purchase'])) {
                $model->vat_rate_purchase = 0;
            }
            if (! isset($model->attributes['vat_rate_sale'])) {
                $model->vat_rate_sale = 0;
            }
            if (! isset($model->attributes['vat_category']) || $model->vat_category === null || $model->vat_category === '') {
                $model->vat_category = 'B';
            }
        });

        // Assigner automatiquement le produit à l'entrepôt par défaut après création
        static::created(function ($model) {
            $model->assignToDefaultWarehouse();
        });

        static::updating(function ($model) {
            // Empêche modification manuelle du code (sécurité supplémentaire)
            if ($model->isDirty('code')) {
                $model->code = $model->getOriginal('code');
            }
        });

        // Avant suppression : nettoyer les enregistrements de stock internes qui
        // référencent le produit en RESTRICT (sinon MySQL bloque avec une 500).
        // Les documents commerciaux (ventes/achats) doivent être vérifiés en amont
        // via hasCommercialHistory() : on ne les supprime jamais ici.
        static::deleting(function ($model) {
            // Dernier rempart : les lignes de facture partiraient en cascade avec le produit
            if ($model->hasCommercialHistory()) {
                return false;
            }

            $id = $model->id;
            \Illuminate\Support\Facades\DB::transaction(function () use ($id) {
                foreach (['stock_movements', 'stock_transfer_items', 'inventory_items', 'product_warehouse'] as $table) {
                    if (\Illuminate\Support\Facades\Schema::hasTable($table)
                        && \Illuminate\Support\Facades\Schema::hasColumn($table, 'product_id')) {
                        \Illuminate\Support\Facades\DB::table($table)->where('product_id', $id)->delete();
                    }
                }
            });
        });
    }

    /**
     * Le prix saisi fait foi : les colonnes HT en sont toujours déduites, que la
     * fiche soit remplie à la main, importée ou mise à jour par un achat.
     */
    protected function syncPricesHt(): void
    {
        $columns = [
            'purchase_price' => ['purchase_price_ht', 'vat_rate_purchase'],
            'price' => ['sale_price_ht', 'vat_rate_sale'],
            'wholesale_price' => ['wholesale_price_ht', 'vat_rate_sale'],
        ];

        foreach ($columns as $entered => [$column, $rate]) {
            if (! array_key_exists($entered, $this->attributes)) {
                continue;
            }

            $price = (float) $this->attributes[$entered];
            if ($price > 0) {
                $vat = $this->prices_include_vat ? (float) ($this->attributes[$rate] ?? 0) : 0;
                $this->attributes[$column] = (int) round($price / (1 + $vat / 100));
            } elseif ($entered === 'wholesale_price') {
                $this->attributes[$column] = null;
            }
        }
    }

    /**
     * La facture e-MCeF suit le groupe, pas le taux : un produit taxé ne peut pas
     * rester en B (exonéré), ni un produit à 0 % en A (18 %).
     */
    protected function syncVatGroup(): void
    {
        if (! array_key_exists('vat_rate_sale', $this->attributes)) {
            return;
        }

        $group = $this->attributes['vat_category'] ?? '';
        $taxed = (float) $this->attributes['vat_rate_sale'] > 0;

        if ($taxed && in_array($group, ['', 'B'], true)) {
            $this->attributes['vat_category'] = 'A';
        } elseif (! $taxed && $group === 'A') {
            $this->attributes['vat_category'] = 'B';
        }
    }

    /**
     * Code imprimé sur l'étiquette et lu par la caisse : celui du fabricant s'il
     * existe, sinon le code interne.
     */
    public function getScanCodeAttribute(): string
    {
        $barcode = trim((string) $this->barcode);

        return preg_match('/^[\x20-\x7E]+$/', $barcode) ? $barcode : (string) $this->code;
    }

    /**
     * Quantité en stock (SQL), tous entrepôts ou seulement ceux indiqués. La colonne
     * products.stock garde le stock de départ : elle ne suit pas les ventes.
     */
    public static function stockSql(?array $warehouseIds = null): string
    {
        $only = $warehouseIds === null ? '' : ' AND warehouse_id IN (' . (implode(',', array_map('intval', $warehouseIds)) ?: '0') . ')';

        return 'COALESCE((SELECT SUM(quantity) FROM product_warehouse WHERE product_id = products.id' . $only . '), '
            . ($warehouseIds === null ? 'products.stock' : '0') . ')';
    }

    /**
     * Indique si le produit est utilisé dans des documents commerciaux
     * (lignes de vente ou d'achat). Dans ce cas il ne doit PAS être supprimé :
     * ses lignes de facture seraient effacées en cascade, corrompant les
     * totaux et les déclarations e-MCeF. Le désactiver/masquer est préférable.
     */
    public function hasCommercialHistory(): bool
    {
        $id = $this->id;

        foreach (['sale_items', 'purchase_items'] as $table) {
            if (\Illuminate\Support\Facades\Schema::hasTable($table)
                && \Illuminate\Support\Facades\Schema::hasColumn($table, 'product_id')
                && \Illuminate\Support\Facades\DB::table($table)->where('product_id', $id)->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Assigne le produit à l'entrepôt par défaut de l'entreprise
     * avec le stock initial défini dans le champ 'stock'
     */
    public function assignToDefaultWarehouse(): bool
    {
        // Vérifier si le produit a déjà un entrepôt assigné
        if ($this->warehouses()->exists()) {
            return false;
        }

        // Trouver l'entrepôt par défaut de l'entreprise
        $defaultWarehouse = Warehouse::getDefault($this->company_id);

        if (!$defaultWarehouse) {
            // Si pas d'entrepôt par défaut, chercher le premier entrepôt actif
            $defaultWarehouse = Warehouse::where('company_id', $this->company_id)
                ->where('is_active', true)
                ->first();
        }

        if (!$defaultWarehouse) {
            return false;
        }

        // Assigner le produit à l'entrepôt avec le stock initial
        \DB::table('product_warehouse')->insert([
            'company_id' => $this->company_id,
            'product_id' => $this->id,
            'warehouse_id' => $defaultWarehouse->id,
            'quantity' => $this->stock ?? 0,
            'reserved_quantity' => 0,
            'min_quantity' => $this->min_stock,
            'max_quantity' => null,
            'reorder_point' => $this->min_stock,
            'reorder_quantity' => null,
            'location_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Créer un mouvement de stock initial si le stock > 0
        if (($this->stock ?? 0) > 0) {
            StockMovement::create([
                'company_id' => $this->company_id,
                'warehouse_id' => $defaultWarehouse->id,
                'product_id' => $this->id,
                'type' => 'initial',
                'quantity' => $this->stock,
                'quantity_before' => 0,
                'quantity_after' => $this->stock,
                'reference' => 'INIT-' . $this->code,
                'reason' => 'Stock initial à la création du produit',
            ]);
        }

        return true;
    }

    public static function generateInternalCode(): string
    {
        try {
            if (\Schema::hasTable('sequences')) {
                return \App\Services\BarcodeGenerator::nextInternalCode();
            }
        } catch (\Throwable $e) {
            // Fallback silencieux
        }
        return \App\Services\BarcodeGenerator::naiveInternalCode();
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function accountingCategory(): BelongsTo
    {
        return $this->belongsTo(AccountingCategory::class, 'accounting_category_id');
    }

    public function saleItems(): HasMany
    {
        return $this->hasMany(SaleItem::class);
    }

    // Multi-Warehouse Relations
    public function warehouses(): BelongsToMany
    {
        return $this->belongsToMany(Warehouse::class, 'product_warehouse')
            ->withPivot([
                'quantity',
                'reserved_quantity',
                'location_id',
                'min_quantity',
                'max_quantity',
                'reorder_point',
                'reorder_quantity',
            ])
            ->withTimestamps();
    }

    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    public function inventoryItems(): HasMany
    {
        return $this->hasMany(InventoryItem::class);
    }

    // Stock Methods
    public function getTotalStockAttribute(): float
    {
        // Utiliser le cache pour les calculs de stock fréquents
        return \Illuminate\Support\Facades\Cache::remember(
            "product.{$this->id}.total_stock",
            now()->addMinutes(5),
            function () {
                // Si multi-entrepôt activé
                $hasWarehouse = \DB::table('product_warehouse')
                    ->where('product_id', $this->id)
                    ->exists();

                if ($hasWarehouse) {
                    return (float) \DB::table('product_warehouse')
                        ->where('product_id', $this->id)
                        ->sum('quantity');
                }

                // Retourner le stock simple si aucun stock entrepôt n'existe
                return (float) ($this->stock ?? 0);
            }
        );
    }

    /**
     * Invalide le cache du stock pour ce produit
     */
    public function clearStockCache(): void
    {
        \Illuminate\Support\Facades\Cache::forget("product.{$this->id}.total_stock");
    }

    /**
     * Invalide le cache du stock pour plusieurs produits
     */
    public static function clearStockCacheForProducts(array $productIds): void
    {
        foreach ($productIds as $id) {
            \Illuminate\Support\Facades\Cache::forget("product.{$id}.total_stock");
        }
    }

    public function getCostPriceAttribute(): ?float
    {
        return $this->purchase_price;
    }

    public function getStockInWarehouse(int $warehouseId, ?int $locationId = null): float
    {
        $query = \DB::table('product_warehouse')
            ->where('product_id', $this->id)
            ->where('warehouse_id', $warehouseId);

        if ($locationId) {
            $query->where('location_id', $locationId);
        }

        return $query->sum('quantity') ?? 0;
    }

    public function getAvailableStockInWarehouse(int $warehouseId, ?int $locationId = null): float
    {
        $query = \DB::table('product_warehouse')
            ->where('product_id', $this->id)
            ->where('warehouse_id', $warehouseId);

        if ($locationId) {
            $query->where('location_id', $locationId);
        }

        $record = $query->first();

        if (!$record) {
            return 0;
        }

        return ($record->quantity ?? 0) - ($record->reserved_quantity ?? 0);
    }

    public function getStockByWarehouse(): array
    {
        return \DB::table('product_warehouse')
            ->join('warehouses', 'warehouses.id', '=', 'product_warehouse.warehouse_id')
            ->where('product_warehouse.product_id', $this->id)
            ->select([
                'warehouses.id',
                'warehouses.name',
                'warehouses.code',
                'product_warehouse.quantity',
                'product_warehouse.reserved_quantity',
                'product_warehouse.min_quantity',
            ])
            ->get()
            ->toArray();
    }

    public function isLowStockInWarehouse(int $warehouseId): bool
    {
        $stock = \DB::table('product_warehouse')
            ->where('product_id', $this->id)
            ->where('warehouse_id', $warehouseId)
            ->first();

        if (!$stock || !$stock->min_quantity) {
            return false;
        }

        return $stock->quantity <= $stock->min_quantity;
    }

    public function needsReorderInWarehouse(int $warehouseId): bool
    {
        $stock = \DB::table('product_warehouse')
            ->where('product_id', $this->id)
            ->where('warehouse_id', $warehouseId)
            ->first();

        if (!$stock || !$stock->reorder_point) {
            return false;
        }

        return $stock->quantity <= $stock->reorder_point;
    }

    // ========================================
    // GESTION TVA ET PRIX HT/TTC
    // ========================================

    /**
     * Retourne le prix d'achat HT
     */
    public function getPurchasePriceHtAttribute(): float
    {
        // Le prix d'achat saisi (purchase_price) fait foi. On en dérive le HT
        // pour éviter qu'une colonne purchase_price_ht obsolète ne soit utilisée.
        $price = (float) ($this->attributes['purchase_price'] ?? 0);

        if ($price > 0) {
            $vatRate = (float) ($this->attributes['vat_rate_purchase'] ?? 0);
            if ($this->prices_include_vat && $vatRate > 0) {
                return round($price / (1 + $vatRate / 100));
            }
            return round($price);
        }

        // Repli : valeur HT stockée (produits sans prix d'achat renseigné)
        return round((float) ($this->attributes['purchase_price_ht'] ?? 0));
    }

    /**
     * Retourne le prix d'achat TTC
     */
    public function getPurchasePriceTtcAttribute(): float
    {
        $priceHt = $this->purchase_price_ht;
        $vatRate = (float) ($this->vat_rate_purchase ?? 20);

        return round($priceHt * (1 + $vatRate / 100));
    }

    /**
     * Retourne le prix de vente HT
     */
    public function getSalePriceHtAttribute(): float
    {
        // Le prix de vente saisi (price) fait foi. On en dérive le HT pour éviter
        // qu'une colonne sale_price_ht obsolète (ex. contenant le prix d'achat)
        // ne soit utilisée lors des ventes.
        $price = (float) ($this->attributes['price'] ?? 0);

        if ($price > 0) {
            $vatRate = (float) ($this->attributes['vat_rate_sale'] ?? 0);
            if ($this->prices_include_vat && $vatRate > 0) {
                return round($price / (1 + $vatRate / 100));
            }
            return round($price);
        }

        // Repli : valeur HT stockée (produits sans prix de vente renseigné)
        return round((float) ($this->attributes['sale_price_ht'] ?? 0));
    }

    /**
     * Retourne le prix de vente TTC
     */
    public function getSalePriceTtcAttribute(): float
    {
        $priceHt = $this->sale_price_ht;
        $vatRate = (float) ($this->vat_rate_sale ?? 20);

        return round($priceHt * (1 + $vatRate / 100));
    }

    /**
     * Retourne la marge brute (en valeur)
     * Marge = Prix de vente HT - Prix d'achat HT
     */
    public function getMarginAttribute(): float
    {
        return round($this->sale_price_ht - $this->purchase_price_ht);
    }

    /**
     * Retourne le taux de marge en pourcentage
     * Taux de marge = (Marge / Prix d'achat HT) × 100
     */
    public function getMarginPercentAttribute(): float
    {
        $purchaseHt = $this->purchase_price_ht;
        
        if ($purchaseHt <= 0) {
            return 0;
        }
        
        return round(($this->margin / $purchaseHt) * 100, 2);
    }

    /**
     * Retourne le taux de marque en pourcentage
     * Taux de marque = (Marge / Prix de vente HT) × 100
     */
    public function getMarkupPercentAttribute(): float
    {
        $saleHt = $this->sale_price_ht;
        
        if ($saleHt <= 0) {
            return 0;
        }
        
        return round(($this->margin / $saleHt) * 100, 2);
    }

    /**
     * Montant de TVA à l'achat (déductible)
     */
    public function getVatAmountPurchaseAttribute(): float
    {
        return round($this->purchase_price_ttc - $this->purchase_price_ht, 2);
    }

    /**
     * Montant de TVA à la vente (collectée)
     */
    public function getVatAmountSaleAttribute(): float
    {
        return round($this->sale_price_ttc - $this->sale_price_ht, 2);
    }

    // ========================================
    // GESTION PRIX DE GROS
    // ========================================

    /**
     * Vérifie si un prix de gros est configuré
     */
    public function hasWholesalePrice(): bool
    {
        return $this->wholesale_price !== null && $this->wholesale_price > 0;
    }

    /**
     * Retourne le prix de gros HT
     */
    public function getWholesalePriceHtAttribute(): float
    {
        if ($this->attributes['wholesale_price_ht'] ?? null) {
            return (float) $this->attributes['wholesale_price_ht'];
        }
        
        // Si pas de prix HT stocké, calculer depuis le prix TTC
        $price = (float) ($this->attributes['wholesale_price'] ?? 0);
        $vatRate = (float) ($this->attributes['vat_rate_sale'] ?? 18);
        
        if ($this->prices_include_vat && $vatRate > 0) {
            return round($price / (1 + $vatRate / 100), 2);
        }
        
        return $price;
    }

    /**
     * Retourne le prix de gros TTC
     */
    public function getWholesalePriceTtcAttribute(): float
    {
        $priceHt = $this->wholesale_price_ht;
        $vatRate = (float) ($this->vat_rate_sale ?? 18);
        
        return round($priceHt * (1 + $vatRate / 100), 2);
    }

    /**
     * Détermine si une quantité bénéficie du prix de gros
     */
    public function qualifiesForWholesale(float|int $quantity): bool
    {
        if (!$this->hasWholesalePrice()) {
            return false;
        }
        
        return $quantity >= ($this->min_wholesale_qty ?? 10);
    }

    /**
     * Retourne le prix unitaire applicable selon la quantité
     * @param int $quantity Quantité commandée
     * @param bool $includingVat Si true, retourne le prix TTC, sinon HT
     * @return float Prix unitaire
     */
    public function getApplicablePrice(float|int $quantity = 1, bool $includingVat = true): float
    {
        if ($this->qualifiesForWholesale($quantity)) {
            return $includingVat ? $this->wholesale_price_ttc : $this->wholesale_price_ht;
        }
        
        return $includingVat ? $this->sale_price_ttc : $this->sale_price_ht;
    }

    /**
     * Retourne le type de prix applicable (retail/wholesale)
     */
    public function getPriceType(float|int $quantity = 1): string
    {
        return $this->qualifiesForWholesale($quantity) ? 'wholesale' : 'retail';
    }

    /**
     * Calcule l'économie réalisée avec le prix de gros
     */
    public function getWholesaleSavings(float|int $quantity): float
    {
        if (!$this->qualifiesForWholesale($quantity)) {
            return 0;
        }
        
        $retailTotal = $quantity * $this->sale_price_ttc;
        $wholesaleTotal = $quantity * $this->wholesale_price_ttc;
        
        return round($retailTotal - $wholesaleTotal, 2);
    }

    /**
     * Calcule le pourcentage de réduction du prix de gros
     */
    public function getWholesaleDiscountPercent(): float
    {
        if (!$this->hasWholesalePrice() || $this->sale_price_ht <= 0) {
            return 0;
        }
        
        $discount = $this->sale_price_ht - $this->wholesale_price_ht;
        return round(($discount / $this->sale_price_ht) * 100, 2);
    }

    /**
     * Catégories TVA pour e-MCeF (Bénin)
     * A = TVA 18% (standard)
     * B = Exonéré 0%
     * C = Exportation de produits taxables
     * D = Régime fiscal particulier
     * E = Taxe spécifique
     * F = Autre taxe
     */
    public static function getVatCategories(): array
    {
        $company = \Filament\Facades\Filament::getTenant();
        
        // Si e-MCeF est activé, utiliser les catégories béninoises
        if ($company?->emcef_enabled) {
            return [
                'A' => 'A - TVA 18% (standard)',
                'B' => 'B - Exonéré (0%)',
                'C' => 'C - Exportation taxable',
                'D' => 'D - Régime fiscal particulier',
                'E' => 'E - TPS (Taxe sur Prestations de Services)',
                'F' => 'F - Autre taxe',
            ];
        }
        
        // Catégories par défaut
        return [
            'S' => 'Standard (taux normal)',
            'AA' => 'Taux réduit',
            'Z' => 'Taux zéro',
            'E' => 'Exonéré de TVA',
            'O' => 'Non soumis à TVA',
        ];
    }

    /**
     * Taux de TVA courants
     * Bénin: 18% standard, 0% exonéré
     *
     * Les clés sont des textes : PHP arrondirait 5.50 à 5. Un taux déjà
     * enregistré mais absent de la liste y est ajouté, sinon le champ
     * afficherait le premier taux à sa place.
     */
    public static function getCommonVatRates(mixed $current = null): array
    {
        $rates = static::standardVatRates();
        $key = is_numeric($current) ? (string) (float) $current : null;

        return $key === null || isset($rates[$key])
            ? $rates
            : $rates + [$key => str_replace('.', ',', $key) . '%'];
    }

    private static function standardVatRates(): array
    {
        $company = \Filament\Facades\Filament::getTenant();
        
        // Si e-MCeF est activé (Bénin), utiliser les taux béninois
        if ($company?->emcef_enabled) {
            return [
                '18' => '18% - TVA standard (Groupe A)',
                '0' => '0% - Exonéré (Groupe B)',
            ];
        }
        
        // Taux par défaut (internationaux)
        return [
            '20' => '20% - Taux normal',
            '18' => '18% - TVA standard',
            '10' => '10% - Taux intermédiaire',
            '5.5' => '5,5% - Taux réduit',
            '0' => '0% - Exonéré',
        ];
    }
}
