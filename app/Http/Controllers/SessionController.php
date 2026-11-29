<?php

namespace App\Http\Controllers;

use App\Exceptions\CaisseException;
use App\Models\SessionCaisse;
use App\Services\CaisseService;
use App\Support\Caisse;
use App\Support\Context;
use Illuminate\Http\Request;

class SessionController extends Controller
{
    public function __construct(private CaisseService $caisse)
    {
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $tdp = Context::tdp($user);
        $today = CaisseService::today();

        $open = $tdp ? $this->caisse->openSession($tdp->id) : null;
        $todaySession = $tdp ? $this->caisse->sessionForDay($tdp->id, $today) : null;
        $prev = $tdp ? $this->caisse->previousClosedSession($tdp->id, $today) : null;
        $openSummary = $open ? $this->caisse->summary($open) : null;
        $pendingCount = $open ? $open->operations()->where('statut', 'en_attente')->count() : 0;

        $scope = $request->query('scope') === 'day' ? 'day' : 'all';
        $history = $tdp
            ? SessionCaisse::with(['openedBy', 'closedBy'])->where('tete_de_pont_id', $tdp->id)
                ->when($scope === 'day', fn ($q) => $q->whereDate('journee', Context::journee($user)))
                ->orderByDesc('journee')->paginate(31)->withQueryString()
            : null;
        $summaries = [];
        foreach ($history ?? [] as $s) {
            $summaries[$s->id] = $this->caisse->summary($s);
        }

        return view('sessions.index', compact('tdp', 'today', 'open', 'todaySession', 'prev', 'openSummary', 'pendingCount', 'history', 'summaries', 'scope'));
    }

    public function open(Request $request)
    {
        $user = $request->user();
        $tdpId = Context::tdpId($user);
        if (!$tdpId) {
            throw new CaisseException('Aucune tête de pont sélectionnée.');
        }
        $esp = Caisse::parseMontant($request->input('solde_ouv_especes'));
        $uv = Caisse::parseMontant($request->input('solde_ouv_uv'));
        if ($esp === null || $uv === null) {
            throw new CaisseException("Saisissez les soldes d'ouverture espèces et UV (0 si vide).");
        }
        $s = $this->caisse->openSessionFor($user, $tdpId, $esp, $uv, $request->input('motif_report'));
        return redirect()->route('sessions')->with('success', "Session du {$s->journeeIso()} ouverte. Vous pouvez saisir les opérations.");
    }

    public function close(Request $request, SessionCaisse $session)
    {
        $esp = Caisse::parseMontant($request->input('solde_ferm_especes'));
        $uv = Caisse::parseMontant($request->input('solde_ferm_uv'));
        if ($esp === null || $uv === null) {
            throw new CaisseException('Saisissez les espèces comptées et le solde UV opérateur.');
        }
        if (!$request->boolean('confirm')) {
            throw new CaisseException('Cochez la confirmation : la clôture est définitive pour la journée.');
        }
        $s = $this->caisse->closeSession($request->user(), $session, $esp, $uv, $request->input('note'));
        return redirect()->route('sessions')->with('success', "Journée du {$s->journeeIso()} clôturée. Écart espèces : " . Caisse::formatF((int) $s->ecart_especes, true) . '.');
    }

    public function fiche(Request $request, SessionCaisse $session)
    {
        abort_unless($request->user()->canAccessTdp((int) $session->tete_de_pont_id), 403);
        $session->load(['teteDePont', 'openedBy', 'closedBy']);
        $ops = $session->operations()->with('pdv')->where('statut', 'validee')->orderBy('heure')->orderBy('id')->get();
        $summary = $this->caisse->summary($session, $ops);
        return view('sessions.fiche', compact('session', 'ops', 'summary'));
    }
}
