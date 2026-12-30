<?php

namespace App\Filament\Superadmin\Resources\CompanyResource\Pages;

use App\Filament\Superadmin\Resources\CompanyResource;
use App\Models\Company;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditCompany extends EditRecord
{
    protected static string $resource = CompanyResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make()
                ->modalHeading('Supprimer l\'entreprise')
                ->modalDescription(fn (Company $record) => CompanyResource::deletionWarning($record))
                ->form([CompanyResource::nameConfirmation()]),
        ];
    }
}
