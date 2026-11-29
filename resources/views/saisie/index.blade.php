@extends('layouts.app')
@section('title', 'Saisie')
@section('content')
@use('App\Support\Caisse')
@php
    $user = auth()->user();
    $tiles = Caisse::TILES;
    $sel = $prefill['tile'];
    $selTile = $tiles[$sel] ?? $tiles['achat_uv:especes'];
    $locked = !$session;
@endphp

<div class="page-head">
    <div>
        <h1>{{ $editing ? 'Modifier une opération' : 'Saisie des opérations' }}</h1>
        <p>{{ $tdp?->label() ?? 'Aucune tête de pont' }} @if ($session)· Session du {{ $session->journeeIso() }}@endif
            @if ($user->isAgent()) · vos saisies partent « en attente » de validation @endif</p>
    </div>
</div>

@if (!$session)
    <div class="alert alert-error">
        <strong>Aucune session ouverte</strong>
        @if ($user->isAgent())
            Votre tête de pont n'a pas encore ouvert la session du jour (ou la journée est clôturée). La saisie est bloquée jusqu'à l'ouverture.
        @else
            Ouvrez la session du jour avec les soldes d'ouverture espèces et UV avant de saisir.
            <a class="btn btn-sm btn-primary" href="{{ route('sessions') }}">Ouvrir la session →</a>
        @endif
    </div>
@endif

@if ($editing)
    <div class="alert alert-info row between">
        <span>Vous modifiez l'opération n° {{ $editing->id }} ({{ $editing->shortLabel() }} · {{ fcfa($editing->montant) }}).</span>
        <a class="btn btn-sm" href="{{ route('saisie') }}">Annuler la modification</a>
    </div>
@endif

