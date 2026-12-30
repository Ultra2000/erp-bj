<?php

namespace App\Http\Middleware;

use Closure;
use Filament\Notifications\Notification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Déconnecte à sa prochaine action une personne dont le compte vient d'être désactivé,
 * ou dont l'entreprise vient d'être suspendue.
 *
 * Sans cela, une page déjà ouverte (la caisse par exemple) continuerait de fonctionner.
 */
class EnsureAccountIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();
        $suspended = $user?->is_active !== false && $user?->isSuspended();
        if ($user?->is_active !== false && ! $suspended) {
            return $next($request);
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // Les écrans ouverts savent déjà réagir à une connexion perdue
        abort_if($request->hasHeader('X-Livewire'), 419);
        if ($request->expectsJson()) {
            return response()->json(['success' => false, 'message' => $suspended ? 'L’accès de votre entreprise est suspendu.' : 'Ce compte est désactivé.'], 401);
        }

        Notification::make()
            ->title($suspended ? 'Entreprise suspendue' : 'Compte désactivé')
            ->body($suspended ? 'L’accès de votre entreprise est suspendu. Contactez FRECORP.' : 'Adressez-vous à votre responsable.')
            ->danger()
            ->send();

        return redirect($request->is('caisse*') ? '/caisse/login' : ($request->is('system*') ? '/system/login' : '/admin/login'));
    }
}
