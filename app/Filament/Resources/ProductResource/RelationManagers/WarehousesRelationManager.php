<?php

namespace App\Filament\Resources\ProductResource\RelationManagers;

use App\Models\Warehouse;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class WarehousesRelationManager extends RelationManager
{
    protected static string $relationship = 'warehouses';

    protected static ?string $title = 'Stock par entrepôt';

    protected static ?string $modelLabel = 'entrepôt';
    protected static ?string $pluralModelLabel = 'entrepôts';

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\TextInput::make('quantity')
                    ->label('Quantité')
                    ->required()
                    ->numeric()
                    ->minValue(0)
                    ->default(0),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label('Entrepôt')
                    ->searchable()
                    ->sortable(),
                Tables\Columns\TextColumn::make('location')
                    ->label('Emplacement')
                    ->searchable()
                    ->toggleable(),
                Tables\Columns\TextColumn::make('pivot.quantity')
                    ->label('Quantité')
                    ->numeric()
                    ->sortable()
                    ->badge()
                    ->color(fn ($state, $record) => $state <= 0 ? 'danger' : ($state <= 10 ? 'warning' : 'success')),
                Tables\Columns\TextColumn::make('pivot.updated_at')
                    ->label('Dernière mise à jour')
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->toggleable(),
            ])
            ->filters([
                //
            ])
            ->headerActions([
                Tables\Actions\Action::make('attach')
                    ->label('Ajouter à un entrepôt')
                    ->icon('heroicon-o-plus')
                    ->modalSubmitActionLabel('Ajouter')
                    ->form([
                        Forms\Components\Select::make('warehouse_id')
                            ->label('Entrepôt')
                            ->options(fn () => Warehouse::where('company_id', $this->ownerRecord->company_id)
                                ->where('is_active', true)
                                ->whereNotIn('id', $this->ownerRecord->warehouses()->select('warehouses.id'))
                                ->pluck('name', 'id'))
                            ->required(),
                        Forms\Components\TextInput::make('quantity')
                            ->label('Quantité initiale')
                            ->required()
                            ->numeric()
                            ->minValue(0)
                            ->default(0),
                    ])
                    ->action(fn (array $data) => $this->moveStock(
                        Warehouse::where('company_id', $this->ownerRecord->company_id)->findOrFail($data['warehouse_id']),
                        (float) $data['quantity'],
                        'Ajout à un entrepôt',
                    )),
            ])
            ->actions([
                Tables\Actions\Action::make('adjust_stock')
                    ->label('Ajuster')
                    ->icon('heroicon-o-adjustments-horizontal')
                    ->form([
                        Forms\Components\Radio::make('type')
                            ->label('Type d\'ajustement')
                            ->options([
                                'add' => 'Ajouter au stock',
                                'remove' => 'Retirer du stock',
                                'set' => 'Définir le stock',
                            ])
                            ->default('add')
                            ->required(),
                        Forms\Components\TextInput::make('quantity')
                            ->label('Quantité')
                            ->required()
                            ->numeric()
                            ->minValue(0)
                            ->default(1),
                        Forms\Components\Textarea::make('reason')
                            ->label('Motif')
                            ->maxLength(255),
                    ])
                    ->action(function (array $data, Warehouse $record) {
                        $locationId = $record->pivot?->location_id;
                        $quantity = (float) $data['quantity'];

                        $this->moveStock($record, match ($data['type']) {
                            'remove' => -$quantity,
                            'set' => $quantity - $record->getProductStock($this->ownerRecord->id, $locationId),
                            default => $quantity,
                        }, $data['reason'] ?: 'Ajustement manuel', $locationId);
                    }),
            ])
            ->emptyStateHeading('Aucun stock dans les entrepôts')
            ->emptyStateDescription('Ce produit n\'est assigné à aucun entrepôt.')
            ->emptyStateIcon('heroicon-o-building-storefront');
    }

    /** Entrée ou sortie tracée dans les mouvements ; rien n'est écrit si le stock manque. */
    protected function moveStock(Warehouse $warehouse, float $delta, string $reason, ?int $locationId = null): void
    {
        try {
            $movement = \Illuminate\Support\Facades\DB::transaction(fn () => $warehouse->adjustStock(
                $this->ownerRecord->id,
                $delta,
                $delta < 0 ? 'adjustment_out' : 'adjustment_in',
                $reason,
                $locationId,
            ));
        } catch (\Throwable $e) {
            Notification::make()->title('Ajustement impossible')->body($e->getMessage())->danger()->persistent()->send();

            return;
        }

        Notification::make()
            ->title('Stock ajusté')
            ->body($warehouse->name . ' : ' . number_format((float) $movement->quantity_after, 0, ',', ' ') . ' ' . ($this->ownerRecord->unit ?? 'unités'))
            ->success()
            ->send();
    }
}
