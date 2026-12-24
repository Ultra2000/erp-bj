<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuse toute requête qui désigne une entreprise dont l'utilisateur ne fait pas partie.
 *
 * Ces routes sont hors du panneau Filament : l'entreprise y arrive par l'adresse,
 * les paramètres ou l'en-tête, donc sous le contrôle de l'utilisateur.
 */
class EnsureCompanyAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $companyIds = [
            $request->route('companyId'),
            $request->route('company'),
            $request->query('company'),
            $request->query('company_id'),
            $request->header('X-Company-Id'),
        ];

        foreach ($companyIds as $companyId) {
            if ($companyId === null || $companyId === '') {
                continue;
            }

            abort_unless($request->user()?->canAccessCompany($companyId), 403, 'Accès refusé à cette entreprise.');
        }

        return $next($request);
    }
}
