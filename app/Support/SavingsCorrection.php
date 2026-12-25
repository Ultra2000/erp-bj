<?php

namespace App\Support;

use App\Models\CashSession;
use App\Models\Customer;
use App\Models\SavingsTransaction;
use Illuminate\Support\Facades\DB;

/**
 * Correction d'un mouvement d'épargne par contre-passation.
 * On ne supprime jamais une écriture : on crée une écriture d'ajustement
 * qui corrige le solde (et le tiroir de caisse si le mouvement était en espèces).
 */
class SavingsCorrection
{
    /** Types de mouvements corrigeables (saisis manuellement). */
    public const CORRECTABLE = ['deposit', 'withdrawal'];

    /**
     * Un mouvement déjà annulé/corrigé (marqué reversed_at) ne peut plus l'être.
     */
    public static function isAdjusted(SavingsTransaction $tx): bool
    {
        return $tx->reversed_at !== null;
    }

    public static function isCorrectable(SavingsTransaction $tx): bool
    {
        return in_array($tx->type, self::CORRECTABLE, true) && $tx->reversed_at === null;
    }

    /**
     * Annule entièrement un mouvement : écriture d'ajustement de sens inverse,
     * et marque l'original comme annulé (exclu des totaux de collecte).
     */
    public static function reverse(SavingsTransaction $tx, ?string $reason = null): SavingsTransaction
    {
        return DB::transaction(function () use ($tx, $reason) {
            $customer = self::lock($tx);
            self::ensureEnough($customer, -(int) $tx->amount);

            $adjustment = self::apply($customer, -(int) $tx->amount, $tx, [
                'payment_method' => $tx->payment_method,
                'reference' => 'ANNUL-' . $tx->id,
                'notes' => 'Annulation du mouvement #' . $tx->id . ($reason ? ' — ' . $reason : ''),
            ]);

            self::markReversed($tx);

            return $adjustment;
        });
    }

    /**
     * Corrige le montant : contre-passe l'original (marqué annulé) et recrée un
     * mouvement « vivant » au bon montant, en conservant l'auteur et la date
     * d'origine (pour une collecte juste). $newMagnitude est un montant positif.
     *
     * Tout ou rien : si la correction est refusée, le mouvement d'origine reste
     * tel quel. Seul le solde final compte : un dépôt déjà dépensé peut être
     * corrigé tant que le client ne passe pas sous zéro.
     */
    public static function correctAmount(SavingsTransaction $tx, int $newMagnitude, ?string $reason = null): SavingsTransaction
    {
        return DB::transaction(function () use ($tx, $newMagnitude, $reason) {
            $customer = self::lock($tx);

            $newMagnitude = abs($newMagnitude);
            $correctSigned = $tx->type === 'withdrawal' ? -$newMagnitude : $newMagnitude;

            if ($correctSigned === (int) $tx->amount) {
                throw new \RuntimeException('Le montant corrigé est identique au montant actuel.');
            }

            self::ensureEnough($customer, $correctSigned - (int) $tx->amount);

            $reversal = fn () => self::apply($customer, -(int) $tx->amount, $tx, [
                'payment_method' => $tx->payment_method,
                'reference' => 'CORR-' . $tx->id,
                'notes' => 'Correction du mouvement #' . $tx->id . ' : '
                    . number_format(abs((int) $tx->amount), 0, ',', ' ') . ' → '
                    . number_format($newMagnitude, 0, ',', ' ')
                    . ($reason ? ' — ' . $reason : ''),
            ]);

            // L'écriture qui ajoute de l'argent passe toujours en premier : le
            // solde ne descend pas sous zéro entre les deux.
            if ($tx->type === 'withdrawal') {
                $reversal();
                $replacement = self::replace($customer, $tx, $newMagnitude);
            } else {
                $replacement = self::replace($customer, $tx, $newMagnitude);
                $reversal();
            }

            self::markReversed($tx);

            return $replacement;
        });
    }

    /** Recrée le mouvement au bon montant : même type, même auteur, même date. */
    protected static function replace(Customer $customer, SavingsTransaction $tx, int $amount): SavingsTransaction
    {
        $session = self::openSession($customer, $tx);

        $meta = [
            'payment_method' => $tx->payment_method,
            'reference' => 'CORR-NEW-' . $tx->id,
            'notes' => 'Montant corrigé (réf. #' . $tx->id . ')',
        ];
        if ($session) {
            $meta['cash_session_id'] = $session->id;
        }

        $replacement = $tx->type === 'withdrawal'
            ? $customer->withdraw($amount, $meta)
            : $customer->deposit($amount, $meta);

        $replacement->created_at = $tx->created_at;
        $replacement->created_by = $tx->created_by;
        $replacement->saveQuietly();

        $session?->recalculate();

        return $replacement;
    }

    /**
     * Verrouille le client puis relit le mouvement : deux corrections envoyées
     * en même temps ne peuvent pas s'appliquer deux fois.
     */
    protected static function lock(SavingsTransaction $tx): Customer
    {
        $customer = Customer::withoutGlobalScopes()->lockForUpdate()->findOrFail($tx->customer_id);
        $tx->refresh();

        if (! self::isCorrectable($tx)) {
            throw new \RuntimeException('Ce mouvement a déjà été corrigé ou annulé.');
        }

        return $customer;
    }

    /** Refuse, avant d'écrire quoi que ce soit, une correction qui rendrait le solde négatif. */
    protected static function ensureEnough(Customer $customer, int $change): void
    {
        $balance = (int) $customer->savings_balance;

        if ($balance + $change < 0) {
            throw new \RuntimeException('Solde d\'épargne insuffisant : il reste ' . number_format($balance, 0, ',', ' ')
                . ' sur ce compte et il faudrait en enlever ' . number_format(-$change, 0, ',', ' ') . '. Rien n\'a été modifié.');
        }
    }

    protected static function markReversed(SavingsTransaction $tx): void
    {
        $tx->reversed_at = now();
        $tx->saveQuietly();
    }

    /** Caisse ouverte de l'utilisateur, si le mouvement était en espèces. */
    protected static function openSession(Customer $customer, SavingsTransaction $tx): ?CashSession
    {
        return $tx->payment_method === 'cash'
            ? CashSession::getOpenSession($customer->company_id, auth()->id())
            : null;
    }

    /**
     * Applique l'ajustement : rattache la session de caisse ouverte si le
     * mouvement était en espèces, écrit l'ajustement et recalcule la session.
     */
    protected static function apply(Customer $customer, int $signedDelta, SavingsTransaction $tx, array $meta): SavingsTransaction
    {
        $session = self::openSession($customer, $tx);

        if ($session) {
            $meta['cash_session_id'] = $session->id;
        }

        $adjustment = $customer->adjust($signedDelta, $meta);

        $session?->recalculate();

        return $adjustment;
    }
}
