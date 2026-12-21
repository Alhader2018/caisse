@extends('layouts.app')
@section('title', 'Bilan')
@section('content')
@php
    $qs = fn (array $extra) => route('bilan', array_merge(request()->except('export'), $extra));
    $total = $bilan['cash']['solde'] + $bilan['uv']['solde'];
    $soldeShown = $scope === 'caisse' ? $bilan['cash']['solde'] : ($scope === 'uv' ? $bilan['uv']['solde'] : $total);
    $soldeLabel = ($periode ? 'Variation ' : 'Solde ') . ['caisse' => 'Espèces (Caisse)', 'uv' => 'UV (Stock)', 'global' => 'Total (Espèces + UV)'][$scope];
@endphp
<section class="tab-panel" data-tab-panel="bilan">
    <div class="section-header">
        <div>
            <h2>Bilan <span class="badge {{ $soldeShown < 0 ? 'badge-danger' : 'badge-ok' }}" style="margin-left:6px">{{ $periode ? 'Variation' : 'Solde' }} : {{ fcfa($soldeShown) }}</span></h2>
            <p class="hint" style="margin:3px 0 0">{{ $tdp?->label() }} · {{ $periodText }} · solde espèces, solde UV et mouvements validés en Crédit et Débit.</p>
        </div>
        <div class="no-print" style="display:flex;gap:8px;flex-wrap:wrap">
            <a class="btn btn-sm" href="{{ $qs(['export' => 'csv']) }}">Exporter CSV</a>
            <button type="button" class="btn btn-sm" onclick="window.print()">Imprimer</button>
        </div>
    </div>

    @if ($sessionReportee)
        <div class="funds-alert-banner no-print" style="margin-bottom:12px">
            <div>
                <strong>Session du {{ \Illuminate\Support\Carbon::parse($from)->format('d/m') }} toujours ouverte</strong>
                <span class="funds-alert-sub">Aucune session n'est encore ouverte aujourd'hui : le bilan présenté est celui de la session en cours (opérations datées du {{ \Illuminate\Support\Carbon::parse($from)->format('d/m/Y') }}). Pensez à la clôturer.</span>
            </div>
            @if (auth()->user()->canManage())<a class="btn btn-sm btn-primary" href="{{ route('sessions') }}">Sessions →</a>@endif
        </div>
    @endif

    @php $kpiWord = $periode ? 'Variation' : 'Solde'; @endphp
    <div class="kpi-grid" style="margin-bottom:14px">
        <article class="kpi-card">
            <div class="kpi-label">{{ $kpiWord }} Espèces (Caisse)</div>
            <div class="kpi-value">{{ fcfa($bilan['cash']['solde']) }}</div>
            <div class="kpi-meta">Ouv. {{ fcfa($bilan['cash']['opening']) }} · Crédit +{{ fcfa($bilan['cash']['entrees']) }} · Débit −{{ fcfa($bilan['cash']['sorties']) }}</div>
        </article>
        <article class="kpi-card">
            <div class="kpi-label">{{ $kpiWord }} UV (Stock)</div>
            <div class="kpi-value">{{ fcfa($bilan['uv']['solde']) }}</div>
            <div class="kpi-meta">Ouv. {{ fcfa($bilan['uv']['opening']) }} · Crédit +{{ fcfa($bilan['uv']['entrees']) }} · Débit −{{ fcfa($bilan['uv']['sorties']) }}</div>
        </article>
        <article class="kpi-card">
            <div class="kpi-label">{{ $kpiWord }} Total (Espèces + UV)</div>
            <div class="kpi-value">{{ fcfa($total) }}</div>
            <div class="kpi-meta">Crédit PDV accordé : {{ fcfa($bilan['credit_accorde']) }}</div>
        </article>
    </div>

    @if ($debts['debtors_count'] > 0)
        <div class="debt-overview-bar no-print">
            <div>
                <strong>Suivi impayés PDV :</strong>
                <span>{{ fcfa($debts['total_debt']) }} dus par {{ $debts['debtors_count'] }} PDV · {{ $debts['unreturned_count'] }} non retourné(s) · {{ $debts['overdue_count'] }} en retard ≥ 3 j</span>
            </div>
            @if (auth()->user()->canManage() || auth()->user()->isConsulter())
                <a class="btn btn-sm btn-danger" href="{{ route('pdv', ['filtre' => 'unreturned']) }}">Voir les non retournés →</a>
            @endif
        </div>
    @endif

    <div class="bilan-toolbar no-print">
        <div class="tabs-row" style="margin:0">
            @foreach (['global' => 'Espèces + UV', 'caisse' => 'Espèces uniquement', 'uv' => 'UV uniquement'] as $k => $l)
                <a class="tab-btn {{ $scope === $k ? 'active' : '' }}" href="{{ $qs(['scope' => $k]) }}">{{ $l }}</a>
            @endforeach
        </div>
        <div class="bilan-right-controls">
            <div class="tabs-row" style="margin:0">
                <a class="tab-btn {{ $mode === 'synthese' ? 'active' : '' }}" href="{{ $qs(['mode' => 'synthese']) }}">Par rubrique</a>
                <a class="tab-btn {{ $mode === 'detail' ? 'active' : '' }}" href="{{ $qs(['mode' => 'detail']) }}">Détail opérations</a>
            </div>
            <select class="bilan-select" title="Période du bilan" onchange="window.location = this.value">
                <option value="{{ $qs(['periode' => 'jour']) }}" @selected(!$periode)>Journée courante</option>
                <option value="{{ $qs(['periode' => 'period']) }}" @selected($periode)>Période…</option>
            </select>
        </div>
    </div>

    @if ($periode)
        <form class="bilan-period-bar no-print" method="get" action="{{ route('bilan') }}">
            <input type="hidden" name="scope" value="{{ $scope }}"><input type="hidden" name="mode" value="{{ $mode }}"><input type="hidden" name="periode" value="period">
            <label>Du <input name="from" type="date" value="{{ $from }}"></label>
            <label>au <input name="to" type="date" value="{{ $to }}"></label>
            <button type="submit" class="btn btn-sm btn-primary">Actualiser</button>
        </form>
    @endif
    @if ($error)<div class="flash flash-error">{{ $error }}</div>@endif

    <div class="table-wrap">
        <table class="bilan-table">
            <thead><tr><th>Libellé</th><th class="num">Crédit</th><th class="num">Débit</th></tr></thead>
            <tbody>
            @forelse ($bilan['rows'] as $r)
                <tr class="{{ $r['opening'] ? 'bilan-row-opening' : '' }}">
                    <td><strong>{{ $r['libelle'] }}</strong>@if ($r['sub'])<span class="cell-sub">{{ $r['sub'] }}</span>@endif</td>
                    <td class="num bilan-credit">{{ $r['credit'] ? fcfa($r['credit']) : '' }}</td>
                    <td class="num bilan-debit">{{ $r['debit'] ? fcfa($r['debit']) : '' }}</td>
                </tr>
            @empty
                <tr><td colspan="3" class="empty-cell">Aucun mouvement validé.</td></tr>
            @endforelse
            </tbody>
            <tfoot>
                <tr class="bilan-total-row"><th>Total</th><th class="num bilan-credit">{{ fcfa($bilan['total_credit']) }}</th><th class="num bilan-debit">{{ fcfa($bilan['total_debit']) }}</th></tr>
                @if ($scope === 'global')
                    <tr class="bilan-subsolde-row"><th>{{ $periode ? 'Variation' : 'Solde' }} Espèces (Caisse)</th><th class="num bilan-credit">{{ fcfa($bilan['cash']['solde']) }}</th><th class="num bilan-debit">—</th></tr>
                    <tr class="bilan-subsolde-row"><th>{{ $periode ? 'Variation' : 'Solde' }} UV (Stock)</th><th class="num bilan-credit">{{ fcfa($bilan['uv']['solde']) }}</th><th class="num bilan-debit">—</th></tr>
                @endif
                <tr class="bilan-solde-row"><th>{{ $soldeLabel }}</th><th class="num bilan-credit">{{ fcfa($soldeShown) }}</th><th class="num bilan-debit">—</th></tr>
            </tfoot>
        </table>
    </div>

    <div class="dash-footer-meta">
        <span>{{ $bilan['ops_count'] }} opération(s) validée(s)@if ($periode) · soldes d'ouverture non inclus en mode période @endif</span>
        @if ($session && $session->especesCloturees())<span>Écart de clôture espèces : {{ fcfa($session->ecart_especes, true) }}</span>@endif
    </div>
</section>
@endsection
