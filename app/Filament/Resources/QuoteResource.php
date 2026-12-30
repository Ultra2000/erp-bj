<?php

namespace App\Filament\Resources;

use App\Filament\Resources\QuoteResource\Pages;
use App\Filament\Resources\QuoteResource\RelationManagers;
use App\Filament\Traits\RestrictedForCashier;
use App\Models\AccountingSetting;
use App\Models\Quote;
use App\Models\QuoteItem;
use App\Models\Customer;
use App\Models\Product;
use App\Services\PosService;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class QuoteResource extends Resource
{
    use RestrictedForCashier;
    protected static ?string $model = Quote::class;

    protected static ?string $navigationIcon = 'heroicon-o-document-text';

    protected static ?string $navigationGroup = 'Ventes';

    protected static ?string $navigationLabel = 'Devis';

    protected static ?string $modelLabel = 'Devis';

    protected static ?string $pluralModelLabel = 'Devis';

    protected static ?int $navigationSort = 2;

    public static function canAccess(): bool
    {
        if (! \App\Support\Modules::opens(static::class)) {
            return false;
        }

        $user = auth()->user();
        return $user && ($user->isAdmin() || $user->hasPermission('quotes.view'));
    }

    /** Un devis devenu une vente ne se modifie plus, sauf si cette vente a été supprimée. */
    public static function canEdit(Model $record): bool
    {
        return ! $record->isLocked() && static::userHasPermission('edit');
    }

    public static function canDelete(Model $record): bool
    {
        return ! $record->isLocked() && static::userHasPermission('delete');
    }

    /** Envoyer un devis ou noter la réponse du client : ceux qui créent ou modifient les devis. */
    public static function canFollowUp(): bool
    {
        return static::canCreate() || (bool) auth()->user()?->hasPermission('quotes.edit');
    }

    /** Compteur du menu : devis acceptés qui attendent leur facture. */
    public static function getNavigationBadge(): ?string
    {
        $count = static::getEloquentQuery()->where('status', 'accepted')->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'success';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Devis acceptés, à transformer en vente';
    }

    /** Montants d'une ligne du formulaire, avec le même calcul qu'à l'enregistrement. */
    protected static function lineAmounts(array $line): array
    {
        $company = Filament::getTenant();

        return QuoteItem::amounts(
            (float) ($line['quantity'] ?? 0),
            (float) ($line['unit_price'] ?? 0),
            AccountingSetting::isVatFranchise($company->id) ? 0 : (float) ($line['vat_rate'] ?? 0),
            (float) ($line['discount_percent'] ?? 0),
            (bool) $company->emcef_enabled,
        );
    }

    /** Total des lignes du formulaire, avant remise globale. */
    protected static function formTotals(array $items): array
    {
        $lines = collect($items)->map(fn (array $line) => static::lineAmounts($line));

        return ['ht' => $lines->sum('ht'), 'total' => $lines->sum('total')];
    }

    protected static function money(mixed $amount): string
    {
        return (new Quote)->setRelation('company', Filament::getTenant())->money($amount);
    }

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Section::make('Informations générales')
                    ->schema([
                        Forms\Components\Grid::make(3)
                            ->schema([
                                Forms\Components\TextInput::make('quote_number')
                                    ->label('N° Devis')
                                    ->disabled()
                                    ->dehydrated(false)
                                    ->placeholder('Généré automatiquement'),
                                Forms\Components\DatePicker::make('quote_date')
                                    ->label('Date du devis')
                                    ->required()
                                    ->default(now()),
                                Forms\Components\DatePicker::make('valid_until')
                                    ->label('Valide jusqu\'au')
                                    ->required()
                                    ->default(now()->addDays(30))
                                    ->after('quote_date'),
                            ]),
                        Forms\Components\Grid::make(2)
                            ->schema([
                                Forms\Components\Select::make('customer_id')
                                    ->label('Client')
                                    ->relationship('customer', 'name')
                                    ->searchable()
                                    ->preload()
                                    ->required()
                                    ->createOptionForm([
                                        \App\Filament\Resources\CustomerResource::nameInput('Nom'),
                                        Forms\Components\TextInput::make('email')
                                            ->email(),
                                        Forms\Components\TextInput::make('phone')
                                            ->label('Téléphone'),
                                    ]),
                                Forms\Components\Select::make('status')
                                    ->label('Statut')
                                    // « Converti » ne se choisit pas : il vient de « Convertir en vente »
                                    ->options(fn (?Quote $record) => array_filter([
                                        'draft' => 'Brouillon',
                                        'sent' => 'Envoyé',
                                        'accepted' => 'Accepté',
                                        'rejected' => 'Refusé',
                                        'expired' => 'Expiré',
                                        'converted' => $record?->status === 'converted' ? 'Converti' : null,
                                    ]))
                                    ->default('draft')
                                    ->required(),
                            ]),
                    ]),

                Forms\Components\Section::make('Articles')
                    ->schema([
                        Forms\Components\Repeater::make('items')
                            ->relationship()
                            ->schema([
                                Forms\Components\Select::make('product_id')
                                    ->label('Produit')
                                    ->options(function () {
                                        return Product::where('company_id', Filament::getTenant()?->id)
                                            ->pluck('name', 'id');
                                    })
                                    ->searchable()
                                    ->reactive()
                                    ->afterStateUpdated(function ($state, Forms\Set $set) {
                                        if ($state) {
                                            $product = Product::find($state);
                                            if ($product) {
                                                $price = PosService::unitPrice($product, Filament::getTenant());
                                                // Prix de la fiche TTC : le HT garde ses centimes pour retomber sur le même TTC
                                                $set('unit_price', $price['keeps_ttc']
                                                    ? round($price['selling_price'] / (1 + $price['vat_rate'] / 100), 2)
                                                    : $price['unit_price']);
                                                $set('description', $product->name);
                                                $set('vat_rate', $price['vat_rate']);
                                                $set('vat_category', $product->vat_category ?? 'S');
                                            }
                                        }
                                    })
                                    ->columnSpan(6),
                                Forms\Components\TextInput::make('description')
                                    ->label('Description')
                                    ->requiredWithout('product_id')
                                    ->validationMessages(['required_without' => 'Choisissez un produit ou écrivez une description.'])
                                    ->columnSpan(6),
                                Forms\Components\TextInput::make('quantity')
                                    ->label('Qté')
                                    ->numeric()
                                    ->default(1)
                                    ->required()
                                    ->minValue(0.01)
                                    ->live(onBlur: true)
                                    ->columnSpan(2),
                                Forms\Components\TextInput::make('unit_price')
                                    ->label('P.U. HT')
                                    ->numeric()
                                    ->minValue(0)
                                    ->required()
                                    ->live(onBlur: true)
                                    ->columnSpan(2),
                                Forms\Components\Select::make('vat_rate')
                                    ->label('TVA')
                                    ->options(fn (Forms\Get $get) => Product::getCommonVatRates($get('vat_rate')))
                                    ->formatStateUsing(fn ($state) => (float) $state)
                                    ->default(0.00)
                                    ->selectablePlaceholder(false)
                                    ->live()
                                    ->columnSpan(2),
                                Forms\Components\TextInput::make('discount_percent')
                                    ->label('Rem. %')
                                    ->numeric()
                                    ->minValue(0)
                                    ->maxValue(100)
                                    ->default(0)
                                    ->live(onBlur: true)
                                    ->columnSpan(2),
                                Forms\Components\Hidden::make('vat_category')
                                    ->default('S'),
                                Forms\Components\Placeholder::make('line_total_ht')
                                    ->label('Total HT')
                                    ->content(fn (Forms\Get $get) => static::money(static::lineAmounts([
                                        'quantity' => $get('quantity'),
                                        'unit_price' => $get('unit_price'),
                                        'vat_rate' => $get('vat_rate'),
                                        'discount_percent' => $get('discount_percent'),
                                    ])['ht']))
                                    ->columnSpan(2),
                                Forms\Components\Placeholder::make('line_total_ttc')
                                    ->label('Total TTC')
                                    ->content(fn (Forms\Get $get) => static::money(static::lineAmounts([
                                        'quantity' => $get('quantity'),
                                        'unit_price' => $get('unit_price'),
                                        'vat_rate' => $get('vat_rate'),
                                        'discount_percent' => $get('discount_percent'),
                                    ])['total']))
                                    ->columnSpan(2),
                            ])
                            ->columns(12)
                            ->defaultItems(1)
                            ->minItems(1)
                            ->addActionLabel('Ajouter un article')
                            ->reorderable()
                            ->collapsible()
                            ->itemLabel(fn (array $state): ?string => 
                                isset($state['description']) && $state['description'] 
                                    ? $state['description'] . ' (x' . ($state['quantity'] ?? 1) . ')'
                                    : null
                            ),
                    ]),

                Forms\Components\Section::make('Totaux')
                    ->schema([
                        Forms\Components\Grid::make(4)
                            ->schema([
                                Forms\Components\TextInput::make('discount_amount')
                                    ->label('Remise globale')
                                    ->numeric()
                                    ->default(0)
                                    ->minValue(0)
                                    ->maxValue(fn (Forms\Get $get) => static::formTotals($get('items') ?? [])['total'])
                                    ->validationMessages(['max' => 'La remise dépasse le total du devis.'])
                                    ->live(onBlur: true)
                                    ->prefix(fn () => Filament::getTenant()->currency ?? 'FCFA')
                                    ->helperText('En francs, enlevée du total TTC'),
                                ...collect(['ht' => 'Total HT', 'vat' => 'Total TVA', 'total' => 'Total TTC'])
                                    ->map(fn (string $label, string $key) => Forms\Components\Placeholder::make("calculated_{$key}")
                                        ->label($label)
                                        ->content(function (Forms\Get $get) use ($key) {
                                            $gross = static::formTotals($get('items') ?? []);
                                            $total = max(0, round($gross['total'] - (float) $get('discount_amount')));
                                            $ht = $gross['total'] > 0 ? round($gross['ht'] * $total / $gross['total']) : 0;

                                            return static::money(['ht' => $ht, 'vat' => $total - $ht, 'total' => $total][$key]);
                                        }))
                                    ->values()
                                    ->all(),
                            ]),
                    ])
                    ->columns(1),

                Forms\Components\Section::make('Notes')
                    ->schema([
                        Forms\Components\Textarea::make('notes')
                            ->label('Notes internes')
                            ->helperText('Pour vous seulement : le client ne les voit pas.')
                            ->rows(2),
                        Forms\Components\Textarea::make('terms')
                            ->label('Conditions générales')
                            ->rows(3)
                            ->default("Conditions de paiement: 30 jours\nValidité du devis: 30 jours"),
                    ])
                    ->collapsed(),
            ]);
    }

    public static function table(Table $table): Table
    {
        // Lus une seule fois pour toutes les lignes de la liste
        $canFollowUp = static::canFollowUp();
        $canCreate = static::canCreate();
        $canConvert = SaleResource::canCreate();

        return $table
            ->columns([
                Tables\Columns\TextColumn::make('quote_number')
                    ->label('N° Devis')
                    ->searchable()
                    ->sortable()
                    ->copyable(),
                Tables\Columns\TextColumn::make('customer.name')
                    ->label('Client')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('quote_date')
                    ->label('Date')
                    ->date('d/m/Y')
                    ->sortable(),
                Tables\Columns\TextColumn::make('valid_until')
                    ->label('Validité')
                    ->date('d/m/Y')
                    ->sortable()
                    ->color(fn (Quote $record) => $record->isPastValidity() ? 'danger' : null),
                Tables\Columns\TextColumn::make('total')
                    ->label('Total TTC')
                    ->formatStateUsing(fn (Quote $record, $state) => $record->money($state))
                    ->sortable(),
                Tables\Columns\BadgeColumn::make('status')
                    ->label('Statut')
                    ->getStateUsing(fn (Quote $record) => $record->shown_status)
                    ->colors([
                        'secondary' => 'draft',
                        'info' => 'sent',
                        'success' => 'accepted',
                        'danger' => 'rejected',
                        'warning' => 'expired',
                        'primary' => 'converted',
                    ])
                    ->formatStateUsing(fn ($state) => match($state) {
                        'draft' => 'Brouillon',
                        'sent' => 'Envoyé',
                        'accepted' => 'Accepté',
                        'rejected' => 'Refusé',
                        'expired' => 'Expiré',
                        'converted' => 'Converti',
                        default => $state,
                    }),
                Tables\Columns\TextColumn::make('user.name')
                    ->label('Créé par')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->label('Statut')
                    // Un devis envoyé dont la date est passée est montré « Expiré »
                    ->query(function (Builder $query, array $data) {
                        $today = now(config('app.display_timezone'))->toDateString();

                        return match ($data['value'] ?? null) {
                            null, '' => $query,
                            'sent' => $query->where('status', 'sent')->whereDate('valid_until', '>=', $today),
                            'expired' => $query->where(fn (Builder $q) => $q->where('status', 'expired')
                                ->orWhere(fn (Builder $q) => $q->where('status', 'sent')->whereDate('valid_until', '<', $today))),
                            default => $query->where('status', $data['value']),
                        };
                    })
                    ->options([
                        'draft' => 'Brouillon',
                        'sent' => 'Envoyé',
                        'accepted' => 'Accepté',
                        'rejected' => 'Refusé',
                        'expired' => 'Expiré',
                        'converted' => 'Converti',
                    ]),
                Tables\Filters\SelectFilter::make('customer')
                    ->label('Client')
                    ->relationship('customer', 'name'),
            ])
            ->actions([
                Tables\Actions\ActionGroup::make([
                    Tables\Actions\ViewAction::make(),
                    Tables\Actions\EditAction::make(),
                    Tables\Actions\Action::make('share')
                        ->label('Envoyer le lien au client')
                        ->icon('heroicon-o-link')
                        ->color('info')
                        ->modalHeading(fn (Quote $record) => 'Envoyer le devis ' . $record->quote_number)
                        ->modalWidth('lg')
                        ->mountUsing(fn (Quote $record) => $record->markAsSent())
                        ->modalContent(fn (Quote $record) => view('filament.quotes.share', ['quote' => $record]))
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel('Fermer')
                        ->visible(fn (Quote $record) => $canFollowUp && $record->canBeSent()),
                    Tables\Actions\Action::make('send')
                        ->label('Envoyer par email')
                        ->icon('heroicon-o-paper-airplane')
                        ->color('info')
                        ->form([
                            \Filament\Forms\Components\Textarea::make('message')
                                ->label('Message personnalisé (optionnel)')
                                ->placeholder('Ajoutez un message personnel qui sera affiché dans l\'email...')
                                ->rows(4)
                                ->maxLength(1000),
                        ])
                        ->action(function (Quote $record, array $data) {
                            if (!$record->customer || !$record->customer->email) {
                                \Filament\Notifications\Notification::make()
                                    ->title('Email manquant')
                                    ->body('Le client n\'a pas d\'adresse email renseignée.')
                                    ->danger()
                                    ->send();
                                return;
                            }

                            // Le devis ne passe à « Envoyé » que si l'e-mail est vraiment parti
                            try {
                                $record->ensurePublicToken();
                                \Illuminate\Support\Facades\Mail::to($record->customer->email)
                                    ->send(new \App\Mail\QuoteMail($record, $data['message'] ?? null));
                            } catch (\Throwable $e) {
                                report($e);
                                \Filament\Notifications\Notification::make()
                                    ->title('E-mail non envoyé')
                                    ->body('Le devis n’est pas parti. Réessayez, ou utilisez « Envoyer le lien au client ».')
                                    ->danger()
                                    ->persistent()
                                    ->send();
                                return;
                            }

                            $record->markAsSent();

                            \Filament\Notifications\Notification::make()
                                ->title('Devis envoyé')
                                ->body("Le devis a été envoyé à {$record->customer->email}")
                                ->success()
                                ->send();
                        })
                        ->visible(fn (Quote $record) => $canFollowUp && $record->canBeSent()),
                    Tables\Actions\Action::make('accept')
                        ->label('Accepter')
                        ->icon('heroicon-o-check-circle')
                        ->color('success')
                        ->requiresConfirmation()
                        ->action(fn (Quote $record) => $record->accept())
                        ->visible(fn (Quote $record) => $canFollowUp && in_array($record->status, ['draft', 'sent', 'expired'], true)),
                    Tables\Actions\Action::make('reject')
                        ->label('Refuser')
                        ->icon('heroicon-o-x-circle')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->action(fn (Quote $record) => $record->reject())
                        ->visible(fn (Quote $record) => $canFollowUp && in_array($record->status, ['draft', 'sent', 'expired'], true)),
                    Tables\Actions\Action::make('convert')
                        ->label('Convertir en vente')
                        ->icon('heroicon-o-shopping-cart')
                        ->color('primary')
                        ->requiresConfirmation()
                        ->modalHeading('Convertir en vente')
                        ->modalDescription('Voulez-vous créer une vente à partir de ce devis accepté ? Une nouvelle facture sera créée en attente ; le stock ne sera impacté qu\'à sa finalisation.')
                        ->action(function (Quote $record, Tables\Actions\Action $action) {
                            if ($missing = $record->linesWithoutProduct()) {
                                \Filament\Notifications\Notification::make()
                                    ->title('Il manque un produit')
                                    ->body('Une vente a besoin d’un produit par ligne. Modifiez le devis et choisissez un produit pour : ' . implode(', ', $missing) . '.')
                                    ->danger()
                                    ->persistent()
                                    ->send();
                                $action->cancel();
                            }

                            // La vente part de la boutique du vendeur, sinon il ne pourrait pas la voir
                            $sale = $record->convertToSale(auth()->user()->defaultWarehouse()?->id);
                            if (! $sale) {
                                \Filament\Notifications\Notification::make()
                                    ->title('Ce devis a déjà été transformé en vente')
                                    ->warning()
                                    ->send();

                                return null;
                            }

                            $visible = SaleResource::getEloquentQuery()->find($sale->id);
                            $page = match (true) {
                                $visible && SaleResource::canEdit($visible) => 'edit',
                                $visible && SaleResource::canView($visible) => 'view',
                                default => null,
                            };
                            \Filament\Notifications\Notification::make()
                                ->title('Vente créée')
                                ->body("La vente {$sale->invoice_number} a été créée." . ($page === 'edit' ? '' : ' Un responsable doit la terminer.'))
                                ->success()
                                ->send();

                            return $page ? redirect()->to(SaleResource::getUrl($page, ['record' => $sale])) : null;
                        })
                        ->visible(fn (Quote $record) => $canConvert && $record->status === 'accepted'),
                    Tables\Actions\Action::make('pdf')
                        ->label('PDF')
                        ->icon('heroicon-o-document-arrow-down')
                        ->color('gray')
                        ->url(fn (Quote $record) => route('quotes.pdf', $record))
                        ->openUrlInNewTab(),
                    Tables\Actions\Action::make('duplicate')
                        ->label('Dupliquer')
                        ->icon('heroicon-o-document-duplicate')
                        ->color('gray')
                        ->visible($canCreate)
                        ->action(function (Quote $record) {
                            $newQuote = $record->replicate();
                            $newQuote->user_id = auth()->id();
                            $newQuote->quote_number = null;
                            $newQuote->public_token = null;
                            $newQuote->status = 'draft';
                            $newQuote->quote_date = now();
                            $newQuote->valid_until = now()->addDays(30);
                            $newQuote->expires_at = null;
                            $newQuote->sent_at = null;
                            $newQuote->accepted_at = null;
                            $newQuote->rejected_at = null;
                            $newQuote->refusal_reason = null;
                            $newQuote->converted_sale_id = null;
                            $newQuote->save();

                            foreach ($record->items as $item) {
                                $newQuote->items()->create($item->toArray());
                            }

                            return redirect()->to(QuoteResource::getUrl('edit', ['record' => $newQuote]));
                        }),
                    Tables\Actions\DeleteAction::make(),
                ]),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListQuotes::route('/'),
            'create' => Pages\CreateQuote::route('/create'),
            'edit' => Pages\EditQuote::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->where('company_id', Filament::getTenant()?->id);
    }
}
