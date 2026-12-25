<?php

namespace App\Filament\Resources\CustomerResource\RelationManagers;

use App\Models\Sale;
use App\Models\SaleItem;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class PurchasedProductsRelationManager extends RelationManager
{
    // Relation requise par Filament ; la requête du tableau est surchargée
    // ci-dessous pour agréger les lignes de vente par produit.
    protected static string $relationship = 'sales';

    protected static ?string $title = 'Articles achetés';

    protected static ?string $icon = 'heroicon-o-shopping-bag';

    public function isReadOnly(): bool
    {
        return true;
    }

    /**
     * Produits achetés par le client, agrégés (quantité, montant, dernier achat).
     */
    protected function getTableQuery(): Builder
    {
        return SaleItem::query()
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->join('products', 'products.id', '=', 'sale_items.product_id')
            ->where('sales.customer_id', $this->getOwnerRecord()->getKey())
            ->where('sales.status', 'completed')
            ->selectRaw(
                'MIN(sale_items.id) as id, sale_items.product_id, products.name as product_name, '
                . 'SUM(' . Sale::signedSql('sale_items.quantity') . ') as qty, SUM(' . Sale::signedSql('sale_items.total_price') . ') as montant, '
                . 'MAX(CASE WHEN ' . Sale::isCreditNoteSql() . ' THEN NULL ELSE sales.created_at END) as dernier'
            )
            ->groupBy('sale_items.product_id', 'products.name')
            // Article entièrement rendu par un avoir : il n'est plus acheté
            ->having('qty', '>', 0);
    }

    public function table(Table $table): Table
    {
        $currency = Filament::getTenant()->currency ?? 'FCFA';

        return $table
            ->columns([
                Tables\Columns\TextColumn::make('product_name')
                    ->label('Article')
                    ->searchable()
                    ->weight('bold'),
                Tables\Columns\TextColumn::make('qty')
                    ->label('Quantité achetée')
                    ->alignCenter()
                    ->sortable()
                    ->formatStateUsing(fn ($state) => number_format((float) $state, 0, ',', ' ')),
                Tables\Columns\TextColumn::make('montant')
                    ->label('Montant total')
                    ->alignEnd()
                    ->sortable()
                    ->formatStateUsing(fn ($state) => number_format((float) $state, 0, ',', ' ') . ' ' . $currency),
                Tables\Columns\TextColumn::make('dernier')
                    ->label('Dernier achat')
                    ->date('d/m/Y')
                    ->sortable(),
            ])
            ->defaultSort('qty', 'desc')
            ->filters([
                Tables\Filters\SelectFilter::make('periode')
                    ->label('Période rapide')
                    ->options([
                        'week' => 'Cette semaine',
                        'month' => 'Ce mois',
                        'year' => 'Cette année',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $from = match ($data['value'] ?? null) {
                            'week' => now()->startOfWeek(),
                            'month' => now()->startOfMonth(),
                            'year' => now()->startOfYear(),
                            default => null,
                        };

                        return $from
                            ? $query->where('sales.created_at', '>=', $from)
                            : $query;
                    }),
                Tables\Filters\Filter::make('plage')
                    ->label('Période personnalisée')
                    ->form([
                        Forms\Components\DatePicker::make('from')->label('Du'),
                        Forms\Components\DatePicker::make('until')->label('Au'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when($data['from'] ?? null, fn (Builder $q, $d) => $q->whereDate('sales.created_at', '>=', $d))
                            ->when($data['until'] ?? null, fn (Builder $q, $d) => $q->whereDate('sales.created_at', '<=', $d));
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
            ])
            ->paginated([10, 25, 50])
            ->emptyStateHeading('Aucun achat')
            ->emptyStateDescription('Ce client n\'a pas encore acheté d\'article.')
            ->emptyStateIcon('heroicon-o-shopping-bag');
    }
}
