<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\RelaisTelephone;
use App\Models\TeteDePont;
use App\Support\Context;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Paramètres › Relais SMS : téléphones qui transmettent à la caisse les SMS de l'opérateur
 * reçus par la tête de pont. Admin (tête de pont choisie en haut) ou tête de pont (la sienne).
 *
 * À l'ajout (ou au renouvellement), un fichier de configuration est proposé au téléchargement :
 * il contient l'adresse et le jeton, à importer dans l'application. Le jeton n'est écrit nulle part
 * en clair côté caisse (ni base, ni session) : seule son empreinte est gardée.
 */
class RelaisController extends Controller
{
    public function index(Request $request, ?array $nouveau = null): View
    {
        $tdp = $this->tdp($request);
        $telephones = $tdp ? $tdp->relaisTelephones()->orderBy('nom')->get() : collect();
        $editing = $request->filled('edit') ? $telephones->firstWhere('id', (int) $request->query('edit')) : null;
        $apk = public_path('telechargements/RelaisSMS.apk');

        return view('admin.relais', [
            'tdp' => $tdp,
            'telephones' => $telephones,
            'editing' => $editing,
            'nouveau' => $nouveau,
            'expediteursParDefaut' => $telephones->first()?->expediteurs
                ?? implode("\n", RelaisTelephone::normaliserExpediteurs((string) config('services.sms_relais.expediteurs'))),
            'apkUrl' => is_file($apk) ? asset('telechargements/RelaisSMS.apk') . '?v=' . filemtime($apk) : null,
        ]);
    }

    public function store(Request $request): View
    {
        $tdp = $this->tdp($request);
        abort_unless($tdp, 404, 'Aucune tête de pont sélectionnée.');
        $data = $this->valider($request);

        $telephone = new RelaisTelephone(['tete_de_pont_id' => $tdp->id] + $data);
        $jeton = $telephone->genererJeton();

        AuditLog::record($request->user(), 'relais.ajout', 'relais_telephone', $telephone->id, "Ajout du téléphone Relais SMS « {$telephone->nom} » ({$tdp->label()})", [], $tdp->id);
        return $this->index($request, $this->donneesFichier($telephone, $jeton, false));
    }

    public function update(Request $request, RelaisTelephone $telephone)
    {
        $this->autoriser($request, $telephone);
        $telephone->update($this->valider($request));
        AuditLog::record($request->user(), 'relais.modif', 'relais_telephone', $telephone->id, "Modification du téléphone Relais SMS « {$telephone->nom} »", [], $telephone->tete_de_pont_id);
        return redirect()->route('admin.relais')->with('success', "Téléphone « {$telephone->nom} » mis à jour : il appliquera les changements dans les 15 minutes.");
    }

    /** Nouveau fichier de configuration (fichier perdu, téléphone remplacé) : l'ancien jeton cesse de fonctionner. */
    public function fichier(Request $request, RelaisTelephone $telephone): View
    {
        $this->autoriser($request, $telephone);
        $jeton = $telephone->genererJeton();
        AuditLog::record($request->user(), 'relais.fichier', 'relais_telephone', $telephone->id, "Nouveau fichier de configuration pour « {$telephone->nom} » (ancien jeton désactivé)", [], $telephone->tete_de_pont_id);
        return $this->index($request, $this->donneesFichier($telephone, $jeton, true));
    }

    public function destroy(Request $request, RelaisTelephone $telephone)
    {
        $this->autoriser($request, $telephone);
        $nom = $telephone->nom;
        AuditLog::record($request->user(), 'relais.retrait', 'relais_telephone', $telephone->id, "Retrait du téléphone Relais SMS « {$nom} » : il ne peut plus envoyer de SMS", [], $telephone->tete_de_pont_id);
        $telephone->delete(); // les SMS déjà reçus sont conservés
        return redirect()->route('admin.relais')->with('success', "Téléphone « {$nom} » retiré : il ne peut plus envoyer de SMS à la caisse.");
    }

    private function tdp(Request $request): ?TeteDePont
    {
        $user = $request->user();
        $tdp = Context::tdp($user);
        abort_if($tdp && !$user->canAccessTdp($tdp->id), 403);
        return $tdp;
    }

    private function autoriser(Request $request, RelaisTelephone $telephone): void
    {
        $tdp = $this->tdp($request);
        abort_unless($tdp && $telephone->tete_de_pont_id === $tdp->id, 404);
    }

    private function valider(Request $request): array
    {
        $data = $request->validate([
            'nom' => ['required', 'string', 'max:100'],
            'expediteurs' => ['nullable', 'string', 'max:1000'],
        ], [
            'nom.required' => 'Donnez un nom au téléphone (ex. « Tecno de Awa »).',
        ]);
        $liste = RelaisTelephone::normaliserExpediteurs((string) ($data['expediteurs'] ?? ''));
        return ['nom' => trim($data['nom']), 'expediteurs' => $liste ? implode("\n", $liste) : null];
    }

    private function donneesFichier(RelaisTelephone $telephone, string $jeton, bool $remplace): array
    {
        $telephone->loadMissing('teteDePont');
        return [
            'telephone' => $telephone,
            'remplace' => $remplace,
            'jeton' => $jeton,
            'url' => url('/api/sms-relais'),
            'nomFichier' => 'relais-sms-' . Str::slug($telephone->teteDePont?->nom . '-' . $telephone->nom) . '.json',
            'contenu' => json_encode($telephone->configuration($jeton), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ];
    }
}
