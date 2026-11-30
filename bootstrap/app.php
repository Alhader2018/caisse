<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'role' => \App\Http\Middleware\EnsureRole::class,
        ]);
        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo(fn () => route('home'));

        // Hébergement cPanel derrière un proxy (LiteSpeed, Cloudflare…) : reconnaître le HTTPS
        // d'origine pour que les cookies de session et les liens soient corrects.
        $middleware->trustProxies(at: '*');
        $middleware->append(\App\Http\Middleware\AdaptSecureCookie::class);
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Règle métier non respectée : retour au formulaire avec le message, sans page d'erreur.
        $exceptions->render(function (\App\Exceptions\CaisseException $e, $request) {
            if ($request->expectsJson()) {
                return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
            }
            return back()->withInput()->with('error', $e->getMessage());
        });

        // 419 « page expirée » (jeton de sécurité du formulaire périmé ou session perdue) :
        // au lieu de la page d'erreur, on revient en arrière avec un message clair.
        $exceptions->render(function (HttpExceptionInterface $e, $request) {
            if ($e->getStatusCode() !== 419) {
                return null;
            }
            $message = "Votre page avait expiré : l'action n'a PAS été enregistrée. "
                . "La page a été rechargée, vérifiez les informations puis recommencez.";

            if ($request->expectsJson()) {
                return response()->json(['ok' => false, 'error' => $message, 'code' => 'PAGE_EXPIREE'], 419);
            }
            if (!$request->user() || $request->routeIs('login.post')) {
                return redirect()->route('login')
                    ->withInput($request->only('username'))
                    ->withErrors(['username' => "La page de connexion avait expiré. Saisissez à nouveau votre mot de passe puis cliquez sur « Se connecter »."]);
            }
            return back()
                ->withInput($request->except(['_token', 'password', 'password_confirmation', 'current_password']))
                ->with('error', $message);
        });
    })->create();
