@extends('layouts.app')
@section('title', 'Relais SMS')
@section('content')
@php
    $fmt = fn ($d) => $d ? $d->locale('fr')->diffForHumans() : 'jamais';
@endphp
<style>
    .relais-etapes { margin:0; padding-left:20px; line-height:1.6; }
    .relais-etapes li { margin-bottom:4px; }
    .relais-fichier { border:2px solid var(--primary); background:var(--primary-soft); border-radius:var(--radius-sm); padding:14px 16px; margin-bottom:16px; }
    .relais-fichier code { word-break:break-all; }
</style>
<section class="tab-panel">
    @include('partials.settings-tabs')

    @if (!$tdp)
        <p class="hint">Choisissez d'abord une tête de pont dans la barre du haut.</p>
    @else

    @if ($nouveau)
        <div class="relais-fichier no-print" role="status">
            <strong style="font-size:16px">
                {{ $nouveau['remplace'] ? 'Nouveau fichier de configuration' : 'Téléphone ajouté' }} : « {{ $nouveau['telephone']->nom }} »
            </strong>
            @if ($nouveau['remplace'])
                <p style="margin:6px 0;color:var(--danger)">L'ancien fichier ne fonctionne plus : importez ce nouveau fichier dans le téléphone.</p>
            @endif
            <p style="margin:6px 0">
                Téléchargez le fichier ci-dessous, envoyez-le sur le téléphone (WhatsApp, câble USB, e-mail…),
                puis dans l'application <strong>Relais SMS</strong> touchez <strong>« Importer un fichier de configuration »</strong>
                (ou ouvrez directement le fichier reçu avec Relais SMS).
                <strong>Ce fichier ne sera plus proposé</strong> et il contient la clé d'accès du téléphone : supprimez-le une fois importé.
            </p>
            <a id="lienFichierRelais" class="btn btn-primary" download="{{ $nouveau['nomFichier'] }}"
               href="data:application/json;base64,{{ base64_encode($nouveau['contenu']) }}">Télécharger le fichier de configuration</a>
            <details style="margin-top:10px">
                <summary>Saisie manuelle (sans fichier)</summary>
                <p style="margin:6px 0">Adresse : <code>{{ $nouveau['url'] }}</code></p>
                <p style="margin:6px 0">Jeton : <code id="jetonRelais">{{ $nouveau['jeton'] }}</code>
                    <button type="button" class="btn btn-sm" onclick="navigator.clipboard && navigator.clipboard.writeText(document.getElementById('jetonRelais').textContent).then(function () { window.showToast('Jeton copié.'); })">Copier</button></p>
            </details>
        </div>
    @endif

    @php $nbIgnores = $telephones->sum(fn ($t) => count($t->ignoresEnAttente())); @endphp
    @if ($nbIgnores > 0)
        <div class="flash flash-error no-print" role="alert" style="display:block">
            <strong>Des SMS sont ignorés par le filtre des téléphones</strong>
            {{ $nbIgnores }} expéditeur{{ $nbIgnores > 1 ? 's' : '' }} non autorisé{{ $nbIgnores > 1 ? 's' : '' }} (voir le tableau ci-dessous).
            S'il s'agit de l'opérateur Mobile Money, cliquez sur <strong>Autoriser</strong> : le téléphone l'appliquera dans les 15 minutes
            et renverra les SMS de cet expéditeur des dernières 24 heures (si la permission « Lire les SMS » est accordée dans l'application).
        </div>
    @endif

    <div class="session-action-card" style="margin-bottom:16px">
        <h3 style="margin:0 0 8px">Comment installer un téléphone relais ({{ $tdp->nom }})</h3>
        <ol class="relais-etapes">
            <li>
                Installez l'application <strong>Relais SMS</strong> sur le téléphone qui reçoit les SMS Mobile Money
                @if ($apkUrl)
                    : <a href="{{ $apkUrl }}">télécharger l'application (APK)</a>, à ouvrir depuis le téléphone.
                @else
                    (fichier APK fourni par l'administrateur).
                @endif
                Si Google Play Protect bloque l'installation : « Plus de détails › Installer quand même ».
            </li>
            <li>Ouvrez l'application une première fois et <strong>autorisez la réception des SMS</strong>.</li>
            <li>Ci-dessous, <strong>ajoutez le téléphone</strong> : un fichier de configuration est proposé au téléchargement.</li>
            <li>Envoyez ce fichier sur le téléphone, puis dans l'application : <strong>« Importer un fichier de configuration »</strong>.</li>
            <li>Touchez <strong>« Envoyer un SMS de test à la caisse »</strong> : il doit apparaître dans l'onglet <a href="{{ route('sms') }}">SMS reçus</a>.</li>
            <li>Touchez <strong>« Ne pas mettre l'application en veille »</strong> et autorisez le démarrage automatique si le téléphone le propose.</li>
        </ol>
        <p class="hint" style="margin:8px 0 0">Le nom du téléphone et un éventuel filtre d'expéditeurs se modifient ici : le téléphone applique les changements tout seul dans les 15 minutes. Un téléphone perdu ou remplacé : <strong>Retirer</strong> (il ne peut plus rien envoyer).</p>
    </div>

    <form method="post" action="{{ $editing ? route('admin.relais.update', $editing) : route('admin.relais.store') }}" style="margin-bottom:16px" class="no-print">
        @csrf
        @if ($editing) @method('PUT') @endif
        <h3 style="margin:0 0 8px">{{ $editing ? 'Modifier « ' . $editing->nom . ' »' : 'Ajouter un téléphone' }}</h3>
        <div class="form-grid-2">
            <div class="field">
                <label for="relaisNom">Nom du téléphone</label>
                <input id="relaisNom" name="nom" type="text" required maxlength="100" placeholder="Ex. Tecno de Awa" value="{{ old('nom', $editing?->nom) }}">
            </div>
            <div class="field">
                <label for="relaisExp">Autres expéditeurs à accepter (un par ligne)</label>
                <textarea id="relaisExp" name="expediteurs" rows="2" maxlength="1000" placeholder="Ex. OrangeMoney (nom de l'opérateur Mobile Money)">{{ old('expediteurs', $editing ? $editing->expediteurs : $expediteursParDefaut) }}</textarea>
            </div>
        </div>
        <p class="hint" style="margin:4px 0 8px">
            Acceptés automatiquement : les numéros de tous les <strong>PDV, commerciaux et têtes de pont</strong> enregistrés dans la caisse
            ({{ number_format($nbNumerosConnus, 0, ',', ' ') }} numéros, mis à jour tout seuls).
            Ajoutez ici le <strong>nom de l'opérateur Mobile Money</strong> (ex. OrangeMoney) et tout autre numéro à accepter.
            Un expéditeur nommé non accepté est signalé ci-dessous avec un bouton « Autoriser ».
        </p>
        <input type="hidden" name="tous_les_sms" value="0">
        <label class="checkbox-row" style="margin-bottom:8px"><input type="checkbox" name="tous_les_sms" value="1" @checked(old('tous_les_sms', $editing?->tous_les_sms))> Transmettre <strong>tous</strong> les SMS reçus par ce téléphone (aucun filtre, y compris les SMS personnels)</label>
        <div class="form-actions">
            <button type="submit" class="btn btn-primary btn-sm">{{ $editing ? 'Enregistrer' : 'Ajouter et télécharger le fichier' }}</button>
            @if ($editing)<a class="btn btn-sm" href="{{ route('admin.relais') }}">Annuler</a>@endif
        </div>
    </form>

    <div class="table-wrap">
        <table>
            <thead><tr><th>Téléphone</th><th>Expéditeurs autorisés</th><th>Dernier contact</th><th style="text-align:right">Actions</th></tr></thead>
            <tbody>
            @forelse ($telephones as $t)
                <tr>
                    <td><strong>{{ $t->nom }}</strong><span class="cell-sub">Ajouté le {{ $t->created_at?->format('d/m/Y') }}</span></td>
                    <td>
                        @if ($t->tous_les_sms)
                            <strong>Tous les SMS</strong> (aucun filtre)
                        @else
                            Numéros PDV, commerciaux et têtes de pont{{ $t->listeExpediteurs() ? ' + ' . implode(', ', $t->listeExpediteurs()) : '' }}
                        @endif
                        @foreach ($t->ignoresEnAttente() as $ig)
                            <form method="post" action="{{ route('admin.relais.autoriser', $t) }}" class="no-print"
                                  style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin-top:6px;padding:6px 8px;border-radius:6px;background:var(--danger-soft);color:var(--danger)">
                                @csrf
                                <input type="hidden" name="expediteur" value="{{ $ig['expediteur'] }}">
                                <span><strong>« {{ $ig['expediteur'] }} »</strong> ignoré : {{ $ig['nombre'] }} SMS @if (!empty($ig['dernier'])), dernier le {{ \Illuminate\Support\Carbon::parse($ig['dernier'])->format('d/m H:i') }}@endif</span>
                                <button type="submit" class="btn btn-sm btn-primary">Autoriser</button>
                            </form>
                        @endforeach
                    </td>
                    <td>
                        <span class="badge {{ $t->enRetard() ? 'badge-danger' : 'badge-ok' }}">{{ $t->dernier_contact_le ? ($t->enRetard() ? 'Injoignable' : 'En ligne') : 'Jamais connecté' }}</span>
                        <span class="cell-sub" title="{{ $t->dernier_contact_le?->format('d/m/Y H:i:s') }}">{{ $fmt($t->dernier_contact_le) }}</span>
                    </td>
                    <td class="cell-actions">
                        <a class="btn-link" href="{{ route('admin.relais', ['edit' => $t->id]) }}">Modifier</a>
                        <form method="post" action="{{ route('admin.relais.fichier', $t) }}" class="inline-form"
                              onsubmit="return confirm('Créer un nouveau fichier de configuration pour « {{ addslashes($t->nom) }} » ? L\'ancien fichier cessera de fonctionner : il faudra importer le nouveau dans le téléphone.')">
                            @csrf<button type="submit" class="btn-link">Nouveau fichier</button>
                        </form>
                        <form method="post" action="{{ route('admin.relais.destroy', $t) }}" class="inline-form"
                              onsubmit="return confirm('Retirer « {{ addslashes($t->nom) }} » ? Ce téléphone ne pourra plus envoyer de SMS à la caisse. Les SMS déjà reçus sont conservés.')">
                            @csrf @method('DELETE')<button type="submit" class="btn-link danger">Retirer</button>
                        </form>
                    </td>
                </tr>
            @empty
                <tr><td colspan="4" class="empty-cell">Aucun téléphone relais pour {{ $tdp->nom }}. Ajoutez-en un ci-dessus.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @endif
</section>
@if ($nouveau)
@push('scripts')
<script>
  // Téléchargement proposé automatiquement (le bouton reste disponible si le navigateur le bloque)
  setTimeout(function () { var a = document.getElementById('lienFichierRelais'); if (a) a.click(); }, 400);
</script>
@endpush
@endif
@endsection
