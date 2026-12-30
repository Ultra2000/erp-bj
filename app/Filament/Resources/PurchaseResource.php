<?php

namespace App\Filament\Resources;

use App\Exceptions\PurchaseStockException;
use App\Filament\Resources\PurchaseResource\Pages;
use App\Filament\Resources\PurchaseResource\RelationManagers;
use App\Filament\Traits\RestrictedForCashier;
use App\Models\Purchase;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\Warehouse;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Infolists\Infolist;
use Filament\Infolists\Components;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;

class PurchaseResource extends Resource
{
    use RestrictedForCashier;
    protected static ?string $model = Purchase::class;

    protected static ?string $navigationIcon = 'heroicon-o-shopping-bag';
    protected static ?string $navigationGroup = 'Stocks & Achats';
    protected static ?int $navigationSort = 3;
    protected static ?string $navigationLabel = 'Achats';
    protected static ?string $modelLabel = 'Achat';
    protected static ?string $pluralModelLabel = 'Achats';

    public static function canAccess(): bool
    {
        if (! \App\Support\Modules::opens(static::class)) {
            return false;
        }

        $user = auth()->user();
        return $user && ($user->isAdmin() || $user->hasPermission('purchases.view'));
    }

    /**
     * Optimisation: Eager loading des relations pour éviter N+1
     * Le scope WarehouseScope est appliqué automatiquement via le modèle Purchase
     */
    public static function getEloquentQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return parent::getEloquentQuery()
            ->with(['supplier', 'warehouse', 'bankAccount']);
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
                $query->whereRaw('1 = 0');
            }
        }
        
        return $query;
    }

    /** Supprime tout ou rien : un achat dont la marchandise est partie reste en place, avec l'explication. */
    public static function deletePurchases(iterable $purchases): bool
    {
        try {
            DB::transaction(function () use ($purchases) {
                foreach ($purchases as $purchase) {
                    $purchase->delete();
                }
            });
        } catch (PurchaseStockException $e) {
            static::notifyStockRefusal('Achat non supprimé', $e);

            return false;
        }

        return true;
    }

    public static function notifyStockRefusal(string $title, PurchaseStockException $e): void
    {
        Notification::make()->title($title)->body($e->getMessage())->danger()->persistent()->send();
    }

    /** Total TTC affiché pour la ligne en cours de saisie */
    protected static function updateLineTotal(Forms\Get $get, Forms\Set $set): void
    {
        $totalHt = round((float) $get('quantity') * round((float) $get('unit_price')));
        $set('total_price', $totalHt + round($totalHt * (float) $get('vat_rate') / 100));
    }

    public static function form(Form $form): Form
    {
        $companyId = Filament::getTenant()?->id;
        $user = auth()->user();

        return $form
            ->schema([
                Forms\Components\Section::make('Informations de l\'achat')
                    ->schema([
                        Forms\Components\TextInput::make('invoice_number')
                            ->label('Numéro de facture')
                            ->disabled()
                            ->dehydrated(false),
                        Forms\Components\Select::make('supplier_id')
                            ->label('Fournisseur')
                            ->relationship('supplier', 'name', fn ($query) => $query->where('company_id', $companyId))
                            ->searchable()
                            ->preload()
                            ->createOptionForm([
                                Forms\Components\TextInput::make('name')->label('Nom')->required()->maxLength(255),
                                Forms\Components\TextInput::make('phone')->label('Téléphone')->tel()->required()->maxLength(255),
                            ])
                            ->createOptionUsing(fn (array $data) => Supplier::create($data + ['company_id' => $companyId])->id)
                            ->createOptionModalHeading('Nouveau fournisseur')
                            ->createOptionAction(fn ($action) => $action->visible(fn () => SupplierResource::canCreate()))
                            ->required(),
                        Forms\Components\Select::make('warehouse_id')
                            ->label('Entrepôt de réception')
                            ->options(fn () => static::getAccessibleWarehouses()->pluck('name', 'id'))
                            ->default(fn () => $user?->defaultWarehouse()?->id ?? Warehouse::getDefault($companyId)?->id)
                            ->required()
                            ->searchable(),
                        Forms\Components\Select::make('status')
                            ->label('Statut')
                            ->options([
                                'pending' => 'En attente',
                                'completed' => 'Terminé',
                                'cancelled' => 'Annulé',
                            ])
                            ->required()
                            ->default('pending')
                            ->helperText('« Terminé » fait entrer la marchandise en stock')
                            ->live(),
                        Forms\Components\Select::make('payment_method')
                            ->label('Mode de paiement')
                            ->options(fn (?Purchase $record) => Purchase::PAYMENT_METHODS
                                + array_intersect_key(Purchase::OLD_PAYMENT_METHODS, [$record?->payment_method => true]))
                            ->required(),
                        Forms\Components\Select::make('bank_account_id')
                            ->label('Compte de paiement')
                            ->relationship('bankAccount', 'name', fn ($query) => $query->where('company_id', $companyId))
                            ->searchable()
                            ->preload()
                            ->visible(fn (Forms\Get $get) => $get('status') === 'completed'),
                    ])->columns(4),

                Forms\Components\Section::make('Paramètres financiers')
                    ->schema([
                        Forms\Components\TextInput::make('discount_percent')
                            ->label('Remise globale %')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(100)
                            ->default(0)
                            ->dehydrateStateUsing(fn ($state) => $state ?: 0)
                            ->helperText('Appliquée sur le total TTC'),
                        Forms\Components\Placeholder::make('total_ht_display')
                            ->label('Total HT')
                            ->content(fn (?Purchase $record) => $record ? number_format($record->total_ht ?? 0, 2, ',', ' ') . ' ' . (Filament::getTenant()->currency ?? 'XOF') : '-'),
                        Forms\Components\Placeholder::make('total_vat_display')
                            ->label('TVA Déductible')
                            ->content(fn (?Purchase $record) => $record ? number_format($record->total_vat ?? 0, 2, ',', ' ') . ' ' . (Filament::getTenant()->currency ?? 'XOF') : '-'),
                        Forms\Components\TextInput::make('total')
                            ->label('Total TTC')
                            ->numeric()
                            ->suffix(fn () => Filament::getTenant()->currency ?? 'XOF')
                            ->disabled(),
                    ])->columns(4),

                // Section Articles - Repeater pour ajouter les produits
                Forms\Components\Section::make('Articles')
                    ->description('Ajoutez les produits achetés avec leur TVA')
                    ->schema([
                        Forms\Components\Repeater::make('items')
                            ->relationship()
                            ->label('')
                            ->schema([
                                Forms\Components\Select::make('product_id')
                                    ->label('Produit')
                                    ->options(function () {
                                        $user = auth()->user();
                                        $query = Product::where('company_id', Filament::getTenant()?->id);
                                        
                                        // Filtrer par entrepôts accessibles si restriction
                                        if ($user && $user->hasWarehouseRestriction()) {
                                            $warehouseIds = $user->accessibleWarehouseIds();
                                            $query->whereHas('warehouses', fn ($q) => $q->whereIn('warehouses.id', $warehouseIds));
                                        }
                                        
                                        return $query->orderBy('name')->pluck('name', 'id');
                                    })
                                    ->searchable()
                                    ->preload()
                                    ->required()
                                    ->live()
                                    ->afterStateUpdated(function ($state, Forms\Get $get, Forms\Set $set) {
                                        if ($product = Product::find($state)) {
                                            // Colonne « P.U. HT » : le prix HT, même si la fiche est saisie en TTC
                                            $set('unit_price', (int) $product->purchase_price_ht);
                                            $set('vat_rate', (float) $product->vat_rate_purchase);
                                            $set('quantity', $get('quantity') ?: 1);
                                            static::updateLineTotal($get, $set);
                                        }
                                    })
                                    ->columnSpan(2),
                                Forms\Components\TextInput::make('quantity')
                                    ->label('Qté')
                                    ->required()
                                    ->numeric()
                                    ->default(1)
                                    ->minValue(0.001)
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(fn (Forms\Get $get, Forms\Set $set) => static::updateLineTotal($get, $set))
                                    ->columnSpan(1),
                                Forms\Components\TextInput::make('unit_price')
                                    ->label('P.U. HT')
                                    ->required()
                                    ->numeric()
                                    ->minValue(0)
                                    ->prefix(fn () => Filament::getTenant()->currency ?? 'XOF')
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(fn (Forms\Get $get, Forms\Set $set) => static::updateLineTotal($get, $set))
                                    ->columnSpan(1),
                                Forms\Components\Select::make('vat_rate')
                                    ->label('TVA')
                                    ->options(fn (Forms\Get $get) => Product::getCommonVatRates($get('vat_rate')))
                                    ->default(0)
                                    ->formatStateUsing(fn ($state) => (float) $state)
                                    ->selectablePlaceholder(false)
                                    ->live()
                                    ->afterStateUpdated(fn (Forms\Get $get, Forms\Set $set) => static::updateLineTotal($get, $set))
                                    ->columnSpan(1),
                                Forms\Components\TextInput::make('total_price')
                                    ->label('Total TTC')
                                    ->numeric()
                                    ->prefix(fn () => Filament::getTenant()->currency ?? 'XOF')
                                    ->disabled()
                                    ->dehydrated(true)
                                    ->columnSpan(1),
                            ])
                            ->columns(6)
                            ->addActionLabel('+ Ajouter un article')
                            ->defaultItems(1)
                            ->minItems(1)
                            ->validationMessages(['min' => 'Ajoutez au moins un article.'])
                            ->reorderable(false)
                            ->collapsible()
                            ->itemLabel(fn (array $state): ?string => 
                                isset($state['product_id']) 
                                    ? Product::find($state['product_id'])?->name . ' (x' . ($state['quantity'] ?? 1) . ')'
                                    : null
                            ),
                    ]),

                Forms\Components\Section::make('Notes')
                    ->schema([
                        Forms\Components\Textarea::make('notes')
                            ->label('')
                            ->rows(3)
                            ->columnSpanFull(),
                    ])->collapsed(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('invoice_number')
                    ->label('Numéro de facture')
                    ->searchable(),
                Tables\Columns\TextColumn::make('supplier.name')
                    ->label('Fournisseur')
                    ->searchable(),
                Tables\Columns\TextColumn::make('createdBy.name')
                    ->label('Opérateur')
                    ->placeholder('—')
                    ->icon('heroicon-m-user')
                    ->toggleable(),
                Tables\Columns\TextColumn::make('warehouse.name')
                    ->label('Entrepôt')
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
                        'completed' => 'Terminé',
                        'cancelled' => 'Annulé',
                        default => 'En attente',
                    }),
                Tables\Columns\TextColumn::make('total')
                    ->label('Total')
                    ->money(fn () => \Filament\Facades\Filament::getTenant()->currency)
                    ->sortable(),
                Tables\Columns\TextColumn::make('amount_paid')
                    ->label('Payé')
                    ->money(fn () => \Filament\Facades\Filament::getTenant()->currency)
                    ->sortable()
                    ->toggleable(),
                Tables\Columns\TextColumn::make('payment_status')
                    ->label('Paiement')
                    ->badge()
                    ->formatStateUsing(fn (string $state) => match ($state) {
                        'paid' => 'Payé',
                        'partial' => 'Partiel',
                        default => 'Impayé',
                    })
                    ->color(fn (string $state) => match ($state) {
                        'paid' => 'success',
                        'partial' => 'warning',
                        default => 'danger',
                    }),
                Tables\Columns\TextColumn::make('created_at')
                    ->label('Date')
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->label('Statut')
                    ->options([
                        'pending' => 'En attente',
                        'completed' => 'Terminé',
                        'cancelled' => 'Annulé',
                    ]),
                Tables\Filters\SelectFilter::make('payment_status')
                    ->label('Paiement')
                    ->options([
                        'unpaid' => 'Impayé',
                        'partial' => 'Partiel',
                        'paid' => 'Payé',
                    ]),
            ])
            ->deferLoading() // Optimisation: Chargement différé via AJAX
            ->defaultSort('created_at', 'desc')
            ->paginated([10, 25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->actions([
                Tables\Actions\ViewAction::make()
                    ->label('Voir'),
                Tables\Actions\EditAction::make()
                    ->label('Modifier'),
                Tables\Actions\DeleteAction::make()
                    ->label('Supprimer')
                    ->action(fn (Purchase $record, Tables\Actions\DeleteAction $action) => static::deletePurchases([$record]) && $action->success()),
                Tables\Actions\Action::make('invoice')
                    ->label('Facture')
                    ->icon('heroicon-o-document-text')
                    ->url(fn (Purchase $record): string => route('purchases.invoice', $record))
                    ->openUrlInNewTab(),
                Tables\Actions\Action::make('preview')
                    ->label('Prévisualiser')
                    ->icon('heroicon-o-eye')
                    ->color('secondary')
                    ->url(fn (Purchase $record): string => route('purchases.invoice.preview', $record))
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
                    ->action(function (array $data, Purchase $record) {
                        \Mail::to($data['email'])->send(new \App\Mail\InvoiceMail('purchase', $record, $data['message'] ?? ''));
                    })
                    ->requiresConfirmation()
                    ->modalHeading('Envoyer la facture par email')
                    ->modalButton('Envoyer')
                    ->color('success'),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make()
                        ->label('Supprimer la sélection')
                        ->action(fn ($records, Tables\Actions\DeleteBulkAction $action) => static::deletePurchases($records) && $action->success()),
                ]),
            ]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        $currency = Filament::getTenant()->currency ?? 'XOF';

        return $infolist
            ->schema([
                Components\Section::make('Informations de l\'achat')
                    ->schema([
                        Components\TextEntry::make('invoice_number')
                            ->label('N° Facture')
                            ->copyable()
                            ->weight('bold'),
                        Components\TextEntry::make('supplier.name')
                            ->label('Fournisseur'),
                        Components\TextEntry::make('warehouse.name')
                            ->label('Entrepôt'),
                        Components\TextEntry::make('status')
                            ->label('Statut')
                            ->badge()
                            ->formatStateUsing(fn (string $state) => match ($state) {
                                'completed' => 'Terminé',
                                'cancelled' => 'Annulé',
                                default => 'En attente',
                            })
                            ->color(fn (string $state) => match ($state) {
                                'completed' => 'success',
                                'cancelled' => 'danger',
                                default => 'warning',
                            }),
                        Components\TextEntry::make('created_at')
                            ->label('Date')
                            ->dateTime('d/m/Y H:i'),
                    ])->columns(5),

                Components\Section::make('Montants & Paiement')
                    ->schema([
                        Components\TextEntry::make('total_ht')
                            ->label('Total HT')
                            ->money($currency),
                        Components\TextEntry::make('total_vat')
                            ->label('TVA')
                            ->money($currency),
                        Components\TextEntry::make('total')
                            ->label('Total TTC')
                            ->money($currency)
                            ->weight('bold')
                            ->size(Components\TextEntry\TextEntrySize::Large),
                        Components\TextEntry::make('amount_paid')
                            ->label('Montant payé')
                            ->money($currency)
                            ->color('success'),
                        Components\TextEntry::make('remaining_amount')
                            ->label('Reste à payer')
                            ->money($currency)
                            ->color(fn ($state) => $state > 0 ? 'danger' : 'success')
                            ->weight('bold'),
                        Components\TextEntry::make('payment_status')
                            ->label('Statut paiement')
                            ->badge()
                            ->formatStateUsing(fn (string $state) => match ($state) {
                                'paid' => 'Payé',
                                'partial' => 'Partiel',
                                default => 'Impayé',
                            })
                            ->color(fn (string $state) => match ($state) {
                                'paid' => 'success',
                                'partial' => 'warning',
                                default => 'danger',
                            }),
                    ])->columns(6),

                Components\Section::make('Notes')
                    ->schema([
                        Components\TextEntry::make('notes')
                            ->label('')
                            ->placeholder('Aucune note'),
                    ])
                    ->collapsed()
                    ->visible(fn ($record) => !empty($record->notes)),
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
            'index' => Pages\ListPurchases::route('/'),
            'create' => Pages\CreatePurchase::route('/create'),
            'view' => Pages\ViewPurchase::route('/{record}'),
            'edit' => Pages\EditPurchase::route('/{record}/edit'),
        ];
    }
} 
