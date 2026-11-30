<?php

namespace App\Http\Controllers;

use App\Exceptions\CaisseException;
use App\Models\Operation;
use App\Services\CaisseService;
use App\Support\Caisse;
use App\Support\Context;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class OperationController extends Controller
{
    public function __construct(private CaisseService $caisse)
    {
    }

    /**
     * Montant suspect d'avoir été saisi en milliers (ex. 1 300 au lieu de 1 300 000) :
     * refusé tant que la personne n'a pas confirmé explicitement ce montant précis.
     */
    private function assertMontantConfirme(Request $request): void
    {
        $montant = Caisse::parseMontant($request->input('montant'));
        if (!Caisse::isPetitMontant($montant)) {
            return;
        }
        if (Caisse::parseMontant($request->input('montant_confirme')) !== $montant) {
            throw new CaisseException('Montant de ' . Caisse::formatF($montant) . ' : ne s\'agit-il pas de '
                . Caisse::formatF($montant * 1000) . ' ? Choisissez « × 1 000 » ou confirmez que le montant est exact.');
        }
    }

    private function payload(Request $request): array
    {
        [$type, $reglement] = array_pad(explode(':', (string) $request->input('tile', '')), 2, '');
        return [
            'type_op'        => $type,
            'reglement'      => $reglement,
            'montant'        => $request->input('montant'),
            'pdv_numero'     => $request->input('pdv_numero'),
            'compte_libelle' => $request->input('compte_libelle'),
            'heure'          => $request->input('heure'),
            'reference_op'   => $request->input('reference_op'),
            'commentaire'    => $request->input('commentaire'),
            'mirror_tdp_id'  => $request->boolean('mirror') ? (int) $request->input('mirror_tdp_id') : 0,
        ];
    }

    public function store(Request $request)
    {
        $user = $request->user();
        $tdpId = Context::tdpId($user);
        if (!$tdpId) {
            throw new CaisseException('Aucune tête de pont sélectionnée.');
        }
        $this->assertMontantConfirme($request);

        // Anti double-enregistrement (connexion lente, double appui, renvoi du formulaire) :
        // chaque formulaire de saisie porte un identifiant unique, accepté une seule fois.
        $cle = (string) $request->input('cle_envoi', '');
        $cacheKey = $cle !== '' ? 'saisie-envoi:' . $user->id . ':' . sha1($cle) : null;
        if ($cacheKey && !Cache::add($cacheKey, true, now()->addHours(12))) {
            return redirect()->route('saisie')->with('warning', 'Cette opération a déjà été enregistrée (envoi en double ignoré). Vérifiez le journal avant de la ressaisir.');
        }

        try {
            $res = $this->caisse->createOperation($user, $tdpId, $this->payload($request));
        } catch (\Throwable $e) {
            // Échec : le même formulaire, une fois corrigé, doit pouvoir être renvoyé.
            if ($cacheKey) {
                Cache::forget($cacheKey);
            }
            throw $e;
        }
        $op = $res['operation'];

        $msg = $user->isAgent()
            ? 'Opération enregistrée — en attente de validation par la tête de pont.'
            : 'Opération enregistrée : ' . Caisse::shortLabel($op->type_op) . ' · ' . $op->target() . ' · ' . Caisse::formatF($op->montant) . '.';
        if ($res['mirror']) {
            $msg .= ' Réception créditée chez la tête de pont destinataire.';
        }

        $redirect = redirect()->route('saisie')->with('success', $msg)->with('last_tile', $request->input('tile'));
        if ($res['mirror_message']) {
            $redirect->with('warning', $res['mirror_message']);
        }
        return $redirect;
    }

    public function update(Request $request, Operation $operation)
    {
        // Montant inchangé : pas de nouvelle confirmation demandée lors d'une simple modification
        if (Caisse::parseMontant($request->input('montant')) !== (int) $operation->montant) {
            $this->assertMontantConfirme($request);
        }
        $this->caisse->updateOperation($request->user(), $operation, $this->payload($request));
        return redirect()->route('journal')->with('success', 'Opération modifiée.');
    }

    public function destroy(Request $request, Operation $operation)
    {
        $this->caisse->deleteOperation($request->user(), $operation);
        return back()->with('success', 'Opération supprimée.');
    }

    public function validateOp(Request $request, Operation $operation)
    {
        $this->caisse->validateOperation($request->user(), $operation);
        $msg = 'Opération validée : ' . $operation->target() . ' · ' . Caisse::formatF($operation->montant) . '.';

        // Ticket POS 80 mm imprimé automatiquement si la tête de pont l'a activé dans les paramètres
        $ticketUrl = $operation->teteDePont?->ticket_auto ? route('operations.ticket', [$operation, 'auto' => 1]) : null;

        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'message' => $msg, 'ticket_url' => $ticketUrl]);
        }
        return back()->with('success', $msg)->with('ticket_url', $ticketUrl);
    }

    public function cancel(Request $request, Operation $operation)
    {
        $this->caisse->cancelOperation($request->user(), $operation, (string) $request->input('motif', ''));
        $msg = 'Opération annulée.';
        return $request->expectsJson() ? response()->json(['ok' => true, 'message' => $msg]) : back()->with('success', $msg);
    }
}
