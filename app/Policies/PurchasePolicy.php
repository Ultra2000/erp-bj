<?php

namespace App\Policies;

use App\Models\User;

class PurchasePolicy extends BasePolicy
{
    protected string $module = 'purchases';

    /**
     * Un achat montre les prix fournisseurs : il faut le droit « Voir les achats »
     * et l'accès à son entrepôt. Être rattaché à l'entrepôt ne suffit pas.
     */
    public function view(User $user, $purchase): bool
    {
        return parent::view($user, $purchase) && $this->inWarehouse($user, $purchase);
    }

    public function update(User $user, $purchase): bool
    {
        return $user->hasAnyPermission(['purchases.edit', 'purchases.update', 'purchases.manage'])
            && $this->inWarehouse($user, $purchase);
    }

    public function delete(User $user, $purchase): bool
    {
        return parent::delete($user, $purchase) && $this->inWarehouse($user, $purchase);
    }

    private function inWarehouse(User $user, $purchase): bool
    {
        return !$purchase->warehouse_id || $user->hasAccessToWarehouse($purchase->warehouse_id);
    }
}
