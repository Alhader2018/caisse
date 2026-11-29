@extends('layouts.app')
@section('title', 'Rapprochement opérateur')
@section('content')
<section class="tab-panel" data-tab-panel="reconcile">
    <div class="section-header">
        <h2>Rapprochement avec l'opérateur</h2>
    </div>
    <p class="hint">Extraction de l'opérateur (.xlsx, un onglet par tête de pont) · {{ $tdp?->label() }} · journée du <strong>{{ $journee }}</strong></p>

    <div id="reconcileDropzone" class="dropzone">
        <input id="operatorFileInput" type="file" accept=".xlsx,.csv,.tsv,.txt">
        <p style="margin:0 0 10px;font-weight:600">Chargez le fichier « Ops du jour ». Il reste sur cet appareil : seul le résultat s'affiche ici.</p>
        <button id="pickOperatorFileBtn" type="button" class="btn btn-primary btn-sm">Choisir le fichier « Ops du jour » (.xlsx / .csv)</button>
    </div>

    <div id="reconcileWorkspace" class="hidden" style="margin-top:16px">
        <div class="inline-controls">
            <div class="field" style="min-width:220px"><label for="sheetSelect">Onglet du classeur</label><select id="sheetSelect"></select></div>
            <div class="field"><label for="colRefSelect">Col. Référence</label><select id="colRefSelect"></select></div>
            <div class="field"><label for="colPdvSelect">Col. PDV</label><select id="colPdvSelect"></select></div>
            <div class="field"><label for="colMontantSelect">Col. Montant</label><select id="colMontantSelect"></select></div>
            <button id="clearReconcileBtn" type="button" class="btn btn-sm">Fermer le fichier</button>
        </div>

        <div id="reconcileSummary" class="reconcile-summary"></div>

        <div id="reconcileTabs" class="tabs-row">
            <button type="button" class="tab-btn active" data-rec-tab="missing_journal">Manquantes dans le journal</button>
            <button type="button" class="tab-btn" data-rec-tab="mismatches">Écarts / anomalies</button>
            <button type="button" class="tab-btn" data-rec-tab="missing_operator">Absentes chez l'opérateur</button>
            <button type="button" class="tab-btn" data-rec-tab="matched">Rapprochées</button>
        </div>

        <div class="table-wrap">
            <table>
                <thead id="reconcileHead"></thead>
                <tbody id="reconcileBody"></tbody>
            </table>
        </div>
    </div>
</section>
@endsection

@push('scripts')
<script>
window.RAPPRO = {
  opsUrl: @json(route('rapprochement.operations', ['journee' => $journee])),
  saisieUrl: @json(route('saisie')),
  reclamationUrl: @json(route('reclamations')),
};
</script>
<script type="module" src="{{ asset('js/rapprochement.js') }}?v=30"></script>
@endpush
