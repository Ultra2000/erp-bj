<?php

namespace App\Http\Middleware;

use Closure;
use Filament\Notifications\Notification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Déconnecte à sa prochaine action une personne dont le compte vient d'être désactivé.
 *
 * Sans cela, une page déjà ouverte (la caisse par exemple) continuerait de fonctionner.
 */
class EnsureAccountIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        if (Auth::user()?->is_active !== false) {
            return $next($request);
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // Les écrans ouverts savent déjà réagir à une connexion perdue
        abort_if($request->hasHeader('X-Livewire'), 419);
        if ($request->expectsJson()) {
            return response()->json(['success' => false, 'message' => 'Ce compte est désactivé.'], 401);
        }

        Notification::make()
            ->title('Compte désactivé')
            ->body('Adressez-vous à votre responsable.')
            ->danger()
            ->send();

        return redirect($request->is('caisse*') ? '/caisse/login' : ($request->is('system*') ? '/system/login' : '/admin/login'));
    }
}
