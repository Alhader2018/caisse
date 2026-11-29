@extends('layouts.app')
@section('title', 'Réclamations')
@section('content')
@use('App\Support\Caisse')
@php
    $f = $editing ? [
        'pdv_numero' => $editing->pdv_numero, 'contact_nom' => $editing->contact_nom, 'categorie' => $editing->categorie,
        'montant_declare' => $editing->montant_declare, 'montant_operateur' => $editing->montant_operateur,
        'reference_op' => $editing->reference_op, 'description' => $editing->description, 'operation_id' => $editing->operation_id,
    ] : $prefill;
    $showForm = $canEdit && ($editing || request()->hasAny(['operation_id', 'pdv', 'declare', 'operateur', 'nouvelle']));
@endphp
<div class="page-head">
    <div>
        <h1>Réclamations</h1>
        <p>{{ $tdp?->label() }} · {{ $activeCount }} dossier(s) actif(s) · écart cumulé {{ fcfa($activeEcart) }}</p>
    </div>
    <div class="row no-print">
        @if ($canEdit && !$showForm)<a class="btn btn-primary" href="{{ route('reclamations', ['nouvelle' => 1]) }}">Nouvelle réclamation</a>@endif
        <a class="btn" href="{{ route('reclamations', ['filtre' => $filtre, 'export' => 'csv']) }}">Exporter CSV</a>
    </div>
</div>

@if ($showForm)
    <form method="post" action="{{ $editing ? route('reclamations.update', $editing) : route('reclamations.store') }}" class="card stack no-print">
        @csrf
        @if ($editing) @method('PUT') <input type="hidden" name="statut" value="{{ $editing->statut }}"> @endif
        <input type="hidden" name="operation_id" value="{{ $f['operation_id'] }}">
        <h2>{{ $editing ? "Modifier le dossier {$editing->numero_dossier}" : 'Nouvelle réclamation' }}</h2>
        <div class="field">
            <label for="categorie">Catégorie</label>
            <select id="categorie" name="categorie">
                @foreach (Caisse::REC_CATEGORIES as $k => $lbl)<option value="{{ $k }}" @selected(old('categorie', $f['categorie']) === $k)>{{ $lbl }}</option>@endforeach
            </select>
        </div>
        <div class="grid-2">
            <div class="field"><label for="pdv_numero">N° PDV</label><input id="pdv_numero" name="pdv_numero" inputmode="numeric" value="{{ old('pdv_numero', $f['pdv_numero']) }}"></div>
            <div class="field"><label for="contact_nom">Contact</label><input id="contact_nom" name="contact_nom" value="{{ old('contact_nom', $f['contact_nom']) }}"></div>
        </div>
        <div class="grid-3">
            <div class="field"><label for="montant_declare">Montant déclaré (journal)</label><input id="montant_declare" name="montant_declare" inputmode="numeric" value="{{ old('montant_declare', $f['montant_declare']) }}"></div>
            <div class="field"><label for="montant_operateur">Montant opérateur</label><input id="montant_operateur" name="montant_operateur" inputmode="numeric" value="{{ old('montant_operateur', $f['montant_operateur']) }}"></div>
            <div class="field"><label for="reference_op">Référence</label><input id="reference_op" name="reference_op" value="{{ old('reference_op', $f['reference_op']) }}"></div>
        </div>
        <div class="field"><label for="description">Description</label><textarea id="description" name="description">{{ old('description', $f['description']) }}</textarea></div>
        <div class="row"><button class="btn btn-primary" type="submit">{{ $editing ? 'Enregistrer' : 'Créer le dossier' }}</button><a class="btn" href="{{ route('reclamations') }}">Annuler</a></div>
    </form>
@endif

<div class="seg no-print">
    @foreach (['actives' => 'Actives', 'resolues' => 'Résolues / rejetées', 'toutes' => 'Toutes'] as $k => $lbl)
        <a class="{{ $filtre === $k ? 'active' : '' }}" href="{{ route('reclamations', ['filtre' => $k]) }}">{{ $lbl }}</a>
    @endforeach
