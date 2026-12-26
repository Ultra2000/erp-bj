<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Quote extends Model
{
    use BelongsToCompany;

    protected $fillable = [
        'company_id',
        'customer_id',
        'user_id',
        'quote_number',
        'public_token',
        'quote_date',
        'valid_until',
        'expires_at',
        'status',
        'subtotal',
        'tax_rate',
        'tax_amount',
        'discount_amount',
        'total',
        'total_ht',
        'total_vat',
        'notes',
        'terms',
        'converted_sale_id',
        'sent_at',
        'accepted_at',
        'rejected_at',
        'refusal_reason',
    ];

    protected $casts = [
        'quote_date' => 'date',
        'valid_until' => 'date',
        'expires_at' => 'datetime',
        'subtotal' => 'decimal:2',
        'tax_rate' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'total' => 'decimal:2',
        'sent_at' => 'datetime',
        'accepted_at' => 'datetime',
        'rejected_at' => 'datetime',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($quote) {
            if (!$quote->quote_number) {
                $quote->quote_number = static::generateQuoteNumber($quote->company_id);
            }
        });

        // La remise change le total même si aucune ligne n'est touchée
        static::updated(function ($quote) {
            if ($quote->wasChanged('discount_amount')) {
                $quote->calculateTotals();
            }
        });

        // Un devis devenu une vente en est la trace : il ne s'efface pas
        static::deleting(fn ($quote) => $quote->isLocked() ? false : null);
    }

    public static function generateQuoteNumber($companyId): string
    {
        $prefix = 'DEV-' . date('Y');
        $lastQuote = static::where('company_id', $companyId)
            ->where('quote_number', 'like', $prefix . '%')
            ->orderByDesc('id')
            ->first();

        if ($lastQuote) {
            $lastNumber = intval(substr($lastQuote->quote_number, -5));
            return $prefix . '-' . str_pad($lastNumber + 1, 5, '0', STR_PAD_LEFT);
        }

        return $prefix . '-00001';
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(QuoteItem::class);
    }

    public function convertedSale(): BelongsTo
    {
        return $this->belongsTo(Sale::class, 'converted_sale_id');
    }

    public function calculateTotals(): void
    {
        $items = $this->items()->get();
        $gross = (float) $items->sum('total_price');
        $grossHt = (float) $items->sum('total_price_ht');

        // La remise globale est un montant TTC ; HT et TVA baissent dans la même proportion
        $this->total = max(0, round($gross - (float) $this->discount_amount));
        $this->total_ht = $gross > 0 ? round($grossHt * $this->total / $gross) : 0;
        $this->total_vat = $this->total - $this->total_ht;
        $this->subtotal = $grossHt; // Pour compatibilité
        $this->tax_amount = $this->total_vat; // Pour compatibilité

        $this->saveQuietly();
    }

    /** Montant lisible par le client : « 118 000 FCFA », centimes seulement s'il y en a. */
    public function money(mixed $amount): string
    {
        $currency = $this->company?->currency;
        $amount = round((float) $amount, 2);

        return number_format($amount, $amount == round($amount) ? 0 : 2, ',', ' ')
            . ' ' . (in_array($currency, [null, '', 'XOF', 'XAF'], true) ? 'FCFA' : $currency);
    }

    /** Adresse de la page où le client voit le devis et répond. */
    public function ensurePublicToken(): string
    {
        if (! $this->public_token) {
            $this->update(['public_token' => \Illuminate\Support\Str::uuid()->toString()]);
        }

        return $this->public_token;
    }

    public function markAsSent(): void
    {
        $this->ensurePublicToken();
        $this->update([
            'status' => 'sent',
            'sent_at' => $this->sent_at ?? now(),
            'expires_at' => $this->valid_until->endOfDay(),
        ]);
    }

    /** Le devis peut-il encore partir chez le client ? */
    public function canBeSent(): bool
    {
        return in_array($this->status, ['draft', 'sent', 'expired'], true) && ! $this->isPastValidity();
    }

    /** Déjà transformé en une vente qui existe toujours. */
    public function isLocked(): bool
    {
        return $this->converted_sale_id !== null
            && Sale::withoutGlobalScopes()->whereKey($this->converted_sale_id)->exists();
    }

    public function accept(): void
    {
        $this->update([
            'status' => 'accepted',
            'accepted_at' => now(),
        ]);
    }

    public function reject(?string $reason = null): void
    {
        $this->update([
            'status' => 'rejected',
            'rejected_at' => now(),
            'refusal_reason' => $reason,
        ]);
    }

    public function getPublicUrl(): string
    {
        return url('/view/quote/' . $this->ensurePublicToken());
    }

    /** Lignes sans produit : une vente en a besoin pour le stock et les rapports. */
    public function linesWithoutProduct(): array
    {
        return $this->items()->whereNull('product_id')->get()
            ->map(fn (QuoteItem $item) => $item->description ?: 'ligne sans nom')
            ->all();
    }

    public function convertToSale(?int $warehouseId = null): ?Sale
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($warehouseId) {
            // Relu et verrouillé : deux clics ne créent pas deux ventes
            $quote = static::withoutGlobalScopes()->lockForUpdate()->find($this->id);
            if (! $quote || $quote->status !== 'accepted' || $quote->isLocked() || $quote->linesWithoutProduct() !== []) {
                return null;
            }

            $items = $quote->items()->get();
            $gross = (float) $items->sum('total_price');

            $sale = Sale::create([
                'company_id' => $quote->company_id,
                'customer_id' => $quote->customer_id,
                'warehouse_id' => $warehouseId,
                'status' => 'pending',
                'payment_status' => 'unpaid',
                'payment_method' => 'cash',
                // La remise du devis est un montant, celle de la vente un pourcentage
                'discount_percent' => $gross > 0 ? round(min((float) $quote->discount_amount / $gross, 1) * 100, 6) : 0,
                'notes' => "Converti depuis le devis {$quote->quote_number}",
            ]);

            foreach ($items as $item) {
                $line = $sale->items()->make([
                    'product_id' => $item->product_id,
                    'quantity' => $item->quantity,
                    // La remise de ligne est comprise dans le prix : une vente n'en a pas
                    'unit_price' => $item->quantity > 0 ? round($item->total_price_ht / $item->quantity) : 0,
                    'vat_rate' => $item->vat_rate,
                    'vat_category' => $item->vat_category,
                ]);
                // La facture reprend le total promis au client, au franc près
                $line->ttcTotal = $quote->company?->emcef_enabled ? null : (float) $item->total_price;
                $line->save();
            }

            $quote->update(['status' => 'converted', 'converted_sale_id' => $sale->id]);
            $this->refresh();

            return $sale->refresh();
        });
    }

    /** Date de validité passée, à l'heure de la boutique. */
    public function isPastValidity(): bool
    {
        return $this->valid_until->toDateString() < now(config('app.display_timezone'))->toDateString();
    }

    public function isExpired(): bool
    {
        return $this->status === 'expired' || ($this->status === 'sent' && $this->isPastValidity());
    }

    /** Statut à montrer : un devis envoyé dont la date est passée est expiré. */
    public function getShownStatusAttribute(): string
    {
        return $this->isExpired() ? 'expired' : $this->status;
    }

    public function getStatusColorAttribute(): string
    {
        return match($this->status) {
            'draft' => 'gray',
            'sent' => 'info',
            'accepted' => 'success',
            'rejected' => 'danger',
            'expired' => 'warning',
            'converted' => 'primary',
            default => 'gray',
        };
    }

    public function getStatusLabelAttribute(): string
    {
        return match($this->status) {
            'draft' => 'Brouillon',
            'sent' => 'Envoyé',
            'accepted' => 'Accepté',
            'rejected' => 'Refusé',
            'expired' => 'Expiré',
            'converted' => 'Converti',
            default => $this->status,
        };
    }
}
