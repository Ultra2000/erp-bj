<?php

namespace App\Support;

use App\Models\Company;
use App\Models\Customer;
use App\Models\User;

/**
 * Qui peut ouvrir quel rapport. Sert aux pages, à leurs boutons et aux adresses
 * des PDF : hors du panneau Filament, l'entreprise doit être précisée.
 * L'administrateur et le super admin ont tous les droits (voir HasRoles::hasPermission).
 */
class Reports
{
    /** Financier, bénéfices, TVA, journaux, classements, créances. */
    public static function canView(?User $user = null, ?Company $company = null): bool
    {
        $user ??= auth()->user();

        return $user && $user->hasPermission('reports.view', $company);
    }

    public static function canViewStock(?User $user = null, ?Company $company = null): bool
    {
        $user ??= auth()->user();

        return $user && $user->hasAnyPermission(['reports.view', 'products.view'], $company);
    }

    /** Relevé d'épargne d'un client : un agent de collecte n'ouvre que ceux de ses zones. */
    public static function canViewStatement(Customer $customer, ?User $user = null): bool
    {
        $user ??= auth()->user();

        if (! $user || ! $user->canAccessCompany($customer->company_id)) {
            return false;
        }

        $company = $customer->company;

        return Tontine::canManage($user, $company)
            || ($user->hasPermission('tontine.collect', $company)
                && $customer->zone_id
                && $user->zones()->whereKey($customer->zone_id)->exists());
    }

    /** Famille de rapports, telle que nommée dans routes/web.php. */
    public static function allows(string $family, User $user, Company $company): bool
    {
        // Module coupé par le super admin : ses rapports se ferment avec ses écrans
        $module = ['tontine' => 'tontine', 'depenses' => 'expenses'][$family] ?? null;
        if ($module && ! $company->isModuleEnabled($module)) {
            return false;
        }

        return match ($family) {
            'finance' => static::canView($user, $company),
            'stock' => static::canViewStock($user, $company),
            'tontine' => Tontine::canManage($user, $company),
            'depenses' => Expenses::canView($user, $company),
        };
    }
}
