<?php

namespace App\Filament\Resources\SaleResource\RelationManagers;

use App\Models\Payment;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use App\Models\Sale;
use App\Support\DateHelper;
use App\Support\SalePayment;

class PaymentsRelationManager extends RelationManager
{
    protected static string $relationship = 'payments';
    protected static ?string $title = 'Paiements';
    protected static ?string $modelLabel = 'Paiement';
    protected static ?string $pluralModelLabel = 'Paiements';
    protected static ?string $icon = 'heroicon-o-currency-dollar';

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                // Le montant et le mode sont déjà comptés dans une caisse ou sur une
                // épargne : pour les corriger, supprimer le paiement et le refaire.
                Forms\Components\DatePicker::make('payment_date')
                    ->label('Date')
                    ->maxDate(DateHelper::now()->toDateString())
                    ->required(),
                Forms\Components\TextInput::make('reference')
                    ->label('Référence / N° Chèque')
                    ->maxLength(100)
                    ->placeholder('Ex: CHQ-123456'),
                Forms\Components\Textarea::make('notes')
                    ->label('Notes')
                    ->columnSpanFull()
                    ->placeholder('Détails supplémentaires...'),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('reference')
            ->columns([
                Tables\Columns\TextColumn::make('payment_date')
                    ->label('Date')
                    ->date('d/m/Y')
                    ->sortable(),
                Tables\Columns\TextColumn::make('payment_method')
                    ->label('Mode')
                    ->formatStateUsing(fn (string $state): string => Sale::paymentMethodLabel($state))
                    ->icon(fn (string $state): string => match ($state) {
                        'cash' => 'heroicon-o-banknotes',
                        'card' => 'heroicon-o-credit-card',
                        'check' => 'heroicon-o-ticket',
                        'transfer' => 'heroicon-o-arrows-right-left',
                        default => 'heroicon-o-currency-dollar',
                    })
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'cash' => 'success',
                        'card' => 'info',
                        'check' => 'warning',
                        default => 'gray',
                    }),
                Tables\Columns\TextColumn::make('amount')
                    ->label('Montant')
                    ->money('XOF')
                    ->sortable()
                    ->weight('bold'),
                Tables\Columns\TextColumn::make('reference')
                    ->label('Référence')
                    ->searchable(),
                Tables\Columns\TextColumn::make('notes')
                    ->label('Notes')
                    ->limit(30)
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('creator.name')
                    ->label('Enregistré par')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
            ])
            ->headerActions([
                SalePayment::configure(
                    Tables\Actions\Action::make('add_payment')
                        ->label('Ajouter un paiement')
                        ->icon('heroicon-o-plus-circle'),
                    // Sur la fiche en lecture, le bouton est déjà en haut de la page
                    fn (PaymentsRelationManager $livewire) => $livewire->isReadOnly() ? null : $livewire->getOwnerRecord(),
                    deposit: true,
                ),
            ])
            ->actions([
                Tables\Actions\Action::make('print_receipt')
                    ->label('Reçu')
                    // Argent rendu par un avoir : ce n'est pas un paiement reçu
                    ->visible(fn (Payment $record) => $record->amount > 0)
                    ->icon('heroicon-o-printer')
                    ->color('info')
                    ->url(fn (Payment $record): string => route('payments.receipt', $record))
                    ->openUrlInNewTab(),
                Tables\Actions\EditAction::make()
                    ->visible(fn (PaymentsRelationManager $livewire) => ! $livewire->isReadOnly() && SalePayment::allowed()),
                Tables\Actions\DeleteAction::make()
                    ->visible(fn (PaymentsRelationManager $livewire) => ! $livewire->isReadOnly() && SalePayment::allowed())
                    ->disabled(fn (Payment $record) => SalePayment::lockedReason($record) !== null)
                    ->tooltip(fn (Payment $record) => SalePayment::lockedReason($record))
                    ->modalDescription('Si ce paiement a utilisé l\'épargne du client, elle lui sera rendue. S\'il est dans une caisse ouverte, il en sera retiré.')
                    ->using(function (Payment $record, PaymentsRelationManager $livewire) {
                        SalePayment::remove($record);
                        $livewire->getOwnerRecord()->refresh();

                        return true;
                    }),
            ]);
    }
}
