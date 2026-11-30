@extends('layouts.app')
@section('title', 'Données de formation')
@section('content')
<section class="tab-panel">
    @include('partials.settings-tabs')

    <div class="backup-status is-late">
        <div>
            <strong>⚠ Suppression définitive des données de formation</strong>
            <span>À faire une seule fois, juste avant le passage en réel : toutes les saisies faites pendant la formation et les essais, sur toutes les têtes de pont, seront effacées. @if (app()->environment('production'))Vous êtes sur le serveur de production : ce sont les vraies données de l'application. @endif</span>
        </div>
    </div>

    <div class="table-wrap" style="max-width:720px">
        <table>
            <thead><tr><th>Sera supprimé (toutes les têtes de pont)</th><th class="num">Nombre</th></tr></thead>
            <tbody>
                <tr><td>Opérations (y compris annulées et supprimées, transferts)</td><td class="num">{{ number_format($comptes['operations'], 0, ',', ' ') }}</td></tr>
                <tr><td>Sessions de caisse (ouvertures, clôtures, écarts)</td><td class="num">{{ number_format($comptes['sessions'], 0, ',', ' ') }}</td></tr>
                <tr><td>Réclamations</td><td class="num">{{ number_format($comptes['reclamations'], 0, ',', ' ') }}</td></tr>
                <tr><td>SMS de l'opérateur relayés par les téléphones (onglet « SMS reçus »)</td><td class="num">{{ number_format($comptes['sms'], 0, ',', ' ') }}</td></tr>
                <tr><td>PDV créés automatiquement à la saisie (numéro seul, sans responsable, téléphone, notes ni commercial)</td><td class="num">{{ number_format($comptes['pdvs_vides'], 0, ',', ' ') }}</td></tr>
                <tr><td>Journal d'audit (Traces) — seule l'entrée « purge effectuée » sera gardée</td><td class="num">{{ number_format($comptes['audit'], 0, ',', ' ') }}</td></tr>
            </tbody>
        </table>
    </div>

    <div class="ticket-help">
        <strong>Conservé</strong>
        <ul>
            <li>Comptes utilisateurs et mots de passe, têtes de pont et leurs réglages (ticket de caisse…).</li>
            <li>Annuaire PDV renseigné (responsable, téléphone, notes ou commercial), commerciaux et portefeuilles.</li>
            <li>Les fichiers de sauvegarde : une <strong>sauvegarde complète de la base est faite automatiquement juste avant</strong> la suppression (onglet Sauvegardes). Si elle échoue, rien n'est supprimé.</li>
        </ul>
    </div>

    <form method="post" action="{{ route('admin.formation.purge') }}" style="margin-top:18px;max-width:720px"
          onsubmit="if(!confirm('Supprimer définitivement toutes les données de formation ? Cette action est irréversible (hors restauration de la sauvegarde).')){return false;}this.querySelector('button').disabled=true;this.querySelector('button').textContent='Sauvegarde puis suppression en cours…'">
        @csrf
        @if ($errors->any())
            <div class="backup-status is-late" style="padding:8px 12px"><div>@foreach ($errors->all() as $e)<span style="display:block">{{ $e }}</span>@endforeach</div></div>
        @endif
        <div class="form-grid-2">
            <div class="field">
                <label for="fConfirmation">Tapez <strong>{{ $mot }}</strong> pour confirmer</label>
                <input id="fConfirmation" name="confirmation" type="text" required autocomplete="off" autocapitalize="characters" placeholder="{{ $mot }}">
            </div>
            <div class="field">
                <label for="fPassword">Votre mot de passe</label>
                <input id="fPassword" name="password" type="password" required autocomplete="current-password">
            </div>
        </div>
        <div class="form-actions">
            <button type="submit" class="btn btn-danger btn-sm">Sauvegarder puis supprimer les données de formation</button>
        </div>
    </form>
</section>
@endsection
