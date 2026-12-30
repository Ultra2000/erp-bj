<?php

namespace App\Filament\Pages\Cashier;

use App\Models\CashSession;
use Filament\Pages\Page;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Filament\Tables;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;

class CashSessionsHistory extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $navigationIcon = 'heroicon-o-clock';
    protected static string $view = 'filament.pages.cashier.cash-sessions-history';
    protected static ?string $navigationLabel = 'Historique sessions';
    protected static ?string $title = 'Historique des sessions de caisse';
    protected static ?string $navigationGroup = 'Point de Vente';
    protected static ?int $navigationSort = 2;

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public static function canAccess(): bool
    {
        if (! \App\Support\Modules::opens(static::class)) {
            return false;
        }

        $tenant = Filament::getTenant();
        if (!$tenant?->isModuleEnabled('pos')) {
            return false;
        }

        $user = auth()->user();
        if (!$user) return false;

        return $user->isAdmin()
            || $user->hasPermission('pos.session')
            || $user->hasPermission('pos.view')
            || $user->hasPermission('sales.view');
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(
                CashSession::query()
                    ->where('company_id', Filament::getTenant()?->id)
                    ->when(
                        !auth()->user()?->isAdmin() && !auth()->user()?->hasPermission('sales.view'),
                        fn (Builder $query) => $query->where('user_id', auth()->id())
                    )
                    ->with('user')
                    ->orderByDesc('opened_at')
            )
            ->columns([
                Tables\Columns\TextColumn::make('user.name')
                    ->label('Caissier')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('opened_at')
                    ->label('Ouverture')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),
                Tables\Columns\TextColumn::make('closed_at')
                    ->label('Fermeture')
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('En cours')
                    ->sortable(),
                Tables\Columns\TextColumn::make('opening_amount')
                    ->label('Fond de caisse')
                    ->money(fn () => Filament::getTenant()?->currency ?? 'XOF')
                    ->alignEnd(),
                Tables\Columns\TextColumn::make('total_sales')
                    ->label('Total ventes')
                    ->state(fn ($record) => $record->amountsHiddenFrom(auth()->user()) ? null : $record->total_sales)
                    ->placeholder('Après comptage')
                    ->money(fn () => Filament::getTenant()?->currency ?? 'XOF')
                    ->alignEnd()
                    ->color('success'),
                Tables\Columns\TextColumn::make('total_cash')
                    ->label('Espèces')
                    ->state(fn ($record) => $record->amountsHiddenFrom(auth()->user()) ? null : $record->total_cash)
                    ->placeholder('Après comptage')
                    ->money(fn () => Filament::getTenant()?->currency ?? 'XOF')
                    ->alignEnd()
                    ->toggleable(),
                Tables\Columns\TextColumn::make('sales_count')
                    ->label('Tickets')
                    ->badge()
                    ->alignEnd(),
                Tables\Columns\TextColumn::make('closing_amount')
                    ->label('Clôture')
                    ->money(fn () => Filament::getTenant()?->currency ?? 'XOF')
                    ->alignEnd()
                    ->placeholder('-'),
                Tables\Columns\TextColumn::make('difference')
                    ->label('Écart')
                    ->formatStateUsing(function ($record) {
                        if (!$record->closed_at) return '-';
                        $diff = floatval($record->closing_amount) - (floatval($record->opening_amount) + floatval($record->total_cash));
                        $sign = $diff >= 0 ? '+' : '';
                        return $sign . number_format($diff, 0, ',', ' ') . ' FCFA';
                    })
                    ->color(function ($record) {
                        if (!$record->closed_at) return 'gray';
                        $diff = floatval($record->closing_amount) - (floatval($record->opening_amount) + floatval($record->total_cash));
                        return $diff == 0 ? 'success' : ($diff > 0 ? 'warning' : 'danger');
                    })
                    ->alignEnd(),
                Tables\Columns\IconColumn::make('status')
                    ->label('Statut')
                    ->icon(fn ($record) => $record->closed_at ? 'heroicon-o-check-circle' : 'heroicon-o-clock')
                    ->color(fn ($record) => $record->closed_at ? 'success' : 'warning'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('user_id')
                    ->label('Caissier')
                    ->relationship('user', 'name')
                    ->visible(fn () => auth()->user()?->isAdmin() || auth()->user()?->hasPermission('sales.view')),
                Tables\Filters\Filter::make('open_sessions')
                    ->label('Sessions en cours')
                    ->query(fn (Builder $query) => $query->whereNull('closed_at'))
                    ->toggle(),
            ])
            ->actions([
                Tables\Actions\Action::make('view')
                    ->label('Détails')
                    ->icon('heroicon-o-eye')
                    ->modalHeading(fn ($record) => 'Session du ' . \App\Support\DateHelper::fmt($record->opened_at, 'd/m/Y H:i'))
                    ->modalContent(function ($record) {
                        $session = $record->fresh();
                        $collections = $session->getCollectionPayments();
                        $collections->load(['payable.customer']);
                        return view('filament.pages.cashier.session-details', [
                            'session' => $session,
                            'collections' => $collections,
                        ]);
                    }),
                Tables\Actions\Action::make('pdf')
                    ->label('PDF')
                    ->icon('heroicon-o-document-arrow-down')
                    ->color('gray')
                    ->url(fn ($record) => route('pos.report.pdf', ['sessionId' => $record->id]) . '?company_id=' . Filament::getTenant()?->id)
                    ->openUrlInNewTab()
                    ->visible(fn ($record) => $record->closed_at !== null),
                Tables\Actions\Action::make('excel')
                    ->label('Excel')
                    ->icon('heroicon-o-table-cells')
                    ->color('gray')
                    ->url(fn ($record) => route('pos.report.excel', ['sessionId' => $record->id]) . '?company_id=' . Filament::getTenant()?->id)
                    ->openUrlInNewTab()
                    ->visible(fn ($record) => $record->closed_at !== null),
            ])
            ->emptyStateHeading('Aucune session de caisse')
            ->emptyStateDescription('Les sessions apparaîtront ici une fois ouvertes depuis le point de vente.');
    }
}