<div class="saisie-layout">
    <form id="opForm" class="card stack" method="post"
          action="{{ $editing ? route('operations.update', $editing) : route('operations.store') }}" autocomplete="off">
        @csrf
        @if ($editing) @method('PUT') @endif
        <input type="hidden" name="tile" id="tileInput" value="{{ $sel }}">

        <fieldset class="stack" style="border:0;padding:0;margin:0" @disabled($locked)>
            <div class="tiles" role="radiogroup" aria-label="Type d'opération">
                @foreach ($tiles as $key => $t)
                    <button type="button" class="tile accent-{{ $t['accent'] }} {{ $t['row'] === 2 ? 'row2' : '' }} {{ $key === $sel ? 'selected' : '' }}"
                            data-tile="{{ $key }}" role="radio" aria-checked="{{ $key === $sel ? 'true' : 'false' }}">
                        <strong>{{ $t['title'] }}</strong>
                        @if ($t['subtitle'] !== '')<span>{{ $t['subtitle'] }}</span>@endif
                    </button>
                @endforeach
            </div>

            <div class="stack" style="gap:6px">
                <p id="tileDescription" class="small muted">{{ $selTile['description'] }}</p>
                <div id="tileImpacts" class="impacts">
                    @foreach ($selTile['impacts'] as [$lbl, $tone])<span class="impact {{ $tone }}">{{ $lbl }}</span>@endforeach
                </div>
            </div>

            <div id="pdvBlock" class="field {{ $selTile['needs_pdv'] ? '' : 'hidden' }}">
                <label for="pdvInput">Numéro du PDV (8 chiffres)</label>
                <input id="pdvInput" name="pdv_numero" inputmode="numeric" maxlength="11" placeholder="76 00 00 01"
                       value="{{ old('pdv_numero', $prefill['pdv_numero'] ? fpdv($prefill['pdv_numero']) : '') }}">
                <div id="pdvHint" class="help"></div>
            </div>

            <div id="compteBlock" class="field {{ $selTile['needs_pdv'] ? 'hidden' : '' }}">
                <label for="compteInput" id="compteLabel">{{ $selTile['compte_label'] ?? 'Compte' }}</label>
                <input id="compteInput" name="compte_libelle" placeholder="{{ $selTile['compte_placeholder'] ?? '' }}"
                       value="{{ old('compte_libelle', $prefill['compte_libelle']) }}">
            </div>

            <div id="mirrorBlock" class="grid-2 {{ $selTile['type_op'] === 'envoi_uv' && !$editing && !$user->isAgent() && $otherTdps->isNotEmpty() ? '' : 'hidden' }}">
                <label class="check"><input type="checkbox" name="mirror" value="1" id="mirrorCheck"> Créditer la réception chez une autre tête de pont</label>
                <div class="field">
                    <label for="mirrorTdp" class="hidden">Tête de pont destinataire</label>
                    <select id="mirrorTdp" name="mirror_tdp_id">
                        @foreach ($otherTdps as $o)<option value="{{ $o->id }}">{{ $o->label() }}</option>@endforeach
                    </select>
                </div>
            </div>

            <div class="field">
                <label for="montantInput">Montant (F CFA)</label>
                <input id="montantInput" name="montant" class="amount-input" inputmode="numeric" placeholder="0" required
                       value="{{ old('montant', $prefill['montant'] ? number_format($prefill['montant'], 0, ',', ' ') : '') }}">
                <div id="thousandsGuard" class="guard hidden"></div>
                <div id="montantHelp" class="help"></div>
            </div>

            <div class="quick" aria-label="Montants rapides">
                @foreach (Caisse::QUICK_AMOUNTS as $a)
                    <button type="button" data-quick="{{ $a }}">+{{ $a >= 1000000 ? rtrim(rtrim(number_format($a / 1000000, 1, ',', ''), '0'), ',') . ' M' : number_format($a, 0, ',', ' ') }}</button>
                @endforeach
                <button type="button" data-quick="clear">Effacer</button>
            </div>

            <details {{ ($prefill['heure'] || $prefill['reference_op'] || $prefill['commentaire']) ? 'open' : '' }}>
                <summary>Heure, référence, commentaire</summary>
                <div class="grid-3" style="margin-top:10px">
                    <div class="field"><label for="heure">Heure</label><input id="heure" name="heure" type="time" value="{{ old('heure', $prefill['heure']) }}"><span class="help">Vide = heure actuelle</span></div>
                    <div class="field"><label for="reference_op">Référence opérateur</label><input id="reference_op" name="reference_op" maxlength="120" value="{{ old('reference_op', $prefill['reference_op']) }}"></div>
                    <div class="field"><label for="commentaire">Commentaire</label><input id="commentaire" name="commentaire" maxlength="1000" value="{{ old('commentaire', $prefill['commentaire']) }}"></div>
                </div>
            </details>

            <button id="submitBtn" class="btn btn-primary btn-lg" type="submit">
                {{ $editing ? 'Mettre à jour' : ($user->isAgent() ? 'Envoyer pour validation' : 'Enregistrer') }}
            </button>
        </fieldset>
    </form>

    <aside class="stack">
        @if ($summary)
            <div class="kpis" style="grid-template-columns:1fr 1fr">
                <div class="kpi accent">
                    <div class="lbl">Caisse théorique</div>
                    <div class="val {{ $summary['theorique_esp'] < 0 ? 'neg' : '' }}">{{ fcfa($summary['theorique_esp']) }}</div>
                    <div class="meta">Ouverture {{ fcfa($summary['fond']) }} · +{{ fcfa($summary['entrees_esp']) }} · −{{ fcfa($summary['sorties_esp']) }}</div>
                </div>
                <div class="kpi accent">
                    <div class="lbl">Stock UV théorique</div>
                    <div class="val">{{ fcfa($summary['theorique_uv']) }}</div>
                    <div class="meta">Ouverture {{ fcfa($summary['uv_debut']) }} · +{{ fcfa($summary['entrees_uv']) }} · −{{ fcfa($summary['sorties_uv']) }}</div>
                </div>
                <div class="kpi"><div class="lbl">Crédit accordé</div><div class="val">{{ fcfa($summary['credit']) }}</div></div>
                <div class="kpi"><div class="lbl">Opérations</div><div class="val">{{ $summary['ops_count'] }}</div>
                    <div class="meta">{{ $ops->where('statut', 'en_attente')->count() }} en attente</div></div>
            </div>
            <p class="small muted">Seules les opérations validées comptent dans la caisse.@if ($user->isAgent()) Le solde « disponible » de la saisie tient compte des opérations en attente.@endif</p>
        @endif

        <div class="card stack">
            <div class="row between"><h2>Dernières opérations</h2><a class="small" href="{{ route('journal') }}">Tout le journal →</a></div>
            @forelse ($ops->take(12) as $op)
                <div class="row between" style="border-top:1px solid var(--border);padding-top:8px">
                    <div class="grow">
                        <strong>{{ $op->shortLabel() }}</strong> · {{ $op->target() }}
                        <span class="sub">{{ $op->heure }} · {{ $op->reglementLabel() }}@if ($op->createdBy) · {{ $op->createdBy->nom }}@endif</span>
                    </div>
                    <div class="num"><strong>{{ fcfa($op->montant) }}</strong><br>@include('partials.op-statut', ['op' => $op])</div>
                </div>
            @empty
                <p class="muted small">Aucune opération dans la session.</p>
            @endforelse
        </div>
    </aside>
</div>
@endsection

@push('scripts')
<script>window.SAISIE = @json($clientData);</script>
<script src="{{ asset('js/saisie.js') }}?v=1" defer></script>
@endpush
