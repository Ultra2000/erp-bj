<?php

namespace App\Support;

use App\Models\CashSession;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Sale;
use App\Models\SavingsTransaction;
use Illuminate\Support\Facades\DB;

/**
 * Remboursement du client quand une vente est annulée par un avoir.
 *
 * Chaque règlement d'origine est rendu par le même moyen, sous forme d'un
 * paiement négatif rattaché à l'avoir et à la caisse qui rend l'argent.
 */
class SaleRefund
{
    /**
     * Répartit un règlement par moyen de paiement. Un règlement mixte est
     * éclaté selon son détail ; la monnaie rendue est retirée des espèces.
     *
     * @return array<string, float> moyen => montant
     */
    public static function split(?string $method, float $amount, array|string|null $details = null): array
    {
        $details = is_string($details) ? json_decode($details, true) : $details;

        if ($method !== 'mixed' || ! $details) {
            return $amount == 0.0 ? [] : [($method ?: 'other') => $amount];
        }

        $left = $amount;
        $lines = [];
        foreach (['card', 'mobile', 'cash'] as $part) {
            $lines[$part] = min($left, max(0, (float) ($details[$part] ?? 0)));
            $left -= $lines[$part];
        }
        $lines['other'] = $left;

        return array_filter($lines, fn (float $value) => $value > 0);
    }

    /**
     * Ce que le client a réellement réglé, à rendre par le même moyen en cas
     * d'avoir. L'épargne (« savings ») ne concerne pas les espèces du tiroir :
     * voir restoreSavings().
     *
     * @return array<string, float> moyen => montant
     */
    public static function lines(Sale $sale, ?int $onlySessionId = null): array
    {
        $payments = Payment::withoutGlobalScopes()
            ->where('payable_type', Sale::class)
            ->where('payable_id', $sale->id)
            ->get();

        if ($payments->isEmpty()) {
            // Ventes anciennes, sans détail des paiements
            $paid = (float) ($sale->amount_paid ?? ($sale->cash_session_id ? $sale->total : 0));
            $parts = [self::split($sale->payment_method, $paid, $sale->payment_details)];
        } else {
            $parts = $payments
                ->when($onlySessionId, fn ($rows) => $rows->where('cash_session_id', $onlySessionId))
                ->map(fn (Payment $payment) => self::split($payment->payment_method, (float) $payment->amount, $sale->payment_details))
                ->all();
        }

        $lines = [];
        foreach ($parts as $part) {
            foreach ($part as $method => $amount) {
                $lines[$method] = ($lines[$method] ?? 0) + $amount;
            }
        }

        return array_filter($lines, fn (float $amount) => $amount > 0);
    }

    public static function cashAmount(Sale $sale): float
    {
        return self::lines($sale)['cash'] ?? 0.0;
    }

    /** Caisses ouvertes de l'entreprise, pour choisir celle qui rend l'argent. */
    public static function sessionOptions(int $companyId): array
    {
        return self::openSessions($companyId)
            ->mapWithKeys(fn (CashSession $session) => [
                $session->id => 'Caisse de ' . ($session->user->name ?? 'N/A') . ' (ouverte le ' . DateHelper::fmt($session->opened_at, 'd/m à H:i') . ')',
            ])
            ->all();
    }

    /**
     * Caisse proposée : celle de l'utilisateur, sinon celle de la vente si elle
     * est encore ouverte, sinon la seule caisse ouverte. Jamais une caisse clôturée.
     */
    public static function defaultSessionId(Sale $sale, ?int $userId): ?int
    {
        $open = self::openSessions($sale->company_id);

        return ($open->firstWhere('user_id', $userId)
            ?? $open->firstWhere('id', $sale->cash_session_id)
            ?? ($open->count() === 1 ? $open->first() : null))?->id;
    }

    /**
     * Enregistre l'argent rendu et met à jour la caisse concernée.
     *
     * @return array<string, float> montants rendus par moyen
     */
    public static function record(Sale $sale, Sale $creditNote, ?int $sessionId): array
    {
        $session = $sessionId ? self::openSessions($sale->company_id)->firstWhere('id', $sessionId) : null;
        $lines = self::lines($sale);

        foreach ($lines as $method => $amount) {
            Payment::create([
                'company_id' => $sale->company_id,
                'payable_type' => Sale::class,
                'payable_id' => $creditNote->id,
                'amount' => -$amount,
                'payment_method' => $method,
                'payment_date' => DateHelper::now()->toDateString(),
                'account_number' => $method === 'savings' ? '419000' : (Payment::ACCOUNTS[$method] ?? '512000'),
                'cash_session_id' => $session?->id,
                'created_by' => auth()->id(),
                'notes' => 'Remboursement de la facture ' . $sale->invoice_number,
            ]);
        }

        $session?->recalculate();

        return $lines;
    }

    /**
     * Vente annulée depuis la caisse. Session encore ouverte : la vente en est
     * simplement retirée. Session clôturée : elle ne bouge plus, et l'argent
     * rendu sort de la caisse ouverte. L'épargne utilisée revient au client.
     *
     * @return int montant remis sur l'épargne
     */
    public static function afterCancellation(Sale $sale): int
    {
        $restored = self::restoreSavings($sale, $sale->invoice_number, 'Annulation de la vente ' . $sale->invoice_number);
        $session = CashSession::withoutGlobalScopes()->find($sale->cash_session_id);

        if ($session && ! $session->isOpen()) {
            self::record($sale, $sale, self::defaultSessionId($sale, auth()->id()));

            return $restored;
        }

        $session?->recalculate();

        return $restored;
    }

    /** Un avoir, ou une vente qui en a déjà un, a déjà été remboursé. */
    public static function alreadyRefunded(Sale $sale): bool
    {
        return $sale->isCreditNote() || $sale->hasCreditNote();
    }

    /**
     * Épargne dépensée pour cette vente et pas encore rendue.
     *
     * @return array<int, int> id du client => montant
     */
    public static function savingsToRestore(Sale $sale): array
    {
        return SavingsTransaction::withoutGlobalScopes()
            ->where('sale_id', $sale->id)
            ->whereIn('type', ['purchase', 'refund'])
            ->selectRaw('customer_id, SUM(amount) as net')
            ->groupBy('customer_id')
            ->pluck('net', 'customer_id')
            ->map(fn ($net) => -(int) $net)
            ->filter(fn (int $amount) => $amount > 0)
            ->all();
    }

    /**
     * Remet sur le solde du client l'épargne utilisée pour payer la vente.
     * Sans effet si elle a déjà été rendue.
     *
     * @return int montant remis
     */
    public static function restoreSavings(Sale $sale, string $reference, string $notes): int
    {
        return DB::transaction(function () use ($sale, $reference, $notes) {
            // Verrou : deux demandes simultanées ne rendent pas l'épargne deux fois
            Sale::withoutGlobalScopes()->whereKey($sale->id)->lockForUpdate()->first();

            $restored = 0;
            foreach (self::savingsToRestore($sale) as $customerId => $amount) {
                $customer = Customer::withoutGlobalScopes()->find($customerId);
                if (! $customer) {
                    continue;
                }
                $customer->refundSavings($amount, ['sale_id' => $sale->id, 'reference' => $reference, 'notes' => $notes]);
                $restored += $amount;
            }

            return $restored;
        });
    }

    private static function openSessions(int $companyId)
    {
        return CashSession::withoutGlobalScopes()
            ->with('user')
            ->where('company_id', $companyId)
            ->where('status', 'open')
            ->orderByDesc('opened_at')
            ->get();
    }
}
