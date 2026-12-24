<?php

namespace App\Policies;

use App\Models\StockTransfer;
use App\Models\User;

class StockTransferPolicy extends BasePolicy
{
    protected string $module = 'transfers';

    /**
     * Voir la liste des transferts
     */
    public function viewAny(User $user): bool
    {
        return $user->hasAnyPermission(StockTransfer::VIEW_RIGHTS);
    }

    /**
     * Voir un transfert spécifique
     */
    public function view(User $user, $model): bool
    {
        return $model->allows($user, 'view');
    }

    /**
     * Modifier un transfert
     */
    public function update(User $user, $model): bool
    {
        // Une fois approuvé, un transfert ne se modifie plus
        return in_array($model->status, ['draft', 'pending']) && $model->allows($user, 'operate');
    }

    /**
     * Supprimer un transfert
     */
    public function delete(User $user, $model): bool
    {
        // Seuls les transferts draft peuvent être supprimés
        if ($model->status !== 'draft') {
            return false;
        }
        
        // Utilisateur restreint: doit avoir accès à l'entrepôt source
        if ($user->hasWarehouseRestriction()) {
            return $user->hasAccessToWarehouse($model->source_warehouse_id);
        }
        
        return parent::delete($user, $model);
    }
}
