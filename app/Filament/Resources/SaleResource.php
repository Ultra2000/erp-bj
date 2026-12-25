<?php

namespace App\Filament\Resources;

use App\Filament\Resources\SaleResource\Pages;
use App\Filament\Resources\SaleResource\RelationManagers;
use App\Filament\Traits\HasModuleCheck;
use App\Models\Sale;
use App\Models\Product;
use App\Models\SaleItem;
use App\Models\Warehouse;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;

class SaleResource extends Resource
{
    use HasModuleCheck;

    protected static ?string $model = Sale::class;
    protected static ?string $requiredModule = 'sales';

    protected static ?string $navigationIcon = 'heroicon-o-shopping-cart';
    protected static ?string $navigationGroup = 'Ventes';
    protected static ?int $navigationSort = 5;
    protected static ?string $navigationLabel = 'Ventes';
    protected static ?string $modelLabel = 'Vente';
    protected static ?string $pluralModelLabel = 'Ventes';

    public static function canAccess(): bool
    {
        $user = auth()->user();
        if (!$user) return false;

        $tenant = Filament::getTenant();
        if ($tenant && !$tenant->isModuleEnabled('sales')) {
            return false;
        }

        return $user->isAdmin() || $user->hasPermission('sales.view');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    /**
     * Optimisation: Eager loading des relations pour éviter N+1
     * Le scope WarehouseScope est appliqué automatiquement via le modèle Sale
     */
    public static function getEloquentQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return parent::getEloquentQuery()
            ->with(['customer', 'warehouse', 'bankAccount']);
    }

    /**
     * Récupère les entrepôts accessibles pour l'utilisateur courant
     */
    protected static function getAccessibleWarehouses(): \Illuminate\Database\Eloquent\Builder
    {
        $companyId = Filament::getTenant()?->id;
        $user = auth()->user();
        
        $query = Warehouse::where('company_id', $companyId)
            ->where('is_active', true);
        
        // Si l'utilisateur est restreint à des entrepôts spécifiques
        if ($user && $user->hasWarehouseRestriction()) {
            $warehouseIds = $user->accessibleWarehouseIds();
            if (!empty($warehouseIds)) {
                $query->whereIn('id', $warehouseIds);
            } else {
                $query->whereRaw('1 = 0'); // Aucun entrepôt
            }
        }
        
        return $query;
    }

