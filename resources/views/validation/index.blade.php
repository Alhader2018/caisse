@extends('layouts.app')
@section('title', 'Opérations')
@section('content')
@use('App\Support\Caisse')
<section class="tab-panel" data-tab-panel="validation">
    <div class="val-header">
        <div>
            <h2>Opérations</h2>
            <p class="hint" style="margin:2px 0 0">Opérations saisies par ordre d'arrivée. Touchez « Validé » pour exécuter ou « Annuler » pour rejeter.</p>
        </div>
        <div class="val-header-right no-print">
            <div class="val-balances-bar">
                <span class="val-bal-chip">Espèces dispo : <strong>{{ $available ? fcfa($available['especes']) : ($todaySession ? 'Journée clôturée' : 'Session fermée') }}</strong></span>
                <span class="val-bal-chip">UV dispo : <strong>{{ $available ? fcfa($available['uv']) : ($todaySession ? 'Journée clôturée' : 'Session fermée') }}</strong></span>
            </div>
            <a class="btn btn-sm" href="{{ route('validation', ['filtre' => $filter]) }}">Actualiser</a>
        </div>
    </div>

    @if (!$session)
        <div class="funds-alert-banner no-print">
            <div>
                @if ($todaySession)
                    <strong>Journée clôturée</strong>
                    <span class="funds-alert-sub">La session du jour est fermée (une seule session par jour). Plus aucune validation possible sur cette journée.</span>
                @else
                    <strong>Session non ouverte</strong>
                    <span class="funds-alert-sub">Ouvrez d'abord une session dans « Sessions » pour pouvoir valider les opérations.</span>
                @endif
            </div>
            @unless ($todaySession)<a class="btn btn-sm btn-primary" href="{{ route('sessions') }}">Ouvrir une session →</a>@endunless
        </div>
    @endif

    <div class="val-toolbar no-print">
        <div class="tabs-row" style="margin:0">
            @foreach (['en_attente' => 'En attente', 'validee' => 'Validées', 'annulee' => 'Annulées', 'all' => 'Toutes'] as $k => $lbl)
                <a class="tab-btn {{ $filter === $k ? 'active' : '' }}" href="{{ route('validation', ['filtre' => $k]) }}">{{ $lbl }}@if ($k !== 'all') ({{ $counts[$k] }})@endif</a>
            @endforeach
        </div>
        <div class="val-pending-total">Total en attente : <strong>{{ fcfa($pendingTotal) }}</strong></div>
    </div>

    <div class="table-wrap val-table-wrap">
        <table class="val-table">
            <thead>
            <tr>
                <th>Numéro</th>
                <th class="num">Montant</th>
                <th>Type opération</th>
                <th class="no-print" style="text-align:right">Action</th>
            </tr>
            </thead>
            <tbody>
            @forelse ($list as $i => $op)
                @php
                    $sub = array_filter([$op->heure ?: '—', $op->pdv?->responsable, $op->createdBy ? 'Saisi par ' . $op->createdBy->nom : null]);
                    $meta = Caisse::OP_STATUTS[$op->statut] ?? ['label' => $op->statut, 'badge' => 'muted'];
                @endphp
                <tr class="{{ $op->statut === 'en_attente' ? 'val-row-pending' : '' }}">
                    <td>
                        <span class="val-order-num">#{{ $i + 1 }}</span>
                        <span class="val-pdv-number">{{ $op->target() }}</span>
                        <span class="cell-sub">{{ implode(' · ', $sub) }}</span>
                    </td>
                    <td class="num"><span class="val-amount">{{ fcfa($op->montant) }}</span></td>
                    <td>
                        <div class="val-op-title">{{ $op->shortLabel() }}</div>
                        <span class="badge badge-{{ Caisse::reglementBadge($op->type_op, $op->reglement) }}" style="margin-top:3px">{{ $op->reglementLabel() }}</span>
                        @if ($op->commentaire)<span class="cell-sub">{{ $op->commentaire }}</span>@endif
                        @if ($op->motif_annulation)<span class="cell-sub">Motif annulation : {{ $op->motif_annulation }}</span>@endif
                    </td>
                    <td class="no-print">
                        @if ($op->statut === 'en_attente' && $session)
                            <div class="val-actions">
                                <form class="inline-form" method="post" action="{{ route('operations.validate', $op) }}">@csrf<button type="submit" class="btn-val-ok">Validé</button></form>
                                <button type="button" class="btn-val-cancel" data-cancel="{{ route('operations.cancel', $op) }}" data-summary="{{ $op->shortLabel() }} · {{ $op->target() }} · {{ fcfa($op->montant) }}">Annuler</button>
                            </div>
                        @else
                            <div style="text-align:right">
                                <span class="badge badge-{{ $meta['badge'] }}">{{ $meta['label'] }}</span>
                                @if ($op->validatedBy)<span class="cell-sub">{{ $op->validatedBy->nom }}</span>@endif
                            </div>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="4" class="empty-cell">{{ $filter === 'en_attente' ? 'Aucune opération en attente de validation.' : 'Aucune opération dans cette catégorie.' }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</section>

<dialog id="cancelOpModal" class="modal modal-compact">
    <div class="modal-header">
        <h2>Motif d'annulation</h2>
        <button type="button" class="btn btn-sm" data-close>Fermer</button>
    </div>
    <div class="modal-body">
        <div id="cancelOpSummary" class="cancel-op-summary"></div>
        <p class="hint" style="margin-bottom:8px">Choisissez un motif rapide ou saisissez votre propre raison :</p>
        <div class="motif-presets">
            @foreach (['Erreur de numéro PDV', 'Erreur de montant', 'Doublon de saisie', 'Solde UV insuffisant', 'Espèces non reçues', 'Client a annulé', 'Transfert non confirmé opérateur', "Mauvais type d'opération"] as $m)
                <button type="button" class="motif-chip" data-motif="{{ $m }}">{{ $m }}</button>
            @endforeach
        </div>
        <form id="cancelOpForm" method="post" style="margin-top:12px">
            @csrf
            <div class="field">
                <label for="cancelMotifInput">Motif d'annulation (obligatoire)</label>
                <input id="cancelMotifInput" name="motif" type="text" placeholder="Ex. Erreur de numéro PDV, doublon…" required minlength="3" autocomplete="off">
            </div>
            <div class="cancel-modal-actions">
                <button type="submit" class="btn-val-cancel-solid">Confirmer l'annulation</button>
                <button type="button" class="btn-clear-main" style="height:46px" data-close>Retour</button>
            </div>
        </form>
    </div>
</dialog>
@endsection

@push('scripts')
<script>
(function () {
  var dlg = document.getElementById('cancelOpModal');
  var form = document.getElementById('cancelOpForm');
  var input = document.getElementById('cancelMotifInput');
  var chips = dlg.querySelectorAll('[data-motif]');
  document.querySelectorAll('[data-cancel]').forEach(function (b) {
    b.addEventListener('click', function () {
      form.action = b.dataset.cancel;
      document.getElementById('cancelOpSummary').textContent = b.dataset.summary;
      input.value = '';
      chips.forEach(function (c) { c.classList.remove('active'); });
      dlg.showModal();
      input.focus();
    });
  });
  chips.forEach(function (c) {
    c.addEventListener('click', function () {
      input.value = c.dataset.motif;
      chips.forEach(function (x) { x.classList.toggle('active', x === c); });
      input.focus();
    });
  });
  dlg.querySelectorAll('[data-close]').forEach(function (b) { b.addEventListener('click', function () { dlg.close(); }); });
  dlg.addEventListener('click', function (e) { if (e.target === dlg) dlg.close(); });
})();
</script>
@endpush
