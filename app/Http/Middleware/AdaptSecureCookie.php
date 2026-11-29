<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cookie de session « HTTPS uniquement » alors que la page est servie en HTTP : le navigateur ne
 * renverrait jamais la session et chaque formulaire (connexion comprise) finirait en erreur 419.
 * Exécuté après TrustProxies, pour que le HTTPS terminé par un proxy (LiteSpeed, Cloudflare…) soit reconnu.
 */
class AdaptSecureCookie
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('session.secure') === true && !$request->isSecure()) {
            config(['session.secure' => false]);
            logger()->warning('SESSION_SECURE_COOKIE=true mais la page est servie en HTTP : cookie sécurisé désactivé pour éviter les erreurs 419. Activez le HTTPS (cPanel → SSL/TLS) ou retirez SESSION_SECURE_COOKIE du fichier .env.');
        }

        return $next($request);
    }
}
