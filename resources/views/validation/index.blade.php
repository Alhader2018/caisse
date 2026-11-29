@extends('layouts.app')
@section('title', 'Opérations à valider')
@section('content')
<div class="page-head">
    <div>
        <h1>Opérations</h1>
        <p>Saisies par ordre d'arrivée. « Valider » compte l'opération dans la caisse, « Annuler » la rejette avec un motif.</p>
    </div>
    <a class="btn no-print" href="{{ route('validation', ['filtre' => $filter]) }}">Actualiser</a>
</div>

@if (!$session)
    <div class="alert alert-error">
        @if ($todaySession)
            <strong>Journée clôturée</strong> La session du jour est fermée (une seule session par jour). Plus aucune validation possible sur cette journée.
        @else
            <strong>Session non ouverte</strong> Ouvrez la session du jour pour pouvoir valider les opérations.
            <a class="btn btn-sm btn-primary" href="{{ route('sessions') }}">Ouvrir la session →</a>
        @endif
    </div>
@else
    <div class="kpis">
        <div class="kpi accent"><div class="lbl">Espèces disponibles</div><div class="val">{{ fcfa($available['especes']) }}</div><div class="meta">Opérations validées uniquement</div></div>
        <div class="kpi accent"><div class="lbl">Stock UV disponible</div><div class="val">{{ fcfa($available['uv']) }}</div></div>
        <div class="kpi"><div class="lbl">En attente</div><div class="val">{{ $counts['en_attente'] }}</div><div class="meta">Total {{ fcfa($pendingTotal) }}</div></div>
    </div>
@endif

<div class="seg no-print">
    @foreach (['en_attente' => 'En attente', 'validee' => 'Validées', 'annulee' => 'Annulées', 'all' => 'Toutes'] as $k => $lbl)
        <a class="{{ $filter === $k ? 'active' : '' }}" href="{{ route('validation', ['filtre' => $k]) }}">{{ $lbl }} ({{ $counts[$k] }})</a>
    @endforeach
</div>

<div class="table-wrap">
    <table>
        <thead><tr><th>#</th><th>PDV / compte</th><th class="num">Montant</th><th>Opération</th><th class="actions no-print">Décision</th></tr></thead>
        <tbody>
        @forelse ($list as $i => $op)
            <tr class="{{ $op->statut === 'en_attente' ? 'row-pending' : '' }}">
                <td>{{ $i + 1 }}</td>
                <td>
                    <strong>{{ $op->target() }}</strong>
                    <span class="sub">{{ $op->heure }}@if ($op->pdv?->responsable) · {{ $op->pdv->responsable }}@endif @if ($op->createdBy) · Saisi par {{ $op->createdBy->nom }}@endif</span>
                </td>
                <td class="num"><strong style="font-size:1.1rem">{{ fcfa($op->montant) }}</strong></td>
                <td>
                    <strong>{{ $op->shortLabel() }}</strong>
                    <span class="badge badge-{{ \App\Support\Caisse::reglementBadge($op->type_op, $op->reglement) }}">{{ $op->reglementLabel() }}</span>
                    @if ($op->commentaire)<span class="sub">{{ $op->commentaire }}</span>@endif
                    @if ($op->motif_annulation)<span class="sub">Motif : {{ $op->motif_annulation }}</span>@endif
                </td>
                <td class="actions no-print">
                    @if ($op->statut === 'en_attente' && $session)
                        <form class="inline-form" method="post" action="{{ route('operations.validate', $op) }}">@csrf<button class="btn btn-ok btn-sm" type="submit">Valider</button></form>
                        <button class="btn btn-danger btn-sm" type="button" data-cancel="{{ route('operations.cancel', $op) }}" data-summary="{{ $op->shortLabel() }} · {{ $op->target() }} · {{ fcfa($op->montant) }}">Annuler</button>
                    @else
                        @include('partials.op-statut', ['op' => $op])
                        @if ($op->validatedBy)<span class="sub">{{ $op->validatedBy->nom }}</span>@endif
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="5" class="empty">{{ $filter === 'en_attente' ? 'Aucune opération en attente de validation.' : 'Aucune opération dans cette catégorie.' }}</td></tr>
        @endforelse
        </tbody>
    </table>
</div>

<dialog id="cancelDialog">
    <form method="post" id="cancelForm">
        @csrf
        <div class="dialog-head"><h2>Annuler l'opération</h2><button class="btn btn-sm" type="button" data-close>Fermer</button></div>
        <div class="dialog-body">
            <p id="cancelSummary" class="small"></p>
            <div class="chips">@foreach ($motifs as $m)<button type="button" data-motif="{{ $m }}">{{ $m }}</button>@endforeach</div>
            <div class="field"><label for="motif">Motif d'annulation (obligatoire)</label><input id="motif" name="motif" required minlength="3" maxlength="500"></div>
            <div class="row"><button class="btn btn-danger" type="submit">Confirmer l'annulation</button><button class="btn" type="button" data-close>Retour</button></div>
        </div>
    </form>
</dialog>
@endsection

@push('scripts')
<script>
(function () {
  const dlg = document.getElementById('cancelDialog');
  const form = document.getElementById('cancelForm');
  const motif = document.getElementById('motif');
  document.querySelectorAll('[data-cancel]').forEach((b) => b.addEventListener('click', () => {
    form.action = b.dataset.cancel;
    document.getElementById('cancelSummary').textContent = b.dataset.summary;
    motif.value = '';
    dlg.showModal();
    motif.focus();
  }));
  document.querySelectorAll('[data-motif]').forEach((b) => b.addEventListener('click', () => { motif.value = b.dataset.motif; motif.focus(); }));
  dlg.querySelectorAll('[data-close]').forEach((b) => b.addEventListener('click', () => dlg.close()));
})();
</script>
@endpush
