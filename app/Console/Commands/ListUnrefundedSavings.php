<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\Sale;
use App\Models\SavingsTransaction;
use App\Support\DateHelper;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Avant la correction, un avoir ou une annulation ne rendait pas l'épargne
 * utilisée pour payer. Cette commande liste ces ventes. LECTURE SEULE.
 */
class ListUnrefundedSavings extends Command
{
    protected $signature = 'epargne:a-rembourser
                            {--company= : ID de l\'entreprise (toutes si non spécifié)}';

    protected $description = 'Liste les ventes annulées dont l\'épargne n\'a pas été rendue au client (ne modifie rien)';

    public function handle(): int
    {
        $companyId = $this->option('company');

        if ($companyId !== null && ! Company::whereKey($companyId)->exists()) {
            $this->error("Aucune entreprise avec l'ID {$companyId}.");

            return self::FAILURE;
        }

        $rows = $this->unrefunded($companyId === null ? null : (int) $companyId);

        if ($rows->isEmpty()) {
            $this->info("Aucune épargne à rendre : toutes les ventes annulées ont été remboursées.");

            return self::SUCCESS;
        }

        $money = fn (int $amount) => number_format($amount, 0, ',', ' ') . ' F';
        $companies = Company::whereKey($rows->pluck('company_id')->unique())->pluck('name', 'id');

        foreach ($rows->groupBy('company_id') as $id => $group) {
            $this->newLine();
            $this->line('<options=bold>' . ($companies[$id] ?? 'Entreprise') . "</> (ID {$id})");
            $this->table(
                ['Client', 'Téléphone', 'Facture', 'Annulée par', 'Le', 'À rendre', 'Solde actuel', 'Remarque'],
                $group->map(fn (array $row) => [
                    $row['customer'], $row['phone'], $row['invoice'], $row['cancelled_by'],
                    DateHelper::fmt($row['cancelled_at'], 'd/m/Y H:i'),
                    $money($row['amount']), $row['balance'] === null ? '-' : $money($row['balance']), $row['remark'],
                ])->all()
            );
            $this->line("{$group->count()} vente(s), {$group->unique('customer_id')->count()} client(s), total à rendre : " . $money($group->sum('amount')));
        }

        $this->newLine();
        $this->info("Liste seulement : aucun solde n'a été modifié.");

        return self::SUCCESS;
    }

    private function unrefunded(?int $companyId): Collection
    {
        $spent = SavingsTransaction::withoutGlobalScopes()
            ->whereNotNull('sale_id')
            ->whereIn('type', ['purchase', 'refund'])
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
            ->selectRaw('company_id, sale_id, customer_id, SUM(amount) as net')
            ->groupBy('company_id', 'sale_id', 'customer_id')
            ->havingRaw('SUM(amount) < 0')
            ->with(['customer' => fn ($q) => $q->withoutGlobalScopes()])
            ->get();

        $rows = collect();

        foreach ($spent->chunk(500) as $chunk) {
            $ids = $chunk->pluck('sale_id')->unique();
            $sales = Sale::withoutGlobalScopes()->whereKey($ids)->get()->keyBy('id');
            $notes = Sale::withoutGlobalScopes()
                ->where('type', 'credit_note')
                ->where('status', 'completed')
                ->whereIn('parent_id', $ids)
                ->orderBy('id')
                ->get()
                ->unique('parent_id')
                ->keyBy('parent_id');

            foreach ($chunk as $line) {
                $sale = $sales->get($line->sale_id);
                $note = $notes->get($line->sale_id);

                if (! $sale || (! $note && $sale->status !== 'cancelled')) {
                    continue; // vente toujours valable
                }

                $amount = -(int) $line->net;
                // Une annulation ne garde pas sa date : on prend la dernière modification
                $cancelledAt = $note ? $note->created_at : $sale->updated_at;

                $rows->push([
                    'company_id' => $line->company_id,
                    'customer_id' => $line->customer_id,
                    'customer' => $line->customer?->name ?? 'Client supprimé',
                    'phone' => $line->customer?->phone ?: '-',
                    'balance' => $line->customer ? (int) $line->customer->savings_balance : null,
                    'invoice' => $sale->invoice_number,
                    'cancelled_by' => $note ? $note->invoice_number : 'Annulation caisse',
                    'cancelled_at' => $cancelledAt,
                    'amount' => $amount,
                    'remark' => $this->remark($line->customer_id, $amount, $cancelledAt),
                ]);
            }
        }

        return $rows->sortBy([['company_id', 'asc'], ['customer', 'asc'], ['cancelled_at', 'asc']])->values();
    }

    /** Signale un crédit du même montant saisi après l'annulation : peut-être déjà rendu à la main. */
    private function remark(int $customerId, int $amount, ?Carbon $since): string
    {
        $credit = SavingsTransaction::withoutGlobalScopes()
            ->where('customer_id', $customerId)
            ->whereIn('type', ['deposit', 'adjustment'])
            ->where('amount', $amount)
            ->whereNull('reversed_at')
            ->when($since, fn ($q) => $q->where('created_at', '>=', $since))
            ->oldest('id')
            ->first();

        return $credit
            ? 'À vérifier : ' . mb_strtolower($credit->type_label) . ' du même montant le ' . DateHelper::fmt($credit->created_at, 'd/m/Y')
            : '';
    }
}
