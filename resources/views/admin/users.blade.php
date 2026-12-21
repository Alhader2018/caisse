@extends('layouts.app')
@section('title', 'Utilisateurs')
@section('content')
<section class="tab-panel">
    @include('partials.settings-tabs')

    <form method="post" action="{{ $editing ? route('admin.users.update', $editing) : route('admin.users.store') }}" style="margin-bottom:14px">
        @csrf
        @if ($editing) @method('PUT') @endif
        <div class="form-grid-2">
            <div class="field"><label for="uUsername">Identifiant (sans espace)</label><input id="uUsername" name="username" type="text" placeholder="ex. mamadou.diallo" required maxlength="64" autocapitalize="none" value="{{ old('username', $editing?->username) }}"></div>
            <div class="field"><label for="uNom">Nom complet</label><input id="uNom" name="nom" type="text" placeholder="Ex. Mamadou Diallo" required maxlength="120" value="{{ old('nom', $editing?->nom) }}"></div>
            <div class="field">
                <label for="uRole">Rôle</label>
                <select id="uRole" name="role">
                    @foreach (['agent_saisie' => 'Agent de saisie (saisie uniquement)', 'commercial' => 'Commercial (saisit depuis son téléphone, la tête de pont valide)', 'tete_de_pont' => 'Tête de pont (validation & caisse)', 'consulter' => 'Consultation (lecture & export uniquement)', 'admin' => 'Administrateur (accès complet)'] as $k => $l)
                        <option value="{{ $k }}" @selected(old('role', $editing?->role ?? 'agent_saisie') === $k)>{{ $l }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label for="userTdpSelect">Tête de pont affectée</label>
                <select id="userTdpSelect" name="tete_de_pont_id">
                    <option value="">— Toutes (Admin / Consultation) —</option>
                    @foreach ($tdps as $t)<option value="{{ $t->id }}" @selected((int) old('tete_de_pont_id', $editing?->tete_de_pont_id) === $t->id)>{{ $t->label() }}</option>@endforeach
                </select>
            </div>
            <div class="field" id="uCommercialWrap">
                <label for="uCommercial">Fiche commercial (rôle Commercial)</label>
                <select id="uCommercial" name="commercial_id">
                    <option value="">— Aucune —</option>
                    @foreach ($commerciaux as $c)<option value="{{ $c->id }}" @selected((int) old('commercial_id', $editing?->commercial_id) === $c->id)>{{ $c->label() }}</option>@endforeach
                </select>
                <span class="hint" style="margin:2px 0 0">Ses PDV (Portefeuilles) lui sont proposés en un appui sur son écran de saisie.</span>
            </div>
            <div class="field"><label for="uPassword">Mot de passe</label><input id="uPassword" name="password" type="password" autocomplete="new-password" minlength="8" placeholder="{{ $editing ? 'Laisser vide pour ne pas changer' : '8 caractères minimum' }}" @required(!$editing)></div>
        </div>
        <div class="form-actions">
            <input type="hidden" name="actif" value="0">
            <label class="checkbox-row"><input type="checkbox" name="actif" value="1" @checked(old('actif', $editing?->actif ?? true))> Compte actif</label>
            <button type="submit" class="btn btn-primary btn-sm">Enregistrer</button>
            <a class="btn btn-sm" href="{{ route('admin.users') }}">Nouveau</a>
        </div>
    </form>

    <div class="table-wrap">
        <table>
            <thead><tr><th>Identifiant</th><th>Nom</th><th>Rôle / TDP</th><th style="text-align:right">Statut</th></tr></thead>
            <tbody>
            @foreach ($users as $u)
                <tr>
                    <td><strong>{{ $u->username }}</strong></td>
                    <td>{{ $u->nom }}</td>
                    <td>{{ $u->roleLabel() }}<span class="cell-sub">{{ $u->teteDePont?->nom ?? 'Toutes les têtes de pont' }}@if ($u->commercial) · {{ $u->commercial->nom }}@endif</span></td>
                    <td class="cell-actions">
                        <span class="badge {{ $u->actif ? 'badge-ok' : 'badge-muted' }}">{{ $u->actif ? 'Actif' : 'Désactivé' }}</span>
                        <a class="btn-link" href="{{ route('admin.users', ['edit' => $u->id]) }}">Modifier</a>
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</section>
<script>
(function () {
  var role = document.getElementById('uRole'), wrap = document.getElementById('uCommercialWrap');
  function maj() { wrap.style.display = role.value === 'commercial' ? '' : 'none'; }
  role.addEventListener('change', maj); maj();
})();
</script>
@endsection
