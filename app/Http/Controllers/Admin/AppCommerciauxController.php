<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Api\CommercialMobileController;
use App\Http\Controllers\Controller;
use App\Models\AccesMobile;
use App\Models\AuditLog;
use App\Models\Commercial;
use App\Models\TeteDePont;
use App\Models\Parametre;
use App\Services\DemandeSmsService;
use App\Services\OrangeSmsClient;
use App\Support\Context;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Paramètres › App commerciaux : accès des commerciaux à l'application mobile SYDRACI.
 * Admin (tête de pont choisie en haut) ou tête de pont (la sienne).
 *
 * Un commercial a deux numéros : son numéro CI (compte distributeur) et son numéro privé, qui reçoit le code
 * d'activation par SMS et sert à la connexion. Il peut être ajouté et modifié ici, ou choisi parmi ceux des Portefeuilles.
 * Le commercial installe l'application, tape ce numéro, reçoit un code à 6 chiffres puis choisit lui-même son code PIN.
 * Réinitialiser (PIN oublié, application bloquée, nouveau téléphone) : le commercial refait l'activation par SMS.
 */
class AppCommerciauxController extends Controller
{
    public const APK = 'telechargements/SydraciCommercial.apk';

    /** Téléchargement public de l'APK (lien court /app-sydraci), avec le bon type pour Android. */
    public function telecharger(): BinaryFileResponse
    {
        $apk = public_path(self::APK);
        abort_unless(is_file($apk), 404, 'Application pas encore disponible.');
        return response()->download($apk, 'SydraciCommercial.apk', [
            'Content-Type' => 'application/vnd.android.package-archive',
            'Cache-Control' => 'no-cache, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function index(Request $request): View
    {
        $tdp = $this->tdp($request);
        $acces = AccesMobile::with('commercial', 'teteDePont')->get()->keyBy('commercial_id');
        $commerciaux = Commercial::where('actif', true)->orderBy('nom')->get();
        $apk = public_path(self::APK);

        return view('admin.app-commerciaux', [
            'tdp' => $tdp,
            'commerciaux' => $commerciaux,
            'acces' => $acces,
            'apkUrl' => is_file($apk) ? route('app-sydraci') : null,
            'apkInfo' => is_file($apk) ? ['taille' => round(filesize($apk) / 1048576, 1), 'date' => date('d/m/Y', filemtime($apk))] : null,
            'smsPret' => OrangeSmsClient::estActif() && app(OrangeSmsClient::class)->estConfigure(),
            'smsDemandesActif' => $tdp ? DemandeSmsService::actifPour($tdp) : true,
            'smsDemandesNumero' => $tdp ? DemandeSmsService::numeroChoisi($tdp) : '',
            'smsDemandesCanal' => $tdp ? DemandeSmsService::canalPour($tdp) : 'puce',
        ]);
    }

    /** SMS à la tête de pont après chaque demande : marche/arrêt et numéro qui le reçoit (vide = numéro de la tête de pont). */
    public function smsDemandes(Request $request): RedirectResponse
    {
        $tdp = $this->tdp($request);
        abort_unless($tdp, 404, 'Aucune tête de pont sélectionnée.');
        $request->merge(['sms_numero' => CommercialMobileController::numero8((string) $request->input('sms_numero', ''))]);
        $d = $request->validate([
            'sms_actif' => ['nullable', 'boolean'],
            'sms_numero' => ['nullable', 'regex:/^[5-9]\d{7}$/'],
            'sms_canal' => ['nullable', 'in:' . implode(',', array_keys(DemandeSmsService::CANAUX))],
        ], ['sms_numero.*' => 'Numéro invalide : 8 chiffres commençant par 5, 6, 7, 8 ou 9 (ou laissez vide).']);
        $actif = $request->boolean('sms_actif');
        $canal = (string) ($d['sms_canal'] ?? DemandeSmsService::canalPour($tdp));
        $numero = (string) ($d['sms_numero'] ?? '');
        if ($numero === CommercialMobileController::numero8((string) $tdp->numero)) {
            $numero = ''; // même numéro que la tête de pont : rien à retenir
        }
        if ($actif && $numero === '' && strlen(CommercialMobileController::numero8((string) $tdp->numero)) !== 8) {
            return back()->withInput()->with('error', 'La tête de pont n’a pas de numéro de téléphone : indiquez le numéro qui doit recevoir les SMS.');
        }
        Parametre::ecrire('demandes_sms_actif_' . $tdp->id, $actif ? '1' : '0');
        Parametre::ecrire('demandes_sms_numero_' . $tdp->id, $numero);
        Parametre::ecrire('demandes_sms_canal_' . $tdp->id, $canal);
        $vers = $numero !== '' ? $numero : (string) $tdp->numero;
        $par = [
            'puce' => 'par la puce du commercial (Orange en secours)',
            'puce_seule' => 'par la puce du commercial uniquement (jamais par Orange)',
        ][$canal] ?? 'par l’API Orange';
        AuditLog::record($request->user(), 'demandes.sms', 'tete_de_pont', $tdp->id,
            $actif ? "SMS des demandes envoyé au {$vers} {$par} ({$tdp->label()})" : "SMS des demandes coupé ({$tdp->label()})", [], $tdp->id);
        return redirect()->route('admin.app-commerciaux')->with('success', $actif
            ? 'Un SMS sera envoyé au ' . trim(chunk_split($vers, 2, ' ')) . " à chaque demande, {$par}."
            : 'Plus de SMS à chaque demande : les demandes restent visibles dans l’onglet Demandes.');
    }

    /** Nouveau commercial saisi à la main (nom, numéro CI, numéro privé) : il reçoit aussitôt l'accès à l'application. */
    public function ajouter(Request $request): RedirectResponse
    {
        $tdp = $this->tdp($request);
        abort_unless($tdp, 404, 'Aucune tête de pont sélectionnée.');
        $d = $this->valider($request);
        if ($autre = Commercial::where('numero', $d['numero'])->first()) {
            return back()->withInput()->with('error', "Le numéro CI {$d['numero']} est déjà celui de {$autre->nom} : choisissez-le dans « Commercial déjà enregistré ».");
        }
        if ($autre = Commercial::avecNumeroPrive($d['telephone'])) {
            return back()->withInput()->with('error', "Le numéro privé {$d['telephone']} est déjà celui de {$autre->nom} : un numéro de connexion par commercial.");
        }
        $c = Commercial::create(['nom' => $d['nom'], 'numero' => $d['numero'], 'telephone' => $d['telephone'], 'actif' => true]);
        $acces = AccesMobile::create(['commercial_id' => $c->id, 'tete_de_pont_id' => $tdp->id, 'telephone' => $d['telephone'], 'actif' => true]);
        AuditLog::record($request->user(), 'commercial.save', 'commercial', $c->id, "Commercial {$c->nom} ajouté (CI {$c->numero}, privé {$d['telephone']})", [], $tdp->id);
        AuditLog::record($request->user(), 'mobile.acces', 'acces_mobile', $acces->id, "Accès à l'application mobile donné à {$c->nom} (numéro privé {$d['telephone']}, {$tdp->label()})", [], $tdp->id);
        return redirect()->route('admin.app-commerciaux')->with('success', $this->consigne($c->nom, $d['telephone'], 'ajouté.'));
    }

    /** Modifier un commercial (nom, numéro CI, numéro privé). Nouveau numéro privé = nouvelle activation par SMS. */
    public function modifier(Request $request, AccesMobile $acces): RedirectResponse
    {
        $this->verifierAcces($request, $acces);
        $c = $acces->commercial;
        abort_unless($c, 404);
        $d = $this->valider($request);
        if ($autre = Commercial::where('numero', $d['numero'])->where('id', '!=', $c->id)->first()) {
            return back()->with('error', "Le numéro CI {$d['numero']} est déjà celui de {$autre->nom}.");
        }
        if ($autre = Commercial::avecNumeroPrive($d['telephone'], $c->id)) {
            return back()->with('error', "Le numéro privé {$d['telephone']} est déjà celui de {$autre->nom} : un numéro de connexion par commercial.");
        }
        $ancienPrive = $c->numeroPrive();
        $c->fill(['nom' => $d['nom'], 'numero' => $d['numero'], 'telephone' => $d['telephone']])->save(); // l'accès suit (Commercial::booted)
        $change = $ancienPrive !== $d['telephone'];
        AuditLog::record($request->user(), 'commercial.save', 'commercial', $c->id, "Commercial {$c->nom} modifié (CI {$c->numero}, privé {$d['telephone']})" . ($change ? ' : nouvelle activation demandée' : ''), [], $acces->tete_de_pont_id);
        return redirect()->route('admin.app-commerciaux')->with('success', $change
            ? $this->consigne($c->nom, $d['telephone'], 'modifié : numéro privé changé, l\'ancien téléphone ne marche plus.')
            : "Commercial {$c->nom} modifié.");
    }

    /** Donner l'accès à un commercial déjà enregistré (Portefeuilles), avec son numéro privé. */
    public function store(Request $request): RedirectResponse
    {
        $tdp = $this->tdp($request);
        abort_unless($tdp, 404, 'Aucune tête de pont sélectionnée.');
        $request->merge(['telephone' => CommercialMobileController::numero8((string) $request->input('telephone', ''))]);
        $data = $request->validate([
            'commercial_id' => ['required', 'integer', Rule::exists('commerciaux', 'id')->where('actif', true)],
            'telephone' => ['required', 'regex:/^[5-9]\d{7}$/'],
        ], [
            'commercial_id.*' => 'Choisissez un commercial.',
            'telephone.*' => 'Numéro privé invalide : 8 chiffres commençant par 5, 6, 7, 8 ou 9.',
        ]);

        $existant = AccesMobile::with('teteDePont')->where('commercial_id', $data['commercial_id'])->first();
        if ($existant && $existant->tete_de_pont_id !== $tdp->id) {
            return back()->withInput()->with('error', "Ce commercial a déjà accès à l'application pour la tête de pont « {$existant->teteDePont?->nom} ». Retirez cet accès d'abord.");
        }
        if ($autre = Commercial::avecNumeroPrive($data['telephone'], (int) $data['commercial_id'])) {
            return back()->withInput()->with('error', "Le numéro {$data['telephone']} est déjà celui de {$autre->nom} : un numéro par commercial.");
        }

        $acces = $existant ?? AccesMobile::create(['commercial_id' => $data['commercial_id'], 'tete_de_pont_id' => $tdp->id, 'telephone' => $data['telephone'], 'actif' => true]);
        $acces->forceFill(['actif' => true])->save();
        $c = Commercial::findOrFail($data['commercial_id']);
        $c->fill(['telephone' => $data['telephone']])->save(); // numéro changé : l'accès suit et l'activation est à refaire
        AuditLog::record($request->user(), 'mobile.acces', 'acces_mobile', $acces->id, "Accès à l'application mobile donné à {$c->nom} (numéro privé {$data['telephone']}, {$tdp->label()})", [], $tdp->id);
        return redirect()->route('admin.app-commerciaux')->with('success', $this->consigne($c->nom, $data['telephone'], 'a l\'accès.'));
    }

    /**
     * Import d'une liste (collée depuis Excel ou lue d'un fichier) : une ligne par commercial,
     * « nom ; numéro CI ; numéro privé » dans n'importe quel ordre de colonnes (séparateur tabulation, ; ou ,).
     * Un seul numéro : c'est le numéro CI, et aussi celui de connexion si le commercial n'a pas déjà un numéro privé.
     * Commercial inconnu : créé (le nom est alors obligatoire). Accès déjà donné avec le même numéro : laissé tel quel
     * (réimporter la même liste ne demande pas de nouvelle activation).
     */
    public function importer(Request $request): RedirectResponse
    {
        $tdp = $this->tdp($request);
        abort_unless($tdp, 404, 'Aucune tête de pont sélectionnée.');
        $texte = (string) $request->validate(['lignes' => ['required', 'string', 'max:200000']], ['lignes.*' => 'Collez la liste des commerciaux (ou choisissez un fichier).'])['lignes'];

        $bilan = ['crees' => 0, 'acces' => 0, 'deja' => 0];
        $erreurs = [];
        $vus = [];
        foreach (preg_split('/\R/u', $texte) as $i => $ligne) {
            $ligne = trim($ligne);
            if ($ligne === '') {
                continue;
            }
            $cellules = array_values(array_filter(array_map('trim', preg_split('/\t|;|,(?!\d{3}\b)|\s{3,}/u', $ligne)), fn ($v) => $v !== ''));
            $numeros = [];
            $noms = [];
            foreach ($cellules as $cel) {
                $n = CommercialMobileController::numero8($cel);
                if (preg_match('/^[5-9]\d{7}$/', $n) && !preg_match('/\p{L}{2,}/u', $cel)) {
                    $numeros[] = $n;
                } elseif (preg_match('/\p{L}/u', $cel)) {
                    $noms[] = $cel;
                }
            }
            $no = 'Ligne ' . ($i + 1);
            if (!$numeros) {
                if ($i > 0 || !$noms) {
                    $erreurs[] = "{$no} : aucun numéro valide (8 chiffres commençant par 5 à 9).";
                }
                continue; // première ligne sans numéro : en-tête
            }
            $ci = $numeros[0];
            $nom = mb_substr(trim(implode(' ', $noms)), 0, 160);
            if (isset($vus[$ci])) {
                $erreurs[] = "{$no} : numéro CI {$ci} déjà présent ligne {$vus[$ci]}.";
                continue;
            }
            $vus[$ci] = $i + 1;

            $c = Commercial::where('numero', $ci)->first();
            $prive = $numeros[1] ?? ($c?->numeroPrive() ?: $ci);
            if (!$c && $nom === '') {
                $erreurs[] = "{$no} : {$ci} n'est pas un commercial enregistré, indiquez son nom.";
                continue;
            }
            if ($autre = Commercial::avecNumeroPrive($prive, $c?->id)) {
                $erreurs[] = "{$no} : le numéro privé {$prive} est déjà celui de {$autre->nom}.";
                continue;
            }
            $existant = $c ? AccesMobile::with('teteDePont')->where('commercial_id', $c->id)->first() : null;
            if ($existant && $existant->tete_de_pont_id !== $tdp->id) {
                $erreurs[] = "{$no} : {$c->nom} a déjà l'accès pour la tête de pont « {$existant->teteDePont?->nom} ».";
                continue;
            }
            if ($existant && $existant->actif && $c->numeroPrive() === $prive) {
                $bilan['deja']++;
                continue;
            }
            if (!$c) {
                $c = Commercial::create(['nom' => $nom, 'numero' => $ci, 'telephone' => $prive, 'actif' => true]);
                $bilan['crees']++;
                AuditLog::record($request->user(), 'commercial.save', 'commercial', $c->id, "Commercial {$c->nom} ajouté par import (CI {$ci}, privé {$prive})", [], $tdp->id);
            } else {
                $c->fill(['telephone' => $prive, 'actif' => true])->save(); // l'accès suit (Commercial::booted)
            }
            $acces = $existant ?? AccesMobile::create(['commercial_id' => $c->id, 'tete_de_pont_id' => $tdp->id, 'telephone' => $prive, 'actif' => true]);
            $acces->forceFill(['actif' => true])->save();
            $bilan['acces']++;
            AuditLog::record($request->user(), 'mobile.acces', 'acces_mobile', $acces->id, "Accès à l'application mobile donné à {$c->nom} par import (numéro privé {$prive}, {$tdp->label()})", [], $tdp->id);
        }

        $msg = "Import : {$bilan['acces']} commercial(aux) ont maintenant l'accès"
            . ($bilan['crees'] ? " (dont {$bilan['crees']} nouveau(x))" : '')
            . ($bilan['deja'] ? ", {$bilan['deja']} l'avai(en)t déjà" : '') . '.'
            . ($bilan['acces'] ? " Chacun installe l'application, tape son numéro privé, reçoit un code par SMS et choisit son code PIN." : '');
        $r = redirect()->route('admin.app-commerciaux');
        if ($erreurs) {
            $r->with('importErreurs', array_slice($erreurs, 0, 50))->withInput();
        }
        return $bilan['acces'] || $bilan['deja'] ? $r->with('success', $msg) : $r->with('error', 'Aucun commercial importé : corrigez les lignes ci-dessous.');
    }

    private function valider(Request $request): array
    {
        $request->merge([
            'numero' => CommercialMobileController::numero8((string) $request->input('numero', '')),
            'telephone' => CommercialMobileController::numero8((string) $request->input('telephone', '')),
            'nom' => trim((string) $request->input('nom', '')),
        ]);
        return $request->validate([
            'nom' => ['required', 'string', 'max:160'],
            'numero' => ['required', 'regex:/^[5-9]\d{7}$/'],
            'telephone' => ['required', 'regex:/^[5-9]\d{7}$/'],
        ], [
            'nom.*' => 'Indiquez le nom du commercial.',
            'numero.*' => 'Numéro CI invalide : 8 chiffres commençant par 5, 6, 7, 8 ou 9.',
            'telephone.*' => 'Numéro privé invalide : 8 chiffres commençant par 5, 6, 7, 8 ou 9.',
        ]);
    }

    private function consigne(string $nom, string $prive, string $quoi): string
    {
        return "Commercial {$nom} {$quoi} Il installe l'application, tape son numéro privé " . trim(chunk_split($prive, 2, ' '))
            . ', reçoit un code par SMS et choisit son code PIN.';
    }

    /** PIN oublié, application bloquée après 3 codes faux, téléphone perdu ou changé : nouvelle activation par SMS. */
    public function reinitialiser(Request $request, AccesMobile $acces): RedirectResponse
    {
        $this->verifierAcces($request, $acces);
        $acces->reinitialiser();
        $nom = $acces->commercial?->nom;
        AuditLog::record($request->user(), 'mobile.reinitialiser', 'acces_mobile', $acces->id, "Application mobile de {$nom} réinitialisée (nouvelle activation par SMS)", [], $acces->tete_de_pont_id);
        return redirect()->route('admin.app-commerciaux')->with('success',
            "Accès de {$nom} réinitialisé : il ouvre l'application, tape son numéro, reçoit un nouveau code par SMS et choisit un nouveau code PIN.");
    }

    public function destroy(Request $request, AccesMobile $acces): RedirectResponse
    {
        $this->verifierAcces($request, $acces);
        $nom = $acces->commercial?->nom;
        AuditLog::record($request->user(), 'mobile.retrait', 'acces_mobile', $acces->id, "Accès à l'application mobile retiré à {$nom}", [], $acces->tete_de_pont_id);
        $acces->delete(); // ses demandes sont conservées
        return redirect()->route('admin.app-commerciaux')->with('success', "Accès de {$nom} retiré : son téléphone ne peut plus envoyer de demandes.");
    }

    private function tdp(Request $request): ?TeteDePont
    {
        $user = $request->user();
        $tdp = Context::tdp($user);
        abort_if($tdp && !$user->canAccessTdp($tdp->id), 403);
        return $tdp;
    }

    private function verifierAcces(Request $request, AccesMobile $acces): void
    {
        $tdp = $this->tdp($request);
        abort_unless($tdp && $acces->tete_de_pont_id === $tdp->id, 404);
    }
}
