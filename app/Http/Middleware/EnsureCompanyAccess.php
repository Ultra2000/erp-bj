<?php

namespace App\Http\Middleware;

use App\Models\Company;
use App\Support\Reports;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuse toute requête qui désigne une entreprise dont l'utilisateur ne fait pas partie.
 *
 * Ces routes sont hors du panneau Filament : l'entreprise y arrive par l'adresse,
 * les paramètres ou l'en-tête, donc sous le contrôle de l'utilisateur.
 *
 * Avec une famille de rapports (« finance », « stock »...), vérifie aussi que son
 * rôle dans cette entreprise y donne accès.
 */
class EnsureCompanyAccess
{
    public function handle(Request $request, Closure $next, ?string $reports = null): Response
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

            if ($reports) {
                abort_unless(Reports::allows($reports, $request->user(), Company::findOrFail($companyId)), 403, 'Votre rôle ne donne pas accès à ce rapport.');
            }
        }

        return $next($request);
    }
}
