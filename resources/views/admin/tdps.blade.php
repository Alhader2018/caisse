@extends('layouts.app')
@section('title', 'Têtes de pont')
@section('content')
<div class="page-head"><div><h1>Têtes de pont</h1><p>Le numéro SIM permet de détecter une erreur quand il est saisi à la place d'un PDV.</p></div></div>

<form method="post" action="{{ $editing ? route('admin.tdps.update', $editing) : route('admin.tdps.store') }}" class="card stack">
    @csrf
    @if ($editing) @method('PUT') @endif
    <h2>{{ $editing ? "Modifier {$editing->nom}" : 'Nouvelle tête de pont' }}</h2>
    <div class="grid-4">
        <div class="field"><label for="code">Code</label><input id="code" name="code" required maxlength="40" value="{{ old('code', $editing?->code) }}" placeholder="TDP-01"></div>
        <div class="field"><label for="nom">Nom</label><input id="nom" name="nom" required maxlength="120" value="{{ old('nom', $editing?->nom) }}"></div>
        <div class="field"><label for="numero">N° SIM (8 chiffres)</label><input id="numero" name="numero" inputmode="numeric" maxlength="8" value="{{ old('numero', $editing?->numero) }}"></div>
        <div class="field"><label for="sheet_name">Onglet du fichier opérateur</label><input id="sheet_name" name="sheet_name" maxlength="120" value="{{ old('sheet_name', $editing?->sheet_name) }}" placeholder="= code si vide"></div>
    </div>
    <input type="hidden" name="actif" value="0">
    <label class="check"><input type="checkbox" name="actif" value="1" @checked(old('actif', $editing?->actif ?? true))> Active</label>
    <div class="row"><button class="btn btn-primary" type="submit">{{ $editing ? 'Enregistrer' : 'Créer' }}</button>@if ($editing)<a class="btn" href="{{ route('admin.tdps') }}">Annuler</a>@endif</div>
</form>

<div class="table-wrap">
    <table>
        <thead><tr><th>Code</th><th>Nom</th><th>N° SIM</th><th>Onglet opérateur</th><th>État</th><th class="actions">Action</th></tr></thead>
        <tbody>
        @forelse ($tdps as $t)
            <tr>
                <td><strong>{{ $t->code }}</strong></td><td>{{ $t->nom }}</td><td>{{ $t->numero ? fpdv($t->numero) : '—' }}</td><td>{{ $t->sheet_name }}</td>
                <td><span class="badge {{ $t->actif ? 'badge-ok' : 'badge-muted' }}">{{ $t->actif ? 'Active' : 'Inactive' }}</span></td>
                <td class="actions"><a class="link-btn" href="{{ route('admin.tdps', ['edit' => $t->id]) }}">Modifier</a></td>
            </tr>
        @empty
            <tr><td colspan="6" class="empty">Aucune tête de pont. Créez la première ci-dessus.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
@endsection
