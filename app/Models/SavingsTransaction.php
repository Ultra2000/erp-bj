<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SavingsTransaction extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'customer_id',
        'type',
        'amount',
        'balance_after',
        'payment_method',
        'sale_id',
        'cash_session_id',
        'created_by',
        'reference',
        'notes',
        'reversed_at',
    ];

    protected $casts = [
        'amount' => 'integer',
        'balance_after' => 'integer',
        'reversed_at' => 'datetime',
    ];

    public const TYPES = [
        'deposit' => 'Dépôt',
        'withdrawal' => 'Retrait',
        'purchase' => 'Achat (utilisation)',
        'refund' => 'Remboursement',
        'adjustment' => 'Ajustement',
        'fee' => 'Frais de tenue de compte',
    ];

    /** Note des frais encaissés avec le premier dépôt. */
    public const FIRST_DEPOSIT_FEE_NOTE = 'Frais de tenue de compte unique';

    public function getTypeLabelAttribute(): string
    {
        return self::TYPES[$this->type] ?? ucfirst((string) $this->type);
    }

    /** Contre-écriture créée en annulant ou en corrigeant un mouvement. */
    public function getIsReversalAttribute(): bool
    {
        return $this->type === 'adjustment' && preg_match('/^(ANNUL|CORR)-\d+$/', (string) $this->reference) === 1;
    }

    /** Mouvement annulé ou contre-écriture : les deux se neutralisent. */
    public function getIsNeutralAttribute(): bool
    {
        return $this->reversed_at !== null || $this->is_reversal;
    }

    /** Libellé dans les historiques : dit si le mouvement a été annulé. */
    public function getHistoryLabelAttribute(): string
    {
        return $this->type_label . match (true) {
            $this->reversed_at !== null => ' (annulé)',
            $this->is_reversal => ' (annulation)',
            default => '',
        };
    }

    /**
     * Frais de tenue de compte encaissés avec ce dépôt (0 si aucun). Ils sont
     * enregistrés juste après le premier dépôt ; un dépôt corrigé garde ceux du
     * dépôt d'origine.
     */
    public function accountFeePaid(): int
    {
        if ($this->type !== 'deposit') {
            return 0;
        }

        if (preg_match('/^CORR-NEW-(\d+)$/', (string) $this->reference, $match)) {
            return (int) static::withoutGlobalScopes()
                ->where('customer_id', $this->customer_id)
                ->find((int) $match[1])?->accountFeePaid();
        }

        $next = static::withoutGlobalScopes()
            ->where('customer_id', $this->customer_id)
            ->where('id', '>', $this->getKey())
            ->orderBy('id')
            ->first();

        return $next?->type === 'fee' && $next->notes === self::FIRST_DEPOSIT_FEE_NOTE ? (int) $next->amount : 0;
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
