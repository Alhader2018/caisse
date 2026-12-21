@extends('layouts.app')
@section('title', 'Tableau de bord')
@section('content')
@php
    $ecartHtml = function ($v) {
        if ($v === null) return '<span class="ecart-val">—</span>';
        return '<span class="ecart-val ' . ($v === 0 ? 'ok' : 'diff') . '">' . e($v === 0 ? '0 F (OK)' : fcfa($v, true)) . '</span>';
    };
    $s = $daySession;
@endphp
<section class="tab-panel" data-tab-panel="dashboard">
    <div class="section-header">
        <div>
            <h2>Tableau de bord de la journée</h2>
            <p class="hint" style="margin:3px 0 0">{{ $tdp?->label() }} · journée du {{ $journee }} · chaque achat et chaque retour d'UV, avec son règlement. La caisse et le stock d'UV se calculent tout seuls.</p>
        </div>
        <div class="no-print" style="display:flex;gap:8px;flex-wrap:wrap">
            <a class="btn btn-sm" href="{{ route('tableau') }}">Actualiser</a>
            @if (auth()->user()->isAdmin())<a class="btn btn-sm" href="{{ route('admin.tdps') }}">Paramètres</a>@endif
            <button type="button" class="btn btn-sm" onclick="window.print()">Aperçu avant impression</button>
        </div>
    </div>

    <div class="kpi-grid">
        <article class="kpi-card">
            <div class="kpi-label">Caisse théorique (espèces)</div>
            <div class="kpi-value">{{ fcfa($day['theorique_esp'] ?? 0) }}</div>
            <div class="kpi-meta">Fond {{ fcfa($day['fond'] ?? 0) }} · +{{ fcfa($day['entrees_esp'] ?? 0) }} · −{{ fcfa($day['sorties_esp'] ?? 0) }}</div>
        </article>
        <article class="kpi-card">
            <div class="kpi-label">Stock d'UV théorique</div>
            <div class="kpi-value">{{ fcfa($day['theorique_uv'] ?? 0) }}</div>
            <div class="kpi-meta">Matin {{ fcfa($day['uv_debut'] ?? 0) }} · +{{ fcfa($day['entrees_uv'] ?? 0) }} · −{{ fcfa($day['sorties_uv'] ?? 0) }}</div>
        </article>
        <article class="kpi-card">
            <div class="kpi-label">Crédit accordé aux PDV ce jour</div>
            <div class="kpi-value">{{ fcfa($day['credit'] ?? 0) }}</div>
            <div class="kpi-meta">Achats d'UV à crédit sur la journée</div>
        </article>
    </div>

    @if ($debts['debtors_count'] > 0)
        <div class="debt-overview-bar no-print" style="margin-bottom:14px">
            <div>
                <strong>Suivi impayés PDV :</strong>
                <span>{{ fcfa($debts['total_debt']) }} dus par {{ $debts['debtors_count'] }} PDV · {{ $debts['unreturned_count'] }} non retourné(s) · {{ $debts['overdue_count'] }} en retard ≥ 3 j · {{ $openRecs }} réclamation(s) ouverte(s)</span>
            </div>
            <a class="btn btn-sm btn-danger" href="{{ route('pdv', ['filtre' => 'unreturned']) }}">Voir les non retournés →</a>
        </div>
    @endif

    <div class="dash-details-grid">
        <div class="cloture-box">
            <h3>Synthèse espèces</h3>
            <div class="dash-row"><span>Fond de caisse (matin)</span><strong class="num">{{ fcfa($day['fond'] ?? 0) }}</strong></div>
            <div class="dash-row"><span>Entrées espèces</span><strong class="num" style="color:var(--ok)">+{{ fcfa($day['entrees_esp'] ?? 0) }}</strong></div>
            <div class="dash-row"><span>Sorties espèces</span><strong class="num" style="color:var(--danger)">−{{ fcfa($day['sorties_esp'] ?? 0) }}</strong></div>
            @if ($s && (int) $s->ecart_report_especes !== 0)
                <div class="dash-row"><span>Écart de report à l'ouverture</span><strong class="num" style="color:var(--danger)" title="{{ $s->motif_report }}">{{ fcfa($s->ecart_report_especes, true) }}</strong></div>
            @endif
            <div class="dash-row"><span>Espèces comptées (fermeture)</span><strong class="num">{{ $s?->solde_ferm_especes !== null && $s ? fcfa($s->solde_ferm_especes) : '—' }}</strong></div>
            <div class="ecart-row"><span>Écart espèces</span>{!! $ecartHtml($s?->ecart_especes) !!}</div>
        </div>
        <div class="cloture-box">
            <h3>Synthèse UV</h3>
            <div class="dash-row"><span>Stock UV (matin)</span><strong class="num">{{ fcfa($day['uv_debut'] ?? 0) }}</strong></div>
            <div class="dash-row"><span>Entrées UV (retours / réceptions)</span><strong class="num" style="color:var(--ok)">+{{ fcfa($day['entrees_uv'] ?? 0) }}</strong></div>
            <div class="dash-row"><span>Sorties UV (achats PDV / envois)</span><strong class="num" style="color:var(--danger)">−{{ fcfa($day['sorties_uv'] ?? 0) }}</strong></div>
            <div class="dash-row"><span>Stock UV (fermeture)</span><strong class="num">{{ $s?->solde_ferm_uv !== null && $s ? fcfa($s->solde_ferm_uv) : '—' }}</strong></div>
            <div class="ecart-row"><span>Écart UV</span>{!! $ecartHtml($s?->ecart_uv) !!}</div>
        </div>
    </div>

    <div class="dash-footer-meta">
        <span>{{ $day['ops_count'] ?? 0 }} validée{{ ($day['ops_count'] ?? 0) > 1 ? 's' : '' }}@if ($dayPending > 0) · {{ $dayPending }} en attente @endif sur la journée</span>
        <span>Session : {{ !$s ? 'non ouverte' : mb_strtolower($s->libelleStatut()) }}</span>
    </div>
