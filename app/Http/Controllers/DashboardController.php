<?php

namespace App\Http\Controllers;

use App\Models\Operation;
use App\Models\Reclamation;
use App\Models\SessionCaisse;
use App\Models\TeteDePont;
use App\Services\CaisseService;
use App\Services\ReportService;
use App\Support\Context;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Vue d'ensemble pour l'administrateur : état des caisses du jour et écarts cumulés.
 */
class DashboardController extends Controller
{
    public function index(Request $request, CaisseService $caisse, ReportService $reports)
    {
        $journee = Context::journee($request->user());
        $since = Carbon::parse($journee)->subDays(29)->toDateString();

        $rows = [];
        foreach (TeteDePont::where('actif', true)->orderBy('nom')->get() as $t) {
            $s = $caisse->sessionForDay($t->id, $journee);
            $sum = $s ? $caisse->summary($s) : null;
            $pending = $s ? Operation::where('session_caisse_id', $s->id)->where('statut', 'en_attente')->count() : 0;

            // Journées dont les espèces sont comptées (la session peut rester ouverte aux opérations sans espèces)
            $hist = SessionCaisse::where('tete_de_pont_id', $t->id)->whereNotNull('closed_at')
                ->whereDate('journee', '>=', $since)->whereDate('journee', '<=', $journee)->get();

            $rows[] = [
                'tdp' => $t, 'session' => $s, 'summary' => $sum, 'pending' => $pending,
                'ecart_cumul' => (int) $hist->sum('ecart_especes'),
                'report_cumul' => (int) $hist->sum('ecart_report_especes'),
                'jours_ecart' => $hist->filter(fn ($x) => (int) $x->ecart_especes !== 0)->count(),
                'jours_report' => $hist->filter(fn ($x) => (int) $x->ecart_report_especes !== 0)->count(),
                'jours_clotures' => $hist->count(),
            ];
        }

        $recentEcarts = SessionCaisse::with(['teteDePont', 'closedBy', 'openedBy'])
            ->whereDate('journee', '>=', $since)
            ->where(fn ($q) => $q->where('ecart_especes', '<>', 0)->orWhere('ecart_report_especes', '<>', 0)->orWhere('ecart_uv', '<>', 0))
            ->orderByDesc('journee')->limit(50)->get();

        $debts = $reports->pdvAccounts(null, null, null)['totals'];
        $openRecs = Reclamation::whereIn('statut', ['ouverte', 'en_cours'])->count();

        // Journée de la tête de pont sélectionnée (vue d'origine)
        $tdp = Context::tdp($request->user());
        $daySession = $tdp ? $caisse->sessionForDay($tdp->id, $journee) : null;
        $day = $daySession ? $caisse->summary($daySession) : null;
        $dayPending = $daySession ? Operation::where('session_caisse_id', $daySession->id)->where('statut', 'en_attente')->count() : 0;

        // Contrôle a posteriori : opérations d'une tête de pont qu'elle a validées elle-même (pas de second regard),
        // à partir du seuil CAISSE_SEUIL_CONTROLE, sur 7 jours.
        $seuil = (int) config('caisse.seuil_controle', 5000000);
        $autoValidees = Operation::with(['teteDePont', 'createdBy', 'pdv'])
            ->where('statut', 'validee')
            ->whereColumn('created_by', 'validated_by')
            ->whereHas('createdBy', fn ($q) => $q->where('role', 'tete_de_pont'))
            ->where('montant', '>=', $seuil)
            ->whereDate('journee', '>=', now()->subDays(7)->toDateString())
            ->orderByDesc('journee')->orderByDesc('id')->limit(100)->get();

        return view('dashboard.index', compact('journee', 'since', 'rows', 'recentEcarts', 'debts', 'openRecs', 'tdp', 'daySession', 'day', 'dayPending', 'autoValidees', 'seuil'));
    }
}
