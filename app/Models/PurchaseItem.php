<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'purchase_id',
        'product_id',
        'quantity',
        'unit_price',
        'vat_rate',
        'unit_price_ht',
        'vat_amount',
        'total_price_ht',
        'total_price',
    ];

    protected $casts = [
        'quantity' => 'float',
        // Montants en FCFA : entiers
        'unit_price' => 'integer',
        'unit_price_ht' => 'integer',
        'vat_amount' => 'integer',
        'total_price_ht' => 'integer',
        'total_price' => 'integer',
        // Taux de TVA : décimales possibles
        'vat_rate' => 'decimal:2',
    ];

    protected static function booted()
    {
        static::creating(function ($item) {
            $item->calculateVat();
        });

        static::updating(function ($item) {
            $item->calculateVat();
        });

        // Achat terminé : le stock et le prix d'achat suivent chaque correction de ligne
        static::created(function ($item) {
            if ($purchase = $item->receivedPurchase()) {
                $purchase->moveStock($item->product_id, (float) $item->quantity, 'Achat');
                $purchase->applyPurchasePrice($item);
            }
        });

        static::updated(function ($item) {
            if (!$purchase = $item->receivedPurchase()) {
                return;
            }

            $oldProductId = (int) $item->getOriginal('product_id');
            $oldQuantity = (float) $item->getOriginal('quantity');

            if ($oldProductId !== (int) $item->product_id) {
                $purchase->moveStock($oldProductId, -$oldQuantity, 'Produit corrigé achat');
                $purchase->moveStock($item->product_id, (float) $item->quantity, 'Produit corrigé achat');
            } else {
                $purchase->moveStock($item->product_id, (float) $item->quantity - $oldQuantity, 'Quantité corrigée achat');
            }

            if ($item->wasChanged(['product_id', 'unit_price'])) {
                $purchase->applyPurchasePrice($item);
            }
        });

        static::deleted(function ($item) {
            $item->receivedPurchase()?->moveStock($item->product_id, -(float) $item->quantity, 'Article retiré achat');
        });
    }

    /** L'achat de cette ligne s'il est terminé, relu en base : son statut a pu changer entre-temps */
    protected function receivedPurchase(): ?Purchase
    {
        return Purchase::withoutGlobalScopes()->where('status', 'completed')->find($this->purchase_id);
    }

    /**
     * Calcule les montants HT, TVA et TTC
     */
    public function calculateVat(): void
    {
        // TVA non précisée : celle du produit, jamais un taux par défaut
        $this->vat_rate ??= Product::withoutGlobalScopes()->find($this->product_id)?->vat_rate_purchase ?? 0;

        // Le prix unitaire est considéré comme HT — montants entiers (FCFA)
        $this->unit_price_ht = round($this->unit_price);
        $this->total_price_ht = round($this->quantity * $this->unit_price_ht);

        // Calculer la TVA déductible
        $vatRate = (float) $this->vat_rate;
        $this->vat_amount = round($this->total_price_ht * ($vatRate / 100));

        // Total TTC
        $this->total_price = $this->total_price_ht + $this->vat_amount;
    }

    /**
     * Retourne le montant TTC unitaire
     */
    public function getUnitPriceTtcAttribute(): float
    {
        $vatRate = (float) $this->vat_rate;
        return round($this->unit_price_ht * (1 + $vatRate / 100), 2);
    }

    public function purchase(): BelongsTo
    {
        return $this->belongsTo(Purchase::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
} 