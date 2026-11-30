@extends('layouts.app')
@section('title', 'Têtes de pont')
@section('content')
<section class="tab-panel">
    @include('partials.settings-tabs')

    <form method="post" action="{{ $editing ? route('admin.tdps.update', $editing) : route('admin.tdps.store') }}" style="margin-bottom:16px">
        @csrf
        @if ($editing) @method('PUT') @endif
        <div class="form-grid-2">
            <div class="field"><label for="tdpCode">Code</label><input id="tdpCode" name="code" type="text" placeholder="Ex. TDP-01" required maxlength="40" value="{{ old('code', $editing?->code) }}"></div>
            <div class="field"><label for="tdpNom">Nom</label><input id="tdpNom" name="nom" type="text" placeholder="Ex. Grand Marché Bamako" required maxlength="120" value="{{ old('nom', $editing?->nom) }}"></div>
            <div class="field"><label for="tdpNumero">Numéro SIM tête de pont (8 chiffres)</label><input id="tdpNumero" name="numero" type="text" inputmode="numeric" maxlength="8" placeholder="Ex. 77989926" value="{{ old('numero', $editing?->numero) }}"></div>
            <div class="field"><label for="tdpSheet">Nom de l'onglet Excel (.xlsx)</label><input id="tdpSheet" name="sheet_name" type="text" placeholder="Ex. 77989926 ou TDP-01" maxlength="120" value="{{ old('sheet_name', $editing?->sheet_name) }}"></div>
        </div>
        <div class="form-actions">
            <input type="hidden" name="actif" value="0">
            <label class="checkbox-row"><input type="checkbox" name="actif" value="1" @checked(old('actif', $editing?->actif ?? true))> Active</label>
            <button type="submit" class="btn btn-primary btn-sm">Enregistrer</button>
            <a class="btn btn-sm" href="{{ route('admin.tdps') }}">Nouveau</a>
        </div>
    </form>

    <div class="table-wrap">
        <table>
            <thead><tr><th>Code</th><th>Nom</th><th>Onglet Excel</th><th>Relais SMS</th><th style="text-align:right">Statut</th></tr></thead>
            <tbody>
            @forelse ($tdps as $t)
                <tr>
                    <td><strong>{{ $t->code }}</strong>@if ($t->numero)<span class="cell-sub">SIM {{ fpdv($t->numero) }}</span>@endif</td>
                    <td>{{ $t->nom }}</td>
                    <td>{{ $t->sheet_name }}</td>
                    <td title="Gérés dans Paramètres › Relais SMS (choisir la tête de pont dans la barre du haut)">
                        <span class="badge {{ $t->relais_telephones_count ? 'badge-ok' : 'badge-muted' }}">{{ $t->relais_telephones_count ? $t->relais_telephones_count . ' téléphone' . ($t->relais_telephones_count > 1 ? 's' : '') : 'Aucun téléphone' }}</span>
                    </td>
                    <td class="cell-actions">
                        <span class="badge {{ $t->actif ? 'badge-ok' : 'badge-muted' }}">{{ $t->actif ? 'Active' : 'Inactive' }}</span>
                        <a class="btn-link" href="{{ route('admin.tdps', ['edit' => $t->id]) }}">Modifier</a>
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="empty-cell">Aucune tête de pont. Créez la première ci-dessus.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</section>
@endsection
