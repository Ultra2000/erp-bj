<?php

namespace App\Filament\Pages;

use App\Support\Guide;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;

class UserGuide extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-book-open';
    protected static ?string $navigationLabel = 'Guide d\'utilisation';
    protected static ?string $title = 'Guide d\'utilisation';
    protected static ?int $navigationSort = 100;
    protected static ?string $slug = 'guide';

    protected static string $view = 'filament.pages.user-guide';

    /** Le titre est dans le bandeau du guide. */
    public function getHeading(): string|Htmlable
    {
        return '';
    }

    protected function getViewData(): array
    {
        return [
            'guide' => (new Guide(auth()->user()))->toArray(),
            'firstName' => str(auth()->user()->name)->trim()->before(' ')->toString(),
        ];
    }
}
