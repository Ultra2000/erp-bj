<?php

namespace App\Models;

use App\Models\Traits\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

class StockTransfer extends Model
{
    use BelongsToCompany, SoftDeletes;

    protected $fillable = [
        'company_id',
        'reference',
        'source_warehouse_id',
        'destination_warehouse_id',
        'status',
        'transfer_date',
        'expected_date',
        'shipped_date',
        'received_date',
        'requested_by',
        'approved_by',
        'shipped_by',
        'received_by',
        'carrier',
        'tracking_number',
        'total_items',
        'total_quantity',
        'total_value',
        'notes',
        'rejection_reason',
    ];

    protected $casts = [
        'transfer_date' => 'date',
        'expected_date' => 'date',
        'shipped_date' => 'date',
        'received_date' => 'date',
        'total_quantity' => 'decimal:4',
        'total_value' => 'decimal:2',
    ];

    // Relations
    public function sourceWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'source_warehouse_id');
    }

    public function destinationWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'destination_warehouse_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(StockTransferItem::class);
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function shippedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'shipped_by');
    }

    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    // Accessors
    public function getStatusLabelAttribute(): string
    {
        return match($this->status) {
            'draft' => 'Brouillon',
            'pending' => 'En attente',
            'approved' => 'Approuvé',
            'in_transit' => 'En transit',
            'partial' => 'Partiel',
            'completed' => 'Terminé',
            'cancelled' => 'Annulé',
            default => $this->status,
        };
    }

    public function getStatusColorAttribute(): string
    {
        return match($this->status) {
            'draft' => 'gray',
            'pending' => 'warning',
            'approved' => 'info',
            'in_transit' => 'primary',
            'partial' => 'warning',
            'completed' => 'success',
            'cancelled' => 'danger',
            default => 'gray',
        };
    }

    public function getProgressPercentAttribute(): float
    {
        if ($this->total_quantity == 0) {
            return 0;
        }

        $received = $this->items->sum('quantity_received');
        return round(($received / $this->total_quantity) * 100, 1);
    }

    // Methods

    /** Créer, soumettre, expédier, réceptionner, annuler : « Voir » ne suffit pas. */
    public const OPERATE_RIGHTS = ['transfers.create', 'transfers.update', 'transfers.edit', 'transfers.approve', 'transfers.manage'];

    public const APPROVE_RIGHTS = ['transfers.approve', 'transfers.manage'];

    /** Qui peut agir sur un transfert peut forcément le voir. */
    public const VIEW_RIGHTS = ['transfers.view', ...self::OPERATE_RIGHTS];

    /**
     * L'utilisateur a-t-il le droit et l'entrepôt voulus pour cette étape ?
     * L'entreprise est précisée : le bon imprimé s'ouvre hors du panneau Filament.
     */
    public function allows(User $user, string $step): bool
    {
        [$rights, $warehouses] = match ($step) {
            'view' => [self::VIEW_RIGHTS, [$this->source_warehouse_id, $this->destination_warehouse_id]],
            'operate' => [self::OPERATE_RIGHTS, [$this->source_warehouse_id]],
            'approve' => [self::APPROVE_RIGHTS, [$this->source_warehouse_id]],
            'receive' => [self::OPERATE_RIGHTS, [$this->destination_warehouse_id]],
        };

        return $user->canAccessCompany($this->company_id)
            && ($user->isAdminOf($this->company)
                || ($user->hasAnyPermission($rights, $this->company)
                    && $user->warehouses()->whereKey($warehouses)->exists()));
    }

    public static function generateReference(int $companyId): string
    {
        $prefix = 'TR';
        $year = date('Y');
        $month = date('m');
        
        $lastTransfer = static::where('company_id', $companyId)
            ->whereYear('created_at', $year)
            ->whereMonth('created_at', $month)
            ->orderBy('id', 'desc')
            ->first();

        $number = 1;
        if ($lastTransfer && preg_match('/(\d+)$/', $lastTransfer->reference, $matches)) {
            $number = (int) $matches[1] + 1;
        }

        return $prefix . $year . $month . '-' . str_pad($number, 4, '0', STR_PAD_LEFT);
    }

    public function calculateTotals(): void
    {
        $this->total_items = $this->items()->count();
        $this->total_quantity = $this->items()->sum('quantity_requested');
        $this->total_value = $this->items()
            ->join('products', 'products.id', '=', 'stock_transfer_items.product_id')
            ->selectRaw('SUM(stock_transfer_items.quantity_requested * COALESCE(stock_transfer_items.unit_cost, products.purchase_price, 0)) as total')
            ->value('total') ?? 0;
        $this->save();
    }

    public function canBeApproved(): bool
    {
        return in_array($this->status, ['draft', 'pending']);
    }

    public function canBeShipped(): bool
    {
        return $this->status === 'approved';
    }

    public function canBeReceived(): bool
    {
        return in_array($this->status, ['in_transit', 'partial']);
    }

    public function canBeCancelled(): bool
    {
        return in_array($this->status, ['draft', 'pending', 'approved']);
    }

    /** Tout ou rien, sur un statut relu et verrouillé : deux clics en même temps bougeraient le stock deux fois. */
    private function transition(string $check, string $error, \Closure $apply): void
    {
        DB::transaction(function () use ($check, $error, $apply) {
            static::withoutGlobalScopes()->whereKey($this->id)->lockForUpdate()->value('id');
            $this->refresh();

            if (! $this->{$check}()) {
                throw new \Exception($error);
            }

            $apply();
        });
    }

    public function approve(?int $userId = null): void
    {
        $this->transition('canBeApproved', 'Ce transfert ne peut pas être approuvé.', fn () => $this->update([
            'status' => 'approved',
            'approved_by' => $userId ?? auth()->id(),
        ]));
    }

    public function ship(?int $userId = null): void
    {
        $this->transition('canBeShipped', 'Ce transfert ne peut pas être expédié.', function () use ($userId) {
            $items = $this->items()->with('product')->get();

            if ($items->isEmpty()) {
                throw new \Exception('Ce transfert ne contient aucun produit.');
            }

            foreach ($items as $item) {
                $this->takeFromSource($item);
                $item->update(['quantity_shipped' => $item->quantity_requested]);
            }

            $this->update([
                'status' => 'in_transit',
                'shipped_date' => now(),
                'shipped_by' => $userId ?? auth()->id(),
            ]);
        });
    }

    private function takeFromSource(StockTransferItem $item): void
    {
        $source = $this->sourceWarehouse;
        $quantity = (float) $item->quantity_requested;
        $reason = "Transfert {$this->reference} vers {$this->destinationWarehouse->name}";
        $location = $item->source_location_id;

        if ($source->allow_negative_stock || $source->getProductStock($item->product_id, $location) >= $quantity) {
            $source->adjustStock($item->product_id, -$quantity, 'transfer_out', $reason, $location);

            return;
        }

        // Stock rangé dans des emplacements : on le prend comme pour une vente
        $available = $location ? $source->getProductStock($item->product_id, $location) : $source->getProductStock($item->product_id);
        $taken = $location || $available < $quantity
            ? 0
            : -collect($source->deductStockFIFO($item->product_id, $quantity, 'transfer_out', $reason))->sum('quantity');

        if (round($taken - $quantity, 4) < 0) {
            throw new \Exception(sprintf(
                "%s : stock insuffisant dans %s (%s disponible, %s demandé). Rien n'a été expédié. Annulez ce transfert et refaites-le avec les bonnes quantités.",
                $item->product?->name, $source->name, static::quantityLabel($available), static::quantityLabel($quantity),
            ));
        }
    }

    public static function quantityLabel(float $quantity): string
    {
        return rtrim(rtrim(number_format($quantity, 4, ',', ' '), '0'), ',');
    }

    public function receive(array $quantities, ?int $userId = null): void
    {
        $this->transition('canBeReceived', 'Ce transfert ne peut pas être réceptionné.', function () use ($quantities, $userId) {
            $items = $this->items()->with('product')->get();
            $anyReceived = false;

            foreach ($items as $item) {
                $quantity = $quantities[$item->id] ?? 0;
                $quantity = $quantity === '' ? 0 : $quantity;
                $name = $item->product?->name;

                if (! is_numeric($quantity) || $quantity < 0) {
                    throw new \Exception("{$name} : quantité reçue incorrecte. Rien n'a été enregistré.");
                }
                if (round($quantity - $item->pending_quantity, 4) > 0) {
                    throw new \Exception(sprintf(
                        "%s : vous ne pouvez pas recevoir plus que les %s en attente. Rien n'a été enregistré.",
                        $name, static::quantityLabel($item->pending_quantity),
                    ));
                }
                if ($quantity == 0) {
                    continue;
                }

                $item->update(['quantity_received' => $item->quantity_received + $quantity]);
                $this->destinationWarehouse->adjustStock(
                    $item->product_id,
                    (float) $quantity,
                    'transfer_in',
                    "Transfert {$this->reference} depuis {$this->sourceWarehouse->name}",
                    $item->destination_location_id
                );
                $anyReceived = true;
            }

            if (! $anyReceived) {
                throw new \Exception('Indiquez au moins une quantité reçue.');
            }

            $complete = $items->every(fn (StockTransferItem $item) => $item->is_complete);

            $this->update([
                'status' => $complete ? 'completed' : 'partial',
                'received_date' => $complete ? now() : $this->received_date,
                'received_by' => $userId ?? auth()->id(),
            ]);
        });
    }

    public function cancel(?string $reason = null): void
    {
        $this->transition('canBeCancelled', 'Ce transfert ne peut pas être annulé.', fn () => $this->update([
            'status' => 'cancelled',
            'rejection_reason' => $reason,
        ]));
    }
}
