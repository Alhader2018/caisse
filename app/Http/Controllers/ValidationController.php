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

        $ops = $session ? $session->operations()->with(['pdv', 'createdBy', 'validatedBy'])->orderBy('id')->get() : collect();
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

        return view('validation.index', [
            'tdp' => $tdp, 'session' => $session, 'list' => $list, 'counts' => $counts, 'filter' => $filter,
            'pendingTotal' => $pendingTotal, 'available' => $available, 'todaySession' => $todaySession,
            'motifs' => Caisse::MOTIFS_ANNULATION,
        ]);
    }
}
