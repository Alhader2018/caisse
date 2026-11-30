<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restreint une route à certains rôles : ->middleware('role:admin,tete_de_pont').
 * Déconnecte aussi un compte désactivé ou une tête de pont / un agent sans affectation.
 */
class EnsureRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();
        if (!$user) {
            return redirect()->route('login');
        }
        if (!$user->actif) {
            Auth::logout();
            $request->session()->invalidate();
            return redirect()->route('login')->withErrors(['username' => 'Ce compte est désactivé. Contactez un administrateur.']);
        }
        if ($user->isScoped() && !$user->tete_de_pont_id) {
            Auth::logout();
            $request->session()->invalidate();
            return redirect()->route('login')->withErrors(['username' => "Votre compte n'est affecté à aucune tête de pont. Contactez l'administrateur."]);
        }
        if ($user->isScoped() && !$user->teteDePont?->actif) {
            Auth::logout();
            $request->session()->invalidate();
            return redirect()->route('login')->withErrors(['username' => "Votre tête de pont est désactivée. Contactez l'administrateur."]);
        }
        if ($roles !== [] && !in_array($user->role, $roles, true)) {
            abort(403, "Votre profil n'a pas accès à cette page.");
        }
        return $next($request);
    }
}
