<?php

namespace App\Filament\Superadmin\Resources\AnnouncementResource\Pages;

use App\Filament\Superadmin\Resources\AnnouncementResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListAnnouncements extends ListRecords
{
    protected static string $resource = AnnouncementResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()->label('Nouvelle annonce'),
        ];
    }
}
