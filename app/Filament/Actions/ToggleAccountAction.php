<?php

namespace App\Filament\Actions;

use App\Models\CashSession;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Tables\Actions\Action;

/**
 * « Désactiver » ou « Réactiver » un compte, selon son état. Tout l'historique est gardé.
 */
class ToggleAccountAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'toggle_account';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(fn (User $record) => $record->is_active ? 'Désactiver' : 'Réactiver');
        $this->icon(fn (User $record) => $record->is_active ? 'heroicon-m-no-symbol' : 'heroicon-m-check-circle');
        $this->color(fn (User $record) => $record->is_active ? 'warning' : 'success');
        $this->visible(fn (User $record) => $record->canBeManagedBy(auth()->user(), Filament::getTenant()));
        $this->requiresConfirmation();
        $this->modalHeading(fn (User $record) => ($record->is_active ? 'Désactiver ' : 'Réactiver ') . $record->name . ' ?');
        $this->modalDescription(fn (User $record) => static::explain($record));
        $this->modalSubmitActionLabel(fn (User $record) => $record->is_active ? 'Désactiver' : 'Réactiver');
        $this->action(function (User $record): void {
            // Vérifié ici aussi : la liste affichée peut dater
            if (! $record->canBeManagedBy(auth()->user(), Filament::getTenant())) {
                return;
            }
            if ($record->worksElsewhere(Filament::getTenant(), auth()->user())) {
                Notification::make()
                    ->title('Compte partagé avec une autre entreprise')
                    ->body('Rien n’a changé. Pour retirer ses droits ici seulement, ouvrez « Modifier » et décochez ses rôles.')
                    ->warning()
                    ->persistent()
                    ->send();

                return;
            }

            $record->update(['is_active' => ! $record->is_active]);

            Notification::make()
                ->title($record->is_active ? 'Compte réactivé' : 'Compte désactivé')
                ->body($record->is_active
                    ? $record->name . ' peut de nouveau se connecter.'
                    : $record->name . ' ne peut plus se connecter. Son historique est gardé.')
                ->success()
                ->send();
        });
    }

    protected static function explain(User $user): string
    {
        if (! $user->is_active) {
            return 'Cette personne pourra de nouveau se connecter, avec les mêmes droits qu’avant.';
        }

        $openTill = CashSession::withoutGlobalScopes()->where('user_id', $user->id)->where('status', 'open')->exists();

        return 'Cette personne ne pourra plus se connecter, et sera déconnectée si elle l’est encore. Ses ventes et ses caisses restent dans l’historique.'
            . ($openTill ? ' Attention : sa caisse est encore ouverte et elle seule peut la fermer. Faites-la fermer d’abord.' : '');
    }
}
