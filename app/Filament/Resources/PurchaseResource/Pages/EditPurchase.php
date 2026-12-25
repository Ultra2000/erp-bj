<?php

namespace App\Filament\Resources\PurchaseResource\Pages;

use App\Exceptions\PurchaseStockException;
use App\Filament\Resources\PurchaseResource;
use App\Models\Purchase;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditPurchase extends EditRecord
{
    protected static string $resource = PurchaseResource::class;

    // Achat, lignes et stock changent ensemble ou pas du tout
    protected ?bool $hasDatabaseTransactions = true;

    public function save(bool $shouldRedirect = true, bool $shouldSendSavedNotification = true): void
    {
        try {
            parent::save($shouldRedirect, $shouldSendSavedNotification);
        } catch (PurchaseStockException $e) {
            // Rien n'est enregistré : le formulaire réaffiche l'achat tel qu'il est
            $this->record = $this->record->fresh();
            $this->fillForm();
            PurchaseResource::notifyStockRefusal('Achat non modifié', $e);
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make()
                ->label('Supprimer')
                ->action(fn (Purchase $record, Actions\DeleteAction $action) => PurchaseResource::deletePurchases([$record]) && $action->success()),
        ];
    }

    public function getTitle(): string
    {
        return 'Modifier l\'achat';
    }

    protected function afterSave(): void
    {
        // Le Repeater a enregistré/ajouté/supprimé les lignes, mais les totaux
        // de l'achat ne sont pas recalculés automatiquement. On les recalcule
        // depuis les lignes puis on rafraîchit les champs affichés (Total HT,
        // TVA, Total TTC).
        $this->record->recalculateTotals();
        $this->refreshFormData(['total', 'total_ht', 'total_vat', 'payment_status']);
    }
} 