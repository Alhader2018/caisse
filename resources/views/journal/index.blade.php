@extends('layouts.app')
@section('title', 'Journal')
@section('content')
@php
    $user = auth()->user();
    $qs = fn (array $extra) => route('journal', array_merge(request()->except('page'), $extra));
@endphp
<div class="page-head">
    <div>
        <h1>Journal des opérations</h1>
        <p>{{ $tdp?->label() }} · {{ $from === $to ? "Journée du {$from}" : "Du {$from} au {$to}" }}</p>
    </div>
    <div class="row no-print">
        <a class="btn" href="{{ $qs(['export' => 'csv']) }}">Exporter CSV</a>
        <button class="btn" type="button" onclick="window.print()">Imprimer</button>
    </div>
</div>

<form class="card filters no-print" method="get" action="{{ route('journal') }}">
    @unless ($user->isAgent())
        <div class="field"><label for="from">Du</label><input id="from" type="date" name="from" value="{{ $from }}"></div>
        <div class="field"><label for="to">Au</label><input id="to" type="date" name="to" value="{{ $to }}"></div>
    @endunless
    <div class="field"><label for="h_from">De</label><input id="h_from" type="time" name="h_from" value="{{ $hFrom }}"></div>
    <div class="field"><label for="h_to">À</label><input id="h_to" type="time" name="h_to" value="{{ $hTo }}"></div>
    <div class="field grow"><label for="q">Recherche</label><input id="q" name="q" value="{{ $q }}" placeholder="PDV, nom, référence, montant…"></div>
    <input type="hidden" name="statut" value="{{ $statut }}">
    <button class="btn btn-primary" type="submit">Filtrer</button>
</form>

<div class="seg no-print" role="tablist">
    @foreach (['all' => 'Toutes', 'en_attente' => 'En attente', 'validee' => 'Validées', 'annulee' => 'Annulées'] as $k => $lbl)
        <a class="{{ $statut === $k ? 'active' : '' }}" href="{{ $qs(['statut' => $k]) }}">{{ $lbl }} ({{ $counts[$k] }})</a>
    @endforeach
</div>

<div class="table-wrap">
    <table>
        <thead>
        <tr>
            <th>{{ $from === $to ? 'Heure' : 'Date / heure' }}</th><th>Statut</th><th>Opération</th><th>PDV / compte</th>
            <th class="num">Montant</th><th>Règlement</th><th>Réf.</th><th class="no-print actions">Actions</th>
        </tr>
        </thead>
        <tbody>
        @forelse ($rows as $op)
            @php
                $locked = !$op->session?->isOpen();
                $canModify = !$user->isConsulter() && !$locked && $op->statut !== 'annulee' && (!$user->isAgent() || $op->statut === 'en_attente');
            @endphp
            <tr class="{{ $op->statut === 'en_attente' ? 'row-pending' : '' }}">
                <td>@if ($from !== $to)<strong>{{ $op->journeeIso() }}</strong><span class="sub">{{ $op->heure }}</span>@else{{ $op->heure }}@endif</td>
                <td>
                    @include('partials.op-statut', ['op' => $op])
                    @if ($op->validatedBy && $op->statut !== 'en_attente')<span class="sub">{{ $op->validatedBy->nom }}</span>@endif
                    @if ($op->motif_annulation)<span class="sub">Motif : {{ $op->motif_annulation }}</span>@endif
                </td>
                <td><strong>{{ $op->shortLabel() }}</strong>@if ($op->createdBy)<span class="sub">Saisi par {{ $op->createdBy->nom }}</span>@endif</td>
                <td><strong>{{ $op->target() }}</strong><span class="sub">{{ $op->pdv?->responsable ?: $op->commentaire }}</span></td>
                <td class="num"><strong>{{ fcfa($op->montant) }}</strong></td>
                <td><span class="badge badge-{{ \App\Support\Caisse::reglementBadge($op->type_op, $op->reglement) }}">{{ $op->reglementLabel() }}</span></td>
                <td><code>{{ $op->reference_op ?: '—' }}</code></td>
                <td class="actions no-print">
                    @if ($canModify)
                        <a class="link-btn" href="{{ route('saisie', ['edit' => $op->id]) }}">Modifier</a>
                        <form class="inline-form" method="post" action="{{ route('operations.destroy', $op) }}" onsubmit="return confirm('Supprimer cette opération de {{ fcfa($op->montant) }} ?')">
                            @csrf @method('DELETE')<button class="link-btn danger" type="submit">Suppr.</button>
                        </form>
                    @elseif ($locked)
                        <span class="sub" title="Session clôturée : corrigez par une opération dans la session ouverte">Verrouillée (clôturée)</span>
                    @else
                        <span class="sub">—</span>
                    @endif
                    @if ($user->canManage())
                        <a class="link-btn" href="{{ route('reclamations', ['operation_id' => $op->id, 'pdv' => $op->pdv_numero, 'contact' => $op->pdv?->responsable, 'declare' => $op->montant, 'ref' => $op->reference_op, 'description' => $op->shortLabel() . ' (' . $op->heure . ') · ' . ($op->commentaire ?: 'À vérifier')]) }}">Réclamer</a>
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="8" class="empty">Aucune opération pour ces critères.</td></tr>
        @endforelse
        </tbody>
        @if ($rows->isNotEmpty())
            <tfoot><tr><td colspan="4">{{ $rows->count() }} opération(s)</td><td class="num">{{ fcfa($rows->where('statut', 'validee')->sum('montant')) }}<span class="sub">validées</span></td><td colspan="3"></td></tr></tfoot>
        @endif
    </table>
</div>
@endsection
