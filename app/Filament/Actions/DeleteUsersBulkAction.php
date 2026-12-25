<?php

namespace App\Filament\Actions;

use App\Models\User;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Tables\Actions\DeleteBulkAction;
use Illuminate\Database\Eloquent\Collection;

/**
 * Suppression groupée qui garde les comptes ayant un historique, et le dit.
 */
class DeleteUsersBulkAction extends DeleteBulkAction
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->modalDescription('Seuls les comptes qui n’ont jamais servi sont supprimés. Pour les autres, utilisez « Désactiver ».');
        $this->action(function (Collection $records): void {
            $deleted = $records
                ->filter(fn (User $user) => $user->canBeDeletedBy(auth()->user(), Filament::getTenant()) && $user->delete())
                ->count();
            $kept = $records->count() - $deleted;

            Notification::make()
                ->title($deleted . ' compte(s) supprimé(s)')
                ->body($kept ? $kept . ' compte(s) gardé(s) : ils ont un historique ou ne peuvent pas être supprimés par vous. Utilisez « Désactiver ».' : null)
                ->status($kept ? 'warning' : 'success')
                ->send();
        });
    }
}
