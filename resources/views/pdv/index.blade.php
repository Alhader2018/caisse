@extends('layouts.app')
@section('title', 'Comptes PDV')
@section('content')
@php
    $user = auth()->user();
    $qs = fn (array $extra) => route('pdv', array_merge(request()->except('page'), $extra));
@endphp
<div class="page-head">
    <div>
        <h1>Comptes des PDV</h1>
        <p>Dette = UV reçues − doublons annulés − payé en espèces − payé en UV · opérations validées uniquement ·
            {{ $toutes ? 'toutes les têtes de pont' : ($tdp?->nom ?? '') }} · {{ $all ? 'tout l\'historique' : "du {$from} au {$to}" }}</p>
    </div>
    <div class="row no-print">
        <a class="btn" href="{{ $qs(['export' => 'csv']) }}">Exporter CSV</a>
        <a class="btn" href="{{ $qs(['export' => 'csv', 'impayes' => 1]) }}">CSV des impayés</a>
        <button class="btn" type="button" onclick="window.print()">Imprimer</button>
    </div>
</div>

<form class="card filters no-print" method="get" action="{{ route('pdv') }}">
    <div class="field"><label for="from">Du</label><input id="from" type="date" name="from" value="{{ $from }}" @disabled($all)></div>
    <div class="field"><label for="to">Au</label><input id="to" type="date" name="to" value="{{ $to }}" @disabled($all)></div>
    <label class="check"><input type="checkbox" name="all" value="1" @checked($all)> Tout l'historique</label>
    @unless ($user->isScoped())
        <label class="check"><input type="checkbox" name="toutes" value="1" @checked($toutes)> Toutes les têtes de pont</label>
    @endunless
    <label class="check"><input type="checkbox" name="impayes" value="1" @checked(request()->boolean('impayes'))> Impayés seulement</label>
    <div class="field grow"><label for="q">Recherche</label><input id="q" name="q" value="{{ request('q') }}" placeholder="N° PDV, responsable, téléphone…"></div>
    <button class="btn btn-primary" type="submit">Afficher</button>
</form>

@if ($error)
    <div class="alert alert-error">{{ $error }}</div>
@else
    <div class="kpis">
        <div class="kpi accent"><div class="lbl">Total des dettes</div><div class="val neg">{{ fcfa($totals['total_debt']) }}</div><div class="meta">{{ $totals['debtors_count'] }} PDV débiteur(s)</div></div>
        <div class="kpi"><div class="lbl">Jamais remboursés</div><div class="val">{{ $totals['unreturned_count'] }}</div><div class="meta">{{ fcfa($totals['unreturned_amount']) }}</div></div>
        <div class="kpi"><div class="lbl">Retard ≥ 3 jours</div><div class="val">{{ $totals['overdue_count'] }}</div></div>
        <div class="kpi"><div class="lbl">UV distribuées</div><div class="val">{{ fcfa($totals['uv_recues']) }}</div><div class="meta">Payé espèces {{ fcfa($totals['paye_especes']) }}</div></div>
    </div>

    <div class="table-wrap">
        <table>
            <thead><tr><th>PDV</th><th>Têtes de pont</th><th class="num">UV reçues</th><th class="num">Doublons</th><th class="num">Payé espèces</th><th class="num">Payé en UV</th><th class="num">Reste dû</th><th>Retard</th><th class="actions no-print">Relevé</th></tr></thead>
            <tbody>
            @forelse ($rows as $r)
                <tr>
                    <td><strong>{{ fpdv($r['pdv']) }}</strong><span class="sub">{{ $r['responsable'] ?: '—' }}@if ($r['telephone']) · {{ $r['telephone'] }}@endif</span></td>
                    <td class="small">{{ $r['tdp_names'] }}</td>
                    <td class="num">{{ fcfa($r['uv_recues']) }}</td>
                    <td class="num">{{ fcfa($r['annule']) }}</td>
                    <td class="num">{{ fcfa($r['paye_especes']) }}</td>
                    <td class="num">{{ fcfa($r['paye_uv']) }}</td>
                    <td class="num"><strong class="{{ $r['reste_du'] > 0 ? 'neg' : 'pos' }}">{{ fcfa($r['reste_du']) }}</strong></td>
                    <td>
                        @if ($r['reste_du'] > 0)
                            <span class="badge {{ $r['days_overdue'] >= 3 ? 'badge-danger' : 'badge-warn' }}">{{ $r['days_overdue'] }} j</span>
                            @if ($r['never_returned'])<span class="sub">Aucun paiement depuis le crédit</span>@endif
                        @else
                            <span class="badge badge-ok">À jour</span>
                        @endif
                    </td>
                    <td class="actions no-print"><a class="link-btn" href="{{ route('pdv.statement', array_merge(['numero' => $r['pdv']], request()->only(['from', 'to', 'all', 'toutes']))) }}">Relevé</a></td>
                </tr>
            @empty
                <tr><td colspan="9" class="empty">Aucun mouvement PDV sur cette période.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
@endif
@endsection