</section>

<section class="tab-panel">
    <div class="section-header">
        <div>
            <h2>Toutes les têtes de pont</h2>
            <p class="hint" style="margin:3px 0 0">État des caisses du {{ $journee }} et écarts cumulés sur 30 jours (du {{ $since }} au {{ $journee }}).</p>
        </div>
    </div>
    @if (count($rows) === 0)
        <div class="funds-alert-banner"><div><strong>Aucune tête de pont</strong><span class="funds-alert-sub">Créez votre première tête de pont dans Paramètres, puis les comptes utilisateurs.</span></div>
            <a class="btn btn-sm btn-primary" href="{{ route('admin.tdps') }}">Paramètres →</a></div>
    @endif
    <div class="table-wrap">
        <table>
            <thead>
            <tr>
                <th>Tête de pont</th><th>Session</th><th class="num">Espèces théo.</th><th class="num">UV théo.</th><th class="num">En attente</th>
                <th class="num">Écart clôture</th><th class="num">Écart cumulé 30 j</th><th class="num">Reports 30 j</th>
            </tr>
            </thead>
            <tbody>
            @foreach ($rows as $r)
                <tr>
                    <td><strong>{{ $r['tdp']->nom }}</strong><span class="cell-sub">{{ $r['tdp']->code }}</span></td>
                    <td>
                        @if (!$r['session'])<span class="badge badge-danger">Non ouverte</span>
                        @elseif ($r['session']->isOpen())<span class="badge {{ $r['session']->especesCloturees() ? 'badge-warn' : 'badge-ok' }}">{{ $r['session']->libelleStatut() }}</span>
                        @else<span class="badge badge-muted">Clôturée</span>@endif
                    </td>
                    <td class="num">{{ $r['summary'] ? fcfa($r['summary']['theorique_esp']) : '—' }}</td>
                    <td class="num">{{ $r['summary'] ? fcfa($r['summary']['theorique_uv']) : '—' }}</td>
                    <td class="num">{{ $r['pending'] ?: '—' }}</td>
                    <td class="num">{!! $r['session'] && $r['session']->especesCloturees() ? $ecartHtml($r['session']->ecart_especes) : '<span class="cell-sub">—</span>' !!}</td>
                    <td class="num">{!! $ecartHtml($r['ecart_cumul']) !!}<span class="cell-sub">{{ $r['jours_ecart'] }} jour(s) sur {{ $r['jours_clotures'] }}</span></td>
                    <td class="num">{!! $ecartHtml($r['report_cumul']) !!}<span class="cell-sub">{{ $r['jours_report'] }} fois</span></td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</section>

