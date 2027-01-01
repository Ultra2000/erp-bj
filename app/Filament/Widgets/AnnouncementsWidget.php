<?php

namespace App\Filament\Widgets;

use App\Models\Announcement;
use Filament\Facades\Filament;
use Filament\Widgets\Widget;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;

/** Annonces de /system, tout en haut du tableau de bord. */
class AnnouncementsWidget extends Widget
{
    protected static bool $isDiscovered = false;
    protected static bool $isLazy = false;
    protected static string $view = 'filament.widgets.announcements';

    protected int | string | array $columnSpan = 'full';

    /** Première ouverture d'une annonce de fête : les confettis partent. */
    #[Locked]
    public bool $party = false;

    public function mount(): void
    {
        foreach ($this->announcements() as $announcement) {
            if ($announcement->markSeenBy(auth()->user()) && $announcement->style === 'fete') {
                $this->party = true;
            }
        }
    }

    public function close(int $id): void
    {
        $this->announcements()->firstWhere('id', $id)?->closeFor(auth()->user());
        $this->party = false;
    }

    protected function getViewData(): array
    {
        return ['announcements' => $this->announcements()];
    }

    private function announcements(): Collection
    {
        $company = Filament::getTenant();
        $user = auth()->user();

        return $company && $user
            ? Announcement::for($user, $company)->latest('starts_on')->latest('id')->get()
            : collect();
    }
}
