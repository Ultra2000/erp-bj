<?php

namespace App\Filament\Resources\PurchaseResource\RelationManagers;

use App\Filament\Resources\PurchaseResource\Pages\ViewPurchase;
use Filament\Facades\Filament;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/** Articles de l'achat, en lecture seule. Ils se corrigent dans le formulaire « Modifier ». */
class ItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'items';

    protected static ?string $title = 'Articles';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return is_a($pageClass, ViewPurchase::class, true);
    }

    public function table(Table $table): Table
    {
        $currency = Filament::getTenant()->currency ?? 'XOF';

        return $table
            ->columns([
                Tables\Columns\TextColumn::make('product.name')
                    ->label('Produit')
                    ->searchable(),
                Tables\Columns\TextColumn::make('quantity')
                    ->label('Quantité')
                    ->numeric(maxDecimalPlaces: 3),
                Tables\Columns\TextColumn::make('unit_price')
                    ->label('Prix unitaire HT')
                    ->money($currency),
                Tables\Columns\TextColumn::make('vat_rate')
                    ->label('TVA')
                    ->formatStateUsing(fn ($state) => (float) $state . ' %'),
                Tables\Columns\TextColumn::make('total_price')
                    ->label('Total TTC')
                    ->money($currency),
            ]);
    }
}
