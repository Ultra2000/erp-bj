<?php

namespace App\Http\Middleware;

use App\Filament\Resources\SaverResource;
use App\Models\Company;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Depuis l'accueil ou le tableau de bord, ouvre l'écran de travail de la personne :
 * la caisse pour qui vend ou encaisse, les épargnants pour un tontinier.
 *
 * Nom gardé : un serveur qui met ses routes en cache le connaît sous ce nom.
 */
class RedirectCashierToPOS
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = auth()->user();

        if (! $user || ! preg_match('#^admin/([^/]+)(/dashboard)?$#', $request->path(), $match)) {
            return $next($request);
        }

        // L'entreprise n'est pas toujours connue de Filament à ce stade
        $company = Filament::getTenant() ?? Company::where('slug', $match[1])->first();
        if (! $company || ! $user->canAccessTenant($company) || $user->isAdminOf($company)) {
            return $next($request);
        }

        if ($user->isTillStaff($company) && $company->isModuleEnabled('pos')) {
            return redirect()->route('filament.admin.pages.cash-register-page', ['tenant' => $company->slug]);
        }
        if ($user->hasRole('tontinier', $company) && $user->hasPermission('tontine.collect', $company)) {
            return redirect(SaverResource::getUrl('index', tenant: $company));
        }

        return $next($request);
    }
}
