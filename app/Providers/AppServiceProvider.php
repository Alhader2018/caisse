<?php

namespace App\Providers;

use App\Models\Operation;
use App\Services\CaisseService;
use App\Support\Caisse;
use App\Support\Context;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(CaisseService::class);
    }

    public function boot(): void
    {
        Paginator::defaultView('partials.pagination');
        Paginator::defaultSimpleView('partials.pagination');

        // Données communes à toutes les pages connectées : contexte, onglets, état de la session.
        View::composer('layouts.app', function ($view) {
            $user = auth()->user();
            if (!$user) {
                return;
            }
            $tdp = Context::tdp($user);
            $open = $tdp ? app(CaisseService::class)->openSession($tdp->id) : null;
            $todaySession = $tdp ? app(CaisseService::class)->sessionForDay($tdp->id, CaisseService::today()) : null;
            $pending = $open && $user->canManage()
                ? Operation::where('session_caisse_id', $open->id)->where('statut', 'en_attente')->count()
                : 0;

            $labels = [
                'saisie' => 'Saisie', 'journal' => 'Journal', 'validation' => 'Opérations', 'sessions' => 'Sessions',
                'pdv' => 'Comptes PDV', 'rapprochement' => 'Rapprochement opérateur', 'reclamations' => 'Réclamations',
                'bilan' => 'Bilan', 'tableau' => 'Tableau de bord',
            ];
            $tabs = [];
            foreach (Caisse::tabsForRole($user->role) as $key) {
                $tabs[] = ['route' => $key, 'label' => $labels[$key], 'count' => $key === 'validation' ? $pending : 0];
            }

            $view->with([
                'authUser' => $user,
                'ctxTdps' => Context::tdps($user),
                'ctxTdp' => $tdp,
                'ctxJournee' => Context::journee($user),
                'ctxOpen' => $open,
                'ctxStale' => app(CaisseService::class)->isStale($open),
                'ctxTodaySession' => $todaySession,
                'navTabs' => $tabs,
            ]);
        });
    }
}
