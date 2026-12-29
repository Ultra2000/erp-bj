<?php

namespace App\Filament\Resources\SaleResource\Pages;

use App\Filament\Resources\SaleResource;
use Filament\Resources\Pages\ViewRecord;
use Filament\Actions;
use Filament\Infolists\Infolist;
use Filament\Infolists\Components;
use App\Models\Sale;
use App\Support\SalePayment;

class ViewSale extends ViewRecord
{
    protected static string $resource = SaleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\EditAction::make()
                ->visible(fn () => $this->record->status !== 'completed'),
            
            SalePayment::configure(
                Actions\Action::make('add_payment')
                    ->label('Ajouter un paiement')
                    ->icon('heroicon-o-plus-circle'),
                fn (ViewSale $livewire) => $livewire->getRecord(),
                deposit: true,
            ),
        ];
    }

    public function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Components\Section::make('Informations de la facture')
                    ->schema([
                        Components\Grid::make(3)
                            ->schema([
                                Components\TextEntry::make('invoice_number')
                                    ->label('N° Facture')
                                    ->weight('bold'),
                                Components\TextEntry::make('customer.name')
                                    ->label('Client'),
                                Components\TextEntry::make('warehouse.name')
                                    ->label('Entrepôt'),
                                Components\TextEntry::make('created_at')
                                    ->label('Date')
                                    ->date('d/m/Y H:i'),
                                Components\TextEntry::make('status')
                                    ->label('Statut')
                                    ->badge()
                                    ->color(fn (string $state): string => match ($state) {
                                        'completed' => 'success',
                                        'pending' => 'warning',
                                        'cancelled' => 'danger',
                                        default => 'gray',
                                    })
                                    ->formatStateUsing(fn (string $state): string => match ($state) {
                                        'completed' => 'Terminée',
                                        'pending' => 'En attente',
                                        'cancelled' => 'Annulée',
                                        default => $state,
                                    }),
                            ]),
                    ]),

                Components\Section::make('Montants et Paiements')
                    ->schema([
                        Components\Grid::make(4)
                            ->schema([
                                Components\TextEntry::make('total_with_aib')
                                    ->label(fn (Sale $record) => $record->aib_amount > 0 ? 'Net à payer (AIB compris)' : 'Total TTC')
                                    ->money('XOF')
                                    ->weight('bold')
                                    ->size(Components\TextEntry\TextEntrySize::Large),
                                Components\TextEntry::make('amount_paid')
                                    ->label('Montant payé')
                                    ->money('XOF')
                                    ->color('success')
                                    ->weight('bold'),
                                Components\TextEntry::make('remaining_amount')
                                    ->label('Reste à payer')
                                    // Une facture annulée n'est plus due
                                    ->state(fn (Sale $record) => $record->payment_status === 'cancelled' ? 0 : $record->remaining_amount)
                                    ->money('XOF')
                                    ->color(fn ($state) => $state > 0 ? 'danger' : 'success')
                                    ->weight('bold'),
                                Components\TextEntry::make('payment_status')
                                    ->label('Statut paiement')
                                    ->badge()
                                    ->color(fn (?string $state): string => match ($state) {
                                        'paid' => 'success',
                                        'partial' => 'warning',
                                        'cancelled' => 'gray',
                                        default => 'danger',
                                    })
                                    ->formatStateUsing(fn (Sale $record): string => $record->payment_status_label),
                            ]),
                    ]),

                Components\Section::make('Historique des paiements')
                    ->schema([
                        Components\RepeatableEntry::make('payments')
                            ->label('')
                            ->schema([
                                Components\Grid::make(5)
                                    ->schema([
                                        Components\TextEntry::make('payment_date')
                                            ->label('Date')
                                            ->date('d/m/Y'),
                                        Components\TextEntry::make('payment_method')
                                            ->label('Mode')
                                            ->formatStateUsing(fn (string $state): string => Sale::paymentMethodLabel($state))
                                            ->badge()
                                            ->color(fn (string $state): string => match ($state) {
                                                'cash' => 'success',
                                                'card' => 'info',
                                                'check' => 'warning',
                                                default => 'gray',
                                            }),
                                        Components\TextEntry::make('amount')
                                            ->label('Montant')
                                            ->money('XOF')
                                            ->weight('bold'),
                                        Components\TextEntry::make('reference')
                                            ->label('Référence'),
                                        Components\TextEntry::make('creator.name')
                                            ->label('Par'),
                                    ]),
                            ])
                            ->placeholder('Aucun paiement enregistré'),
                    ])
                    ->collapsible(),
            ]);
    }
}
