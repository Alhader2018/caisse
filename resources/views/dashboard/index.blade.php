@extends('layouts.app')
@section('title', 'Tableau de bord')
@section('content')
<div class="page-head">
    <div>
        <h1>Tableau de bord</h1>
        <p>Journée du {{ $journee }} · écarts cumulés du {{ $since }} au {{ $journee }}</p>
    </div>
</div>

<div class="kpis">
    <div class="kpi accent"><div class="lbl">Dettes PDV (toutes têtes de pont)</div><div class="val neg">{{ fcfa($debts['total_debt']) }}</div><div class="meta">{{ $debts['debtors_count'] }} PDV · {{ $debts['overdue_count'] }} en retard ≥ 3 j</div></div>
    <div class="kpi"><div class="lbl">Réclamations actives</div><div class="val">{{ $openRecs }}</div></div>
    <div class="kpi"><div class="lbl">Écart espèces cumulé (30 j)</div><div class="val {{ ecart_class(collect($rows)->sum('ecart_cumul')) }}">{{ fcfa(collect($rows)->sum('ecart_cumul'), true) }}</div></div>
    <div class="kpi"><div class="lbl">Écarts de report cumulés (30 j)</div><div class="val {{ ecart_class(collect($rows)->sum('report_cumul')) }}">{{ fcfa(collect($rows)->sum('report_cumul'), true) }}</div><div class="meta">Argent entré ou sorti entre deux journées</div></div>
</div>

@if (collect($rows)->isEmpty())
    <div class="alert alert-info"><strong>Aucune tête de pont</strong> Créez votre première tête de pont dans <a href="{{ route('admin.tdps') }}">Têtes de pont</a>, puis les comptes dans <a href="{{ route('admin.users') }}">Utilisateurs</a>.</div>
@endif

<h2>État des caisses du {{ $journee }}</h2>
<div class="table-wrap">
    <table>
        <thead><tr><th>Tête de pont</th><th>Session</th><th class="num">Espèces théo.</th><th class="num">UV théo.</th><th class="num">En attente</th><th class="num">Écart clôture</th><th class="num">Écart cumulé 30 j</th><th class="num">Reports 30 j</th></tr></thead>
        <tbody>
        @foreach ($rows as $r)
            <tr>
                <td><strong>{{ $r['tdp']->nom }}</strong><span class="sub">{{ $r['tdp']->code }}</span></td>
                <td>
                    @if (!$r['session'])<span class="badge badge-danger">Non ouverte</span>
                    @elseif ($r['session']->isOpen())<span class="badge badge-ok">Ouverte</span>
                    @else<span class="badge badge-muted">Clôturée</span>@endif
                </td>
                <td class="num">{{ $r['summary'] ? fcfa($r['summary']['theorique_esp']) : '—' }}</td>
                <td class="num">{{ $r['summary'] ? fcfa($r['summary']['theorique_uv']) : '—' }}</td>
                <td class="num">{{ $r['pending'] ?: '—' }}</td>
                <td class="num">{{ $r['session'] && !$r['session']->isOpen() ? fcfa($r['session']->ecart_especes, true) : '—' }}</td>
                <td class="num"><strong class="{{ ecart_class($r['ecart_cumul']) }}">{{ fcfa($r['ecart_cumul'], true) }}</strong><span class="sub">{{ $r['jours_ecart'] }} jour(s) sur {{ $r['jours_clotures'] }}</span></td>
                <td class="num"><strong class="{{ ecart_class($r['report_cumul']) }}">{{ fcfa($r['report_cumul'], true) }}</strong><span class="sub">{{ $r['jours_report'] }} fois</span></td>
            </tr>
        @endforeach
        </tbody>
    </table>
</div>

<h2>Journées avec écart (30 derniers jours)</h2>
<div class="table-wrap">
    <table>
        <thead><tr><th>Journée</th><th>Tête de pont</th><th class="num">Écart espèces</th><th class="num">Écart UV</th><th class="num">Écart de report</th><th>Explication</th></tr></thead>
        <tbody>
        @forelse ($recentEcarts as $s)
            <tr>
                <td>{{ $s->journeeIso() }}</td>
                <td>{{ $s->teteDePont->nom }}<span class="sub">{{ $s->closedBy?->nom ?? $s->openedBy?->nom }}</span></td>
                <td class="num"><strong class="{{ ecart_class($s->ecart_especes) }}">{{ $s->ecart_especes !== null ? fcfa($s->ecart_especes, true) : '—' }}</strong></td>
                <td class="num">{{ $s->ecart_uv !== null ? fcfa($s->ecart_uv, true) : '—' }}</td>
                <td class="num">{{ (int) $s->ecart_report_especes !== 0 ? fcfa($s->ecart_report_especes, true) : '—' }}</td>
                <td class="small">{{ $s->note }}@if ($s->motif_report)<span class="sub">Report : {{ $s->motif_report }}</span>@endif</td>
            </tr>
        @empty
            <tr><td colspan="6" class="empty">Aucun écart sur la période.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
@endsection
