<?php

namespace App\Models;

use App\Exceptions\PurchaseStockException;
use App\Models\Traits\BelongsToCompany;
use App\Models\Traits\HasWarehouseScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Activitylog\LogOptions;

class Purchase extends Model
{
    use HasFactory, BelongsToCompany, LogsActivity, HasWarehouseScope;

    protected $fillable = [
        'company_id',
        'created_by',
        'invoice_number',
        'supplier_id',
        'warehouse_id',
        'bank_account_id',
        'status',
        'payment_status',
        'payment_method',
        'total',
        'total_ht',
        'total_vat',
        'amount_paid',
        'notes',
        'discount_percent',
        'tax_percent',
    ];

    /** Moyens de paiement proposés */
    public const PAYMENT_METHODS = [
        'cash' => 'Espèces',
        'mobile_money' => 'Mobile Money',
        'transfer' => 'Virement',
        'check' => 'Chèque',
        'card' => 'Carte bancaire',
    ];

    /** Moyens encore présents sur d'anciens achats */
    public const OLD_PAYMENT_METHODS = [
        'sepa_debit' => 'Prélèvement',
        'paypal' => 'PayPal',
    ];

    protected $casts = [
        // Montants en FCFA : entiers
        'total' => 'integer',
        'total_ht' => 'integer',
        'total_vat' => 'integer',
        'amount_paid' => 'integer',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['invoice_number', 'supplier_id', 'total', 'status', 'payment_method'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('purchases')
            ->setDescriptionForEvent(fn(string $eventName) => "Achat {$eventName}")
            ->dontLogIfAttributesChangedOnly(['updated_at']);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    /**
     * Écritures comptables liées à cet achat
     */
    public function accountingEntries()
    {
        return $this->morphMany(AccountingEntry::class, 'source');
    }

    protected static function booted()
    {
        static::creating(function ($purchase) {
            if (empty($purchase->created_by) && auth()->check()) {
                $purchase->created_by = auth()->id();
            }

            if (empty($purchase->invoice_number)) {
                // Numérotation séquentielle par entreprise - Compatible SQLite et MySQL
                $driver = config('database.default');
                $substringFn = $driver === 'sqlite' ? 'SUBSTR' : 'SUBSTRING';
                
                $lastNumber = self::withoutGlobalScopes()
                    ->where('company_id', $purchase->company_id)
                    ->selectRaw("MAX(CAST({$substringFn}(invoice_number, 5) AS INTEGER)) as max_num")
                    ->value('max_num') ?? 0;
                $purchase->invoice_number = 'ACH-' . str_pad($lastNumber + 1, 6, '0', STR_PAD_LEFT);
            }
            
            // Assigner l'entrepôt par défaut si non spécifié
            if (empty($purchase->warehouse_id)) {
                $defaultWarehouse = Warehouse::getDefault($purchase->company_id);
                $purchase->warehouse_id = $defaultWarehouse?->id;
            }
        });

        // Gérer le cas d'un achat créé directement avec status = 'completed'
        static::created(function ($purchase) {
            // Si l'achat est créé avec le statut "completed" ET que le total est défini
            if ($purchase->status === 'completed' && $purchase->total > 0) {
                // Créer la transaction bancaire si compte bancaire lié
                if ($purchase->bank_account_id) {
                    $exists = BankTransaction::where('reference', $purchase->invoice_number)->exists();
                    
                    if (!$exists) {
                        BankTransaction::create([
                            'bank_account_id' => $purchase->bank_account_id,
                            'date' => now(),
                            'amount' => $purchase->total,
                            'type' => 'debit',
                            'label' => "Achat " . $purchase->invoice_number,
                            'reference' => $purchase->invoice_number,
                            'status' => 'pending',
                            'metadata' => ['purchase_id' => $purchase->id],
                        ]);
                    }
                }

                // Générer les écritures comptables
                // DESACTIVE: Module comptabilité désactivé
                /*
                try {
                    $accountingService = app(\App\Services\AccountingEntryService::class);
                    $accountingService->createEntriesForPurchase($purchase);
                } catch (\Exception $e) {
                    \Illuminate\Support\Facades\Log::error(
                        "Erreur génération écritures comptables achat (création) {$purchase->invoice_number}: " . $e->getMessage()
                    );
                }
                */
            }
        });

        static::updated(function ($purchase) {
            // Si l'achat passe à "completed" et qu'un compte bancaire est lié
            if ($purchase->wasChanged('status') && $purchase->status === 'completed' && $purchase->bank_account_id) {
                // Vérifier si une transaction existe déjà pour éviter les doublons
                $exists = BankTransaction::where('reference', $purchase->invoice_number)->exists();
                
                if (!$exists) {
                    BankTransaction::create([
                        'bank_account_id' => $purchase->bank_account_id,
                        'date' => now(),
                        'amount' => $purchase->total,
                        'type' => 'debit',
                        'label' => "Achat " . $purchase->invoice_number,
                        'reference' => $purchase->invoice_number,
                        'status' => 'pending',
                        'metadata' => ['purchase_id' => $purchase->id],
                    ]);
                }
            }

            // Générer les écritures comptables quand l'achat passe à "completed"
            // DESACTIVE: Module comptabilité désactivé
            /*
            if ($purchase->wasChanged('status') && $purchase->status === 'completed') {
                try {
                    $accountingService = app(\App\Services\AccountingEntryService::class);
                    $accountingService->createEntriesForPurchase($purchase);
                } catch (\Exception $e) {
                    \Illuminate\Support\Facades\Log::error(
                        "Erreur génération écritures comptables achat {$purchase->invoice_number}: " . $e->getMessage()
                    );
                }
            }
            */

            $wasReceived = $purchase->getOriginal('status') === 'completed';
            $isReceived = $purchase->status === 'completed';
            $oldWarehouseId = $purchase->getOriginal('warehouse_id');

            if ($wasReceived && !$isReceived) {
                $purchase->moveItems(-1, $oldWarehouseId, 'Annulation achat');
            } elseif (!$wasReceived && $isReceived) {
                $purchase->processStockReception();
            } elseif ($isReceived && $purchase->wasChanged('warehouse_id')) {
                $purchase->moveItems(-1, $oldWarehouseId, "Changement d'entrepôt achat");
                $purchase->moveItems(1, $purchase->warehouse_id, "Changement d'entrepôt achat");
            }

            if ($wasReceived && $isReceived && $purchase->wasChanged('discount_percent')) {
                $purchase->items()->get()->each(fn (PurchaseItem $item) => $purchase->applyPurchasePrice($item));
            }
        });

        static::deleting(function ($purchase) {
            if ($purchase->status === 'completed') {
                $purchase->reverseStockReception();
            }
        });
    }

    /**
     * Réception : la marchandise entre en stock et la fiche produit prend le prix payé
     */
    public function processStockReception(): void
    {
        if (!$this->receptionWarehouse($this->warehouse_id)) {
            throw new \Exception("Aucun entrepôt disponible pour traiter l'achat.");
        }

        $this->moveItems(1, $this->warehouse_id, 'Achat');
        $this->items()->get()->each(fn (PurchaseItem $item) => $this->applyPurchasePrice($item, true));
    }

    /**
     * Annuler la réception de stock
     */
    public function reverseStockReception(): void
    {
        $this->moveItems(-1, $this->warehouse_id, 'Annulation achat');
    }

    /** Toutes les lignes entrent (1) ou sortent (-1), relues en base : la relation chargée peut être ancienne. */
    protected function moveItems(int $direction, ?int $warehouseId, string $reason): void
    {
        foreach ($this->items()->get() as $item) {
            $this->moveStock($item->product_id, $direction * (float) $item->quantity, $reason, $warehouseId);
        }
    }

    protected function receptionWarehouse(?int $warehouseId): ?Warehouse
    {
        return ($warehouseId ? Warehouse::withoutGlobalScopes()->find($warehouseId) : null)
            ?? Warehouse::getDefault($this->company_id);
    }

    /**
     * Fait entrer (+) ou sortir (-) un produit de cet achat.
     * Refuse de reprendre ce qui a déjà été vendu ou déplacé.
     */
    public function moveStock(int $productId, float $quantity, string $reason, ?int $warehouseId = null): void
    {
        $warehouse = $this->receptionWarehouse($warehouseId ?? $this->warehouse_id);
        if (!$warehouse || $quantity == 0) {
            return;
        }

        $reason = "{$reason} {$this->invoice_number}";

        if ($quantity > 0) {
            $warehouse->adjustStock($productId, $quantity, 'purchase', $reason);

            return;
        }

        if ($warehouse->allow_negative_stock || $warehouse->getProductStock($productId, null) >= -$quantity) {
            $warehouse->adjustStock($productId, $quantity, 'return_out', $reason);

            return;
        }

        // Stock rangé dans des emplacements : on le prend comme pour une vente
        $available = $warehouse->getProductStock($productId);
        $taken = $available < -$quantity
            ? 0
            : -collect($warehouse->deductStockFIFO($productId, -$quantity, 'return_out', $reason))->sum('quantity');

        if (round($taken + $quantity, 4) < 0) {
            $label = fn (float $value) => rtrim(rtrim(number_format($value, 3, ',', ' '), '0'), ',');

            throw new PurchaseStockException(sprintf(
                "%s : il faudrait en retirer %s, mais il n'en reste que %s dans %s. Le reste a déjà été vendu ou déplacé. Rien n'a été modifié.",
                Product::withoutGlobalScopes()->find($productId)?->name, $label(-$quantity), $label($available), $warehouse->name,
            ));
        }
    }

    /**
     * La fiche produit prend le dernier prix payé (remise déduite), pour que la
     * marge et la valeur du stock restent justes. Le prix de vente ne change jamais.
     * Corriger un vieil achat ne remplace pas le prix d'un achat plus récent.
     */
    public function applyPurchasePrice(PurchaseItem $item, bool $justReceived = false): void
    {
        $priceHt = round($item->unit_price_ht * (1 - (float) $this->discount_percent / 100));
        $product = Product::withoutGlobalScopes()->find($item->product_id);

        // Prix inchangé : ne pas réécrire, l'aller-retour HT/TTC ferait bouger la fiche d'un franc
        if (!$product || $priceHt <= 0 || $priceHt == $product->purchase_price_ht) {
            return;
        }

        $replaced = !$justReceived && static::withoutGlobalScopes()
            ->where('company_id', $this->company_id)
            ->where('status', 'completed')
            ->where('id', '>', $this->id)
            ->whereHas('items', fn ($query) => $query->where('product_id', $item->product_id))
            ->exists();
        if ($replaced) {
            return;
        }

        $vatRate = $product->prices_include_vat ? (float) $product->vat_rate_purchase : 0;
        $product->update([
            'purchase_price' => round($priceHt * (1 + $vatRate / 100)),
            'purchase_price_ht' => $priceHt,
        ]);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'created_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(PurchasePayment::class);
    }

    public function getRemainingAmountAttribute(): float
    {
        return max(0, (float) $this->total - (float) $this->amount_paid);
    }

    public function getPaymentMethodLabelAttribute(): string
    {
        return (self::PAYMENT_METHODS + self::OLD_PAYMENT_METHODS)[$this->payment_method] ?? 'Non spécifié';
    }

    public function getPaymentStatusLabelAttribute(): string
    {
        return match ($this->payment_status) {
            'paid' => 'Payé',
            'partial' => 'Partiel',
            default => 'Impayé',
        };
    }

    public function updatePaymentStatus(): void
    {
        $totalPaid = $this->payments()->sum('amount');
        $this->amount_paid = $totalPaid;

        if ($totalPaid <= 0) {
            $this->payment_status = 'unpaid';
        } elseif ($totalPaid >= (float) $this->total) {
            $this->payment_status = 'paid';
        } else {
            $this->payment_status = 'partial';
        }

        $this->saveQuietly();
    }

    /**
     * Totaux de la facture imprimée : chaque ligne s'ajoute à la précédente jusqu'au total.
     * HT et TVA sont arrondis chacun de leur côté : le franc d'écart va sur la TVA.
     */
    public function invoiceTotals(): array
    {
        $percent = (float) $this->discount_percent;
        $rest = 1 - $percent / 100;
        $grossHt = (int) $this->items->sum('total_price_ht');
        $grossVat = (int) $this->items->sum('vat_amount');
        $ht = round($grossHt * $rest);
        $vat = round($grossVat * $rest);
        $total = (float) ($this->total ?: round(($grossHt + $grossVat) * $rest));
        if (abs($total - $ht - $vat) <= 1) {
            $vat = $total - $ht;
        }

        $rates = $this->items->groupBy(fn (PurchaseItem $item) => number_format((float) $item->vat_rate, 1))->sortKeys()
            ->map(fn ($items, $rate) => ['rate' => (string) $rate, 'base_ht' => round($items->sum('total_price_ht') * $rest), 'vat_amount' => round($items->sum('vat_amount') * $rest)])
            ->values()->all();
        // La dernière ligne de TVA absorbe les arrondis des autres
        if ($rates) {
            $last = array_key_last($rates);
            $rates[$last]['base_ht'] += $ht - array_sum(array_column($rates, 'base_ht'));
            $rates[$last]['vat_amount'] += $vat - array_sum(array_column($rates, 'vat_amount'));
        }

        return [
            'gross' => $grossHt + $grossVat,
            'discount' => $grossHt + $grossVat - $ht - $vat,
            'discount_label' => 'Remise (' . str_replace('.', ',', (string) round($percent, 2)) . '%)',
            'ht' => $ht, 'vat' => $vat, 'total' => $total, 'rates' => $rates,
        ];
    }

    public function recalculateTotals(): void
    {
        // Calculer les totaux à partir des lignes (TVA gérée par ligne)
        $totalHt = $this->items()->sum('total_price_ht');
        $totalVat = $this->items()->sum('vat_amount');
        $subtotal = $totalHt + $totalVat; // Total TTC avant remise
        
        // Appliquer la remise globale (sur TTC)
        $discount = $subtotal * ($this->discount_percent / 100);
        $afterDiscount = $subtotal - $discount;
        
        $this->total_ht = round($totalHt * (1 - $this->discount_percent / 100));
        $this->total_vat = round($totalVat * (1 - $this->discount_percent / 100));
        $this->total = round($afterDiscount);
        // Un total qui change peut rouvrir un achat déjà soldé, ou solder un achat partiel
        if ($this->amount_paid > 0) {
            $this->payment_status = $this->amount_paid >= $this->total ? 'paid' : 'partial';
        }
        $this->save();

        // Créer la transaction bancaire si achat completed avec compte bancaire
        // (exécuté ici car le total est maintenant calculé)
        if ($this->status === 'completed' && $this->bank_account_id && $this->total > 0) {
            $exists = BankTransaction::where('reference', $this->invoice_number)->exists();
            
            if (!$exists) {
                BankTransaction::create([
                    'bank_account_id' => $this->bank_account_id,
                    'date' => now(),
                    'amount' => $this->total,
                    'type' => 'debit',
                    'label' => "Achat " . $this->invoice_number,
                    'reference' => $this->invoice_number,
                    'status' => 'pending',
                    'metadata' => ['purchase_id' => $this->id],
                ]);
            }
        }
    }

    /**
     * Retourne la ventilation TVA par taux (pour comptabilité)
     * TVA Déductible sur les achats
     * @return array [['rate' => 20, 'base' => 100, 'amount' => 20], ...]
     */
    public function getVatBreakdown(): array
    {
        $breakdown = [];
        
        foreach ($this->items as $item) {
            $rate = (string) $item->vat_rate;
            
            if (!isset($breakdown[$rate])) {
                $breakdown[$rate] = [
                    'rate' => (float) $rate,
                    'base' => 0,
                    'amount' => 0,
                ];
            }
            
            // Appliquer la remise proportionnellement
            $discountFactor = 1 - ($this->discount_percent / 100);
            $breakdown[$rate]['base'] += round($item->total_price_ht * $discountFactor, 2);
            $breakdown[$rate]['amount'] += round($item->vat_amount * $discountFactor, 2);
        }
        
        return array_values($breakdown);
    }
} 