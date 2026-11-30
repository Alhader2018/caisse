<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * En-têtes de sécurité HTTP ajoutés à toutes les réponses.
 * (Pas de Content-Security-Policy stricte : les pages utilisent des scripts intégrés.)
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $h = $response->headers;

        // Pas d'affichage de l'application dans un cadre d'un autre site (le ticket s'imprime via un cadre du même site)
        $h->set('X-Frame-Options', 'SAMEORIGIN');
        $h->set('X-Content-Type-Options', 'nosniff');
        $h->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $h->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()');
        $h->set('Cross-Origin-Opener-Policy', 'same-origin');
        // HTTPS imposé au navigateur pendant 6 mois, seulement si la page est déjà servie en HTTPS
        if ($request->isSecure()) {
            $h->set('Strict-Transport-Security', 'max-age=15552000');
        }
        // Pages de la caisse : jamais mises en cache par un proxy partagé (données financières)
        if (!$h->has('Content-Disposition') && str_contains((string) $h->get('Content-Type'), 'text/html')) {
            $h->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}
