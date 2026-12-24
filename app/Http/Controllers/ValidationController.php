<?php

namespace App\Http\Controllers;

use App\Services\CaisseService;
use App\Support\Caisse;
use App\Support\Context;
use Illuminate\Http\Request;

class ValidationController extends Controller
{
    public function index(Request $request, CaisseService $caisse)
    {
        $user = $request->user();
        $tdp = Context::tdp($user);
        $session = $tdp ? $caisse->openSession($tdp->id) : null;
        $filter = (string) $request->query('filtre', 'en_attente');

        // Journée courante, plus les opérations non validées des journées précédentes encore à clôturer
        $anciennes = $session ? $caisse->journeesACloturer($tdp->id, $session)->pluck('id')->all() : [];
        $ops = $session ? \App\Models\Operation::with(['pdv', 'createdBy.commercial', 'validatedBy', 'liee.teteDePont'])
            ->where(fn ($q) => $q->where('session_caisse_id', $session->id)
                ->orWhere(fn ($a) => $a->whereIn('session_caisse_id', $anciennes)->where('statut', 'en_attente')))
            ->orderBy('id')->get() : collect();
        $counts = [
            'en_attente' => $ops->where('statut', 'en_attente')->count(),
            'validee' => $ops->where('statut', 'validee')->count(),
            'annulee' => $ops->where('statut', 'annulee')->count(),
            'all' => $ops->count(),
        ];
        $pendingTotal = $ops->where('statut', 'en_attente')->sum('montant');
        $list = $filter === 'all' ? $ops : $ops->where('statut', $filter)->values();
        $available = $session ? $caisse->available($session) : null;
        $todaySession = $tdp ? $caisse->sessionForDay($tdp->id, CaisseService::today()) : null;

        // Alerte avant validation : l'opération ferait passer les espèces ou l'UV sous zéro
        $warnings = [];
        if ($available) {
            foreach ($ops->where('statut', 'en_attente') as $op) {
                [$dc, $du] = Caisse::deltas($op->type_op, $op->reglement, (int) $op->montant);
                $w = [];
                if ($dc < 0 && $available['especes'] + $dc < 0) {
                    $w[] = 'Espèces insuffisantes (dispo ' . Caisse::formatF($available['especes']) . ')';
                }
                if ($du < 0 && $available['uv'] + $du < 0) {
                    $w[] = 'UV insuffisant (dispo ' . Caisse::formatF($available['uv']) . ')';
                }
                if ($w) {
                    $warnings[$op->id] = implode(' · ', $w);
                }
            }
        }

        // Montant suspect d'avoir été saisi en milliers (1 300 au lieu de 1 300 000)
        $petits = [];
        foreach ($ops->where('statut', 'en_attente') as $op) {
            if (Caisse::isPetitMontant((int) $op->montant)) {
                $petits[$op->id] = 'Montant inhabituellement petit : ' . Caisse::formatF($op->montant)
                    . ' — vérifiez qu\'il ne s\'agit pas de ' . Caisse::formatF($op->montant * 1000) . '.';
            }
        }

        // Demandes des commerciaux (application mobile) en attente : validées ici comme les opérations
        $demandes = $tdp && $filter === 'en_attente'
            ? \App\Models\Demande::with('commercial')->where('tete_de_pont_id', $tdp->id)->where('statut', 'en_attente')->orderBy('id')->get()
            : collect();

        return view('validation.index', [
            'demandes' => $demandes,
            'petits' => $petits,
            'tdp' => $tdp, 'session' => $session, 'list' => $list, 'counts' => $counts, 'filter' => $filter,
            'pendingTotal' => $pendingTotal, 'available' => $available, 'todaySession' => $todaySession,
            'motifs' => Caisse::MOTIFS_ANNULATION, 'warnings' => $warnings,
            'ticketAuto' => (bool) $tdp?->ticket_auto,
        ]);
    }

    /** Nombre d'opérations à valider (onglet « Opérations » du mode caisse, page Saisie). */
    public function compte(Request $request, CaisseService $caisse)
    {
        $tdp = Context::tdp($request->user());
        $session = $tdp ? $caisse->openSession($tdp->id) : null;
        $demandes = $tdp ? \App\Models\Demande::where('tete_de_pont_id', $tdp->id)->where('statut', 'en_attente')->count() : 0;
        return response()->json(['en_attente' => ($session ? $caisse->nbEnAttente($tdp->id) : 0) + $demandes])
            ->header('Cache-Control', 'no-store');
    }
}
