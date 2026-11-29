@extends('layouts.app')
@section('title', 'Comptes PDV')
@section('content')
@php
    $user = auth()->user();
    $qs = fn (array $extra) => route('pdv', array_merge(request()->except('page'), $extra));
@endphp
<section class="tab-panel" data-tab-panel="pdv">
    <div class="section-header">
        <div>
            <h2>Comptes des PDV &amp; suivi des impayés</h2>
            <p class="hint" style="margin:2px 0 0">Dette = UV reçues − annulé − payé espèces − payé en UV ({{ $toutes ? 'toutes têtes de pont confondues' : 'tête de pont ' . ($tdp?->nom ?? '') }}).</p>
        </div>
        <div class="no-print" style="display:flex;gap:8px;flex-wrap:wrap">
            @if ($counts['debtors'] > 0)<a class="btn btn-sm btn-danger" href="{{ $qs(['export' => 'csv', 'csv' => 'impayes']) }}">Exporter impayés (CSV)</a>@endif
            @if ($counts['all'] > 0)<a class="btn btn-sm" href="{{ $qs(['export' => 'csv', 'csv' => 'tout']) }}">Exporter tout (CSV)</a>@endif
        </div>
    </div>

    <div class="kpi-grid" style="margin-bottom:14px">
        <article class="kpi-card">
            <div class="kpi-label">Total dettes impayées</div>
            <div class="kpi-value" style="color:var(--danger)">{{ fcfa($totals['total_debt']) }}</div>
            <div class="kpi-meta">{{ $totals['debtors_count'] }} PDV débiteur{{ $totals['debtors_count'] > 1 ? 's' : '' }}</div>
        </article>
        <article class="kpi-card">
            <div class="kpi-label">Non retournés (sans paiement)</div>
            <div class="kpi-value" style="color:var(--danger)">{{ $totals['unreturned_count'] }}</div>
            <div class="kpi-meta">Montant : {{ fcfa($totals['unreturned_amount']) }}</div>
        </article>
        <article class="kpi-card">
            <div class="kpi-label">En retard (≥ 3 jours)</div>
            <div class="kpi-value" style="color:var(--warning)">{{ $totals['overdue_count'] }}</div>
            <div class="kpi-meta">{{ $totals['overdue_count'] > 0 ? 'À relancer en priorité' : 'Aucun retard ≥ 3 jours' }}</div>
        </article>
    </div>

    <form method="get" action="{{ route('pdv') }}" class="no-print">
        <input type="hidden" name="filtre" value="{{ $filtre }}">
        <div class="inline-controls">
            <div class="field">
                <label for="pdvScopeSelect">Périmètre</label>
                <select id="pdvScopeSelect" name="perimetre" onchange="document.getElementById('pdvDateInputsWrap').classList.toggle('hidden', this.value !== 'range')">
                    <option value="all" @selected($all)>Tout l'historique (recommandé)</option>
                    <option value="range" @selected(!$all)>Période précise (62 j max)</option>
                </select>
            </div>
            <div id="pdvDateInputsWrap" class="{{ $all ? 'hidden' : '' }}" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
                <div class="field"><label for="pdvFromInput">Du</label><input id="pdvFromInput" name="from" type="date" value="{{ $from }}"></div>
                <div class="field"><label for="pdvToInput">Au</label><input id="pdvToInput" name="to" type="date" value="{{ $to }}"></div>
            </div>
            @unless ($user->isScoped())
                <div class="field">
                    <label for="pdvTdpSelect">Têtes de pont</label>
                    <select id="pdvTdpSelect" name="tdp">
                        <option value="toutes" @selected($toutes)>Toutes</option>
                        <option value="courante" @selected(!$toutes)>{{ $tdp?->nom ?? 'Tête de pont courante' }}</option>
                    </select>
                </div>
            @endunless
            <button type="submit" class="btn btn-primary">Actualiser</button>
        </div>

        <div class="val-toolbar" style="margin-top:10px">
            <div class="tabs-row" style="margin:0">
                @foreach (['debtors' => 'Avec dette', 'unreturned' => 'Non retournés', 'overdue' => 'En retard ≥ 3j', 'all' => 'Tous'] as $k => $lbl)
                    <a class="tab-btn {{ $filtre === $k ? 'active' : '' }}" href="{{ $qs(['filtre' => $k]) }}">{{ $lbl }} ({{ $counts[$k] }})</a>
                @endforeach
            </div>
            <input name="q" type="search" value="{{ request('q') }}" placeholder="Filtrer PDV, nom, tél, TDP…" style="max-width:250px">
        </div>
    </form>

    @if ($error)<div class="flash flash-error">{{ $error }}</div>@endif

    <div class="table-wrap">
        <table>
            <thead>
            <tr>
                <th>PDV / Responsable</th>
                <th>Dernier crédit</th>
                <th>Dernier retour</th>
                <th class="num">UV reçues</th>
                <th class="num">Payé (Esp. / UV)</th>
                <th class="num">Annulé</th>
                <th class="num">Reste dû</th>
                <th class="no-print" style="text-align:right">Actions</th>
            </tr>
            </thead>
            <tbody>
            @forelse ($rows as $r)
                @php
                    $subInfo = implode(' · ', array_filter([$r['responsable'], $r['telephone'], $r['tdp_names']]));
                    $d = $r['days_overdue'];
                    $color = $r['reste_du'] > 0 ? 'var(--danger)' : ($r['reste_du'] < 0 ? 'var(--info)' : 'var(--ok)');
                    $period = request()->only(['perimetre', 'from', 'to', 'tdp']);
                @endphp
                <tr class="{{ $r['never_returned'] ? 'pdv-row-unreturned' : '' }}">
                    <td><strong>{{ fpdv($r['pdv']) }}</strong>@if ($subInfo)<span class="cell-sub">{{ $subInfo }}</span>@endif</td>
                    <td>
                        @if ($r['last_credit_date'])<strong>{{ $r['last_credit_date'] }}</strong>@else<span class="cell-sub">—</span>@endif
                        <div style="margin-top:3px">
                            @if ($r['reste_du'] > 0)
                                <span class="badge {{ $d >= 7 ? 'badge-danger' : ($d >= 2 ? 'badge-warn' : 'badge-muted') }}">{{ $d === 0 ? "Aujourd'hui" : "J+{$d}" }}</span>
                            @else
                                <span class="badge badge-ok">Soldé</span>
                            @endif
                        </div>
                    </td>
                    <td>
                        @if ($r['never_returned'])
                            <span class="badge badge-danger">{{ $r['last_retour_date'] ? 'Non retourné depuis crédit' : 'Jamais retourné' }}</span>
                            @if ($r['last_retour_date'])<span class="cell-sub">Ancien : {{ $r['last_retour_date'] }}</span>@endif
                        @elseif ($r['last_retour_date'])
                            <strong>{{ $r['last_retour_date'] }}</strong>
                        @else
                            <span class="cell-sub">—</span>
                        @endif
                    </td>
                    <td class="num">{{ fcfa($r['uv_recues']) }}</td>
                    <td class="num"><strong>{{ fcfa($r['paye_especes'] + $r['paye_uv']) }}</strong><span class="cell-sub">Esp. {{ fcfa($r['paye_especes']) }} · UV {{ fcfa($r['paye_uv']) }}</span></td>
                    <td class="num">{{ fcfa($r['annule']) }}</td>
                    <td class="num"><strong style="color:{{ $color }}">{{ fcfa($r['reste_du']) }}</strong></td>
                    <td class="cell-actions no-print">
                        <a class="btn-link" href="{{ route('pdv.statement', array_merge(['numero' => $r['pdv']], $period)) }}">Relevé</a>
                        @if ($user->canManage() && $r['reste_du'] > 0)
                            <a class="btn-link danger" href="{{ route('reclamations', ['pdv' => $r['pdv'], 'contact' => $r['responsable'], 'categorie' => 'retour_non_confirme', 'declare' => $r['reste_du'], 'description' => 'Dette non soldée : ' . fcfa($r['reste_du']) . ' (' . ($r['never_returned'] ? 'aucun retour depuis crédit' : 'retard J+' . $d) . ')']) }}">Réclamer</a>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="8" class="empty-cell">Aucun PDV dans cette sélection.</td></tr>
            @endforelse
            </tbody>
            @if ($rows->isNotEmpty())
                <tfoot>
                <tr>
                    <th>Total ({{ $rows->count() }})</th><th></th><th></th>
                    <th class="num">{{ fcfa($rows->sum('uv_recues')) }}</th>
                    <th class="num">{{ fcfa($rows->sum('paye_especes') + $rows->sum('paye_uv')) }}</th>
                    <th class="num">{{ fcfa($rows->sum('annule')) }}</th>
                    <th class="num" style="color:var(--danger)">{{ fcfa($rows->sum('reste_du')) }}</th>
                    <th class="no-print"></th>
                </tr>
                </tfoot>
            @endif
        </table>
    </div>
</section>
@endsection
