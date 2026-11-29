@extends('layouts.print')
@section('title', 'Réclamation ' . $r->numero_dossier)
@section('content')
@use('App\Support\Caisse')
<h1>Dossier de réclamation {{ $r->numero_dossier }}</h1>
<p>Tête de pont : <strong>{{ $r->teteDePont->label() }}</strong> · Date : <strong>{{ $r->journee->format('Y-m-d') }}</strong> ·
    Statut : <strong>{{ Caisse::REC_STATUTS[$r->statut]['label'] ?? $r->statut }}</strong></p>
<div class="box">
    <div class="line"><span>Catégorie</span><span>{{ Caisse::REC_CATEGORIES[$r->categorie] ?? $r->categorie }}</span></div>
    <div class="line"><span>PDV</span><span>{{ $r->pdv_numero ? fpdv($r->pdv_numero) : '—' }} {{ $r->contact_nom ? "({$r->contact_nom})" : '' }}</span></div>
    <div class="line"><span>Référence opérateur</span><span>{{ $r->reference_op ?: '—' }}</span></div>
    <div class="line"><span>Montant déclaré (journal)</span><span>{{ fcfa($r->montant_declare) }}</span></div>
    <div class="line"><span>Montant opérateur</span><span>{{ fcfa($r->montant_operateur) }}</span></div>
    <div class="line"><span>Écart constaté</span><strong>{{ fcfa($r->ecart, true) }}</strong></div>
    @if ($r->operation)<div class="line"><span>Opération liée</span><span>n° {{ $r->operation->id }} · {{ $r->operation->shortLabel() }} · {{ $r->operation->heure }}</span></div>@endif
</div>
<p><strong>Description :</strong> {{ $r->description ?: '—' }}</p>
<p><strong>Résolution :</strong> {{ $r->resolution_note ?: '—' }}@if ($r->resolvedBy) ({{ $r->resolvedBy->nom }}, {{ $r->resolved_at?->format('d/m/Y') }})@endif</p>
<p class="small">Ouvert par {{ $r->createdBy?->nom ?? '—' }} le {{ $r->created_at?->format('d/m/Y H:i') }}</p>
<div class="signs">
    <div class="sign">Signature tête de pont</div>
    <div class="sign">Visa opérateur / contrôle</div>
</div>
@endsection
