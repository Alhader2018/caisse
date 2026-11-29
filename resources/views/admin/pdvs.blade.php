@extends('layouts.app')
@section('title', 'Annuaire PDV')
@section('content')
<div class="page-head"><div><h1>Annuaire des PDV</h1><p>{{ $total }} PDV enregistrés. Un PDV saisi pour la première fois est ajouté automatiquement.</p></div></div>

<div class="grid-2">
    <form method="post" action="{{ route('admin.pdvs.store') }}" class="card stack">
        @csrf
        <h2>{{ $editing ? 'Modifier le PDV ' . fpdv($editing->numero) : 'Ajouter ou modifier un PDV' }}</h2>
        <div class="grid-2">
            <div class="field"><label for="numero">N° PDV (8 chiffres)</label><input id="numero" name="numero" inputmode="numeric" required value="{{ old('numero', $editing?->numero) }}" @readonly($editing)></div>
            <div class="field"><label for="responsable">Responsable</label><input id="responsable" name="responsable" maxlength="160" value="{{ old('responsable', $editing?->responsable) }}"></div>
        </div>
        <div class="grid-2">
            <div class="field"><label for="telephone">Téléphone</label><input id="telephone" name="telephone" maxlength="40" value="{{ old('telephone', $editing?->telephone) }}"></div>
            <div class="field"><label for="notes">Notes</label><input id="notes" name="notes" maxlength="1000" value="{{ old('notes', $editing?->notes) }}"></div>
        </div>
        <input type="hidden" name="actif" value="0">
        <label class="check"><input type="checkbox" name="actif" value="1" @checked(old('actif', $editing?->actif ?? true))> Actif</label>
        <div class="row"><button class="btn btn-primary" type="submit">Enregistrer</button>@if ($editing)<a class="btn" href="{{ route('admin.pdvs') }}">Annuler</a>@endif</div>
    </form>

    <div class="card stack">
        <h2>Importer depuis Excel / CSV</h2>
        <p class="small muted">Colonnes reconnues : n° PDV (8 chiffres), responsable / nom, téléphone. Le fichier est lu sur cet appareil ; seules les lignes valides sont envoyées. Un champ vide n'écrase pas une valeur existante.</p>
        <input type="file" id="pdvImport" accept=".xlsx,.csv,text/csv">
        <p id="pdvImportResult" class="small" role="status"></p>
    </div>
</div>

<form class="card filters" method="get" action="{{ route('admin.pdvs') }}">
    <div class="field grow"><label for="q">Recherche</label><input id="q" name="q" value="{{ $q }}" placeholder="N° PDV, responsable, téléphone…"></div>
    <button class="btn" type="submit">Rechercher</button>
</form>

<div class="table-wrap">
    <table>
        <thead><tr><th>N° PDV</th><th>Responsable</th><th>Téléphone</th><th>Notes</th><th>État</th><th class="actions">Action</th></tr></thead>
        <tbody>
        @forelse ($pdvs as $p)
            <tr>
                <td><strong>{{ fpdv($p->numero) }}</strong></td><td>{{ $p->responsable ?: '—' }}</td><td>{{ $p->telephone ?: '—' }}</td><td class="small">{{ $p->notes }}</td>
                <td><span class="badge {{ $p->actif ? 'badge-ok' : 'badge-muted' }}">{{ $p->actif ? 'Actif' : 'Inactif' }}</span></td>
                <td class="actions"><a class="link-btn" href="{{ route('admin.pdvs', ['edit' => $p->numero, 'q' => $q]) }}">Modifier</a></td>
            </tr>
        @empty
            <tr><td colspan="6" class="empty">Aucun PDV.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
{{ $pdvs->links() }}
@endsection

@push('scripts')
<script>window.PDV_IMPORT_URL = @json(route('admin.pdvs.import'));</script>
<script type="module" src="{{ asset('js/pdv-import.js') }}?v=1"></script>
@endpush
