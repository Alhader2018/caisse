<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Operation;
use App\Models\Pdv;
use App\Models\Reclamation;
use App\Models\SessionCaisse;
use App\Models\SmsRecu;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Paramètres → Données de formation (administrateur) : efface les saisies faites pendant
 * la formation et les essais, avant le passage en réel.
 *
 * Supprimé (toutes les têtes de pont) : opérations (y compris annulées / supprimées),
 * sessions de caisse, réclamations, SMS relayés, journal d'audit, PDV « vides » créés automatiquement à la saisie.
 * Conservé : utilisateurs, têtes de pont et leurs réglages, PDV renseignés, commerciaux et portefeuilles.
 * Une sauvegarde complète de la base est faite juste avant ; sans elle, rien n'est supprimé.
 */
class FormationController extends Controller
{
    public const MOT_CONFIRMATION = 'SUPPRIMER';

    public function index()
    {
        return view('admin.formation', [
            'comptes' => $this->comptes(),
            'mot'     => self::MOT_CONFIRMATION,
        ]);
    }

    public function purge(Request $request)
    {
        $request->validate([
            'confirmation' => ['required', 'string'],
            'password'     => ['required', 'string'],
        ], [
            'confirmation.required' => 'Tapez ' . self::MOT_CONFIRMATION . ' pour confirmer.',
            'password.required'     => 'Votre mot de passe est obligatoire.',
        ]);

        if (trim((string) $request->input('confirmation')) !== self::MOT_CONFIRMATION) {
            return back()->withErrors(['confirmation' => 'Tapez exactement ' . self::MOT_CONFIRMATION . ' (en majuscules) pour confirmer.']);
        }
        if (!Hash::check((string) $request->input('password'), $request->user()->password)) {
            return back()->withErrors(['password' => 'Mot de passe incorrect.']);
        }

        // 1. Sauvegarde complète juste avant : sans sauvegarde, on ne supprime rien.
        @set_time_limit(900);
        $code = Artisan::call('caisse:sauvegarde');
        $sortie = trim(Artisan::output());
        if ($code !== 0) {
            return back()->withErrors(['confirmation' => 'Sauvegarde préalable impossible, aucune donnée supprimée. ' . $sortie]);
        }
        $sauvegarde = preg_match('/caisse_\d{8}_\d{6}\.\w+\.gz/', $sortie, $m) ? $m[0] : '';

        // 2. Purge en une seule transaction
        $avant = $this->comptes();
        DB::transaction(function () {
            Reclamation::query()->delete();
            SmsRecu::query()->delete();
            // Liens internes (transferts, report de session) coupés d'abord pour ne heurter aucune clé étrangère
            Operation::withTrashed()->whereNotNull('operation_liee_id')->update(['operation_liee_id' => null]);
            Operation::withTrashed()->forceDelete();
            SessionCaisse::query()->whereNotNull('previous_session_id')->update(['previous_session_id' => null]);
            SessionCaisse::query()->delete();
            $this->pdvVides()->delete();
            AuditLog::query()->delete();
        });

        // 3. Seule trace conservée : la purge elle-même
        AuditLog::record(
            $request->user(),
            'formation.purge',
            'registre',
            'formation',
            "Purge des données de formation : {$avant['operations']} opération(s), {$avant['sessions']} session(s), {$avant['reclamations']} réclamation(s), {$avant['sms']} SMS, {$avant['pdvs_vides']} PDV vide(s), {$avant['audit']} trace(s). Sauvegarde préalable : " . ($sauvegarde ?: 'oui'),
            $avant + ['sauvegarde' => $sauvegarde]
        );

        return redirect()->route('admin.formation')
            ->with('success', 'Données de formation supprimées. Sauvegarde préalable : ' . ($sauvegarde ?: 'faite') . '.');
    }

    /** @return array{operations:int, sessions:int, reclamations:int, sms:int, pdvs_vides:int, audit:int} */
    private function comptes(): array
    {
        return [
            'operations'   => Operation::withTrashed()->count(),
            'sessions'     => SessionCaisse::count(),
            'reclamations' => Reclamation::count(),
            'sms'          => SmsRecu::count(),
            'pdvs_vides'   => $this->pdvVides()->count(),
            'audit'        => AuditLog::count(),
        ];
    }

    /** PDV créés automatiquement à la saisie : numéro seul, sans responsable, téléphone, notes ni commercial. */
    private function pdvVides(): Builder
    {
        return Pdv::query()
            ->where('responsable', '')
            ->where('telephone', '')
            ->whereNull('commercial_id')
            ->where(fn ($q) => $q->whereNull('notes')->orWhere('notes', ''));
    }
}
