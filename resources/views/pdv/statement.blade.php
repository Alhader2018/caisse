@extends('layouts.app')
@section('title', 'Relevé PDV ' . fpdv($numero))
@section('content')
<div class="page-head">
    <div>
        <h1>Relevé du PDV {{ fpdv($numero) }}</h1>
        <p>{{ $pdv?->responsable ?: 'Responsable non renseigné' }}@if ($pdv?->telephone) · {{ $pdv->telephone }}@endif ·
            {{ $from ? "du {$from} au {$to}" : 'tout l\'historique' }} · {{ $toutes ? 'toutes les têtes de pont' : 'votre tête de pont' }}</p>
    </div>
    <div class="row no-print">
        <a class="btn" href="{{ route('pdv', request()->only(['from', 'to', 'all', 'toutes'])) }}">← Comptes PDV</a>
        <button class="btn btn-primary" type="button" onclick="window.print()">Imprimer le relevé</button>
    </div>
</div>

<div class="kpis">
    <div class="kpi"><div class="lbl">Dette reportée</div><div class="val">{{ fcfa($st['opening']) }}</div></div>
    <div class="kpi accent"><div class="lbl">Reste dû</div><div class="val {{ $st['closing'] > 0 ? 'neg' : 'pos' }}">{{ fcfa($st['closing']) }}</div></div>
</div>

<div class="table-wrap">
    <table>
        <thead><tr><th>Date</th><th>Opération</th><th>Tête de pont</th><th>Réf.</th><th class="num">Montant</th><th class="num">Effet sur la dette</th><th class="num">Solde dû</th></tr></thead>
        <tbody>
        @if ($from)
            <tr><td colspan="6"><em>Dette reportée au {{ $from }}</em></td><td class="num"><strong>{{ fcfa($st['opening']) }}</strong></td></tr>
        @endif
        @forelse ($st['lines'] as $l)
            <tr>
                <td>{{ $l['op']->journeeIso() }}<span class="sub">{{ $l['op']->heure }}</span></td>
                <td>{{ $l['op']->fullLabel() }}</td>
                <td class="small">{{ $l['op']->teteDePont?->nom }}</td>
                <td><code>{{ $l['op']->reference_op ?: '—' }}</code></td>
                <td class="num">{{ fcfa($l['op']->montant) }}</td>
                <td class="num {{ $l['delta'] > 0 ? 'neg' : ($l['delta'] < 0 ? 'pos' : 'muted') }}">{{ $l['delta'] === 0 ? '—' : fcfa($l['delta'], true) }}</td>
                <td class="num"><strong>{{ fcfa($l['solde']) }}</strong></td>
            </tr>
        @empty
            <tr><td colspan="7" class="empty">Aucune opération validée pour ce PDV sur la période.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
<p class="small muted">Un achat payé en espèces n'a pas d'effet sur la dette. Le crédit l'augmente ; les paiements (espèces ou UV) et les doublons annulés la diminuent.</p>
@endsection
