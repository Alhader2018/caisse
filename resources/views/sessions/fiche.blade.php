@extends('layouts.print')
@section('title', 'Fiche de session ' . $session->journeeIso())
@section('content')
@php
    $open = $session->isOpen();
    $theoEsp = $open ? $summary['theorique_esp'] : $session->theorique_especes;
    $theoUv = $open ? $summary['theorique_uv'] : $session->theorique_uv;
    $ecart = fn ($v) => $v === null ? '—' : ($v === 0 ? '0 F (OK)' : fcfa($v, true));
@endphp
<div class="sps-header">
    <div>
        <h1>Fiche de session de caisse — Session du {{ $session->journeeIso() }}</h1>
        <div class="sps-meta">
            Tête de pont : <strong>{{ $session->teteDePont->label() }}</strong>
            · Journée : <strong>{{ $session->journeeIso() }}</strong>
            · Statut : <strong>{{ !$open ? 'FERMÉE' : ($session->especesCloturees() ? 'ESPÈCES CLÔTURÉES (UV provisoire)' : 'OUVERTE (état provisoire)') }}</strong>
        </div>
        <div class="sps-meta">
            Ouverture : {{ $session->opened_at?->format('H:i') }}@if ($session->openedBy) ({{ $session->openedBy->nom }})@endif
            · Clôture espèces : {{ $session->especesCloturees() ? $session->closed_at?->format('H:i') : 'En cours' }}@if ($session->especesCloturees() && $session->closedBy) ({{ $session->closedBy->nom }})@endif
        </div>
    </div>
    <div class="sps-meta" style="text-align:right">Imprimé le<br>{{ now()->format('d/m/Y H:i') }}</div>
</div>

<div class="sps-grid">
    <div class="sps-box">
        <h3>Caisse Espèces</h3>
        <div class="sps-row"><span>Solde d'ouverture espèces</span><span>{{ fcfa($session->solde_ouv_especes) }}</span></div>
        <div class="sps-row"><span>Entrées espèces</span><span>+{{ fcfa($summary['entrees_esp']) }}</span></div>
        <div class="sps-row"><span>Sorties espèces</span><span>−{{ fcfa($summary['sorties_esp']) }}</span></div>
        <div class="sps-row"><span>Solde théorique</span><span>{{ fcfa($theoEsp) }}</span></div>
        <div class="sps-row"><span>Solde de fermeture compté</span><span>{{ $session->solde_ferm_especes !== null ? fcfa($session->solde_ferm_especes) : '—' }}</span></div>
        <div class="sps-row"><span>Écart espèces</span><span>{{ $ecart($session->ecart_especes) }}</span></div>
    </div>
    <div class="sps-box">
        <h3>Stock UV</h3>
        <div class="sps-row"><span>Solde d'ouverture UV</span><span>{{ fcfa($session->solde_ouv_uv) }}</span></div>
        <div class="sps-row"><span>Entrées UV</span><span>+{{ fcfa($summary['entrees_uv']) }}</span></div>
        <div class="sps-row"><span>Sorties UV</span><span>−{{ fcfa($summary['sorties_uv']) }}</span></div>
        <div class="sps-row"><span>Solde UV théorique</span><span>{{ fcfa($theoUv) }}</span></div>
        <div class="sps-row"><span>Solde UV fermeture (opérateur)</span><span>{{ $session->solde_ferm_uv !== null ? fcfa($session->solde_ferm_uv) : '—' }}</span></div>
        <div class="sps-row"><span>Écart UV</span><span>{{ $ecart($session->ecart_uv) }}</span></div>
    </div>
</div>

@if ($session->hasReportGap())
    <p style="font-size:12px;margin:0 0 12px"><strong>Écart de report à l'ouverture :</strong>
        Espèces {{ fcfa($session->ecart_report_especes, true) }} (fermeture précédente {{ fcfa($session->report_ref_especes) }})
        · UV {{ fcfa($session->ecart_report_uv, true) }} (fermeture précédente {{ fcfa($session->report_ref_uv) }})
        — Motif : {{ $session->motif_report ?: 'NON RENSEIGNÉ' }}</p>
@endif
@if ($session->note)<p style="font-size:12px;margin:0 0 12px"><strong>Observation :</strong> {{ $session->note }}</p>@endif

<h3 style="font-size:13px;margin:10px 0 6px">Opérations de la session ({{ $ops->count() }})</h3>
<table>
    <thead><tr><th>Heure</th><th>Opération</th><th>PDV / compte</th><th class="num">Montant</th><th>Règlement</th><th>Réf.</th></tr></thead>
    <tbody>
    @forelse ($ops as $op)
        <tr>
            <td>{{ $op->heure ?: '—' }}</td>
            <td>{{ $op->shortLabel() }}</td>
            <td>{{ $op->target() }}@if ($op->pdv?->responsable) ({{ $op->pdv->responsable }})@endif</td>
            <td class="num">{{ fcfa($op->montant) }}</td>
            <td>{{ $op->reglementLabel() }}</td>
            <td>{{ $op->reference_op ?: '—' }}</td>
        </tr>
    @empty
        <tr><td colspan="6" style="text-align:center;color:#666;padding:12px">Aucune opération dans cette session.</td></tr>
    @endforelse
    </tbody>
</table>

<div class="sps-signatures">
    <div class="sps-sig-box">Signature Caissier ({{ $session->closedBy?->nom ?? $session->openedBy?->nom }})</div>
    <div class="sps-sig-box">Visa Superviseur / Contrôle</div>
</div>
@endsection
