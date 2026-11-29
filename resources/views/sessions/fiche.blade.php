@extends('layouts.print')
@section('title', 'Fiche de session ' . $session->journeeIso())
@section('content')
@php $open = $session->isOpen(); @endphp
<div class="row between">
    <div>
        <h1>Fiche de caisse — journée du {{ $session->journeeIso() }}</h1>
        <p>Tête de pont : <strong>{{ $session->teteDePont->label() }}</strong> · Statut : <strong>{{ $open ? 'OUVERTE (état provisoire)' : 'CLÔTURÉE' }}</strong></p>
        <p class="small">Ouverture {{ $session->opened_at?->format('H:i') }}@if ($session->openedBy) ({{ $session->openedBy->nom }})@endif
            · Clôture {{ $open ? 'en cours' : $session->closed_at?->format('H:i') }}@if (!$open && $session->closedBy) ({{ $session->closedBy->nom }})@endif</p>
    </div>
</div>

<div class="boxes">
    <div class="box">
        <h3>Caisse espèces</h3>
        <div class="line"><span>Solde d'ouverture</span><span>{{ fcfa($session->solde_ouv_especes) }}</span></div>
        <div class="line"><span>Entrées espèces</span><span>+{{ fcfa($summary['entrees_esp']) }}</span></div>
        <div class="line"><span>Sorties espèces</span><span>−{{ fcfa($summary['sorties_esp']) }}</span></div>
        <div class="line"><span>Solde théorique</span><strong>{{ fcfa($open ? $summary['theorique_esp'] : $session->theorique_especes) }}</strong></div>
        <div class="line"><span>Espèces comptées</span><span>{{ $session->solde_ferm_especes !== null ? fcfa($session->solde_ferm_especes) : '—' }}</span></div>
        <div class="line"><span>Écart espèces</span><strong>{{ $session->ecart_especes !== null ? ($session->ecart_especes === 0 ? '0 F (OK)' : fcfa($session->ecart_especes, true)) : '—' }}</strong></div>
    </div>
    <div class="box">
        <h3>Stock UV</h3>
        <div class="line"><span>Solde d'ouverture</span><span>{{ fcfa($session->solde_ouv_uv) }}</span></div>
        <div class="line"><span>Entrées UV</span><span>+{{ fcfa($summary['entrees_uv']) }}</span></div>
        <div class="line"><span>Sorties UV</span><span>−{{ fcfa($summary['sorties_uv']) }}</span></div>
        <div class="line"><span>Solde théorique</span><strong>{{ fcfa($open ? $summary['theorique_uv'] : $session->theorique_uv) }}</strong></div>
        <div class="line"><span>Solde UV opérateur</span><span>{{ $session->solde_ferm_uv !== null ? fcfa($session->solde_ferm_uv) : '—' }}</span></div>
        <div class="line"><span>Écart UV</span><strong>{{ $session->ecart_uv !== null ? ($session->ecart_uv === 0 ? '0 F (OK)' : fcfa($session->ecart_uv, true)) : '—' }}</strong></div>
    </div>
</div>

@if ($session->hasReportGap())
    <p class="small"><strong>Écart de report à l'ouverture :</strong>
        espèces {{ fcfa($session->ecart_report_especes, true) }} (clôture précédente {{ fcfa($session->report_ref_especes) }}) ·
        UV {{ fcfa($session->ecart_report_uv, true) }} (clôture précédente {{ fcfa($session->report_ref_uv) }}) —
        Motif : {{ $session->motif_report ?: 'NON RENSEIGNÉ' }}</p>
@endif
@if ($session->note)<p class="small"><strong>Observation :</strong> {{ $session->note }}</p>@endif
<p class="small">Crédit accordé aux PDV : <strong>{{ fcfa($summary['credit']) }}</strong></p>

<h3>Opérations validées ({{ $ops->count() }})</h3>
<table>
    <thead><tr><th>Heure</th><th>Opération</th><th>PDV / compte</th><th class="num">Montant</th><th>Règlement</th><th>Réf.</th></tr></thead>
    <tbody>
    @forelse ($ops as $op)
        <tr><td>{{ $op->heure }}</td><td>{{ $op->shortLabel() }}</td><td>{{ $op->target() }}@if ($op->pdv?->responsable) ({{ $op->pdv->responsable }})@endif</td>
            <td class="num">{{ fcfa($op->montant) }}</td><td>{{ $op->reglementLabel() }}</td><td>{{ $op->reference_op ?: '—' }}</td></tr>
    @empty
        <tr><td colspan="6" class="empty">Aucune opération validée.</td></tr>
    @endforelse
    </tbody>
</table>

<div class="signs">
    <div class="sign">Signature tête de pont ({{ $session->closedBy?->nom ?? $session->openedBy?->nom }})</div>
    <div class="sign">Visa superviseur / contrôle</div>
</div>
@endsection
