<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use App\Support\SaleRefund;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

class CashSession extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'user_id',
        'opening_amount',
        'closing_amount',
        'expected_amount',
        'difference',
        'sales_count',
        'total_sales',
        'total_cash',
        'total_card',
        'total_mobile',
        'total_other',
        'total_savings',
        'notes',
        'opened_at',
        'closed_at',
        'status',
    ];

    protected $casts = [
        'opening_amount' => 'decimal:2',
        'closing_amount' => 'decimal:2',
        'expected_amount' => 'decimal:2',
        'difference' => 'decimal:2',
        'total_sales' => 'decimal:2',
        'total_cash' => 'decimal:2',
        'total_card' => 'decimal:2',
        'total_mobile' => 'decimal:2',
        'total_other' => 'decimal:2',
        'total_savings' => 'decimal:2',
        'opened_at' => 'datetime',
        'closed_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * Clôture aveugle : tant que la caisse n'est pas comptée, les montants
     * encaissés sont masqués à qui n'a pas le droit « Voir les rapports caisse ».
     */
    public function amountsHiddenFrom(?User $user): bool
    {
        return $this->closed_at === null
            && ! ($user?->hasPermission('pos.reports', $this->company) ?? false);
    }

    /**
     * Vérifie si la session est ouverte
     */
    public function isOpen(): bool
    {
        return $this->status === 'open';
    }

    /**
     * Ouvre une nouvelle session de caisse
     */
    public static function openSession(int $companyId, int $userId, float $openingAmount = 0): self
    {
        return static::create([
            'company_id' => $companyId,
            'user_id' => $userId,
            'opening_amount' => $openingAmount,
            'opened_at' => now(),
            'status' => 'open',
        ]);
    }

    /**
     * Ferme la session de caisse
     */
    public function closeSession(float $closingAmount, ?string $notes = null): self
    {
        $this->recalculate();
        
        $this->update([
            'closing_amount' => $closingAmount,
            'difference' => $closingAmount - $this->expected_amount,
            'notes' => $notes,
            'closed_at' => now(),
            'status' => 'closed',
        ]);

        return $this;
    }

    /**
     * Recalcule les totaux de la session : argent réellement encaissé pendant
     * la session (ventes et factures réglées), moins l'argent rendu (avoirs).
     */
    public function recalculate(): self
    {
        $sales = Sale::withoutGlobalScopes()->countedIn($this)->get()->keyBy('id');
        $creditNotes = Sale::withoutGlobalScopes()
            ->where('cash_session_id', $this->id)
            ->where('status', 'completed')
            ->where('type', 'credit_note')
            ->get();

        $totals = ['cash' => 0.0, 'card' => 0.0, 'mobile' => 0.0, 'other' => 0.0];
        $add = function (array $lines, int $sign = 1) use (&$totals) {
            foreach ($lines as $method => $amount) {
                $totals[array_key_exists($method, $totals) ? $method : 'other'] += $sign * $amount;
            }
        };

        // Paiements passés dans CETTE session. Un règlement fait plus tard, dans
        // une autre session, ne doit pas modifier celle-ci.
        $payments = $this->getCountedPayments();

        foreach ($payments as $payment) {
            $add(SaleRefund::split($payment->payment_method, (float) $payment->amount, $sales->get($payment->payable_id)?->payment_details));
        }

        // Ventes anciennes, sans paiement rattaché à une session
        $tracked = Payment::withoutGlobalScopes()
            ->where('payable_type', Sale::class)
            ->whereIn('payable_id', $sales->keys())
            ->whereNotNull('cash_session_id')
            ->pluck('payable_id')
            ->flip();

        // Dette réglée plus tard sans passer par une caisse : ce n'est pas l'argent de celle-ci
        $paidLater = Payment::withoutGlobalScopes()
            ->where('payable_type', Sale::class)
            ->whereIn('payable_id', $sales->keys())
            ->whereNull('cash_session_id')
            ->get()
            ->filter(fn (Payment $p) => $p->created_at > $sales[$p->payable_id]->created_at->copy()->addMinute())
            ->groupBy('payable_id')
            ->map(fn ($rows) => (float) $rows->sum('amount'));

        foreach ($sales as $sale) {
            if (! $tracked->has($sale->id)) {
                $paid = (float) ($sale->amount_paid ?? $sale->total) - $paidLater->get($sale->id, 0.0);
                $add(SaleRefund::split($sale->payment_method, max(0.0, $paid), $sale->payment_details));
            }
        }

        $collections = $payments->filter(fn (Payment $p) => $p->amount > 0 && ! $sales->has($p->payable_id));
        $refunds = $payments->filter(fn (Payment $p) => $p->amount < 0);

        // Une vente annulée par un avoir n'est plus une vente, ni une facture encaissée
        $creditedIds = $this->creditedSaleIds();
        $this->sales_count = $sales->except($creditedIds->all())->count()
            + $collections->pluck('payable_id')->unique()->diff($creditedIds)->count();
        $this->total_sales = $sales->sum('total') + $collections->sum('amount') + $refunds->sum('amount');

        // Anciens avoirs (sans paiement de remboursement) faits avant la clôture
        $legacyNotes = $creditNotes->filter(fn (Sale $note) => $note->parent_id
            && $sales->has($note->parent_id)
            && ($this->closed_at === null || $note->created_at <= $this->closed_at));

        foreach ($legacyNotes as $note) {
            $add(SaleRefund::lines($sales->get($note->parent_id), $this->id), -1);
            $this->total_sales -= abs((float) $note->total);
        }

        // Vente à crédit annulée par un avoir : la part jamais payée n'est plus
        // une vente (la part payée est déjà déduite par le remboursement).
        $creditedIds = Sale::withoutGlobalScopes()
            ->where('type', 'credit_note')
            ->whereNull('cash_session_id')
            ->whereIn('parent_id', $sales->keys())
            ->when($this->closed_at, fn ($q) => $q->where('created_at', '<=', $this->closed_at))
            ->pluck('parent_id')
            ->unique();

        foreach ($creditedIds as $id) {
            $this->total_sales -= max(0, (float) $sales[$id]->total - (float) $sales[$id]->amount_paid);
        }

        $this->total_cash = $totals['cash'];
        $this->total_card = $totals['card'];
        $this->total_mobile = $totals['mobile'];
        $this->total_other = $totals['other'];

        // Mouvements d'épargne en espèces rattachés à cette session :
        // dépôts (+) et retraits (-) affectent le tiroir. Les « achats »
        // (épargne utilisée pour payer une vente) n'impliquent pas d'espèces.
        $savingsCash = (int) SavingsTransaction::withoutGlobalScopes()
            ->where('cash_session_id', $this->id)
            ->where('payment_method', 'cash')
            ->whereIn('type', ['deposit', 'withdrawal', 'adjustment', 'refund', 'fee'])
            ->sum('amount');

        // Épargne/tontine conservée pour information uniquement : elle est gérée
        // hors du tiroir POS et N'ENTRE PAS dans le rapprochement de caisse.
        $this->total_savings = $savingsCash;

        $this->expected_amount = $this->opening_amount + $this->total_cash;

        // Caisse déjà clôturée : l'écart reste toujours « compté − attendu »
        if ($this->closed_at !== null && $this->closing_amount !== null) {
            $this->difference = $this->closing_amount - $this->expected_amount;
        }

        $this->save();

        return $this;
    }

    /**
     * Ventes de cette caisse annulées par un avoir, et factures dont elle a rendu
     * l'argent : elles restent dans les listes, mais ne comptent plus dans le
     * nombre de ventes ni dans les produits vendus. Une vente remboursée après la
     * clôture, ou par une autre caisse, reste comptée ici : son argent est toujours
     * dans le total de cette caisse.
     *
     * @return Collection<int, int>
     */
    public function creditedSaleIds(): Collection
    {
        $notes = Sale::withoutGlobalScopes()
            ->where('type', 'credit_note')
            ->where('status', 'completed')
            ->whereIn('parent_id', Sale::withoutGlobalScopes()->countedIn($this)->select('sales.id'))
            ->where(fn ($q) => $q->whereNull('cash_session_id')->orWhere('cash_session_id', $this->id))
            ->when($this->closed_at, fn ($q) => $q->where('created_at', '<=', $this->closed_at))
            ->pluck('parent_id', 'id');

        $refundedElsewhere = Payment::withoutGlobalScopes()
            ->where('payable_type', Sale::class)
            ->whereIn('payable_id', $notes->keys())
            ->where('amount', '<', 0)
            ->where(fn ($q) => $q->whereNull('cash_session_id')->orWhere('cash_session_id', '!=', $this->id))
            ->pluck('payable_id');

        $refundedHere = $this->getRefundPayments()->flatMap(fn (Payment $payment) => [$payment->payable_id, $payment->payable?->parent_id]);

        return $notes->except($refundedElsewhere->all())->merge($refundedHere)->filter()->unique()->values();
    }

    /**
     * Paiements de la session, sans ceux de ses ventes annulées avant la clôture.
     */
    public function getCountedPayments(): Collection
    {
        $own = Sale::withoutGlobalScopes()->where('cash_session_id', $this->id)->pluck('id');
        $voided = $own->diff(Sale::withoutGlobalScopes()->countedIn($this)->pluck('id'))->flip();

        return Payment::withoutGlobalScopes()
            ->where('cash_session_id', $this->id)
            ->where('payable_type', Sale::class)
            ->get()
            ->reject(fn (Payment $payment) => $payment->amount > 0 && $voided->has($payment->payable_id))
            ->values();
    }

    /**
     * Paiements d'encaissement : paiements enregistrés dans cette session
     * pour des factures créées dans une autre session.
     */
    public function getCollectionPayments(?array $excludeSaleIds = null): Collection
    {
        $own = Sale::withoutGlobalScopes()->where('cash_session_id', $this->id)->pluck('id')->all();

        return $this->withSales(Payment::withoutGlobalScopes()
            ->where('cash_session_id', $this->id)
            ->where('payable_type', Sale::class)
            ->where('amount', '>', 0)
            ->whereNotIn('payable_id', array_merge($own, $excludeSaleIds ?? []))
            ->get());
    }

    /**
     * Rattache à chaque paiement sa facture ou son avoir. Sans les filtres
     * globaux : hors du panneau (exports), celui des entrepôts la masquerait.
     */
    private function withSales(Collection $payments): Collection
    {
        $sales = Sale::withoutGlobalScopes()->with('customer')->findMany($payments->pluck('payable_id')->unique())->keyBy('id');

        return $payments->each(fn (Payment $payment) => $payment->setRelation('payable', $sales->get($payment->payable_id)));
    }

    /**
     * Argent rendu aux clients pendant la session (avoirs), en montants négatifs.
     */
    public function getRefundPayments(): Collection
    {
        return $this->withSales(Payment::withoutGlobalScopes()
            ->where('cash_session_id', $this->id)
            ->where('payable_type', Sale::class)
            ->where('amount', '<', 0)
            ->orderBy('created_at')
            ->get());
    }

    /**
     * Récupère la session ouverte pour un utilisateur
     */
    public static function getOpenSession(int $companyId, int $userId): ?self
    {
        // company_id est déjà contraint explicitement : on retire le scope global
        // pour que la recherche fonctionne aussi hors contexte tenant (web, jobs).
        return static::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('user_id', $userId)
            ->where('status', 'open')
            ->first();
    }

    /**
     * Total des ventes de la session
     */
    public function getTotalAttribute(): float
    {
        return $this->total_cash + $this->total_card + $this->total_mobile + $this->total_other;
    }
}
