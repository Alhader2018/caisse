@extends('layouts.app')
@section('title', 'Rapprochement opérateur')
@section('content')
<div class="page-head">
    <div>
        <h1>Rapprochement opérateur</h1>
        <p>{{ $tdp?->label() }} · journée du <strong>{{ $journee }}</strong> · le fichier est lu sur cet appareil et n'est jamais envoyé au serveur.</p>
    </div>
</div>

<div id="dropzone" class="dropzone no-print">
    <p><strong>Déposez l'extraction opérateur (.xlsx ou .csv)</strong> ou</p>
    <p style="margin-top:8px"><button class="btn btn-primary" type="button" id="pickBtn">Choisir un fichier</button></p>
    <input type="file" id="fileInput" accept=".xlsx,.csv,text/csv" class="hidden">
    <p class="small muted" style="margin-top:8px">L'onglet correspondant à la tête de pont est choisi automatiquement. Seules les opérations validées du journal sont comparées.</p>
</div>

<div id="workspace" class="stack hidden">
    <div class="card filters">
        <div class="field"><label for="sheetSelect">Onglet</label><select id="sheetSelect"></select></div>
        <div class="field"><label for="colRef">Colonne référence</label><select id="colRef"></select></div>
        <div class="field"><label for="colPdv">Colonne PDV</label><select id="colPdv"></select></div>
        <div class="field"><label for="colMontant">Colonne montant</label><select id="colMontant"></select></div>
        <button class="btn" type="button" id="clearBtn">Changer de fichier</button>
    </div>
    <div id="summary" class="kpis"></div>
    <div class="seg" id="recTabs">
        <a href="#" data-tab="missing_journal" class="active">Manquantes au journal</a>
        <a href="#" data-tab="mismatches">Écarts et anomalies</a>
        <a href="#" data-tab="missing_operator">Absentes chez l'opérateur</a>
        <a href="#" data-tab="matched">Rapprochées</a>
    </div>
    <div class="table-wrap"><table><thead id="recHead"></thead><tbody id="recBody"></tbody></table></div>
</div>
@endsection

@push('scripts')
<script>
window.RAPPRO = {
  opsUrl: @json(route('rapprochement.operations', ['journee' => $journee])),
  saisieUrl: @json(route('saisie')),
  reclamationUrl: @json(route('reclamations')),
};
</script>
<script type="module" src="{{ asset('js/rapprochement.js') }}?v=1"></script>
@endpush
