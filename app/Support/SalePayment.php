<?php

namespace App\Support;

use App\Models\CashSession;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\User;
use Closure;
use Filament\Actions\MountableAction;
use Filament\Forms;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;

/**
 * Paiement d'une facture enregistré depuis « Ventes » (hors écran de caisse).
 * La liste des ventes, la fiche et l'onglet Paiements partagent ces règles.
 */
class SalePayment
{
    /** Le droit de recevoir l'argent : encaisser à la caisse, ou modifier des ventes. */
    public static function allowed(?User $user = null): bool
    {
        $user ??= auth()->user();

        return $user && $user->hasAnyPermission(['pos.collect', 'sales.edit', 'sales.update', 'sales.manage']);
    }

    /**
     * Bouton « Paiement » : même fenêtre et mêmes contrôles partout.
     *
     * @param Closure $sale retrouve la vente : fn ($livewire, $record): Sale
     * @param bool $deposit accepter aussi un acompte sur une vente en attente
     */
    public static function configure(MountableAction $action, Closure $sale, bool $deposit = false): MountableAction
    {
        return $action
            ->color('success')
            ->visible(fn ($livewire, $record = null) => self::allowed() && $sale($livewire, $record)?->canReceivePayment($deposit))
            ->modalHeading(fn ($livewire, $record = null) => 'Paiement de la facture ' . $sale($livewire, $record)?->invoice_number)
            ->modalSubmitActionLabel('Enregistrer le paiement')
            ->form(fn ($livewire, $record = null) => self::form($sale($livewire, $record)))
            ->action(function (array $data, $livewire, $record = null) use ($sale) {
                $invoice = $sale($livewire, $record);

                try {
                    $payment = self::record($invoice, $data);
                } catch (\DomainException $e) {
                    Notification::make()->title('Paiement refusé')->body($e->getMessage())->danger()->send();

                    return;
                }

                $remaining = $invoice->remaining_amount;
                Notification::make()
                    ->title('Paiement enregistré')
                    ->body(($remaining > 0 ? 'Reste à payer : ' . self::money($remaining) . '.' : 'La facture est soldée.')
                        . ($payment->payment_method === 'savings' ? ' Nouveau solde d\'épargne : ' . self::money($invoice->customer->fresh()->savings_balance) . '.' : ''))
                    ->success()
                    ->send();
            });
    }

    /** @return array<string, string> */
    public static function methods(Sale $sale): array
    {
        $balance = (int) $sale->customer?->savings_balance;

        return Payment::METHODS + ($balance > 0 ? ['savings' => 'Épargne (solde : ' . self::money($balance) . ')'] : []);
    }

    public static function form(Sale $sale): array
    {
        $remaining = (int) round($sale->remaining_amount);
        $sessions = SaleRefund::sessionOptions($sale->company_id);
        $today = DateHelper::now()->toDateString();

        return [
            Forms\Components\TextInput::make('amount')
                ->label('Montant reçu')
                ->integer()
                ->required()
                ->minValue(1)
                ->maxValue($remaining)
                ->validationMessages([
                    'min' => 'Le montant doit être supérieur à 0.',
                    'max' => 'Le client ne doit plus que ' . self::money($remaining) . '.',
                ])
                ->suffix('FCFA')
                ->default($remaining)
                ->helperText('Reste à payer : ' . self::money($remaining) . '. Réduisez le montant pour un acompte.'),
            Forms\Components\Select::make('payment_method')
                ->label('Mode de paiement')
                ->options(self::methods($sale))
                ->in(array_keys(self::methods($sale)))
                ->required()
                ->live()
                ->default('cash'),
            Forms\Components\Select::make('cash_session_id')
                ->label('Caisse qui reçoit l\'argent')
                ->options($sessions)
                ->in(array_keys($sessions))
                ->default(SaleRefund::defaultSessionId($sale, auth()->id()))
                ->placeholder('Aucune caisse')
                ->helperText($sessions === []
                    ? 'Aucune caisse n\'est ouverte : ces espèces ne seront comptées dans aucune caisse.'
                    : 'Ces espèces seront ajoutées au montant attendu dans cette caisse.')
                ->visible(fn (Forms\Get $get) => $get('payment_method') === 'cash'),
            Forms\Components\DatePicker::make('payment_date')
                ->label('Date du paiement')
                ->default($today)
                ->maxDate($today)
                ->validationMessages(['before_or_equal' => 'La date ne peut pas être dans le futur.'])
                ->required(),
            Forms\Components\TextInput::make('reference')
                ->label('Référence')
                ->maxLength(100)
                ->placeholder('N° de chèque, de virement ou de transaction'),
            Forms\Components\Textarea::make('notes')
                ->label('Notes')
                ->rows(2),
        ];
    }

