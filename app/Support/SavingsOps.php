<?php

namespace App\Support;

use App\Models\CashSession;
use App\Models\Company;
use App\Models\Customer;
use App\Models\SavingsTransaction;

/**
 * Exécution centralisée des opérations d'épargne (dépôt / retrait) :
 * rattachement à la session de caisse ouverte si espèces + recalcul du tiroir.
 * Au tout premier dépôt d'un client, des frais de tenue de compte uniques
 * sont prélevés EN PLUS (revenu entreprise, hors solde d'épargne).
 */
class SavingsOps
{
    public static function deposit(Customer $customer, int $amount, string $method = 'cash', ?string $notes = null): SavingsTransaction
    {
        $meta = ['payment_method' => $method, 'notes' => $notes];

        $session = $method === 'cash'
            ? CashSession::getOpenSession($customer->company_id, auth()->id())
            : null;

        if ($session) {
            $meta['cash_session_id'] = $session->id;
        }

        $fee = self::accountFeeDue($customer);

        $tx = $customer->deposit($amount, $meta);

        if ($fee > 0) {
            self::chargeAccountFee($customer, $fee, $method, $session?->id);
        }

        $session?->recalculate();

        return $tx;
    }

    public static function withdraw(Customer $customer, int $amount, ?string $notes = null): SavingsTransaction
    {
        $meta = ['payment_method' => 'cash', 'notes' => $notes];

        $session = CashSession::getOpenSession($customer->company_id, auth()->id());
        if ($session) {
            $meta['cash_session_id'] = $session->id;
        }

        $tx = $customer->withdraw($amount, $meta);

        $session?->recalculate();

        return $tx;
    }

    /**
     * Frais de tenue de compte à encaisser en plus du prochain dépôt : une seule
     * fois, au tout premier dépôt du client. 0 si rien n'est dû.
     */
    public static function accountFeeDue(Customer $customer): int
    {
        $alreadyStarted = SavingsTransaction::withoutGlobalScopes()
            ->where('customer_id', $customer->getKey())
            ->whereIn('type', ['deposit', 'fee'])
            ->exists();

        if ($alreadyStarted) {
            return 0;
        }

        return max(0, (int) (Company::find($customer->company_id)?->tontine_fee ?? 2000));
    }

    /**
     * Confirmation affichée après un dépôt : nouveau solde et, au premier dépôt,
     * somme totale à recevoir du client.
     */
    public static function depositSummary(SavingsTransaction $deposit, string $currency): string
    {
        $fmt = fn (int $value) => number_format($value, 0, ',', ' ') . ' ' . $currency;
        $fee = $deposit->accountFeePaid();

        return 'Nouveau solde : ' . $fmt((int) $deposit->balance_after) . '.'
            . ($fee > 0
                ? ' À recevoir du client : ' . $fmt((int) $deposit->amount + $fee) . ', dont ' . $fmt($fee) . ' de frais de tenue de compte.'
                : '');
    }

    protected static function chargeAccountFee(Customer $customer, int $fee, string $method, ?int $sessionId): void
    {
        $meta = [
            'payment_method' => $method,
            'notes' => SavingsTransaction::FIRST_DEPOSIT_FEE_NOTE,
            'reference' => 'FEE-' . $customer->getKey(),
        ];

        if ($sessionId) {
            $meta['cash_session_id'] = $sessionId;
        }

        $customer->chargeAccountFee($fee, $meta);
    }
}