    public static function form(Form $form): Form
    {
        $companyId = Filament::getTenant()?->id;
        $user = auth()->user();

        return $form
            ->disabled(fn (?Sale $record) => $record?->status === 'completed')
            ->schema([
                Forms\Components\Section::make('Informations de la vente')
                    ->schema([
                        Forms\Components\TextInput::make('invoice_number')
                            ->label('Numéro de facture')
                            ->disabled()
                            ->dehydrated(false),
                        Forms\Components\Select::make('customer_id')
                            ->label('Client')
                            ->relationship('customer', 'name', fn ($query) => $query->where('company_id', $companyId))
                            ->required()
                            ->searchable()
                            ->preload()
                            ->createOptionForm([
                                \App\Filament\Resources\CustomerResource::nameInput('Nom'),
                                Forms\Components\TextInput::make('phone')
                                    ->label('Téléphone')
                                    ->tel()
                                    ->maxLength(255),
                                Forms\Components\TextInput::make('email')
                                    ->label('Email')
                                    ->email()
                                    ->maxLength(255),
                                Forms\Components\TextInput::make('address')
                                    ->label('Adresse')
                                    ->maxLength(255),
                            ])
                            ->createOptionUsing(function (array $data) use ($companyId) {
                                $data['company_id'] = $companyId;
                                return \App\Models\Customer::create($data)->id;
                            }),
                        Forms\Components\Select::make('warehouse_id')
                            ->label('Entrepôt source')
                            ->options(fn () => static::getAccessibleWarehouses()->pluck('name', 'id'))
                            ->default(fn () => $user?->defaultWarehouse()?->id ?? Warehouse::getDefault($companyId)?->id)
                            ->required()
                            ->searchable()
                            ->reactive()
                            ->afterStateUpdated(fn (Forms\Set $set) => $set('items', [])),
                        Forms\Components\Select::make('status')
                            ->label('Statut')
                            ->options([
                                'pending' => 'En attente',
                                'completed' => 'Terminée',
                                'cancelled' => 'Annulée',
                            ])
                            ->required()
                            ->default('pending')
                            ->live(),
                        Forms\Components\Select::make('delivery_status')
                            ->label('Retrait de la marchandise')
                            ->options([
                                'delivered' => 'Emporté immédiatement',
                                'to_deliver' => 'À retirer (laissé en magasin)',
                            ])
                            ->default('delivered')
                            ->required()
                            ->native(false)
                            ->helperText('« À retirer » : payé/facturé mais la marchandise reste en magasin.'),
                        Forms\Components\Select::make('payment_method')
                            ->label('Mode de paiement')
                            ->options(function () {
                                $company = Filament::getTenant();
                                // Si e-MCeF est activé, utiliser les modes de paiement compatibles
                                if ($company?->emcef_enabled) {
                                    return [
                                        'cash' => 'Espèces',
                                        'card' => 'Carte bancaire',
                                        'transfer' => 'Virement bancaire',
                                        'mobile_money' => 'Mobile Money (MTN/Moov)',
                                        'check' => 'Chèque',
                                        'credit' => 'Crédit',
                                        'other' => 'Autre',
                                    ];
                                }
                                // Modes par défaut
                                return [
                                    'cash' => 'Espèces',
                                    'card' => 'Carte bancaire',
                                    'transfer' => 'Virement bancaire',
                                    'check' => 'Chèque',
                                    'mobile_money' => 'Mobile Money',
                                    'credit' => 'Crédit',
                                    'other' => 'Autre',
                                ];
                            })
                            ->required(),
                        Forms\Components\Radio::make('is_export')
                            ->label('Type de vente')
                            ->options([
                                false => '🏠 Vente locale',
                                true => '✈️ Vente à l\'exportation',
                            ])
                            ->default(false)
                            ->inline()
                            ->live()
                            ->afterStateUpdated(function ($state, Forms\Set $set, Forms\Get $get) {
                                $isExport = filter_var($state, FILTER_VALIDATE_BOOLEAN);
                                $items = $get('items') ?? [];
                                foreach ($items as $index => $item) {
                                    if ($isExport) {
                                        // Export : forcer Groupe C, TVA 0%
                                        $set("items.{$index}.vat_category", 'C');
                                        $set("items.{$index}.vat_rate", 0);
                                        $set("items.{$index}.tax_specific_amount", null);
                                        $set("items.{$index}.tax_specific_label", null);
                                        // Recalculer le total = HT pur (pas de TVA, pas de taxe spécifique)
                                        $qty = floatval($item['quantity'] ?? 0);
                                        $unitPrice = floatval($item['unit_price'] ?? 0);
                                        $set("items.{$index}.total_price", $qty * $unitPrice);
                                    } else {
                                        // Retour à la vente locale : restaurer depuis le produit
                                        $productId = $item['product_id'] ?? null;
                                        if ($productId) {
                                            $product = \App\Models\Product::find($productId);
                                            if ($product) {
                                                $company = \Filament\Facades\Filament::getTenant();
                                                $defaultVatRate = 0;
                                                $vatRate = (float) ($product->vat_rate_sale ?? $defaultVatRate);
                                                $set("items.{$index}.vat_category", $product->vat_category ?? ($company?->emcef_enabled ? 'B' : 'S'));
                                                $set("items.{$index}.vat_rate", $vatRate);
                                                $set("items.{$index}.tax_specific_amount", $product->tax_specific_amount);
                                                $set("items.{$index}.tax_specific_label", $product->tax_specific_label);
                                                $qty = floatval($item['quantity'] ?? 0);
                                                $unitPrice = floatval($item['unit_price'] ?? 0);
                                                $totalHt = $qty * $unitPrice;
                                                $vat = round($totalHt * ($vatRate / 100), 2);
                                                $taxSpec = $product->tax_specific_amount > 0 ? round($product->tax_specific_amount * $qty, 2) : 0;
                                                $set("items.{$index}.total_price", $totalHt + $vat + $taxSpec);
                                            }
                                        }
                                    }
                                }
                            })
                            ->helperText('Exportation : TVA exonérée, type EV pour e-MCeF')
                            ->visible(fn () => Filament::getTenant()?->emcef_enabled),
                    ])->columns(2),

                // Section e-MCeF (Bénin) - Affichée uniquement si certifiée
                Forms\Components\Section::make('Certification e-MCeF')
                    ->description('Informations de certification électronique DGI Bénin')
                    ->icon('heroicon-o-shield-check')
                    ->schema([
                        Forms\Components\Grid::make(4)
                            ->schema([
                                Forms\Components\Placeholder::make('emcef_status_display')
                                    ->label('Statut')
                                    ->content(fn (?Sale $record) => match ($record?->emcef_status) {
                                        'certified' => '✅ Certifiée',
                                        'submitted' => '🔄 Soumise',
                                        'pending' => '⏳ En attente',
                                        'error' => '❌ Erreur',
                                        'cancelled' => '🚫 Annulée',
                                        default => '-',
                                    }),
                                Forms\Components\Placeholder::make('emcef_nim_display')
                                    ->label('NIM')
                                    ->content(fn (?Sale $record) => $record?->emcef_nim ?? '-'),
                                Forms\Components\Placeholder::make('emcef_code_display')
                                    ->label('Code MECeF DGI')
                                    ->content(fn (?Sale $record) => $record?->emcef_code_mecef ?? '-'),
                                Forms\Components\Placeholder::make('emcef_certified_at_display')
                                    ->label('Certifiée le')
                                    ->content(fn (?Sale $record) => \App\Support\DateHelper::fmt($record?->emcef_certified_at) ?: '-'),
                            ]),
                        Forms\Components\Placeholder::make('emcef_counters_display')
                            ->label('Compteurs')
                            ->content(fn (?Sale $record) => $record?->emcef_counters ?? '-')
                            ->visible(fn (?Sale $record) => !empty($record?->emcef_counters)),
                        Forms\Components\Placeholder::make('emcef_error_display')
                            ->label('Erreur')
                            ->content(fn (?Sale $record) => $record?->emcef_error)
                            ->visible(fn (?Sale $record) => $record?->emcef_status === 'error'),
                    ])
                    ->visible(function (?Sale $record) {
                        $company = Filament::getTenant();
                        return $company?->emcef_enabled && $record && $record->emcef_status !== null && $record->emcef_status !== 'pending';
                    })
                    ->collapsed(fn (?Sale $record) => $record?->emcef_status === 'certified'),

                Forms\Components\Section::make('Articles')
                    ->schema([
                        Forms\Components\Repeater::make('items')
                            ->label('Articles')
                            ->schema([
                                Forms\Components\Select::make('product_id')
                                    ->label('Produit')
                                    ->options(function (Forms\Get $get) {
                                        $warehouseId = $get('../../warehouse_id');
                                        if (!$warehouseId) {
                                            // Fallback: tous les produits avec stock > 0
                                            return Product::whereHas('warehouses', fn ($q) => $q->where('quantity', '>', 0))
                                                ->pluck('name', 'id');
                                        }
                                        
                                        // Produits avec stock dans l'entrepôt sélectionné
                                        return \DB::table('product_warehouse')
                                            ->join('products', 'products.id', '=', 'product_warehouse.product_id')
                                            ->where('product_warehouse.warehouse_id', $warehouseId)
                                            ->where('product_warehouse.quantity', '>', 0)
                                            ->pluck('products.name', 'products.id');
                                    })
                                    ->required()
                                    ->searchable()
                                    ->preload()
                                    ->live()
                                    ->afterStateUpdated(function ($state, Forms\Set $set, Forms\Get $get) {
                                        if ($state) {
                                            $product = Product::find($state);
                                            if ($product) {
                                                $company = Filament::getTenant();
                                                $isExport = filter_var($get('../../is_export'), FILTER_VALIDATE_BOOLEAN);
                                                $defaultVatRate = 0;
                                                $defaultVatCategory = $company?->emcef_enabled ? 'B' : 'S';
                                                
                                                // Utiliser le prix de vente HT du produit (quantité initiale = 1)
                                                $set('unit_price', $product->sale_price_ht);
                                                $set('quantity', 1);
                                                $set('is_wholesale', false);
                                                $set('retail_unit_price', null);

                                                if ($isExport) {
                                                    // Export : forcer Groupe C, TVA 0%, pas de taxe spécifique
                                                    $set('vat_rate', 0.00);
                                                    $set('vat_category', 'C');
                                                    $set('tax_specific_amount', null);
                                                    $set('tax_specific_label', null);
                                                    $set('total_price', $product->sale_price_ht);
                                                } else {
                                                    $vatRate = (float) ($product->vat_rate_sale ?? $defaultVatRate);
                                                    $set('vat_rate', $vatRate);
                                                    $set('vat_category', $product->vat_category ?? $defaultVatCategory);
                                                    $set('tax_specific_amount', $product->tax_specific_amount);
                                                    $set('tax_specific_label', $product->tax_specific_label);
                                                    // Calculer le total TTC = HT + TVA + taxe spécifique
                                                    $totalHt = $product->sale_price_ht;
                                                    $vat = round($totalHt * ($vatRate / 100), 2);
                                                    $taxSpec = $product->tax_specific_amount > 0 ? round($product->tax_specific_amount * 1, 2) : 0;
                                                    $set('total_price', $totalHt + $vat + $taxSpec);
                                                }
                                                
                                                // Info prix de gros si disponible
                                                if ($product->hasWholesalePrice()) {
                                                    $set('wholesale_info', "Prix gros: " . number_format($product->wholesale_price_ht, 0, ',', ' ') . " (≥{$product->min_wholesale_qty})");
                                                } else {
                                                    $set('wholesale_info', null);
                                                }
                                                
                                                // Récupérer le stock disponible dans l'entrepôt
                                                $warehouseId = $get('../../warehouse_id');
                                                if ($warehouseId) {
                                                    $stock = \DB::table('product_warehouse')
                                                        ->where('product_id', $state)
                                                        ->where('warehouse_id', $warehouseId)
                                                        ->value('quantity') ?? 0;
                                                    $set('available_stock', $stock);
                                                }
                                            }
                                        }
                                    }),
                                Forms\Components\TextInput::make('available_stock')
                                    ->label('Dispo.')
                                    ->disabled()
                                    ->dehydrated(false),
                                Forms\Components\TextInput::make('quantity')
                                    ->label('Qté')
                                    ->required()
                                    ->numeric()
                                    ->step(0.001)
                                    ->default(1)
                                    ->minValue(0.001)
                                    ->maxValue(function (Forms\Get $get) {
                                        $productId = $get('product_id');
                                        $warehouseId = $get('../../warehouse_id');
                                        if ($productId && $warehouseId) {
                                            return \DB::table('product_warehouse')
                                                ->where('product_id', $productId)
                                                ->where('warehouse_id', $warehouseId)
                                                ->value('quantity') ?? 1;
                                        }
                                        return 999999;
                                    })
                                    ->live()
                                    ->afterStateUpdated(function ($state, Forms\Set $set, Forms\Get $get) {
                                        $quantity = floatval($state);
                                        $productId = $get('product_id');
                                        $vatRate = $get('vat_rate') ?? 0;
                                        
                                        if ($quantity && $productId) {
                                            $product = Product::find($productId);
                                            if ($product) {
                                                // Vérifier si le prix de gros s'applique
                                                $priceData = SaleItem::calculatePriceForQuantity($product, $quantity);
                                                
                                                $unitPrice = $priceData['unit_price'];
                                                $set('unit_price', $unitPrice);
                                                $set('is_wholesale', $priceData['is_wholesale']);
                                                $set('retail_unit_price', $priceData['retail_unit_price']);
                                                
                                                // Calculer le total TTC = HT + TVA + taxe spécifique
                                                $totalHt = $quantity * $unitPrice;
                                                $vat = round($totalHt * ($vatRate / 100), 2);
                                                $taxSpec = (float) ($get('tax_specific_amount') ?? 0);
                                                $taxSpecTotal = $taxSpec > 0 ? round($taxSpec * $quantity, 2) : 0;
                                                $set('total_price', $totalHt + $vat + $taxSpecTotal);
                                                
                                                // Message prix de gros
                                                if ($priceData['is_wholesale']) {
                                                    $savings = ($priceData['retail_unit_price'] - $unitPrice) * $quantity;
                                                    $set('wholesale_info', "✅ Prix GROS appliqué! Économie: " . number_format($savings, 0, ',', ' '));
                                                } elseif ($product->hasWholesalePrice()) {
                                                    $remaining = $product->min_wholesale_qty - $quantity;
                                                    $set('wholesale_info', "Encore {$remaining} unité(s) pour le prix gros (-" . $product->getWholesaleDiscountPercent() . "%)");
                                                }
                                            }
                                        } else {
                                            $unitPrice = $get('unit_price');
                                            if ($quantity && $unitPrice) {
                                                $totalHt = $quantity * $unitPrice;
                                                $vat = round($totalHt * ($vatRate / 100), 2);
                                                $taxSpec = (float) ($get('tax_specific_amount') ?? 0);
                                                $taxSpecTotal = $taxSpec > 0 ? round($taxSpec * $quantity, 2) : 0;
                                                $set('total_price', $totalHt + $vat + $taxSpecTotal);
                                            }
                                        }
                                    }),
                                Forms\Components\TextInput::make('unit_price')
                                    ->label('P.U. HT')
                                    ->required()
                                    ->numeric()
                                    ->suffix(fn () => Filament::getTenant()->currency ?? 'XOF')
                                    ->live()
                                    ->afterStateUpdated(function ($state, Forms\Set $set, Forms\Get $get) {
                                        $company = Filament::getTenant();
                                        $defaultVatRate = 0;
                                        $quantity = $get('quantity');
                                        $unitPrice = $state;
                                        $vatRate = $get('vat_rate') ?? $defaultVatRate;
                                        if ($quantity && $unitPrice) {
                                            $totalHt = $quantity * $unitPrice;
                                            $vat = round($totalHt * ($vatRate / 100), 2);
                                            $taxSpec = (float) ($get('tax_specific_amount') ?? 0);
                                            $taxSpecTotal = $taxSpec > 0 ? round($taxSpec * floatval($quantity), 2) : 0;
                                            $set('total_price', $totalHt + $vat + $taxSpecTotal);
                                        }
                                    }),
                                Forms\Components\Select::make('vat_rate')
                                    ->label('TVA')
                                    ->options(fn (Forms\Get $get) => Product::getCommonVatRates($get('vat_rate')))
                                    ->formatStateUsing(fn ($state) => (float) $state)
                                    ->default(0.00)
                                    ->selectablePlaceholder(false)
                                    ->live()
                                    ->afterStateUpdated(function ($state, Forms\Set $set, Forms\Get $get) {
                                        $company = Filament::getTenant();
                                        $defaultVatRate = 0;
                                        $quantity = $get('quantity');
                                        $unitPrice = $get('unit_price');
                                        $vatRate = $state ?? $defaultVatRate;
                                        if ($quantity && $unitPrice) {
                                            $totalHt = $quantity * $unitPrice;
                                            $vat = round($totalHt * ($vatRate / 100), 2);
                                            $taxSpec = (float) ($get('tax_specific_amount') ?? 0);
                                            $taxSpecTotal = $taxSpec > 0 ? round($taxSpec * floatval($quantity), 2) : 0;
                                            $set('total_price', $totalHt + $vat + $taxSpecTotal);
                                        }
                                    }),
                                Forms\Components\Hidden::make('vat_category')
                                    ->default(fn () => Filament::getTenant()?->emcef_enabled ? 'B' : 'S'),
                                Forms\Components\Hidden::make('tax_specific_amount')
                                    ->default(null),
                                Forms\Components\Hidden::make('tax_specific_label')
                                    ->default(null),
                                Forms\Components\Hidden::make('is_wholesale')
                                    ->default(false),
                                Forms\Components\Hidden::make('retail_unit_price'),
                                Forms\Components\TextInput::make('total_price')
                                    ->label('Total TTC')
                                    ->required()
                                    ->numeric()
                                    ->suffix(fn () => Filament::getTenant()->currency ?? 'XOF')
                                    ->disabled(),
                                Forms\Components\Placeholder::make('wholesale_info')
                                    ->label('')
                                    ->content(fn (Forms\Get $get) => $get('wholesale_info') 
                                        ? new \Illuminate\Support\HtmlString("<span class='text-xs text-green-600'>" . $get('wholesale_info') . "</span>")
                                        : null)
                                    ->hidden(fn (Forms\Get $get) => empty($get('wholesale_info'))),
                            ])
                            ->columns(6)
                            ->defaultItems(1)
                            ->reorderable(false)
                            ->columnSpanFull()
                            ->hidden(fn (Forms\Get $get) => !$get('warehouse_id')),
                    ]),

                Forms\Components\Section::make('Remise & Totaux')
                    ->schema([
                        Forms\Components\TextInput::make('discount_amount_input')
                            ->label('Remise (FCFA)')
                            ->numeric()->minValue(0)->default(0)
                            ->live(debounce: '750ms')
                            ->suffix(fn () => Filament::getTenant()->currency ?? 'XOF')
                            ->dehydrated(false)
                            ->afterStateUpdated(function ($state, Forms\Set $set, Forms\Get $get) {
                                $discountAmount = floatval($state ?? 0);
                                $items = $get('items') ?? [];
                                $total = 0;
                                foreach ($items as $item) {
                                    $total += floatval($item['total_price'] ?? 0);
                                }
                                if ($total > 0 && $discountAmount > 0) {
                                    $percent = ($discountAmount / $total) * 100;
                                    $set('discount_percent', min(round($percent, 6), 100));
                                } else {
                                    $set('discount_percent', 0);
                                }
                            }),
                        Forms\Components\Placeholder::make('discount_percent_display')
                            ->label('Soit en %')
                            ->content(function (Forms\Get $get) {
                                $percent = floatval($get('discount_percent') ?? 0);
                                if ($percent <= 0) return '-';
                                return new \Illuminate\Support\HtmlString(
                                    '<span style="color: #ef4444; font-weight: 600;">' . number_format($percent, 2, ',', ' ') . ' %</span>'
                                );
                            }),
                        Forms\Components\Hidden::make('discount_percent')->default(0)->live(),
                        Forms\Components\Placeholder::make('total_ht_display')
                            ->label('Total HT')
                            ->content(function (Forms\Get $get) {
                                $currency = Filament::getTenant()->currency ?? 'XOF';
                                $items = $get('items') ?? [];
                                $totalHt = 0;
                                $totalVat = 0;
                                foreach ($items as $item) {
                                    $qty = floatval($item['quantity'] ?? 0);
                                    $ht = floatval($item['unit_price'] ?? 0) * $qty;
                                    $totalHt += $ht;
                                    $totalVat += round($ht * floatval($item['vat_rate'] ?? 0) / 100);
                                }
                                if ($totalHt <= 0) return '-';
                                $discountAmount = floatval($get('discount_amount_input') ?? 0);
                                $subtotal = $totalHt + $totalVat;
                                if ($subtotal > 0 && $discountAmount > 0) {
                                    $totalHt = round($totalHt - $discountAmount * $totalHt / $subtotal);
                                }
                                return number_format($totalHt, 0, ',', ' ') . ' ' . $currency;
                            }),
                        Forms\Components\Placeholder::make('total_vat_display')
                            ->label('Total TVA')
                            ->content(function (Forms\Get $get) {
                                $currency = Filament::getTenant()->currency ?? 'XOF';
                                $items = $get('items') ?? [];
                                $totalHt = 0;
                                $totalVat = 0;
                                foreach ($items as $item) {
                                    $qty = floatval($item['quantity'] ?? 0);
                                    $ht = floatval($item['unit_price'] ?? 0) * $qty;
                                    $totalHt += $ht;
                                    $totalVat += round($ht * floatval($item['vat_rate'] ?? 0) / 100);
                                }
                                if ($totalVat <= 0) return '-';
                                $discountAmount = floatval($get('discount_amount_input') ?? 0);
                                $subtotal = $totalHt + $totalVat;
                                if ($subtotal > 0 && $discountAmount > 0) {
                                    $totalVat = round($totalVat - $discountAmount * $totalVat / $subtotal);
                                }
                                return number_format($totalVat, 0, ',', ' ') . ' ' . $currency;
                            }),
                        Forms\Components\Placeholder::make('total_ttc_display')
                            ->label('Total TTC')
                            ->content(function (Forms\Get $get) {
                                $currency = Filament::getTenant()->currency ?? 'XOF';
                                $items = $get('items') ?? [];
                                $totalHt = 0;
                                $totalVat = 0;
                                $totalTaxSpecific = 0;
                                foreach ($items as $item) {
                                    $qty = floatval($item['quantity'] ?? 0);
                                    $ht = floatval($item['unit_price'] ?? 0) * $qty;
                                    $totalHt += $ht;
                                    $totalVat += round($ht * floatval($item['vat_rate'] ?? 0) / 100);
                                    $taxSpec = floatval($item['tax_specific_amount'] ?? 0);
                                    if ($taxSpec > 0) $totalTaxSpecific += round($taxSpec * $qty);
                                }
                                $subtotal = $totalHt + $totalVat;
                                if ($subtotal <= 0) return '-';
                                $discountAmount = floatval($get('discount_amount_input') ?? 0);
                                $ttc = round($subtotal - $discountAmount + $totalTaxSpecific);
                                return new \Illuminate\Support\HtmlString(
                                    '<span style="font-weight: 700; font-size: 1.1em;">' . number_format($ttc, 0, ',', ' ') . ' ' . $currency . '</span>'
                                );
                            }),
                        Forms\Components\Hidden::make('total')->default(0),
                    ])->columns(5),

                // Section AIB (Bénin uniquement) — après les articles pour afficher le net à payer
                Forms\Components\Section::make('AIB (Acompte sur Impôt Bénéfices)')
                    ->description('Prélèvement fiscal obligatoire au Bénin')
                    ->schema([
                        Forms\Components\Select::make('aib_rate')
                            ->label('Taux AIB')
                            ->options([
                                'A' => 'Taux A (1%) - Client avec IFU',
                                'B' => 'Taux B (5%) - Client sans IFU',
                            ])
                            ->placeholder('Aucun (exonéré)')
                            ->live()
                            ->afterStateUpdated(function ($state, Forms\Get $get, Forms\Set $set, ?Sale $record) {
                                if ($record) {
                                    $record->aib_rate = $state;
                                    $record->aib_amount = $record->calculateAibAmount();
                                    $record->save();
                                }
                                // Mettre à jour les placeholders en temps réel (création & édition)
                                $items = $get('items') ?? [];
                                $totalHt = 0;
                                $totalTtc = 0;
                                foreach ($items as $item) {
                                    $qty = floatval($item['quantity'] ?? 0);
                                    $unitPrice = floatval($item['unit_price'] ?? 0);
                                    $ht = $qty * $unitPrice;
                                    $totalHt += $ht;
                                    $totalTtc += floatval($item['total_price'] ?? $ht);
                                }
                                $discountPercent = floatval($get('discount_percent') ?? 0);
                                $totalHt *= (1 - $discountPercent / 100);
                                $totalTtc *= (1 - $discountPercent / 100);
                                $aibPercent = match ($state) { 'A' => 1, 'B' => 5, default => 0 };
                                $aibAmount = round($totalHt * ($aibPercent / 100), 2);
                                $set('_aib_amount_calc', $aibAmount);
                                $set('_net_a_payer_calc', round($totalTtc + $aibAmount, 2));
                            })
                            ->helperText(function () {
                                $company = Filament::getTenant();
                                return match ($company?->aib_mode ?? 'auto') {
                                    'auto' => '🔄 Mode automatique : calculé selon l\'IFU du client',
                                    'manual' => '✋ Mode manuel : sélectionnez le taux applicable',
                                    'disabled' => '⛔ AIB désactivé pour cette entreprise',
                                };
                            }),
                        Forms\Components\Toggle::make('aib_exempt')
                            ->label('Exonérer cette vente de l\'AIB')
                            ->live()
                            ->afterStateUpdated(function ($state, Forms\Set $set, ?Sale $record) {
                                if ($record) {
                                    $record->aib_exempt = $state;
                                    if ($state) {
                                        $record->aib_rate = null;
                                        $record->aib_amount = 0;
                                    } else {
                                        $record->applyAib();
                                    }
                                    $record->save();
                                }
                                if ($state) {
                                    $set('_aib_amount_calc', 0);
                                    $set('_net_a_payer_calc', 0);
                                }
                            }),
                        Forms\Components\Hidden::make('_aib_amount_calc')->default(0)->dehydrated(false),
                        Forms\Components\Hidden::make('_net_a_payer_calc')->default(0)->dehydrated(false),
                        Forms\Components\Placeholder::make('aib_amount_display')
                            ->label('Montant AIB')
                            ->content(function (?Sale $record, Forms\Get $get) {
                                $currency = Filament::getTenant()->currency ?? 'XOF';
                                // En édition, utiliser la valeur stockée ; en création, la valeur calculée
                                if ($record && $record->aib_amount > 0) {
                                    return number_format($record->aib_amount, 0, ',', ' ') . ' ' . $currency;
                                }
                                $calc = floatval($get('_aib_amount_calc') ?? 0);
                                return $calc > 0 ? number_format($calc, 0, ',', ' ') . ' ' . $currency : '-';
                            }),
                        Forms\Components\Placeholder::make('total_with_aib_display')
                            ->label('Net à payer (TTC + AIB)')
                            ->content(function (?Sale $record, Forms\Get $get) {
                                $currency = Filament::getTenant()->currency ?? 'XOF';
                                if ($record && $record->aib_amount > 0) {
                                    return number_format($record->total_with_aib, 0, ',', ' ') . ' ' . $currency;
                                }
                                $calc = floatval($get('_net_a_payer_calc') ?? 0);
                                return $calc > 0 ? number_format($calc, 0, ',', ' ') . ' ' . $currency : '-';
                            })
                            ->extraAttributes(['class' => 'font-bold text-lg']),
                    ])
                    ->columns(3)
                    ->visible(fn () => Filament::getTenant()?->aib_mode !== 'disabled')
                    ->collapsed(fn (?Sale $record) => !$record || $record->aib_amount == 0),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('invoice_number')
                    ->label('Numéro de facture')
                    ->searchable(),
                Tables\Columns\TextColumn::make('type')
                    ->label('Type')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'credit_note' => 'danger',
                        default => 'primary',
                    })
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'credit_note' => 'Avoir',
                        default => 'Facture',
                    }),
                Tables\Columns\TextColumn::make('warehouse.name')
                    ->label('Entrepôt')
                    ->toggleable(),
                Tables\Columns\TextColumn::make('customer.name')
                    ->label('Client')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('created_by')
                    ->label('Opérateur')
                    ->getStateUsing(fn (Sale $record) => $record->createdBy?->name ?? $record->cashSession?->user?->name ?? '—')
                    ->icon('heroicon-m-user')
                    ->toggleable(),
                Tables\Columns\TextColumn::make('status')
                    ->label('Statut')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'completed' => 'success',
                        'cancelled' => 'danger',
                        default => 'warning',
                    })
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'completed' => 'Terminée',
                        'cancelled' => 'Annulée',
                        default => 'En attente',
                    }),
                Tables\Columns\TextColumn::make('payment_status')
                    ->label('Paiement')
                    ->badge()
                    ->color(fn (?string $state): string => match ($state) {
                        'paid' => 'success',
                        'partial' => 'warning',
                        'cancelled' => 'gray',
                        default => 'danger',
                    })
                    ->formatStateUsing(fn (?string $state): string => match ($state) {
                        'paid' => 'Payé',
                        'partial' => 'Partiel',
                        'cancelled' => 'Annulé',
                        default => 'Non payé',
                    }),
                Tables\Columns\TextColumn::make('delivery_status')
                    ->label('Retrait')
                    ->badge()
                    ->getStateUsing(fn (Sale $record): string => $record->delivery_status_label)
                    ->color(fn (string $state): string => match ($state) {
                        'À retirer' => 'warning',
                        'Annulé' => 'gray',
                        default => 'success',
                    }),
                Tables\Columns\TextColumn::make('total')
                    ->label('Total')
                    ->getStateUsing(fn (Sale $record) => $record->total + ($record->aib_amount ?? 0))
                    ->money(fn () => \Filament\Facades\Filament::getTenant()->currency)
                    ->sortable(),
                Tables\Columns\TextColumn::make('amount_paid')
                    ->label('Payé')
                    ->money(fn () => \Filament\Facades\Filament::getTenant()->currency)
                    ->color('success')
                    ->toggleable(),
                // e-MCeF (Bénin)
                Tables\Columns\TextColumn::make('emcef_status')
                    ->label('e-MCeF')
                    ->badge()
                    ->color(fn (?string $state): string => match ($state) {
                        'certified' => 'success',
                        'submitted' => 'info',
                        'pending' => 'warning',
                        'error' => 'danger',
                        'cancelled' => 'gray',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn (?string $state): string => match ($state) {
                        'certified' => '✅ Certifiée',
                        'submitted' => '🔄 Soumise',
                        'pending' => '⏳ En attente',
                        'error' => '❌ Erreur',
                        'cancelled' => '🚫 Annulée',
                        null => '-',
                        default => $state,
                    })
                    ->toggleable()
                    ->visible(fn () => Filament::getTenant()?->emcef_enabled ?? false),
                Tables\Columns\TextColumn::make('emcef_nim')
                    ->label('NIM')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->visible(fn () => Filament::getTenant()?->emcef_enabled ?? false)
                    ->copyable(),
                Tables\Columns\TextColumn::make('emcef_code_mecef')
                    ->label('Code MECeF')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->visible(fn () => Filament::getTenant()?->emcef_enabled ?? false)
                    ->copyable(),
                Tables\Columns\TextColumn::make('aib_rate')
                    ->label('AIB')
                    ->badge()
                    ->color(fn (?string $state): string => match ($state) {
                        'A' => 'success',
                        'B' => 'warning',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn (?string $state): string => match ($state) {
                        'A' => '1%',
                        'B' => '5%',
                        default => '-',
                    })
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->visible(fn () => Filament::getTenant()?->aib_mode !== 'disabled'),
                Tables\Columns\TextColumn::make('aib_amount')
                    ->label('Montant AIB')
                    ->money(fn () => Filament::getTenant()?->currency ?? 'XOF')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->visible(fn () => Filament::getTenant()?->aib_mode !== 'disabled'),
                Tables\Columns\TextColumn::make('created_at')
                    ->label('Créé le')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('updated_at')
                    ->label('Mis à jour le')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('warehouse_id')
                    ->label('Boutique')
                    ->relationship('warehouse', 'name')
                    ->searchable()
                    ->preload()
                    ->visible(fn () => auth()->user()?->isAdmin() || auth()->user()?->is_super_admin),
                Tables\Filters\SelectFilter::make('payment_status')
                    ->label('Statut paiement')
                    ->options([
                        'pending' => 'Non payé',
                        'unpaid' => 'Non payé',
                        'partial' => 'Paiement partiel',
                        'paid' => 'Payé',
                    ]),
                Tables\Filters\SelectFilter::make('status')
                    ->label('Statut vente')
                    ->options([
                        'pending' => 'En attente',
                        'completed' => 'Terminée',
                        'cancelled' => 'Annulée',
                    ]),
                Tables\Filters\SelectFilter::make('delivery_status')
                    ->label('Retrait')
                    ->options([
                        'to_deliver' => 'À retirer',
                        'delivered' => 'Retiré',
                    ])
                    ->query(fn ($query, array $data) => match ($data['value'] ?? null) {
                        'to_deliver' => $query->awaitingCollection(),
                        'delivered' => $query->where('sales.delivery_status', 'delivered'),
                        default => $query,
                    }),
                Tables\Filters\SelectFilter::make('type')
                    ->label('Type')
                    ->options([
                        'invoice' => 'Facture',
                        'credit_note' => 'Avoir',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return match ($data['value'] ?? null) {
                            'invoice' => $query->where(fn ($q) => $q->whereNull('type')->orWhere('type', '!=', 'credit_note')),
                            'credit_note' => $query->where('type', 'credit_note'),
                            default => $query,
                        };
                    }),
                Tables\Filters\SelectFilter::make('payment_method')
                    ->label('Mode de paiement')
                    ->options([
                        'cash' => 'Espèces',
                        'card' => 'Carte bancaire',
                        'transfer' => 'Virement',
                        'mobile_money' => 'Mobile Money',
                        'check' => 'Chèque',
                        'credit' => 'Crédit',
                        'other' => 'Autre',
                    ]),
                Tables\Filters\Filter::make('created_at')
                    ->label('Période')
                    ->form([
                        Forms\Components\DatePicker::make('from')->label('Du'),
                        Forms\Components\DatePicker::make('until')->label('Au'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when($data['from'] ?? null, fn (Builder $q, $d) => $q->whereDate('created_at', '>=', $d))
                            ->when($data['until'] ?? null, fn (Builder $q, $d) => $q->whereDate('created_at', '<=', $d));
                    })
                    ->indicateUsing(function (array $data): array {
                        $ind = [];
                        if ($data['from'] ?? null) {
                            $ind[] = 'Du ' . \Carbon\Carbon::parse($data['from'])->format('d/m/Y');
                        }
                        if ($data['until'] ?? null) {
                            $ind[] = 'Au ' . \Carbon\Carbon::parse($data['until'])->format('d/m/Y');
                        }
                        return $ind;
                    }),
                Tables\Filters\Filter::make('montant')
                    ->label('Montant')
                    ->form([
                        Forms\Components\TextInput::make('min')->label('Montant min')->numeric(),
                        Forms\Components\TextInput::make('max')->label('Montant max')->numeric(),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when($data['min'] ?? null, fn (Builder $q, $v) => $q->where('total', '>=', $v))
                            ->when($data['max'] ?? null, fn (Builder $q, $v) => $q->where('total', '<=', $v));
                    })
                    ->indicateUsing(function (array $data): array {
                        $ind = [];
                        if ($data['min'] ?? null) {
                            $ind[] = 'Min ' . number_format((float) $data['min'], 0, ',', ' ');
                        }
                        if ($data['max'] ?? null) {
                            $ind[] = 'Max ' . number_format((float) $data['max'], 0, ',', ' ');
                        }
                        return $ind;
                    }),
            ])
            ->filtersFormColumns(2)
            ->deferLoading() // Optimisation: Chargement différé via AJAX
            ->defaultSort('created_at', 'desc')
            ->paginated([10, 25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->actions([
                Tables\Actions\ViewAction::make()
                    ->label('Voir'),
                Tables\Actions\Action::make('mark_delivered')
                    ->label('Marquer comme retiré')
                    ->icon('heroicon-o-check-badge')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Confirmer le retrait')
                    ->modalDescription(fn (Sale $record) => 'Confirmer que le client a récupéré la marchandise de la vente ' . $record->invoice_number . ' ?')
                    ->visible(fn (Sale $record) => $record->isAwaitingCollection())
                    ->action(function (Sale $record) {
                        $record->markAsDelivered();
                        \Filament\Notifications\Notification::make()
                            ->title('Marchandise retirée')
                            ->body('La vente ' . $record->invoice_number . ' est marquée comme retirée.')
                            ->success()->send();
                    }),
                Tables\Actions\EditAction::make()
                    ->label('Modifier')
                    ->hidden(fn (Sale $record) => $record->status === 'completed'),
                Tables\Actions\Action::make('add_payment')
                    ->label('Paiement')
                    ->icon('heroicon-o-banknotes')
                    ->color('success')
                    ->hidden(fn (Sale $record) => ! $record->canReceivePayment())
                    ->form([
                        Forms\Components\DatePicker::make('payment_date')
                            ->label('Date')
                            ->default(now())
                            ->required(),
                        Forms\Components\Select::make('payment_method')
                            ->label('Mode de paiement')
                            ->options(function (Sale $record) {
                                $opts = \App\Models\Payment::METHODS;
                                $cust = $record->customer;
                                if ($cust && (int) $cust->savings_balance > 0) {
                                    $opts['savings'] = 'Épargne (solde : ' . number_format((int) $cust->savings_balance, 0, ',', ' ') . ' FCFA)';
                                }
                                return $opts;
                            })
                            ->required()
                            ->default('cash'),
                        Forms\Components\TextInput::make('amount')
                            ->label('Montant')
                            ->numeric()
                            ->required()
                            ->prefix('FCFA')
                            ->default(fn (Sale $record) => $record->remaining_amount),
                        Forms\Components\TextInput::make('reference')
                            ->label('Référence'),
                        Forms\Components\Textarea::make('notes')
                            ->label('Notes'),
                    ])
                    ->action(function (Sale $record, array $data) {
                        $method = $data['payment_method'];
                        $amount = (int) round((float) $data['amount']);
                        $totalDue = (float) $record->total + (float) ($record->aib_amount ?? 0);
                        if ((float) $record->amount_paid + $amount > $totalDue) {
                            \Filament\Notifications\Notification::make()
                                ->title('Montant trop élevé')
                                ->body('Le paiement dépasse le montant restant dû.')
                                ->danger()
                                ->send();
                            return;
                        }

                        // Paiement depuis l'épargne : on débite le solde du client
                        if ($method === 'savings') {
                            $cust = $record->customer;
                            if (! $cust || (int) $cust->savings_balance < $amount) {
                                \Filament\Notifications\Notification::make()
                                    ->title('Solde d\'épargne insuffisant')
                                    ->danger()->send();
                                return;
                            }
                            try {
                                $cust->spendSavings($amount, [
                                    'sale_id' => $record->id,
                                    'reference' => $record->invoice_number,
                                    'notes' => 'Paiement facture ' . $record->invoice_number,
                                ]);
                            } catch (\Throwable $e) {
                                \Filament\Notifications\Notification::make()
                                    ->title('Paiement épargne impossible')->body($e->getMessage())->danger()->send();
                                return;
                            }
                        }

                        $record->payments()->create([
                            'company_id' => $record->company_id,
                            'amount' => $amount,
                            'payment_method' => $method,
                            'payment_date' => $data['payment_date'],
                            'reference' => $data['reference'] ?? null,
                            'account_number' => $method === 'savings' ? '419000' : (\App\Models\Payment::ACCOUNTS[$method] ?? '512000'),
                            'notes' => $data['notes'] ?? null,
                            'created_by' => auth()->id(),
                        ]);

                        $record->updatePaymentStatus();

                        \Filament\Notifications\Notification::make()
                            ->title('Paiement enregistré')
                            ->body($method === 'savings'
                                ? 'Réglé depuis l\'épargne. Nouveau solde client : ' . number_format((int) $record->customer->fresh()->savings_balance, 0, ',', ' ') . ' FCFA'
                                : null)
                            ->success()
                            ->send();
                    }),
                Tables\Actions\DeleteAction::make()
                    ->label('Supprimer')
                    ->hidden(fn (Sale $record) => $record->status === 'completed'),
                Tables\Actions\Action::make('invoice')
                    ->label('Facture')
                    ->icon('heroicon-o-document-text')
                    ->url(fn (Sale $record): string => route('sales.invoice', $record))
                    ->openUrlInNewTab(),
                Tables\Actions\Action::make('preview')
                    ->label('Prévisualiser')
                    ->icon('heroicon-o-eye')
                    ->color('secondary')
                    ->url(fn (Sale $record): string => route('sales.invoice.preview', $record))
                    ->openUrlInNewTab(),
                Tables\Actions\Action::make('send_email')
                    ->label('Envoyer email')
                    ->icon('heroicon-o-paper-airplane')
                    ->form([
                        Forms\Components\TextInput::make('email')
                            ->label('Destinataire')
                            ->email()
                            ->required(),
                        Forms\Components\Textarea::make('message')
                            ->label('Message (optionnel)')
                            ->rows(3),
                    ])
                    ->action(function (array $data, Sale $record) {
                        \Mail::to($data['email'])->send(new \App\Mail\InvoiceMail('sale', $record, $data['message'] ?? ''));
                    })
                    ->requiresConfirmation()
                    ->modalHeading('Envoyer la facture par email')
                    ->modalButton('Envoyer')
                    ->color('success'),
                // e-MCeF Actions (Bénin)
                Tables\Actions\Action::make('certify_emcef')
                    ->label('Certifier (e-MCeF)')
                    ->icon('heroicon-o-shield-check')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Certifier la facture')
                    ->modalDescription('Voulez-vous certifier cette facture auprès de la DGI Bénin (e-MCeF) ?')
                    ->action(function (Sale $record) {
                        $company = \Filament\Facades\Filament::getTenant();
                        if (!$company->emcef_enabled) {
                            \Filament\Notifications\Notification::make()
                                ->title('e-MCeF non configuré')
                                ->body('Veuillez d\'abord configurer e-MCeF dans les paramètres.')
                                ->danger()
                                ->send();
                            return;
                        }
                        
                        $emcefService = new \App\Services\EmcefService($company);
                        $result = $emcefService->submitInvoice($record);
                        
                        if ($result['success']) {
                            \Filament\Notifications\Notification::make()
                                ->title('Facture certifiée !')
                                ->body('NIM: ' . $record->fresh()->emcef_nim . ' | Code: ' . $record->fresh()->emcef_code_mecef)
                                ->success()
                                ->send();
                        } else {
                            \Filament\Notifications\Notification::make()
                                ->title('Erreur de certification')
                                ->body($result['error'] ?? 'Erreur inconnue')
                                ->danger()
                                ->send();
                        }
                    })
                    ->visible(function (Sale $record) {
                        $company = \Filament\Facades\Filament::getTenant();
                        return $company?->emcef_enabled 
                            && $record->status === 'completed' 
                            && !in_array($record->emcef_status, ['certified', 'submitted']);
                    }),
                Tables\Actions\Action::make('view_emcef_details')
                    ->label('Détails e-MCeF')
                    ->icon('heroicon-o-document-magnifying-glass')
                    ->color('info')
                    ->modalHeading('Détails de certification e-MCeF')
                    ->modalContent(fn (Sale $record) => view('filament.modals.emcef-details', ['sale' => $record]))
                    ->modalSubmitAction(false)
                    ->visible(fn (Sale $record) => $record->emcef_status === 'certified'),
                Tables\Actions\Action::make('retry_emcef')
                    ->label('Réessayer e-MCeF')
                    ->icon('heroicon-o-arrow-path')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalHeading('Réessayer la certification')
                    ->modalDescription(function (Sale $record) {
                        if ($record->emcef_status === 'submitted' && $record->emcef_submitted_at) {
                            $minutes = now()->diffInMinutes($record->emcef_submitted_at);
                            if ($minutes < 2) {
                                return "La facture a été soumise il y a {$minutes} minute(s). La confirmation sera retentée.";
                            }
                            return "Le délai de 2 minutes est dépassé ({$minutes} min). La facture sera re-soumise entièrement.";
                        }
                        return 'Voulez-vous réessayer la certification de cette facture ?';
                    })
                    ->action(function (Sale $record) {
                        $company = \Filament\Facades\Filament::getTenant();
                        if (!$company->emcef_enabled) {
                            \Filament\Notifications\Notification::make()
                                ->title('e-MCeF non configuré')
                                ->danger()
                                ->send();
                            return;
                        }

                        // Exécution immédiate (pas de job) pour le retry manuel
                        $emcefService = new \App\Services\EmcefService($company);
                        $result = $emcefService->submitInvoice($record);
                        
                        if ($result['success']) {
                            \Filament\Notifications\Notification::make()
                                ->title('Facture certifiée !')
                                ->body('NIM: ' . $record->fresh()->emcef_nim . ' | Code: ' . $record->fresh()->emcef_code_mecef)
                                ->success()
                                ->send();
                        } else {
                            \Filament\Notifications\Notification::make()
                                ->title('Erreur de certification')
                                ->body($result['error'] ?? 'Erreur inconnue')
                                ->danger()
                                ->send();
                        }
                    })
                    ->visible(fn (Sale $record) => in_array($record->emcef_status, ['error', 'submitted'])),
                // Action pour confirmer uniquement (facture déjà soumise)
                Tables\Actions\Action::make('confirm_emcef_only')
                    ->label('Confirmer (2 min)')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Confirmer la facture')
                    ->modalDescription(function (Sale $record) {
                        if ($record->emcef_submitted_at) {
                            $seconds = now()->diffInSeconds($record->emcef_submitted_at);
                            $remaining = max(0, 120 - $seconds);
                            return "⏱️ Temps restant estimé : " . floor($remaining / 60) . "min " . ($remaining % 60) . "s. Confirmer maintenant ?";
                        }
                        return 'Confirmer cette facture auprès de la DGI ?';
                    })
                    ->action(function (Sale $record) {
                        $company = \Filament\Facades\Filament::getTenant();
                        $emcefService = new \App\Services\EmcefService($company);
                        $result = $emcefService->confirmInvoice($record);
                        
                        if ($result['success']) {
                            \Filament\Notifications\Notification::make()
                                ->title('Facture confirmée !')
                                ->body('NIM: ' . $record->fresh()->emcef_nim)
                                ->success()
                                ->send();
                        } else {
                            \Filament\Notifications\Notification::make()
                                ->title('Erreur de confirmation')
                                ->body($result['error'] ?? 'Délai peut-être dépassé. Utilisez "Réessayer" pour resoumettre.')
                                ->danger()
                                ->send();
                        }
                    })
                    ->visible(fn (Sale $record) => $record->emcef_status === 'submitted' && !empty($record->emcef_uid)),
                Tables\Actions\Action::make('credit_note')
                    ->label('Générer un avoir')
                    ->icon('heroicon-o-receipt-refund')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading('Générer un avoir')
                    ->modalDescription(function (Sale $record) {
                        $company = \Filament\Facades\Filament::getTenant();
                        $desc = 'Voulez-vous vraiment générer un avoir pour cette facture ? Cela créera une nouvelle facture négative et réintégrera le stock.';

                        $savings = array_sum(\App\Support\SaleRefund::savingsToRestore($record));
                        if ($savings > 0) {
                            $desc .= ' ' . number_format($savings, 0, ',', ' ') . ' FCFA seront remis sur l\'épargne du client.';
                        }

                        if ($company?->emcef_enabled) {
                            if ($record->emcef_status !== 'certified' || empty($record->emcef_code_mecef)) {
                                return $desc . "\n\n⚠️ La facture d'origine n'est pas certifiée e-MCeF : l'avoir sera créé en interne mais ne sera pas transmis à la DGI.";
                            }
                            $desc .= "\n\n✅ L'avoir sera automatiquement certifié e-MCeF avec référence à la facture " . $record->emcef_code_mecef;
                        }
                        return $desc;
                    })
                    ->form([
                        Forms\Components\Select::make('refund_session_id')
                            ->label('Caisse qui rend l\'argent au client')
                            ->options(fn (Sale $record) => \App\Support\SaleRefund::sessionOptions($record->company_id))
                            ->default(fn (Sale $record) => \App\Support\SaleRefund::defaultSessionId($record, auth()->id()))
                            ->placeholder('Aucune caisse')
                            ->helperText(function (Sale $record) {
                                $amount = number_format(\App\Support\SaleRefund::cashAmount($record), 0, ',', ' ') . ' FCFA';

                                return \App\Support\SaleRefund::sessionOptions($record->company_id) === []
                                    ? "Aucune caisse n'est ouverte : les {$amount} en espèces ne seront déduits d'aucune caisse."
                                    : "{$amount} en espèces seront déduits du montant attendu dans cette caisse.";
                            })
                            ->visible(fn (Sale $record) => \App\Support\SaleRefund::cashAmount($record) > 0),
                    ])
                    ->action(function (Sale $record, array $data) {
                        $company = \Filament\Facades\Filament::getTenant();

                        // On ne certifie l'avoir e-MCeF que si la facture d'origine est
                        // certifiée (la DGI exige la référence de la facture certifiée).
                        // Sinon l'avoir est quand même créé en interne (annulation +
                        // réintégration du stock), mais non transmis à la DGI.
                        $willCertify = $company?->emcef_enabled
                            && $record->emcef_status === 'certified'
                            && ! empty($record->emcef_code_mecef);

                        // 1. Dupliquer la vente en avoir
                        $creditNote = $record->replicate([
                            'invoice_number', 
                            'security_hash', 
                            'previous_hash', 
                            'created_at', 
                            'updated_at',
                            // Propre à l'envoi de la caisse, unique par vente
                            'pos_reference',
                            // Reset e-MCeF fields
                            'emcef_uid',
                            'emcef_submitted_at',
                            'emcef_nim',
                            'emcef_code_mecef',
                            'emcef_qr_code',
                            'emcef_counters',
                            'emcef_status',
                            'emcef_certified_at',
                            'emcef_error',
                        ]);
                        $creditNote->type = 'credit_note';
                        $creditNote->parent_id = $record->id;
                        // L'avoir n'est pas une vente de la caisse : c'est le remboursement
                        // (étape 2.c) qui est rattaché à la caisse qui rend l'argent.
                        $creditNote->cash_session_id = null;
                        $creditNote->status = 'completed';
                        $creditNote->notes = "Avoir annulant la facture n°{$record->invoice_number}";
                        $creditNote->total = -abs($record->total);
                        $creditNote->total_ht = -abs($record->total_ht ?? 0);
                        $creditNote->total_vat = -abs($record->total_vat ?? 0);
                        $creditNote->emcef_status = $willCertify ? 'pending' : null;
                        $creditNote->save();

                        // 2. Dupliquer les articles avec les mêmes taux TVA
                        foreach ($record->items as $item) {
                            $line = $creditNote->items()->make([
                                'product_id' => $item->product_id,
                                'quantity' => $item->quantity,
                                'unit_price' => $item->unit_price, // Prix positif
                                'total_price' => $item->quantity * $item->unit_price, // Total positif (le type credit_note indique l'inversion)
                                'vat_rate' => $item->vat_rate ?? 0,
                                'vat_category' => $item->vat_category ?? 'A',
                                'tax_specific_amount' => $item->tax_specific_amount,
                                'tax_specific_label' => $item->tax_specific_label,
                            ]);
                            // L'avoir annule exactement le montant de la ligne
                            $line->ttcTotal = (float) $item->total_price - (float) $item->tax_specific_total;
                            $line->save();
                        }
                        
                        // 2.b La facture d'origine est annulée par l'avoir : la part non
                        //      réglée n'est plus due (plus de créance) et aucun paiement
                        //      ne peut plus être enregistré sur la facture ni sur l'avoir.
                        $record->payment_status = 'cancelled';
                        $record->saveQuietly();
                        $creditNote->payment_status = 'cancelled';
                        $creditNote->saveQuietly();

                        // 2.c Argent rendu au client, sorti de la caisse choisie
                        $refundSessionId = \App\Support\SaleRefund::cashAmount($record) > 0
                            ? ($data['refund_session_id'] ?? null)
                            : \App\Support\SaleRefund::defaultSessionId($record, auth()->id());
                        \App\Support\SaleRefund::record($record, $creditNote, $refundSessionId ? (int) $refundSessionId : null);

                        // 2.d Épargne utilisée pour payer : remise sur le solde du client
                        $restored = \App\Support\SaleRefund::restoreSavings($record, $creditNote->invoice_number, 'Avoir sur la facture ' . $record->invoice_number);
                        if ($restored > 0) {
                            \Filament\Notifications\Notification::make()
                                ->title('Épargne remise au client')
                                ->body(number_format($restored, 0, ',', ' ') . ' FCFA ont été remis sur son solde d\'épargne.')
                                ->success()
                                ->send();
                        }

                        // 3. Certifier automatiquement l'avoir uniquement si la facture
                        //    d'origine est certifiée (référence DGI disponible).
                        if ($willCertify) {
                            $emcefService = new \App\Services\EmcefService($company);
                            $result = $emcefService->submitInvoice($creditNote);

                            if ($result['success']) {
                                \Filament\Notifications\Notification::make()
                                    ->title('Avoir créé et certifié !')
                                    ->body('NIM: ' . $creditNote->fresh()->emcef_nim . ' | Réf. facture: ' . $record->emcef_code_mecef)
                                    ->success()
                                    ->send();
                            } else {
                                \Filament\Notifications\Notification::make()
                                    ->title('Avoir créé mais erreur e-MCeF')
                                    ->body($result['error'] ?? 'Erreur inconnue. Vous pouvez réessayer manuellement.')
                                    ->warning()
                                    ->send();
                            }
                        } elseif ($company?->emcef_enabled) {
                            \Filament\Notifications\Notification::make()
                                ->title('Avoir créé (non transmis à la DGI)')
                                ->body('L\'avoir ' . $creditNote->invoice_number . ' a été créé. La facture d\'origine n\'étant pas certifiée e-MCeF, l\'avoir n\'a pas été transmis à la DGI.')
                                ->warning()
                                ->send();
                        } else {
                            \Filament\Notifications\Notification::make()
                                ->title('Avoir créé')
                                ->body('L\'avoir ' . $creditNote->invoice_number . ' a été créé.')
                                ->success()
                                ->send();
                        }
                        
                        // Redirection vers l'avoir créé
                        return redirect()->to(SaleResource::getUrl('edit', ['record' => $creditNote]));
                    })
                    ->visible(fn (Sale $record) => $record->status === 'completed' && $record->type === 'invoice' && !$record->creditNotes()->exists()),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make()
                        ->label('Supprimer la sélection')
                        ->before(function (\Illuminate\Database\Eloquent\Collection $records, Tables\Actions\DeleteBulkAction $action) {
                            if ($records->contains('status', 'completed')) {
                                \Filament\Notifications\Notification::make()
                                    ->danger()
                                    ->title('Action refusée')
                                    ->body('Impossible de supprimer des ventes terminées.')
                                    ->send();
                                
                                $action->halt();
                            }
                        }),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\ItemsRelationManager::class,
            RelationManagers\PaymentsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSales::route('/'),
            'create' => Pages\CreateSale::route('/create'),
            'view' => Pages\ViewSale::route('/{record}'),
            'edit' => Pages\EditSale::route('/{record}/edit'),
        ];
    }
}