    /**
     * Enregistre le paiement, met à jour la facture et la caisse qui reçoit l'argent.
     *
     * @throws \DomainException refus à expliquer à l'utilisateur
     */
    public static function record(Sale $sale, array $data): Payment
    {
        $method = $data['payment_method'];
        $amount = (int) round((float) $data['amount']);
        $session = $method === 'cash' && ! empty($data['cash_session_id'])
            ? CashSession::withoutGlobalScopes()->where('company_id', $sale->company_id)->where('status', 'open')->find($data['cash_session_id'])
            : null;

        if ($method === 'cash' && ! empty($data['cash_session_id']) && ! $session) {
            throw new \DomainException('Cette caisse vient d\'être fermée : choisissez-en une autre.');
        }

        $payment = DB::transaction(function () use ($sale, $data, $method, $amount, $session) {
            // Verrou : deux personnes n'encaissent pas deux fois la même facture
            $locked = Sale::withoutGlobalScopes()->whereKey($sale->id)->lockForUpdate()->firstOrFail();

            if (! $locked->canReceivePayment(true)) {
                throw new \DomainException('Cette facture est réglée ou annulée : elle ne peut plus recevoir de paiement.');
            }
            if ($amount < 1 || $amount > round($locked->remaining_amount)) {
                throw new \DomainException('Le montant doit être compris entre 1 FCFA et ' . self::money($locked->remaining_amount) . '.');
            }

            if ($method === 'savings') {
                try {
                    $locked->customer->spendSavings($amount, [
                        'sale_id' => $locked->id,
                        'reference' => $locked->invoice_number,
                        'notes' => 'Paiement facture ' . $locked->invoice_number,
                    ]);
                } catch (\RuntimeException $e) {
                    throw new \DomainException($e->getMessage());
                }
            }

            $locked->useFirstPaymentMethod($method);
            $payment = $locked->payments()->create([
                'company_id' => $locked->company_id,
                'cash_session_id' => $session?->id,
                'amount' => $amount,
                'payment_method' => $method,
                'payment_date' => $data['payment_date'],
                'reference' => $data['reference'] ?? null,
                'account_number' => $method === 'savings' ? '419000' : (Payment::ACCOUNTS[$method] ?? '512000'),
                'notes' => $data['notes'] ?? null,
                'created_by' => auth()->id(),
            ]);
            $locked->updatePaymentStatus();

            return $payment;
        });

        $session?->recalculate();
        $sale->refresh();

        return $payment;
    }

    /** Pourquoi ce paiement ne peut pas être supprimé, ou null. */
    public static function lockedReason(Payment $payment): ?string
    {
        $sale = Sale::withoutGlobalScopes()->find($payment->payable_id);

        return match (true) {
            $payment->amount < 0 || ! $sale || SaleRefund::alreadyRefunded($sale) => 'Un avoir a déjà remboursé cette facture.',
            $payment->cashSession()->withoutGlobalScopes()->first()?->isOpen() === false => 'La caisse qui a reçu ce paiement est clôturée : annulez la facture avec un avoir.',
            default => null,
        };
    }

    /**
     * Supprime un paiement saisi par erreur : l'épargne utilisée revient au
     * client et l'argent sort du montant attendu dans la caisse.
     *
     * @throws \DomainException
     */
    public static function remove(Payment $payment): void
    {
        if ($reason = self::lockedReason($payment)) {
            throw new \DomainException($reason);
        }

        DB::transaction(function () use ($payment) {
            $sale = Sale::withoutGlobalScopes()->whereKey($payment->payable_id)->lockForUpdate()->firstOrFail();

            if ($payment->payment_method === 'savings') {
                $spent = SaleRefund::savingsToRestore($sale)[$sale->customer_id] ?? 0;
                if (($amount = min($spent, (int) $payment->amount)) > 0) {
                    $sale->customer->refundSavings($amount, [
                        'sale_id' => $sale->id,
                        'reference' => $sale->invoice_number,
                        'notes' => 'Paiement supprimé, facture ' . $sale->invoice_number,
                    ]);
                }
            }

            $payment->delete();
            $sale->updatePaymentStatus();
        });

        $payment->cashSession()->withoutGlobalScopes()->first()?->recalculate();
    }

    private static function money(float|int $amount): string
    {
        return number_format($amount, 0, ',', ' ') . ' FCFA';
    }
}
