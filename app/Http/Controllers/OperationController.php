<?php

namespace App\Http\Controllers;

use App\Exceptions\CaisseException;
use App\Models\Operation;
use App\Services\CaisseService;
use App\Support\Caisse;
use App\Support\Context;
use Illuminate\Http\Request;

class OperationController extends Controller
{
    public function __construct(private CaisseService $caisse)
    {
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
        $res = $this->caisse->createOperation($user, $tdpId, $this->payload($request));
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
        return back()->with('success', 'Opération validée : ' . $operation->target() . ' · ' . Caisse::formatF($operation->montant) . '.');
    }

    public function cancel(Request $request, Operation $operation)
    {
        $this->caisse->cancelOperation($request->user(), $operation, (string) $request->input('motif', ''));
        return back()->with('success', 'Opération annulée.');
    }
}
