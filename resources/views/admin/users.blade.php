@extends('layouts.app')
@section('title', 'Utilisateurs')
@section('content')
<div class="page-head"><div><h1>Utilisateurs</h1><p>Les comptes tête de pont et agent de saisie sont rattachés à une seule tête de pont.</p></div></div>

<form method="post" action="{{ $editing ? route('admin.users.update', $editing) : route('admin.users.store') }}" class="card stack">
    @csrf
    @if ($editing) @method('PUT') @endif
    <h2>{{ $editing ? "Modifier « {$editing->username} »" : 'Nouveau compte' }}</h2>
    <div class="grid-3">
        <div class="field"><label for="username">Identifiant</label><input id="username" name="username" required maxlength="64" autocapitalize="none" value="{{ old('username', $editing?->username) }}" placeholder="ex. agent.marche"></div>
        <div class="field"><label for="nom">Nom complet</label><input id="nom" name="nom" required maxlength="120" value="{{ old('nom', $editing?->nom) }}"></div>
        <div class="field"><label for="password">{{ $editing ? 'Nouveau mot de passe (laisser vide pour garder)' : 'Mot de passe (8 caractères min.)' }}</label>
            <input id="password" name="password" type="password" autocomplete="new-password" minlength="8" @required(!$editing)></div>
    </div>
    <div class="grid-3">
        <div class="field"><label for="role">Profil</label>
            <select id="role" name="role">@foreach ($roles as $k => $l)<option value="{{ $k }}" @selected(old('role', $editing?->role ?? 'agent_saisie') === $k)>{{ $l }}</option>@endforeach</select></div>
        <div class="field"><label for="tete_de_pont_id">Tête de pont (tête de pont / agent)</label>
            <select id="tete_de_pont_id" name="tete_de_pont_id"><option value="">—</option>@foreach ($tdps as $t)<option value="{{ $t->id }}" @selected((int) old('tete_de_pont_id', $editing?->tete_de_pont_id) === $t->id)>{{ $t->label() }}</option>@endforeach</select></div>
        <div class="field" style="align-self:end">
            <input type="hidden" name="actif" value="0">
            <label class="check"><input type="checkbox" name="actif" value="1" @checked(old('actif', $editing?->actif ?? true))> Compte actif</label>
        </div>
    </div>
    <div class="row"><button class="btn btn-primary" type="submit">{{ $editing ? 'Enregistrer' : 'Créer le compte' }}</button>@if ($editing)<a class="btn" href="{{ route('admin.users') }}">Annuler</a>@endif</div>
</form>

<div class="table-wrap">
    <table>
        <thead><tr><th>Identifiant</th><th>Nom</th><th>Profil</th><th>Tête de pont</th><th>État</th><th class="actions">Action</th></tr></thead>
        <tbody>
        @foreach ($users as $u)
            <tr>
                <td><strong>{{ $u->username }}</strong></td><td>{{ $u->nom }}</td><td>{{ $u->roleLabel() }}</td><td>{{ $u->teteDePont?->nom ?? '—' }}</td>
                <td><span class="badge {{ $u->actif ? 'badge-ok' : 'badge-muted' }}">{{ $u->actif ? 'Actif' : 'Désactivé' }}</span></td>
                <td class="actions"><a class="link-btn" href="{{ route('admin.users', ['edit' => $u->id]) }}">Modifier</a></td>
            </tr>
        @endforeach
        </tbody>
    </table>
</div>
@endsection
