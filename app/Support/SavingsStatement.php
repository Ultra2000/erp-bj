<?php

namespace App\Support;

use App\Models\Customer;
use App\Models\SavingsTransaction;
use Illuminate\Support\Carbon;

/**
 * Relevé d'épargne d'un client sur une période.
 *
 * Une correction garde trois écritures : le mouvement d'origine (annulé), sa
 * contre-écriture et le bon mouvement, à la date d'origine. Les deux premières
 * se neutralisent : elles restent visibles mais ne comptent ni dans les totaux
 * ni dans le solde. Le solde est recalculé dans l'ordre des dates, car le
 * « solde après » enregistré suit l'ordre de saisie.
 */
class SavingsStatement
{
    /**
     * @return array{movements: \Illuminate\Support\Collection, opening: int, closing: int, deposits: int, withdrawals: int, purchases: int}
     */
    public static function build(Customer $customer, Carbon $start, Carbon $end): array
    {
        $all = SavingsTransaction::withoutGlobalScopes()
            ->where('customer_id', $customer->getKey())
            ->where('created_at', '<=', $end)
            ->with('createdBy:id,name')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $balance = 0;
        $opening = 0;
        $movements = collect();

        foreach ($all as $movement) {
            // Les frais de tenue de compte sont payés à part, hors du solde.
            if ($movement->type !== 'fee' && ! $movement->is_neutral) {
                $balance += (int) $movement->amount;
            }

            if ($movement->created_at->lt($start)) {
                $opening = $balance;

                continue;
            }

            $movement->running_balance = $balance;
            $movements->push($movement);
        }

        $sum = fn (string $type) => (int) abs((int) $movements->where('type', $type)->whereNull('reversed_at')->sum('amount'));

        return [
            'movements' => $movements,
            'opening' => $opening,
            'closing' => $balance,
            'deposits' => $sum('deposit'),
            'withdrawals' => $sum('withdrawal'),
            'purchases' => $sum('purchase') - $sum('refund'), // net des avoirs
        ];
    }
}