<section class="tab-panel">
    <div class="section-header">
        <div>
            <h2>Journées avec écart <span class="badge badge-muted" style="margin-left:6px">30 derniers jours</span></h2>
            <p class="hint" style="margin:3px 0 0">Écarts de clôture et écarts de report entre deux journées, avec leur explication.</p>
        </div>
    </div>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Journée</th><th>Tête de pont</th><th class="num">Écart espèces</th><th class="num">Écart UV</th><th class="num">Écart de report</th><th>Explication</th></tr></thead>
            <tbody>
            @forelse ($recentEcarts as $e)
                <tr>
                    <td><strong>{{ $e->journeeIso() }}</strong></td>
                    <td>{{ $e->teteDePont->nom }}<span class="cell-sub">{{ $e->closedBy?->nom ?? $e->openedBy?->nom }}</span></td>
                    <td class="num">{!! $ecartHtml($e->ecart_especes) !!}</td>
                    <td class="num">{!! $ecartHtml($e->ecart_uv) !!}</td>
                    <td class="num">{!! (int) $e->ecart_report_especes !== 0 ? $ecartHtml($e->ecart_report_especes) : '<span class="cell-sub">—</span>' !!}</td>
                    <td>{{ $e->note }}@if ($e->motif_report)<span class="cell-sub">Report : {{ $e->motif_report }}</span>@endif</td>
                </tr>
            @empty
                <tr><td colspan="6" class="empty-cell">Aucun écart sur la période.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</section>

<section class="tab-panel">
    <div class="section-header">
        <div>
            <h2>Saisies validées par leur auteur <span class="badge {{ $autoValidees->isNotEmpty() ? 'badge-warn' : 'badge-muted' }}" style="margin-left:6px">7 derniers jours · ≥ {{ fcfa($seuil) }}</span></h2>
            <p class="hint" style="margin:3px 0 0">Opérations saisies par une tête de pont et validées par elle-même, sans second contrôle. À vérifier par l'administrateur (rapprochement, réclamation si besoin).</p>
        </div>
    </div>
    <div class="table-wrap">
        <table>
            <thead><tr><th>Journée</th><th>Tête de pont</th><th>Opération</th><th>PDV / compte</th><th class="num">Montant</th><th>Saisie et validée par</th></tr></thead>
            <tbody>
            @forelse ($autoValidees as $o)
                <tr>
                    <td><strong>{{ $o->journee->format('d/m/Y') }}</strong><span class="cell-sub">{{ $o->heure }}</span></td>
                    <td>{{ $o->teteDePont?->nom }}</td>
                    <td>{{ $o->fullLabel() }}@if ($o->motif_modification)<span class="cell-sub">Modifiée : {{ $o->motif_modification }}</span>@endif</td>
                    <td>{{ $o->target() }}@if ($o->pdv?->responsable)<span class="cell-sub">{{ $o->pdv->responsable }}</span>@endif</td>
                    <td class="num"><strong>{{ fcfa($o->montant) }}</strong></td>
                    <td>{{ $o->createdBy?->nom }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="empty-cell">Aucune saisie importante validée par son auteur sur la période.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</section>
@endsection
