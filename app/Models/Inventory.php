<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use App\Models\Traits\HasWarehouseScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

class Inventory extends Model
{
    use BelongsToCompany, SoftDeletes, HasWarehouseScope;

    protected $fillable = [
        'company_id',
        'warehouse_id',
        'reference',
        'name',
        'type',
        'status',
        'inventory_date',
        'validated_at',
        'created_by',
        'validated_by',
        'total_items',
        'items_counted',
        'discrepancies_count',
        'total_value_expected',
        'total_value_counted',
        'value_difference',
        'notes',
    ];

    protected $casts = [
        'inventory_date' => 'date',
        'validated_at' => 'date',
        'total_value_expected' => 'decimal:2',
        'total_value_counted' => 'decimal:2',
        'value_difference' => 'decimal:2',
    ];

    // Relations
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(InventoryItem::class);
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function validatedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validated_by');
    }

    // Accessors
    public function getTypeLabelAttribute(): string
    {
        return match($this->type) {
            'full' => 'Complet',
            'partial' => 'Partiel',
            'cycle' => 'Cyclique',
            default => $this->type,
        };
    }

    public function getStatusLabelAttribute(): string
    {
        return match($this->status) {
            'draft' => 'Brouillon',
            'in_progress' => 'En cours',
            'pending_validation' => 'En attente validation',
            'validated' => 'Validé',
            'cancelled' => 'Annulé',
            default => $this->status,
        };
    }

    public function getStatusColorAttribute(): string
    {
        return match($this->status) {
            'draft' => 'gray',
            'in_progress' => 'info',
            'pending_validation' => 'warning',
            'validated' => 'success',
            'cancelled' => 'danger',
            default => 'gray',
        };
    }

    public function getProgressPercentAttribute(): float
    {
        if ($this->total_items == 0) {
            return 0;
        }
        return round(($this->items_counted / $this->total_items) * 100, 1);
    }

    // Methods
    public static function generateReference(int $companyId): string
    {
        $prefix = 'INV';
        $year = date('Y');
        $month = date('m');

        try {
            $lastInventory = static::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('reference', 'LIKE', $prefix . $year . $month . '-%')
                ->orderByRaw('LENGTH(reference) DESC, reference DESC')
                ->first();
        } catch (\Throwable $e) {
            $lastInventory = null;
        }

        $number = 1;
        if ($lastInventory && preg_match('/(\d+)$/', $lastInventory->reference, $matches)) {
            $number = (int) $matches[1] + 1;
        }

        return $prefix . $year . $month . '-' . str_pad($number, 4, '0', STR_PAD_LEFT);
    }

    public function initializeItems(?array $productIds = null, ?int $locationId = null): void
    {
        $query = \DB::table('product_warehouse')
            ->where('warehouse_id', $this->warehouse_id);

        if ($productIds) {
            $query->whereIn('product_id', $productIds);
        }

        if ($locationId) {
            $query->where('location_id', $locationId);
        }

        $stocks = $query->get();

        foreach ($stocks as $stock) {
            $product = Product::find($stock->product_id);
            
            $this->items()->create([
                'product_id' => $stock->product_id,
                'location_id' => $stock->location_id,
                'quantity_expected' => $stock->quantity,
                'unit_cost' => $product?->cost_price,
            ]);
        }

        $this->calculateTotals();
    }

    public function calculateTotals(): void
    {
        $this->total_items = $this->items()->count();
        $this->items_counted = $this->items()->where('is_counted', true)->count();
        $this->discrepancies_count = $this->items()
            ->where('is_counted', true)
            ->whereRaw('quantity_counted != quantity_expected')
            ->count();

        $this->total_value_expected = $this->items()
            ->selectRaw('SUM(quantity_expected * COALESCE(unit_cost, 0)) as total')
            ->value('total') ?? 0;

        $this->total_value_counted = $this->items()
            ->where('is_counted', true)
            ->selectRaw('SUM(COALESCE(quantity_counted, 0) * COALESCE(unit_cost, 0)) as total')
            ->value('total') ?? 0;

        // Un produit pas encore compté n'est pas un produit perdu
        $this->value_difference = $this->items()->where('is_counted', true)->sum('value_difference');
        
        $this->save();
    }

    public function start(): void
    {
        if ($this->status !== 'draft') {
            throw new \Exception('L\'inventaire doit être en brouillon pour être démarré.');
        }

        $this->update(['status' => 'in_progress']);
    }

    public function submitForValidation(): void
    {
        if ($this->status !== 'in_progress') {
            throw new \Exception('L\'inventaire doit être en cours pour être soumis.');
        }

        $this->calculateTotals();
        $this->update(['status' => 'pending_validation']);
    }

    /** Tout ou rien : une erreur sur un produit laisse le stock de tous les autres intact. */
    public function validate(?int $userId = null): void
    {
        DB::transaction(function () use ($userId) {
            // Relu et verrouillé : deux validations en même temps corrigeraient le stock deux fois
            $status = static::withoutGlobalScopes()->whereKey($this->id)->lockForUpdate()->value('status');

            if ($status !== 'pending_validation') {
                throw new \Exception('L\'inventaire doit être en attente de validation.');
            }

            foreach ($this->items()->with('product')->where('is_counted', true)->get() as $item) {
                if ($item->quantity_difference == 0) {
                    continue;
                }

                $stock = $this->warehouse->getProductStock($item->product_id, $item->location_id);
                if ($stock + $item->quantity_difference < 0 && ! $this->warehouse->allow_negative_stock) {
                    throw new \Exception("{$item->product?->name} : le stock a changé depuis le comptage et deviendrait négatif. Aucun stock n'a été modifié. Annulez cet inventaire et recomptez.");
                }

                $this->warehouse->adjustStock(
                    $item->product_id,
                    $item->quantity_difference,
                    'inventory',
                    "Inventaire {$this->reference}",
                    $item->location_id
                );
            }

            $this->update([
                'status' => 'validated',
                'validated_at' => now(),
                'validated_by' => $userId ?? auth()->id(),
            ]);
        });
    }

    /**
     * Fiche imprimée : mêmes règles que dans le panneau (droit et entrepôt), mais
     * l'adresse est hors du panneau Filament, donc l'entreprise doit être précisée.
     */
    public function canBeOpenedBy(User $user): bool
    {
        return $user->canAccessCompany($this->company_id)
            && $user->hasAnyPermission(['inventory.view', 'inventory.manage'], $this->company)
            && ($user->isAdminOf($this->company) || $user->warehouses()->whereKey($this->warehouse_id)->exists());
    }

    public function cancel(): void
    {
        if (in_array($this->status, ['validated', 'cancelled'])) {
            throw new \Exception('Cet inventaire ne peut pas être annulé.');
        }

        $this->update(['status' => 'cancelled']);
    }
}
