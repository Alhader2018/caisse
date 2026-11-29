@extends('layouts.app')
@section('title', 'Bilan')
@section('content')
@php
    $qs = fn (array $extra) => route('bilan', array_merge(request()->query(), $extra));
    $scopeTitle = ['caisse' => 'Espèces (caisse)', 'uv' => 'Stock UV', 'global' => 'Espèces + UV'][$scope];
@endphp
<div class="page-head">
    <div>
        <h1>Bilan — {{ $scopeTitle }}</h1>
        <p>{{ $tdp?->label() }} · {{ $periodText }} · {{ $bilan['ops_count'] }} opération(s) validée(s)</p>
    </div>
    <div class="row no-print">
        <a class="btn" href="{{ $qs(['export' => 'csv']) }}">Exporter CSV</a>
        <button class="btn" type="button" onclick="window.print()">Imprimer</button>
    </div>
</div>

<div class="row no-print">
    <div class="seg">
        @foreach (['caisse' => 'Espèces', 'uv' => 'Stock UV', 'global' => 'Global'] as $k => $l)
            <a class="{{ $scope === $k ? 'active' : '' }}" href="{{ $qs(['scope' => $k]) }}">{{ $l }}</a>
        @endforeach
    </div>
    <div class="seg">
        <a class="{{ $mode === 'synthese' ? 'active' : '' }}" href="{{ $qs(['mode' => 'synthese']) }}">Synthèse</a>
        <a class="{{ $mode === 'detail' ? 'active' : '' }}" href="{{ $qs(['mode' => 'detail']) }}">Détail</a>
    </div>
    <div class="seg">
        <a class="{{ !$periode ? 'active' : '' }}" href="{{ $qs(['periode' => 'jour']) }}">Journée</a>
        <a class="{{ $periode ? 'active' : '' }}" href="{{ $qs(['periode' => 'period']) }}">Période</a>
    </div>
</div>

@if ($periode)
    <form class="card filters no-print" method="get" action="{{ route('bilan') }}">
        <input type="hidden" name="scope" value="{{ $scope }}"><input type="hidden" name="mode" value="{{ $mode }}"><input type="hidden" name="periode" value="period">
        <div class="field"><label for="from">Du</label><input id="from" type="date" name="from" value="{{ $from }}"></div>
        <div class="field"><label for="to">Au</label><input id="to" type="date" name="to" value="{{ $to }}"></div>
        <button class="btn btn-primary" type="submit">Calculer</button>
    </form>
    <p class="small muted">En mode période, les soldes d'ouverture ne sont pas inclus : le bilan montre les mouvements de la période.</p>
@endif
@if ($error)<div class="alert alert-error">{{ $error }}</div>@endif

<div class="kpis">
    <div class="kpi accent"><div class="lbl">Espèces</div><div class="val">{{ fcfa($bilan['cash']['solde']) }}</div>
        <div class="meta">Ouv. {{ fcfa($bilan['cash']['opening']) }} · +{{ fcfa($bilan['cash']['entrees']) }} · −{{ fcfa($bilan['cash']['sorties']) }}</div></div>
    <div class="kpi accent"><div class="lbl">Stock UV</div><div class="val">{{ fcfa($bilan['uv']['solde']) }}</div>
        <div class="meta">Ouv. {{ fcfa($bilan['uv']['opening']) }} · +{{ fcfa($bilan['uv']['entrees']) }} · −{{ fcfa($bilan['uv']['sorties']) }}</div></div>
    <div class="kpi"><div class="lbl">Crédit accordé</div><div class="val">{{ fcfa($bilan['credit_accorde']) }}</div></div>
    @if ($session && !$session->isOpen())
        <div class="kpi"><div class="lbl">Écart de clôture espèces</div><div class="val {{ ecart_class($session->ecart_especes) }}">{{ fcfa($session->ecart_especes, true) }}</div></div>
    @endif
</div>

<div class="table-wrap">
    <table>
        <thead><tr><th>Libellé</th><th class="num">Crédit (entrées)</th><th class="num">Débit (sorties)</th></tr></thead>
        <tbody>
        @forelse ($bilan['rows'] as $r)
            <tr>
                <td>@if ($r['opening'])<em>{{ $r['libelle'] }}</em>@else{{ $r['libelle'] }}@endif<span class="sub">{{ $r['sub'] }}</span></td>
                <td class="num">{{ $r['credit'] ? fcfa($r['credit']) : '' }}</td>
                <td class="num">{{ $r['debit'] ? fcfa($r['debit']) : '' }}</td>
            </tr>
        @empty
            <tr><td colspan="3" class="empty">Aucun mouvement validé.</td></tr>
        @endforelse
        </tbody>
        <tfoot>
            <tr><td>Totaux</td><td class="num">{{ fcfa($bilan['total_credit']) }}</td><td class="num">{{ fcfa($bilan['total_debit']) }}</td></tr>
            <tr><td>Solde (crédit − débit)</td><td class="num" colspan="2">{{ fcfa($bilan['solde']) }}</td></tr>
        </tfoot>
    </table>
</div>
@endsection