</div>

<div class="table-wrap">
    <table>
        <thead><tr><th>Dossier</th><th>PDV / contact</th><th>Catégorie</th><th class="num">Déclaré</th><th class="num">Opérateur</th><th class="num">Écart</th><th>Statut</th><th class="actions no-print">Actions</th></tr></thead>
        <tbody>
        @forelse ($list as $r)
            @php $st = Caisse::REC_STATUTS[$r->statut] ?? ['label' => $r->statut, 'badge' => 'muted']; @endphp
            <tr>
                <td><strong>{{ $r->numero_dossier }}</strong><span class="sub">{{ $r->journee->format('Y-m-d') }}@if ($r->createdBy) · {{ $r->createdBy->nom }}@endif</span></td>
                <td>{{ $r->pdv_numero ? fpdv($r->pdv_numero) : '—' }}<span class="sub">{{ $r->contact_nom }}</span></td>
                <td class="small">{{ Caisse::REC_CATEGORIES[$r->categorie] ?? $r->categorie }}@if ($r->description)<span class="sub">{{ \Illuminate\Support\Str::limit($r->description, 90) }}</span>@endif</td>
                <td class="num">{{ fcfa($r->montant_declare) }}</td>
                <td class="num">{{ fcfa($r->montant_operateur) }}</td>
                <td class="num"><strong class="{{ $r->ecart !== 0 ? 'neg' : 'pos' }}">{{ fcfa($r->ecart, true) }}</strong></td>
                <td><span class="badge badge-{{ $st['badge'] }}">{{ $st['label'] }}</span>@if ($r->resolution_note)<span class="sub">{{ \Illuminate\Support\Str::limit($r->resolution_note, 60) }}</span>@endif</td>
                <td class="actions no-print">
                    <a class="link-btn" href="{{ route('reclamations.fiche', $r) }}" target="_blank" rel="noopener">Fiche</a>
                    @if ($canEdit)
                        <a class="link-btn" href="{{ route('reclamations', ['edit' => $r->id, 'filtre' => $filtre]) }}">Modifier</a>
                        <button class="link-btn" type="button" data-status="{{ route('reclamations.update', $r) }}" data-current="{{ $r->statut }}" data-note="{{ $r->resolution_note }}" data-title="{{ $r->numero_dossier }}">Statut</button>
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="8" class="empty">Aucune réclamation dans cette catégorie.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>

<dialog id="statusDialog">
    <form method="post" id="statusForm">
        @csrf @method('PUT')
        <div class="dialog-head"><h2 id="statusTitle">Statut</h2><button class="btn btn-sm" type="button" data-close>Fermer</button></div>
        <div class="dialog-body">
            <div class="field"><label for="statut">Nouveau statut</label>
                <select id="statut" name="statut">@foreach (Caisse::REC_STATUTS as $k => $s)<option value="{{ $k }}">{{ $s['label'] }}</option>@endforeach</select></div>
            <div class="field"><label for="resolution_note">Note de résolution <span class="muted">(obligatoire pour Résolue / Rejetée)</span></label><textarea id="resolution_note" name="resolution_note"></textarea></div>
            <div class="row"><button class="btn btn-primary" type="submit">Enregistrer</button><button class="btn" type="button" data-close>Retour</button></div>
        </div>
    </form>
</dialog>
@endsection

@push('scripts')
<script>
(function () {
  const dlg = document.getElementById('statusDialog');
  document.querySelectorAll('[data-status]').forEach((b) => b.addEventListener('click', () => {
    document.getElementById('statusForm').action = b.dataset.status;
    document.getElementById('statusTitle').textContent = 'Statut du dossier ' + b.dataset.title;
    document.getElementById('statut').value = b.dataset.current;
    document.getElementById('resolution_note').value = b.dataset.note || '';
    dlg.showModal();
  }));
  dlg.querySelectorAll('[data-close]').forEach((b) => b.addEventListener('click', () => dlg.close()));
})();
</script>
@endpush
