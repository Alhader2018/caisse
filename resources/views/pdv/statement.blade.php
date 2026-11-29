@extends('layouts.app')
@section('title', 'Relevé PDV ' . fpdv($numero))
@section('content')
@php
    $a = $account;
    $back = request()->only(['perimetre', 'from', 'to', 'tdp']);
@endphp
<section class="tab-panel" data-tab-panel="pdv">
    <div class="section-header">
        <div>
            <h2>Relevé PDV {{ fpdv($numero) }}@if ($pdv?->responsable) — {{ $pdv->responsable }}@endif</h2>
            <p class="hint" style="margin:2px 0 0">{{ $from ? "Du {$from} au {$to}" : "Tout l'historique" }} · {{ $toutes ? 'toutes têtes de pont' : 'votre tête de pont' }} · opérations validées</p>
        </div>
        <div class="no-print" style="display:flex;gap:8px">
            <button type="button" class="btn btn-sm btn-primary" onclick="window.print()">Imprimer le relevé</button>
            <a class="btn btn-sm" href="{{ route('pdv', $back) }}">Fermer</a>
        </div>
    </div>

    <div class="pdv-stmt-summary">
        <div class="pdv-stmt-kv"><span>Responsable / Tél.</span><strong>{{ $pdv?->responsable ?: '—' }}@if ($pdv?->telephone) · {{ $pdv->telephone }}@endif</strong></div>
        <div class="pdv-stmt-kv"><span>Tête(s) de pont</span><strong>{{ $a['tdp_names'] ?? '—' }}</strong></div>
        <div class="pdv-stmt-kv"><span>UV reçues</span><strong>{{ fcfa($a['uv_recues'] ?? 0) }}</strong></div>
        <div class="pdv-stmt-kv"><span>Payé (Esp. + UV)</span><strong>{{ fcfa(($a['paye_especes'] ?? 0) + ($a['paye_uv'] ?? 0)) }}</strong></div>
        <div class="pdv-stmt-kv"><span>Reste dû</span><strong style="color:{{ $st['closing'] > 0 ? 'var(--danger)' : 'var(--ok)' }}">{{ fcfa($st['closing']) }}</strong></div>
        <div class="pdv-stmt-kv"><span>Statut retour</span><strong>
            @if (!$a || $a['reste_du'] <= 0) Soldé
            @elseif ($a['never_returned']) Non retourné (J+{{ $a['days_overdue'] }})
            @else Retard J+{{ $a['days_overdue'] }}
            @endif
        </strong></div>
    </div>

    <div class="table-wrap" style="margin-top:12px">
        <table>
            <thead>
            <tr>
                <th>Date / Heure</th>
                <th>Tête de pont</th>
                <th>Opération</th>
                <th>Règlement</th>
                <th class="num">Montant</th>
                <th class="num">Effet sur la dette</th>
                <th class="num">Solde dû</th>
                <th>Réf. / Note</th>
            </tr>
            </thead>
            <tbody>
            @if ($from)
                <tr><td colspan="6"><em>Dette reportée au {{ $from }}</em></td><td class="num"><strong>{{ fcfa($st['opening']) }}</strong></td><td></td></tr>
            @endif
            @forelse ($st['lines'] as $l)
                @php $op = $l['op']; @endphp
                <tr>
                    <td><strong>{{ $op->journeeIso() }}</strong> <span class="cell-sub">{{ $op->heure ?: '—' }}</span></td>
                    <td>{{ $op->teteDePont?->nom ?? '—' }}</td>
                    <td><strong>{{ $op->shortLabel() }}</strong></td>
                    <td>{{ $op->reglementLabel() }}</td>
                    <td class="num"><strong>{{ fcfa($op->montant) }}</strong></td>
                    <td class="num" style="color:{{ $l['delta'] > 0 ? 'var(--danger)' : ($l['delta'] < 0 ? 'var(--ok)' : 'inherit') }}">{{ $l['delta'] === 0 ? '—' : fcfa($l['delta'], true) }}</td>
                    <td class="num"><strong>{{ fcfa($l['solde']) }}</strong></td>
                    <td><code>{{ $op->reference_op ?: '—' }}</code>@if ($op->commentaire)<span class="cell-sub">{{ $op->commentaire }}</span>@endif</td>
                </tr>
            @empty
                <tr><td colspan="8" class="empty-cell">Aucune opération validée trouvée pour ce PDV.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <p class="hint">Un achat payé en espèces ne change pas la dette. Un achat à crédit l'augmente ; les paiements (espèces ou UV) et les doublons annulés la diminuent.</p>
</section>
@endsection
