<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Operation;
use App\Support\Context;
use Illuminate\Http\Request;

/**
 * Ticket de caisse POS 80 mm (imprimé après validation par la tête de pont)
 * et réglage « impression automatique » propre à chaque tête de pont.
 */
class TicketController extends Controller
{
    public function settings(Request $request)
    {
        return view('admin.ticket', ['tdp' => Context::tdp($request->user())]);
    }

    public function updateSettings(Request $request)
    {
        $user = $request->user();
        $tdp = Context::tdp($user);
        abort_unless($tdp && $user->canAccessTdp($tdp->id), 403);

        $data = $request->validate(['ticket_pied' => ['nullable', 'string', 'max:160']]);
        $tdp->update([
            'ticket_auto' => $request->boolean('ticket_auto'),
            'ticket_pied' => trim((string) ($data['ticket_pied'] ?? '')),
        ]);
        AuditLog::record($user, 'tdp.ticket', 'tdp', $tdp->id,
            'Ticket après validation : ' . ($tdp->ticket_auto ? 'activé' : 'désactivé'), [], $tdp->id);

        return redirect()->route('admin.ticket')->with('success', $tdp->ticket_auto
            ? 'Impression automatique du ticket activée.'
            : 'Impression automatique du ticket désactivée.');
    }

    public function show(Request $request, Operation $operation)
    {
        abort_unless($request->user()->canAccessTdp((int) $operation->tete_de_pont_id), 403);
        $operation->load(['teteDePont', 'pdv', 'createdBy', 'validatedBy']);

        return view('operations.ticket', [
            'op'   => $operation,
            'tdp'  => $operation->teteDePont,
            'auto' => $request->boolean('auto'),
        ]);
    }

    /** Ticket d'essai pour régler l'imprimante depuis les paramètres. */
    public function test(Request $request)
    {
        $tdp = Context::tdp($request->user());
        $op = new Operation([
            'type_op' => 'achat_uv', 'reglement' => 'especes', 'montant' => 100000,
            'pdv_numero' => '70000000', 'heure' => now()->format('H:i'), 'statut' => 'validee',
            'reference_op' => 'ESSAI', 'journee' => now(),
        ]);
        $op->id = 0;
        $op->validated_at = now();
        $op->setRelation('teteDePont', $tdp);
        $op->setRelation('validatedBy', $request->user());
        $op->setRelation('createdBy', $request->user());
        $op->setRelation('pdv', null);

        return view('operations.ticket', ['op' => $op, 'tdp' => $tdp, 'auto' => true, 'essai' => true]);
    }
}
