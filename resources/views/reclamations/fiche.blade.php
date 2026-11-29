@extends('layouts.print')
@section('title', 'Réclamation ' . $r->numero_dossier)
@section('content')
@use('App\Support\Caisse')
<div class="sps-header">
    <div>
        <h1>Fiche de réclamation — {{ $r->numero_dossier }}</h1>
        <div class="sps-meta">
            Tête de pont : <strong>{{ $r->teteDePont->label() }}</strong> · Date : <strong>{{ $r->journee->format('Y-m-d') }}</strong>
            · Statut : <strong>{{ Caisse::REC_STATUTS[$r->statut]['label'] ?? $r->statut }}</strong>
        </div>
    </div>
    <div class="sps-meta" style="text-align:right">Imprimé le<br>{{ now()->format('d/m/Y H:i') }}</div>
</div>

<div class="sps-grid">
    <div class="sps-box">
        <h3>Réclamation</h3>
        <div class="sps-row"><span>Catégorie</span><span>{{ Caisse::REC_CATEGORIES[$r->categorie] ?? $r->categorie }}</span></div>
        <div class="sps-row"><span>PDV</span><span>{{ $r->pdv_numero ? fpdv($r->pdv_numero) : '—' }}</span></div>
        <div class="sps-row"><span>Contact</span><span>{{ $r->contact_nom ?: '—' }}</span></div>
        <div class="sps-row"><span>Référence opérateur</span><span>{{ $r->reference_op ?: '—' }}</span></div>
        <div class="sps-row"><span>Opération liée</span><span>{{ $r->operation ? "n° {$r->operation->id} · {$r->operation->shortLabel()} · {$r->operation->heure}" : '—' }}</span></div>
    </div>
    <div class="sps-box">
        <h3>Montants</h3>
        <div class="sps-row"><span>Montant déclaré</span><span>{{ fcfa($r->montant_declare) }}</span></div>
        <div class="sps-row"><span>Montant opérateur</span><span>{{ fcfa($r->montant_operateur) }}</span></div>
        <div class="sps-row"><span>Écart constaté</span><span>{{ fcfa($r->ecart, true) }}</span></div>
    </div>
</div>

<p style="font-size:12px;margin:0 0 8px"><strong>Description :</strong> {{ $r->description ?: '—' }}</p>
<p style="font-size:12px;margin:0 0 8px"><strong>Résolution :</strong> {{ $r->resolution_note ?: '—' }}@if ($r->resolvedBy) ({{ $r->resolvedBy->nom }}, {{ $r->resolved_at?->format('d/m/Y') }})@endif</p>
<p style="font-size:12px;margin:0"><strong>Ouvert par :</strong> {{ $r->createdBy?->nom ?? '—' }} le {{ $r->created_at?->format('d/m/Y H:i') }}</p>

<div class="sps-signatures">
    <div class="sps-sig-box">Signature Tête de pont</div>
    <div class="sps-sig-box">Visa Opérateur / Contrôle</div>
</div>
@endsection
