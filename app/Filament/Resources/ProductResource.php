<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ProductResource\Pages;
use App\Filament\Resources\ProductResource\RelationManagers;
use App\Filament\Traits\RestrictedForCashier;
use App\Models\Product;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Str;
use Filament\Tables\Actions\Action;
use App\Models\Product as ProductModel;

class ProductResource extends Resource
{
    use RestrictedForCashier;
    protected static ?string $model = Product::class;

    protected static ?string $navigationIcon = 'heroicon-o-cube';

    protected static ?string $navigationGroup = 'Stocks & Achats';
    protected static ?int $navigationSort = 1;
    protected static ?string $navigationLabel = 'Produits';
    protected static ?string $modelLabel = 'Produit';
    protected static ?string $pluralModelLabel = 'Produits';

    public static function canAccess(): bool
    {
        if (! \App\Support\Modules::opens(static::class)) {
            return false;
        }

        $user = auth()->user();
        return $user && ($user->isAdmin() || $user->hasPermission('products.view'));
    }

    /**
     * Optimisation: Eager loading des relations pour éviter N+1
     * + Filtrage par entrepôt pour les utilisateurs restreints
     */
    public static function getEloquentQuery(): \Illuminate\Database\Eloquent\Builder
    {
        $query = parent::getEloquentQuery()
            ->with(['supplier', 'warehouses']);
        
        // Appliquer le filtrage par entrepôt si l'utilisateur est restreint
        $user = auth()->user();
        if ($user && $user->hasWarehouseRestriction()) {
            $warehouseIds = $user->accessibleWarehouseIds();
            if (!empty($warehouseIds)) {
                // Ne montrer que les produits qui ont du stock dans les entrepôts de l'utilisateur
                $query->whereHas('warehouses', function ($q) use ($warehouseIds) {
                    $q->whereIn('warehouses.id', $warehouseIds);
                });
            } else {
                // Pas d'entrepôt assigné = aucun produit visible
                $query->whereRaw('1 = 0');
            }
        }
        
        return $query;
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Informations générales')
                    ->schema([
                        Forms\Components\TextInput::make('name')
                            ->label('Nom')
                            ->required()
                            ->maxLength(255),
                        Forms\Components\TextInput::make('code')
                            ->label('Code interne')
                            ->maxLength(255)
                            ->helperText('Généré automatiquement à la création')
                            ->disabled()
                            ->dehydrated(false)
                            ->visibleOn('edit'),
                        Forms\Components\TextInput::make('barcode')
                            ->label('Code-barres')
                            ->maxLength(255)
                            ->dehydrateStateUsing(fn (?string $state) => trim((string) $state) ?: null)
                            ->rule(fn (?Product $record) => function (string $attribute, mixed $value, \Closure $fail) use ($record) {
                                $other = Product::where('company_id', Filament::getTenant()?->id)
                                    ->where('barcode', trim((string) $value))
                                    ->when($record, fn (Builder $query) => $query->whereKeyNot($record->id))
                                    ->value('name');
                                if ($other !== null) {
                                    $fail("Ce code-barres est déjà celui du produit « {$other} ».");
                                }
                            })
                            ->helperText('Celui de l’emballage : la caisse le reconnaît au scan. Vide : le code interne sert d’étiquette.')
                            ->placeholder('Scannez ou saisissez le code-barres')
                            ->suffixIcon('heroicon-o-qr-code'),
                        Forms\Components\Select::make('barcode_type')
                            ->label('Type code-barres')
                            ->options([
                                'code128' => 'Code 128',
                            ])
                            ->default('code128')
                            ->disabled()
                            ->dehydrated(),
                        Forms\Components\Textarea::make('description')
                            ->label('Description')
                            ->maxLength(1000)
                            ->columnSpanFull(),
                    ])->columns(2),

                Forms\Components\Section::make('Prix et TVA')
                    ->description('Saisissez les prix HT - les prix TTC seront calculés automatiquement')
                    ->schema([
                        // Toggle pour choisir si on saisit en HT ou TTC
                        Forms\Components\Toggle::make('prices_include_vat')
                            ->label('Les prix saisis sont TTC')
                            ->default(false)
                            ->helperText('Activez si vous saisissez des prix TTC (ex: prix affichés en magasin)')
                            ->live()
                            ->columnSpanFull(),

                        // Section Achat
                        Forms\Components\Fieldset::make('Prix d\'achat (fournisseur)')
                            ->schema([
                                Forms\Components\TextInput::make('purchase_price')
                                    ->label(fn (Forms\Get $get) => $get('prices_include_vat') ? 'Prix d\'achat TTC' : 'Prix d\'achat HT')
                                    ->required()
                                    ->numeric()
                                    ->minValue(0)
                                    ->default(0)
                                    ->live(onBlur: true)
                                    ->suffix(fn () => Filament::getTenant()->currency ?? 'XOF')
                                    ->afterStateUpdated(function ($state, Forms\Get $get, Forms\Set $set) {
                                        $vatRate = (float) ($get('vat_rate_purchase') ?? 20);
                                        $pricesTtc = $get('prices_include_vat');
                                        
                                        if ($pricesTtc && $vatRate > 0) {
                                            // Prix saisi est TTC, calculer HT
                                            $ht = round((float)$state / (1 + $vatRate / 100), 2);
                                            $set('purchase_price_ht', $ht);
                                        } else {
                                            // Prix saisi est HT
                                            $set('purchase_price_ht', (float)$state);
                                        }
                                    }),
                                Forms\Components\Select::make('vat_rate_purchase')
                                    ->label('TVA Achat')
                                    ->options(fn (Forms\Get $get) => Product::getCommonVatRates($get('vat_rate_purchase')))
                                    ->formatStateUsing(fn ($state) => (float) $state)
                                    ->default(0.00)
                                    ->live()
                                    ->afterStateUpdated(function ($state, Forms\Get $get, Forms\Set $set) {
                                        $price = (float) ($get('purchase_price') ?? 0);
                                        $vatRate = (float) $state;
                                        $pricesTtc = $get('prices_include_vat');
                                        
                                        if ($pricesTtc && $vatRate > 0) {
                                            $ht = round($price / (1 + $vatRate / 100), 2);
                                            $set('purchase_price_ht', $ht);
                                        } else {
                                            $set('purchase_price_ht', $price);
                                        }
                                    }),
                                Forms\Components\Placeholder::make('purchase_price_calculated')
                                    ->label(fn (Forms\Get $get) => $get('prices_include_vat') ? 'Prix HT calculé' : 'Prix TTC calculé')
                                    ->content(function (Forms\Get $get) {
                                        $price = (float) ($get('purchase_price') ?? 0);
                                        $vatRate = (float) ($get('vat_rate_purchase') ?? 20);
                                        $pricesTtc = $get('prices_include_vat');
                                        $currency = Filament::getTenant()->currency ?? 'XOF';
                                        
                                        if ($pricesTtc) {
                                            $ht = $vatRate > 0 ? round($price / (1 + $vatRate / 100), 2) : $price;
                                            return number_format($ht, 0, ',', ' ') . ' ' . $currency . ' HT';
                                        } else {
                                            $ttc = round($price * (1 + $vatRate / 100), 2);
                                            return number_format($ttc, 0, ',', ' ') . ' ' . $currency . ' TTC';
                                        }
                                    }),
                            ])->columns(3),

                        // Section Vente
                        Forms\Components\Fieldset::make('Prix de vente (client)')
                            ->schema([
                                Forms\Components\TextInput::make('price')
                                    ->label(fn (Forms\Get $get) => $get('prices_include_vat') ? 'Prix de vente TTC' : 'Prix de vente HT')
                                    ->required()
                                    ->numeric()
                                    ->minValue(0)
                                    ->default(0)
                                    ->live(onBlur: true)
                                    ->suffix(fn () => Filament::getTenant()->currency ?? 'XOF')
                                    ->afterStateUpdated(function ($state, Forms\Get $get, Forms\Set $set) {
                                        $vatRate = (float) ($get('vat_rate_sale') ?? 20);
                                        $pricesTtc = $get('prices_include_vat');
                                        
                                        if ($pricesTtc && $vatRate > 0) {
                                            $ht = round((float)$state / (1 + $vatRate / 100), 2);
                                            $set('sale_price_ht', $ht);
                                        } else {
                                            $set('sale_price_ht', (float)$state);
                                        }
                                    }),
                                Forms\Components\Select::make('vat_rate_sale')
                                    ->label('TVA Vente')
                                    ->options(fn (Forms\Get $get) => Product::getCommonVatRates($get('vat_rate_sale')))
                                    ->formatStateUsing(fn ($state) => (float) $state)
                                    ->default(0.00)
                                    ->live()
                                    ->afterStateUpdated(function ($state, Forms\Get $get, Forms\Set $set) {
                                        $price = (float) ($get('price') ?? 0);
                                        $vatRate = (float) $state;
                                        $pricesTtc = $get('prices_include_vat');
                                        
                                        if ($pricesTtc && $vatRate > 0) {
                                            $ht = round($price / (1 + $vatRate / 100), 2);
                                            $set('sale_price_ht', $ht);
                                        } else {
                                            $set('sale_price_ht', $price);
                                        }
                                    }),
                                Forms\Components\Placeholder::make('sale_price_calculated')
                                    ->label(fn (Forms\Get $get) => $get('prices_include_vat') ? 'Prix HT calculé' : 'Prix TTC calculé')
                                    ->content(function (Forms\Get $get) {
                                        $price = (float) ($get('price') ?? 0);
                                        $vatRate = (float) ($get('vat_rate_sale') ?? 20);
                                        $pricesTtc = $get('prices_include_vat');
                                        $currency = Filament::getTenant()->currency ?? 'XOF';
                                        
                                        if ($pricesTtc) {
                                            $ht = $vatRate > 0 ? round($price / (1 + $vatRate / 100), 2) : $price;
                                            return number_format($ht, 0, ',', ' ') . ' ' . $currency . ' HT';
                                        } else {
                                            $ttc = round($price * (1 + $vatRate / 100), 2);
                                            return number_format($ttc, 0, ',', ' ') . ' ' . $currency . ' TTC';
                                        }
                                    }),
                            ])->columns(3),

                        // Catégorie TVA pour facturation électronique
                        Forms\Components\Select::make('vat_category')
                            ->label(fn () => Filament::getTenant()?->emcef_enabled ? 'Groupe TVA e-MCeF' : 'Catégorie TVA')
                            ->options(Product::getVatCategories())
                            ->default(fn () => Filament::getTenant()?->emcef_enabled ? 'B' : 'S')
                            ->helperText(fn () => Filament::getTenant()?->emcef_enabled 
                                ? 'Groupe de taxation DGI Bénin (A=18%, B=0%, C=Export, E=TPS)' 
                                : 'Utilisé pour la facturation électronique')
                            ->visible(fn () => (Filament::getTenant()?->isModuleEnabled('e_invoicing') ?? false) || (Filament::getTenant()?->emcef_enabled ?? false))
                            ->live()
                            ->afterStateUpdated(function ($state, Forms\Set $set, Forms\Get $get) {
                                if ($state === 'B' || $state === 'C') {
                                    // Exonéré (B) ou Export (C) = 0%
                                    $set('vat_rate_sale', 0.00);
                                    $price = (float) ($get('price') ?? 0);
                                    $set('sale_price_ht', $price);
                                } elseif ($state === 'A') {
                                    $set('vat_rate_sale', 18.00);
                                    $price = (float) ($get('price') ?? 0);
                                    $pricesTtc = $get('prices_include_vat');
                                    if ($pricesTtc) {
                                        $set('sale_price_ht', round($price / 1.18, 2));
                                    } else {
                                        $set('sale_price_ht', $price);
                                    }
                                } elseif ($state === 'E') {
                                    // TPS (Taxe sur Prestations de Services) — taxe synthétique non facturée au client
                                    $set('vat_rate_sale', 0.00);
                                    $price = (float) ($get('price') ?? 0);
                                    $set('sale_price_ht', $price);
                                }
                            })
                            ->columnSpan(1),

                        // Montant de taxe spécifique (Groupe E e-MCeF) — cumulable avec la TVA
                        Forms\Components\TextInput::make('tax_specific_amount')
                            ->label('Taxe spécifique / unité')
                            ->numeric()
                            ->live()
                            ->suffix(fn () => Filament::getTenant()->currency ?? 'XOF')
                            ->helperText('Montant fixe de taxe par unité (Groupe E). Se cumule avec la TVA du groupe sélectionné ci-dessus.')
                            ->placeholder('Laisser vide si aucune taxe spécifique')
                            ->visible(fn () => (Filament::getTenant()?->emcef_enabled ?? false))
                            ->columnSpan(1),

                        Forms\Components\TextInput::make('tax_specific_label')
                            ->label('Libellé de la taxe')
                            ->placeholder('Taxe spécifique')
                            ->helperText('Ex: Taxe de séjour, Droit d\'accise, Taxe communale...')
                            ->visible(fn (Forms\Get $get) => (Filament::getTenant()?->emcef_enabled ?? false) && floatval($get('tax_specific_amount') ?? 0) > 0)
                            ->columnSpan(1),

                        // Affichage de la marge
                        Forms\Components\Placeholder::make('margin_info')
                            ->label('📊 Marge')
                            ->content(function (Forms\Get $get) {
                                $purchasePrice = (float) ($get('purchase_price') ?? 0);
                                $salePrice = (float) ($get('price') ?? 0);
                                $vatPurchase = (float) ($get('vat_rate_purchase') ?? 20);
                                $vatSale = (float) ($get('vat_rate_sale') ?? 20);
                                $pricesTtc = $get('prices_include_vat');
                                $currency = Filament::getTenant()->currency ?? 'XOF';
                                
                                // Calculer les prix HT
                                if ($pricesTtc) {
                                    $purchaseHt = $vatPurchase > 0 ? $purchasePrice / (1 + $vatPurchase / 100) : $purchasePrice;
                                    $saleHt = $vatSale > 0 ? $salePrice / (1 + $vatSale / 100) : $salePrice;
                                } else {
                                    $purchaseHt = $purchasePrice;
                                    $saleHt = $salePrice;
                                }
                                
                                $margin = $saleHt - $purchaseHt;
                                $marginPercent = $purchaseHt > 0 ? ($margin / $purchaseHt) * 100 : 0;
                                $markupPercent = $saleHt > 0 ? ($margin / $saleHt) * 100 : 0;
                                
                                $color = $margin > 0 ? 'text-green-600' : ($margin < 0 ? 'text-red-600' : 'text-gray-600');
                                
                                return new \Illuminate\Support\HtmlString("
                                    <div class='text-sm space-y-1'>
                                        <div class='{$color} font-semibold'>
                                            Marge brute: " . number_format($margin, 0, ',', ' ') . " {$currency}
                                        </div>
                                        <div class='text-gray-500'>
                                            Taux de marge: " . number_format($marginPercent, 1, ',', ' ') . "%
                                            <span class='mx-2'>|</span>
                                            Taux de marque: " . number_format($markupPercent, 1, ',', ' ') . "%
                                        </div>
                                    </div>
                                ");
                            })
                            ->columnSpan(2),

                        // Champs cachés pour stocker les prix HT calculés
                        Forms\Components\Hidden::make('purchase_price_ht'),
                        Forms\Components\Hidden::make('sale_price_ht'),
                    ])->columns(3),

                // Section Prix de Gros
                Forms\Components\Section::make('Prix de gros')
                    ->description('Optionnel - Prix réduit pour les achats en quantité')
                    ->schema([
                        Forms\Components\TextInput::make('wholesale_price')
                            ->label(fn (Forms\Get $get) => $get('prices_include_vat') ? 'Prix de gros TTC' : 'Prix de gros HT')
                            ->numeric()
                            ->minValue(0)
                            ->live(onBlur: true)
                            ->suffix(fn () => Filament::getTenant()->currency ?? 'XOF')
                            ->placeholder('Laisser vide si pas de prix de gros')
                            ->afterStateUpdated(function ($state, Forms\Get $get, Forms\Set $set) {
                                if (empty($state)) {
                                    $set('wholesale_price_ht', null);
                                    return;
                                }
                                $vatRate = (float) ($get('vat_rate_sale') ?? 18);
                                $pricesTtc = $get('prices_include_vat');
                                
                                if ($pricesTtc && $vatRate > 0) {
                                    $ht = round((float)$state / (1 + $vatRate / 100), 2);
                                    $set('wholesale_price_ht', $ht);
                                } else {
                                    $set('wholesale_price_ht', (float)$state);
                                }
                            }),
                        Forms\Components\TextInput::make('min_wholesale_qty')
                            ->label('Quantité minimum')
                            ->numeric()
                            ->default(10)
                            ->minValue(2)
                            ->helperText('Quantité min. pour bénéficier du prix de gros')
                            ->suffix('unités'),
                        Forms\Components\Placeholder::make('wholesale_info')
                            ->label('💰 Réduction gros')
                            ->content(function (Forms\Get $get) {
                                $retailPrice = (float) ($get('price') ?? 0);
                                $wholesalePrice = (float) ($get('wholesale_price') ?? 0);
                                $minQty = (int) ($get('min_wholesale_qty') ?? 10);
                                $currency = Filament::getTenant()->currency ?? 'XOF';
                                
                                if ($wholesalePrice <= 0 || $retailPrice <= 0) {
                                    return new \Illuminate\Support\HtmlString("<span class='text-gray-400'>Saisissez un prix de gros</span>");
                                }
                                
                                $discount = $retailPrice - $wholesalePrice;
                                $discountPercent = round(($discount / $retailPrice) * 100, 1);
                                
                                if ($discount <= 0) {
                                    return new \Illuminate\Support\HtmlString("<span class='text-red-500'>⚠️ Le prix de gros doit être inférieur au prix de détail</span>");
                                }
                                
                                return new \Illuminate\Support\HtmlString("
                                    <div class='text-sm space-y-1'>
                                        <div class='text-green-600 font-semibold'>
                                            -{$discountPercent}% soit -" . number_format($discount, 0, ',', ' ') . " {$currency}/unité
                                        </div>
                                        <div class='text-gray-500'>
                                            À partir de {$minQty} unités
                                        </div>
                                    </div>
                                ");
                            }),
                        Forms\Components\Hidden::make('wholesale_price_ht'),
                    ])->columns(3)
                    ->collapsed()
                    ->collapsible(),

                Forms\Components\Section::make('Stock')
                    ->schema([
                        Forms\Components\TextInput::make('stock')
                            ->label('Stock initial')
                            ->required()
                            ->numeric()
                            ->minValue(0)
                            ->default(0)
                            ->helperText('Stock initial assigné à l\'entrepôt par défaut')
                            ->visibleOn('create'),
                        Forms\Components\Placeholder::make('total_stock_display')
                            ->label('Stock total (tous entrepôts)')
                            ->content(fn ($record) => $record ? number_format($record->total_stock, 0, ',', ' ') . ' ' . ($record->unit ?? 'unités') : '-')
                            ->visibleOn('edit'),
                        Forms\Components\Select::make('unit')
                            ->label('Unité de mesure')
                            ->options([
                                // Unités de quantité
                                'pièce' => 'Pièce',
                                'unité' => 'Unité',
                                'paquet' => 'Paquet',
                                'boîte' => 'Boîte',
                                'carton' => 'Carton',
                                'lot' => 'Lot',
                                'palette' => 'Palette',
                                // Unités de poids
                                'g' => 'Gramme (g)',
                                'kg' => 'Kilogramme (kg)',
                                'tonne' => 'Tonne',
                                // Unités de volume
                                'ml' => 'Millilitre (ml)',
                                'cl' => 'Centilitre (cl)',
                                'l' => 'Litre (L)',
                                // Unités de longueur
                                'm' => 'Mètre (m)',
                                'cm' => 'Centimètre (cm)',
                                'm²' => 'Mètre carré (m²)',
                                'm³' => 'Mètre cube (m³)',
                                // Autres
                                'sachet' => 'Sachet',
                                'bouteille' => 'Bouteille',
                                'bidon' => 'Bidon',
                                'sac' => 'Sac',
                                'rouleau' => 'Rouleau',
                                'feuille' => 'Feuille',
                                'heure' => 'Heure',
                                'jour' => 'Jour',
                                'service' => 'Service',
                            ])
                            ->required()
                            ->default('pièce')
                            ->searchable(),
                        Forms\Components\TextInput::make('min_stock')
                            ->label('Stock minimum (alerte)')
                            ->required()
                            ->numeric()
                            ->minValue(0)
                            ->default(0),
                    ])->columns(2),

                Forms\Components\Section::make('Fournisseur')
                    ->schema([
                        Forms\Components\Select::make('supplier_id')
                            ->label('Fournisseur')
                            ->relationship(
                                'supplier', 
                                'name',
                                fn ($query) => $query->where('company_id', \Filament\Facades\Filament::getTenant()?->id)
                            )
                            ->searchable()
                            ->preload()
                            ->createOptionForm([
                                Forms\Components\TextInput::make('name')
                                    ->label('Nom')
                                    ->required(),
                                Forms\Components\TextInput::make('email')
                                    ->label('Email')
                                    ->email(),
                                Forms\Components\TextInput::make('phone')
                                    ->label('Téléphone'),
                            ]),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        // Lu une seule fois pour toutes les lignes de la liste
        $canAdjustStock = static::canAdjustStock();

        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label('Nom')
                    ->searchable(),
                Tables\Columns\TextColumn::make('code')
                    ->label('Code')
                    ->searchable()
                    ->toggleable(),
                Tables\Columns\TextColumn::make('barcode')
                    ->label('Code-barres')
                    ->searchable()
                    ->placeholder('—')
                    ->icon('heroicon-o-qr-code')
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\ViewColumn::make('barcode_preview')
                    ->label('Aperçu')
                    ->view('tables.columns.barcode-preview')
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('purchase_price')
                    ->label('Prix d’achat')
                    ->money(fn () => \Filament\Facades\Filament::getTenant()->currency)
                    ->description(fn (Product $record) => static::vatMention($record, $record->vat_rate_purchase))
                    ->sortable(),
                Tables\Columns\TextColumn::make('vat_rate_purchase')
                    ->label('TVA Achat')
                    ->formatStateUsing(fn ($state) => number_format($state, 1) . '%')
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('price')
                    ->label('Prix de vente')
                    ->money(fn () => \Filament\Facades\Filament::getTenant()->currency)
                    ->description(fn (Product $record) => static::vatMention($record, $record->vat_rate_sale))
                    ->sortable(),
                Tables\Columns\TextColumn::make('vat_rate_sale')
                    ->label('TVA Vente')
                    ->formatStateUsing(fn ($state) => number_format($state, 1) . '%'),
                Tables\Columns\TextColumn::make('margin')
                    ->label('Marge')
                    ->getStateUsing(fn ($record) => $record->margin ?? 0)
                    ->money(fn () => \Filament\Facades\Filament::getTenant()->currency)
                    ->color(fn ($state) => $state > 0 ? 'success' : ($state < 0 ? 'danger' : 'gray'))
                    ->sortable(query: fn ($query, $direction) => $query->orderByRaw('(price - purchase_price) ' . $direction)),
                Tables\Columns\TextColumn::make('margin_percent')
                    ->label('Marge %')
                    ->getStateUsing(fn ($record) => $record->margin_percent ?? 0)
                    ->formatStateUsing(fn ($state) => number_format($state, 1) . '%')
                    ->color(fn ($state) => $state > 0 ? 'success' : ($state < 0 ? 'danger' : 'gray')),
                Tables\Columns\TextColumn::make('wholesale_price')
                    ->label('Prix Gros')
                    ->money(fn () => \Filament\Facades\Filament::getTenant()->currency)
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->placeholder('-')
                    ->description(fn ($record) => $record->wholesale_price 
                        ? "≥{$record->min_wholesale_qty} unités (-{$record->getWholesaleDiscountPercent()}%)" 
                        : null),
                Tables\Columns\TextColumn::make('warehouse_stock')
                    ->label('Stock')
                    ->getStateUsing(function ($record) {
                        $user = auth()->user();
                        if ($user && $user->hasWarehouseRestriction()) {
                            // Afficher le stock dans les entrepôts de l'utilisateur
                            $warehouseIds = $user->accessibleWarehouseIds();
                            return $record->warehouses()
                                ->whereIn('warehouses.id', $warehouseIds)
                                ->sum('product_warehouse.quantity');
                        }
                        return $record->total_stock;
                    })
                    ->numeric()
                    ->sortable(query: fn ($query, $direction) => $query->orderByRaw(static::stockSql() . ' ' . ($direction === 'desc' ? 'desc' : 'asc')))
                    ->badge()
                    ->color(fn ($state, $record) => $state <= ($record->min_stock ?? 0) ? 'danger' : 'success')
                    ->tooltip(function ($record) {
                        $user = auth()->user();
                        if ($user && $user->hasWarehouseRestriction()) {
                            $warehouse = $user->defaultWarehouse();
                            return $warehouse ? 'Stock dans: ' . $warehouse->name : 'Stock entrepôt';
                        }
                        return 'Stock total tous entrepôts';
                    }),
                Tables\Columns\TextColumn::make('unit')
                    ->label('Unité')
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('min_stock')
                    ->label('Stock min.')
                    ->numeric()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('supplier.name')
                    ->label('Fournisseur')
                    ->sortable()
                    ->toggleable(),
                Tables\Columns\TextColumn::make('vat_category')
                    ->label('Cat. TVA')
                    ->badge()
                    ->toggleable(isToggledHiddenByDefault: true),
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
                Tables\Filters\TernaryFilter::make('low_stock')
                    ->label('Stock bas')
                    ->placeholder('Tous les produits')
                    ->trueLabel('Stock bas uniquement')
                    ->falseLabel('Stock OK')
                    ->queries(
                        true: fn (Builder $query) => $query->where('min_stock', '>', 0)->whereRaw(static::stockSql() . ' <= products.min_stock'),
                        false: fn (Builder $query) => $query->where(fn (Builder $q) => $q
                            ->whereRaw(static::stockSql() . ' > products.min_stock')
                            ->orWhere('min_stock', '<=', 0)),
                        blank: fn (Builder $query) => $query,
                    ),
                Tables\Filters\SelectFilter::make('supplier_id')
                    ->label('Fournisseur')
                    ->relationship('supplier', 'name')
                    ->searchable()
                    ->preload(),
            ])
            ->deferLoading() // Optimisation: Chargement différé via AJAX
            ->defaultSort('created_at', 'desc')
            ->paginated([10, 25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->actions([
                Tables\Actions\EditAction::make()
                    ->label('Modifier'),
                Action::make('regen_code')
                    ->label('Régénérer code')
                    ->icon('heroicon-o-arrow-path')
                    ->requiresConfirmation()
                    ->modalDescription('Cette action va générer un nouveau code unique pour ce produit. Cette opération est irréversible.')
                    ->visible(fn ($record) => auth()->user()?->isAdmin())
                    ->action(function ($record) {
                        // Bypass model protection avec DB::table direct
                        $newCode = ProductModel::generateInternalCode();
                        \Illuminate\Support\Facades\DB::table('products')
                            ->where('id', $record->id)
                            ->update(['code' => $newCode]);
                        $record->refresh();
                    })
                    ->after(function ($record) {
                        \Filament\Notifications\Notification::make()
                            ->title('Nouveau code: '.$record->code)
                            ->success()
                            ->send();
                    }),
                Action::make('print_labels_single')
                    ->label('Imprimer étiquettes')
                    ->icon('heroicon-o-printer')
                    ->modalHeading('Imprimer étiquettes produit')
                    ->form([
                        Forms\Components\TextInput::make('quantity')
                            ->label('Quantité')
                            ->numeric()
                            ->default(1)
                            ->minValue(1)
                            ->maxValue(500)
                            ->required(),
                        Forms\Components\Select::make('columns')
                            ->label('Colonnes par ligne')
                            ->options([2=>2,3=>3,4=>4])
                            ->default(3),
                        Forms\Components\Toggle::make('show_price')
                            ->label('Afficher le prix')
                            ->default(false),
                    ])
                    ->action(function($record, array $data){
                        $qty = (int)($data['quantity'] ?? 1);
                        if($qty < 1){ $qty = 1; }
                        $params = [
                            'ids' => $record->id,
                            'q' => $record->id . ':' . $qty,
                            'cols' => $data['columns'] ?? 3,
                        ];
                        if(!empty($data['show_price'])){ $params['price'] = 1; }
                        return redirect()->route('products.labels.print', $params);
                    }),
                Tables\Actions\Action::make('adjust_stock')
                    ->label('Ajuster le stock')
                    ->icon('heroicon-o-adjustments-horizontal')
                    ->color('warning')
                    ->visible($canAdjustStock)
                    ->modalHeading(fn (Product $record) => 'Ajuster le stock — ' . $record->name)
                    ->modalDescription('Corrige la quantité réelle en stock. Un mouvement d\'ajustement traçable est créé automatiquement.')
                    ->modalSubmitActionLabel('Enregistrer l\'ajustement')
                    ->form(function (Product $record) {
                        $warehouses = \App\Models\Warehouse::where('company_id', $record->company_id)
                            ->where('is_active', true)
                            ->orderByDesc('is_default')
                            ->get();

                        $options = [];
                        foreach ($warehouses as $w) {
                            $current = (float) $w->getProductStock($record->id);
                            $options[$w->id] = $w->name . ' (stock actuel : ' . number_format($current, 0, ',', ' ') . ')';
                        }

                        $defaultId = $warehouses->firstWhere('is_default', true)?->id ?? $warehouses->first()?->id;

                        return [
                            Forms\Components\Select::make('warehouse_id')
                                ->label('Entrepôt')
                                ->options($options)
                                ->default($defaultId)
                                ->required()
                                ->live()
                                ->afterStateUpdated(function ($state, Forms\Set $set) use ($record) {
                                    if ($state) {
                                        $w = \App\Models\Warehouse::find($state);
                                        $set('new_quantity', $w ? (int) round($w->getProductStock($record->id)) : 0);
                                    }
                                }),
                            Forms\Components\Placeholder::make('current_stock')
                                ->label('Stock actuel dans cet entrepôt')
                                ->content(function (Forms\Get $get) use ($record) {
                                    $w = $get('warehouse_id') ? \App\Models\Warehouse::find($get('warehouse_id')) : null;
                                    return $w ? number_format($w->getProductStock($record->id), 0, ',', ' ') . ' ' . ($record->unit ?? 'unités') : '—';
                                }),
                            Forms\Components\TextInput::make('new_quantity')
                                ->label('Quantité réelle (corrigée)')
                                ->helperText('Saisis la bonne quantité. Ex. : si tu avais mis 100 par erreur et qu\'il y en a 50, saisis 50.')
                                ->numeric()
                                ->minValue(0)
                                ->required()
                                ->default(function () use ($defaultId, $record) {
                                    $w = $defaultId ? \App\Models\Warehouse::find($defaultId) : null;
                                    return $w ? (int) round($w->getProductStock($record->id)) : 0;
                                }),
                            Forms\Components\TextInput::make('reason')
                                ->label('Motif')
                                ->placeholder('Ex. : correction saisie initiale')
                                ->default('Correction manuelle du stock')
                                ->maxLength(255),
                        ];
                    })
                    ->action(function (Product $record, array $data) {
                        $warehouse = \App\Models\Warehouse::find($data['warehouse_id']);
                        if (! $warehouse) {
                            \Filament\Notifications\Notification::make()
                                ->title('Entrepôt introuvable')->danger()->send();
                            return;
                        }

                        $current = (float) $warehouse->getProductStock($record->id);
                        $target = (float) round((float) $data['new_quantity']);
                        $delta = $target - $current;

                        if ($delta == 0.0) {
                            \Filament\Notifications\Notification::make()
                                ->title('Aucun changement')
                                ->body('La quantité saisie est identique au stock actuel.')
                                ->warning()->send();
                            return;
                        }

                        $type = $delta > 0 ? 'adjustment_in' : 'adjustment_out';

                        try {
                            $warehouse->adjustStock(
                                $record->id,
                                $delta,
                                $type,
                                $data['reason'] ?: 'Correction manuelle du stock',
                            );
                        } catch (\Throwable $e) {
                            \Filament\Notifications\Notification::make()
                                ->title('Ajustement impossible')
                                ->body($e->getMessage())
                                ->danger()->persistent()->send();
                            return;
                        }

                        \Filament\Notifications\Notification::make()
                            ->title('Stock ajusté')
                            ->body($record->name . ' : ' . number_format($current, 0, ',', ' ') . ' → ' . number_format($target, 0, ',', ' ') . ' dans ' . $warehouse->name . '.')
                            ->success()->send();
                    }),
                Tables\Actions\DeleteAction::make()
                    ->label('Supprimer')
                    ->before(fn (Product $record, Tables\Actions\DeleteAction $action) => static::stopIfSold($record, $action)),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make()
                        ->label('Supprimer la sélection')
                        ->before(function (\Illuminate\Support\Collection $records, Tables\Actions\DeleteBulkAction $action) {
                            $blocked = $records->filter(fn (Product $p) => $p->hasCommercialHistory());
                            if ($blocked->isNotEmpty()) {
                                \Filament\Notifications\Notification::make()
                                    ->title('Suppression impossible')
                                    ->body($blocked->count() . ' produit(s) sont utilisés dans des ventes ou des achats et ne peuvent pas être supprimés : ' . $blocked->pluck('name')->take(10)->implode(', ') . '. Désélectionnez-les puis réessayez.')
                                    ->danger()
                                    ->persistent()
                                    ->send();
                                $action->cancel();
                            }
                        }),
                    Tables\Actions\BulkAction::make('print_labels')
                        ->label('Imprimer étiquettes')
                        ->icon('heroicon-o-printer')
                        ->form([
                            Forms\Components\TextInput::make('quantity')
                                ->label('Étiquettes par produit')
                                ->numeric()
                                ->default(1)
                                ->minValue(1)
                                ->maxValue(500)
                                ->required(),
                            Forms\Components\Select::make('columns')
                                ->label('Colonnes')
                                ->options([2=>2,3=>3,4=>4])
                                ->default(3),
                            Forms\Components\Toggle::make('show_price')
                                ->label('Afficher le prix')
                                ->default(false),
                        ])
                        ->action(function (\Illuminate\Support\Collection $records, array $data) {
                            $ids = $records->pluck('id')->implode(',');
                            $params = [
                                'ids' => $ids,
                                'cols' => $data['columns'] ?? 3,
                            ];
                            $params['q'] = $records->map(fn (Product $product) => $product->id . ':' . (int) $data['quantity'])->implode(',');
                            if (!empty($data['show_price'])) {
                                $params['price'] = 1;
                            }
                            $url = route('products.labels.print', $params);
                            return redirect($url);
                        })
                        ->deselectRecordsAfterCompletion(),
                ]),
            ])
            ->headerActions([
                Tables\Actions\Action::make('import')
                    ->label('Importer')
                    ->icon('heroicon-o-arrow-up-tray')
                    ->color('gray')
                    ->visible(fn () => \App\Filament\Pages\ImportProducts::canAccess())
                    ->url(fn () => \App\Filament\Pages\ImportProducts::getUrl()),
            ]);
    }

    /** Corriger une quantité : il faut « Gérer le stock » ou « Modifier les produits ». */
    public static function canAdjustStock(): bool
    {
        return (bool) auth()->user()?->hasAnyPermission(['products.stock', 'products.edit']);
    }

    /** « TTC » ou « HT » sous un prix, seulement quand une TVA les distingue. */
    protected static function vatMention(Product $record, mixed $rate): ?string
    {
        return (float) $rate > 0 ? ($record->prices_include_vat ? 'TTC' : 'HT') : null;
    }

    /** Stock réel affiché à l'utilisateur : ses entrepôts, ou tous pour un administrateur. */
    protected static function stockSql(): string
    {
        $user = auth()->user();

        return Product::stockSql($user?->hasWarehouseRestriction() ? $user->accessibleWarehouseIds() : null);
    }

    /** Un produit déjà vendu ou acheté ne se supprime pas, depuis la liste comme depuis la fiche. */
    public static function stopIfSold(Product $record, \Filament\Actions\DeleteAction|Tables\Actions\DeleteAction $action): void
    {
        if (! $record->hasCommercialHistory()) {
            return;
        }

        \Filament\Notifications\Notification::make()
            ->title('Suppression impossible')
            ->body('Ce produit est utilisé dans des ventes ou des achats : le supprimer effacerait des lignes de ces documents. Mettez plutôt son stock à zéro, il ne sera plus proposé à la caisse.')
            ->danger()
            ->persistent()
            ->send();
        $action->cancel();
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\WarehousesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListProducts::route('/'),
            'create' => Pages\CreateProduct::route('/create'),
            'edit' => Pages\EditProduct::route('/{record}/edit'),
        ];
    }
}

