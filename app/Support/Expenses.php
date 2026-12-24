<?php

namespace App\Support;

use App\Models\Company;
use App\Models\User;

/**
 * Règles d'accès du module Dépenses.
 */
class Expenses
{
    public static function canView(?User $user = null, ?Company $company = null): bool
    {
        $user ??= auth()->user();

        // Admin et super admin compris (voir HasRoles::hasPermission)
        return $user && $user->hasAnyPermission(['expenses.view', 'expenses.manage'], $company);
    }

    public static function canManage(?User $user = null): bool
    {
        $user ??= auth()->user();

        return $user && (
            $user->is_super_admin
            || $user->isAdmin()
            || $user->hasPermission('expenses.manage')
        );
    }
}
