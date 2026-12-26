<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QuoteItem extends Model
{
    protected $fillable = [
        'quote_id',
        'product_id',
        'description',
        'quantity',
        'unit_price',
        'unit_price_ht',
        'discount_percent',
        'vat_rate',
        'vat_amount',
        'total_price_ht',
        'total_price',
        'vat_category',
    ];

    protected $casts = [
        'quantity' => 'decimal:2',
        'unit_price' => 'decimal:2',
        'unit_price_ht' => 'decimal:2',
        'discount_percent' => 'decimal:2',
        'vat_rate' => 'decimal:2',
        'vat_amount' => 'decimal:2',
        'total_price_ht' => 'decimal:2',
        'total_price' => 'decimal:2',
    ];

    protected static function boot()
    {
        parent::boot();

        static::saving(function ($item) {
            $item->calculateVat();
        });

        static::saved(fn ($item) => $item->refreshQuoteTotals());
        static::deleted(fn ($item) => $item->refreshQuoteTotals());
    }

    /** Relu en base : une remise modifiée dans la même requête doit être prise en compte. */
    protected function refreshQuoteTotals(): void
    {
        Quote::withoutGlobalScopes()->find($this->quote_id)?->calculateTotals();
    }

    /**
     * Montants d'une ligne, en francs entiers.
     *
     * Un prix saisi TTC (118 000 F) arrive ici en HT avec des centimes : on retrouve
     * le prix TTC rond pour que le client voie exactement le prix de la boutique.
     * Avec e-MCeF, la DGI recalcule depuis le HT : on suit le même calcul que la facture.
     */
    public static function amounts(float $quantity, float $unitPriceHt, float $vatRate, float $discountPercent, bool $emcef = false): array
    {
        $factor = $quantity * (1 - $discountPercent / 100);

        if ($emcef) {
            $ht = round($unitPriceHt * $factor);
            $vat = round($ht * $vatRate / 100);

            return ['ht' => $ht, 'vat' => $vat, 'total' => $ht + $vat];
        }

        $unitTtc = $unitPriceHt * (1 + $vatRate / 100);
        if (abs($unitTtc - round($unitTtc)) < 0.01) {
            $unitTtc = round($unitTtc);
        }
        $total = round($unitTtc * $factor);
        $ht = round($total / (1 + $vatRate / 100));

        return ['ht' => $ht, 'vat' => $total - $ht, 'total' => $total];
    }

    /**
     * Calcule les montants HT, TVA et TTC
     */
    public function calculateVat(): void
    {
        $company = $this->quote?->company;
        $emcef = (bool) $company?->emcef_enabled;

        $rate = $this->vat_rate ?? $this->product?->vat_rate_sale ?? 0;
        $this->vat_rate = $company && AccountingSetting::isVatFranchise($company->id) ? 0 : $rate;
        $this->unit_price_ht = $this->unit_price;

        $amounts = static::amounts((float) $this->quantity, (float) $this->unit_price, (float) $this->vat_rate, (float) $this->discount_percent, $emcef);
        $this->total_price_ht = $amounts['ht'];
        $this->vat_amount = $amounts['vat'];
        $this->total_price = $amounts['total'];

        // Le groupe suit le taux : il part tel quel sur la facture e-MCeF
        $taxed = (float) $this->vat_rate > 0;
        $this->vat_category = match (true) {
            $taxed && $this->vat_category === 'B' => 'A',
            ! $taxed && $this->vat_category === 'A' => 'B',
            $emcef && in_array($this->vat_category, [null, '', 'S'], true) => $taxed ? 'A' : 'B',
            default => $this->vat_category ?: 'S',
        };
    }

    /** Prix unitaire HT repris sur la vente, remise de ligne comprise. */
    public function saleUnitPrice(): float
    {
        return $this->quantity > 0 ? round($this->total_price_ht / $this->quantity) : 0;
    }

    /** Total TTC promis au client, pour une autre quantité au même prix. */
    public function totalFor(float $quantity): float
    {
        return static::amounts($quantity, (float) $this->unit_price, (float) $this->vat_rate, (float) $this->discount_percent)['total'];
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
