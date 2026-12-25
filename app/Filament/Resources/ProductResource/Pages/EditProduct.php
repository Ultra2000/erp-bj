<?php

namespace App\Filament\Resources\ProductResource\Pages;

use App\Filament\Resources\ProductResource;
use App\Models\Product;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditProduct extends EditRecord
{
    protected static string $resource = ProductResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make()
                ->label('Supprimer')
                ->before(fn (Product $record, Actions\DeleteAction $action) => ProductResource::stopIfSold($record, $action)),
        ];
    }

    public function getTitle(): string
    {
        return 'Modifier le produit';
    }
}
