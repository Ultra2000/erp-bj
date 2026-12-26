<?php

namespace App\Filament\Resources\SaleResource\Pages;

use App\Filament\Resources\SaleResource;
use App\Models\Sale;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class EditSale extends EditRecord
{
    protected static string $resource = SaleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make()
                ->label('Supprimer')
                ->hidden(fn () => $this->record->status === 'completed'),
        ];
    }

    public function getTitle(): string
    {
        return 'Modifier la vente';
    }

    /**
     * Charger les lignes existantes dans le Repeater "items".
     * Ce Repeater n'est pas une relation Filament : sans cela, la section
     * Articles s'affiche vide à l'édition.
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['items'] = $this->record->items->map(fn ($item) => [
            'product_id' => $item->product_id,
            'quantity' => $item->quantity,
            'unit_price' => $item->unit_price,
            'vat_rate' => $item->vat_rate,
            'vat_category' => $item->vat_category,
            'tax_specific_amount' => $item->tax_specific_amount,
            'tax_specific_label' => $item->tax_specific_label,
            'is_wholesale' => $item->is_wholesale,
            'retail_unit_price' => $item->retail_unit_price,
            'total_price' => $item->total_price,
        ])->toArray();
        // La remise est enregistrée en % : sans ce montant, l'écran affiche le total avant remise
        $data['discount_amount_input'] = round($this->record->items->sum('total_price') * (float) $this->record->discount_percent / 100);

        return $data;
    }

    /**
     * "items" n'est pas une colonne de la table sales : on le retire des
     * données enregistrées sur l'enregistrement (les lignes sont
     * synchronisées séparément dans syncItems).
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        unset($data['items'], $data['_aib_amount_calc'], $data['_net_a_payer_calc']);

        return $data;
    }

    /**
     * Les articles et le total d'abord, « Terminée » ensuite : le stock sort au
     * moment où le statut change, il doit donc trouver les bonnes quantités.
     * Tout ou rien : si le stock manque, la vente reste comme avant.
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $completing = $record->status !== 'completed' && ($data['status'] ?? null) === 'completed';

        try {
            return DB::transaction(function () use ($record, $data, $completing) {
                $record->update($completing ? Arr::except($data, 'status') : $data);

                // Articles verrouillés une fois la vente terminée
                if ($record->status !== 'completed') {
                    $this->syncItems($record);
                }
                if ($completing) {
                    $record->update(['status' => 'completed']);
                }

                return $record;
            });
        } catch (\Exception $e) {
            if (! str_starts_with($e->getMessage(), 'Stock insuffisant')) {
                throw $e;
            }
            $record->refresh();
            Notification::make()->title('Stock insuffisant')->body("La vente n'a pas été modifiée. Vérifiez les quantités.")->danger()->send();
            $this->halt();
        }
    }

    /**
     * Synchroniser les lignes de vente depuis le Repeater, puis recalculer les totaux.
     */
    protected function syncItems(Sale $sale): void
    {
        $items = $this->data['items'] ?? [];
        $isExport = filter_var($this->data['is_export'] ?? false, FILTER_VALIDATE_BOOLEAN);

        // Empêcher calculateTotal de se déclencher N fois pendant la resynchronisation
        Sale::$skipRecalculationForIds[] = $sale->id;

        try {
            // Une ligne que personne n'a modifiée garde son total exact (prix TTC, devis converti)
            $signature = fn (array $line) => implode('|', [(int) $line['product_id'], (float) $line['quantity'], (float) $line['unit_price'], (float) ($line['vat_rate'] ?? 0)]);
            $totals = $sale->items()->get()->mapWithKeys(fn ($line) => [
                $signature($line->toArray()) => (float) $line->total_price - (float) $line->tax_specific_total,
            ]);

            // Remplacer les lignes (suppression via query builder = pas d'événements
            // stock ; sans effet sur le stock pour une vente non terminée).
            $sale->items()->delete();

            foreach ($items as $item) {
                if (empty($item['product_id'])) {
                    continue;
                }
                $line = $sale->items()->make([
                    'product_id' => $item['product_id'],
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['unit_price'],
                    'vat_rate' => $isExport ? 0 : ($item['vat_rate'] ?? null),
                    'vat_category' => $isExport ? 'C' : ($item['vat_category'] ?? null),
                    'tax_specific_amount' => $isExport ? null : ($item['tax_specific_amount'] ?? null),
                    'tax_specific_label' => $isExport ? null : ($item['tax_specific_label'] ?? null),
                    'is_wholesale' => $item['is_wholesale'] ?? false,
                    'retail_unit_price' => $item['retail_unit_price'] ?? null,
                    'total_price' => $item['total_price'],
                ]);
                // Prix du devis : le client paie ce qui lui a été promis, même pour une autre quantité
                $line->ttcTotal = $isExport || $sale->company?->emcef_enabled ? null : $totals->get($signature($item))
                    ?? $sale->quoteLine((int) $item['product_id'], (float) $item['unit_price'], (float) ($item['vat_rate'] ?? 0))?->totalFor((float) $item['quantity']);
                $line->save();
            }
        } finally {
            Sale::$skipRecalculationForIds = array_diff(
                Sale::$skipRecalculationForIds, [$sale->id]
            );
        }

        // Un seul recalcul après toutes les lignes
        $sale->refresh();
        // La remise affichée est en francs : elle ne bouge pas quand les articles changent
        $discount = (float) ($this->data['discount_amount_input'] ?? 0);
        $subtotal = (float) $sale->items()->sum('total_price_ht') + (float) $sale->items()->sum('vat_amount');
        if ($subtotal > 0 && round($subtotal * $sale->discount_percent / 100) != $discount) {
            $sale->discount_percent = min(100, round($discount / $subtotal * 100, 6));
        }
        $sale->calculateTotal();

        // Réappliquer l'AIB depuis les données du formulaire
        $aibRate = $this->data['aib_rate'] ?? $sale->aib_rate ?? null;
        if ($aibRate) {
            $aibPercent = match ($aibRate) {
                'A' => 1,
                'B' => 5,
                default => 0,
            };
            $sale->aib_rate = $aibRate;
            $sale->aib_amount = round($sale->total_ht * ($aibPercent / 100), 2);
            $sale->saveQuietly();
        }
    }
}
