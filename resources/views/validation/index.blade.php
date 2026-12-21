@extends('layouts.app')
@section('title', 'Validation')
@section('content')
@use('App\Support\Caisse')
<section class="tab-panel" data-tab-panel="validation">
@include('partials.onglets-caisse', ['actif' => 'operations'])
<div id="valLive" data-ticket-url="{{ session('ticket_url') }}">
    <div class="val-header val-header-compact">
        <div class="val-header-right no-print">
            <div class="val-balances-bar">
                <span class="val-bal-chip">Espèces dispo : <strong>{{ $available ? fcfa($available['especes']) : ($todaySession ? 'Journée clôturée' : 'Session fermée') }}</strong></span>
                <span class="val-bal-chip">UV dispo : <strong>{{ $available ? fcfa($available['uv']) : ($todaySession ? 'Journée clôturée' : 'Session fermée') }}</strong></span>
            </div>
            <a class="val-ticket-chip {{ $ticketAuto ? 'on' : '' }}" href="{{ route('admin.ticket') }}" title="Changer dans Paramètres → Ticket de caisse">🖨 Ticket auto : {{ $ticketAuto ? 'activé' : 'désactivé' }}</a>
            <span id="valRefreshStatus" class="val-refresh-status" aria-live="polite"></span>
            <a class="btn btn-sm" data-val-refresh href="{{ route('validation', ['filtre' => $filter]) }}">Actualiser</a>
        </div>
    </div>

    @if (!$session)
        <div class="funds-alert-banner no-print">
            <div>
                @if ($todaySession)
                    <strong>Journée clôturée</strong>
                    <span class="funds-alert-sub">La session du jour est fermée (une seule session par jour). Plus aucune validation possible sur cette journée.</span>
                @else
                    <strong>Session non ouverte</strong>
                    <span class="funds-alert-sub">Ouvrez d'abord une session dans « Sessions » pour pouvoir valider les opérations.</span>
                @endif
            </div>
            @unless ($todaySession)<a class="btn btn-sm btn-primary" href="{{ route('sessions') }}">Ouvrir une session →</a>@endunless
        </div>
    @endif

    <div class="val-toolbar no-print">
        <div class="tabs-row" style="margin:0">
            @foreach (['en_attente' => 'En attente', 'validee' => 'Validées', 'annulee' => 'Annulées', 'all' => 'Toutes'] as $k => $lbl)
                <a data-val-filter class="tab-btn {{ $filter === $k ? 'active' : '' }}" href="{{ route('validation', ['filtre' => $k]) }}">{{ $lbl }}@if ($k !== 'all') ({{ $counts[$k] + ($k === 'en_attente' ? ($demandes ?? collect())->count() : 0) }})@endif</a>
            @endforeach
        </div>
        <div class="val-pending-total">Total en attente : <strong>{{ fcfa($pendingTotal) }}</strong></div>
    </div>

    @php $demandes = $demandes ?? collect(); @endphp
    <div class="vcards" data-pending-ids="{{ $list->where('statut', 'en_attente')->pluck('id')->merge($demandes->map(fn ($d) => 'd' . $d->id))->implode(',') }}" data-pending-count="{{ $counts['en_attente'] + $demandes->count() }}">
        {{-- Demandes des commerciaux (application mobile) : Valider crée l'opération de caisse et imprime le ticket --}}
        @foreach ($demandes as $d)
            @php
                $c = $d->commercial;
                $numCom = $c?->numero ? Caisse::formatPdv($c->numero) : null;
                $libelle = \App\Models\Demande::LIBELLES_CAISSE[$d->type] ?? $d->type;
                $cible = $d->pdv_numero !== '' ? Caisse::formatPdv($d->pdv_numero) : 'Espèces remises à la caisse';
                $par = trim(($c?->nom ?? '') . ($numCom ? ' · ' . $numCom : ''));
            @endphp
            <article class="vcard vcard-en_attente vcard-demande" data-op-id="d{{ $d->id }}">
                <div class="vcard-main">
                    <div class="vcard-top">
                        <span class="vcard-time">{{ $d->heure ?: '—' }}</span>
                        <span class="vcard-type">{{ $libelle }}</span>
                        <span class="badge badge-warn">📱 App · {{ $d->reference }}</span>
                    </div>
                    @if ($c)<div class="vcard-par">{{ $c->nom }}@if ($numCom)<small> · {{ $numCom }}</small>@endif</div>@endif
                    <div class="vcard-target">
                        <span class="val-pdv-number">{{ $cible }}</span>
                        @if ($d->nom_contact !== '')<span class="vcard-resp">{{ $d->nom_contact }}</span>@endif
                    </div>
                    <div class="cell-sub">Demande de {{ $c?->nom ?? 'commercial' }} · {{ $d->journee->format('d/m') }}</div>
                </div>
                <div class="vcard-amount"><span class="val-amount">{{ fcfa($d->montant) }}</span></div>
                <div class="vcard-actions no-print">
                    @if ($session)
                        <form class="inline-form" data-val-action data-validate method="post" action="{{ route('demandes.valider', $d) }}"
                              data-c-type="{{ $libelle }}" data-c-cible="{{ $cible }}" data-c-resp="{{ $d->nom_contact }}"
                              data-c-par="{{ $par }}" data-c-montant="{{ fcfa($d->montant) }}" data-c-alerte="" data-c-libelle="Valider">@csrf
                            <button type="submit" class="btn-val-ok btn-val-big">✓ Valider</button>
                        </form>
                        <button type="button" class="btn-val-cancel" data-cancel="{{ route('demandes.rejeter', $d) }}" data-summary="{{ $libelle }} · {{ $cible }} · {{ fcfa($d->montant) }} (demande {{ $d->reference }})">Rejeter</button>
                    @endif
                </div>
            </article>
        @endforeach
        @forelse ($list as $i => $op)
            @php
                $meta = Caisse::OP_STATUTS[$op->statut] ?? ['label' => $op->statut, 'badge' => 'muted'];
                $pending = $op->statut === 'en_attente';
                $warn = $warnings[$op->id] ?? null;
                $petit = $pending ? ($petits[$op->id] ?? null) : null;
                $sub = array_filter([
                    $op->createdBy ? 'Saisi par ' . $op->createdBy->nom : null,
                    $op->reference_op ? 'Réf. ' . $op->reference_op : null,
                    $op->commentaire,
                ]);
                $reception = $op->isReceptionAAccepter();
                // Numéro du commercial qui a saisi (fiche commercial liée à son compte)
                $numCom = $op->createdBy?->commercial?->numero ? Caisse::formatPdv($op->createdBy->commercial->numero) : null;
                $transfertNote = null;
                if ($op->isTransfert() && $op->liee) {
                    $autre = $op->liee->teteDePont?->nom ?? 'autre tête de pont';
                    $transfertNote = $op->type_op === 'envoi_uv'
                        ? '⇄ Transfert vers ' . $autre . ' · ' . ['en_attente' => "en attente d'acceptation", 'validee' => 'accepté', 'annulee' => 'refusé / annulé'][$op->liee->statut]
                        : ($reception
                            ? "⇄ Transfert reçu de {$autre} : acceptez seulement après avoir vérifié l'arrivée de l'UV chez l'opérateur. Un refus annule l'envoi."
                            : '⇄ Transfert reçu de ' . $autre);
                }
            @endphp
            <article class="vcard vcard-{{ $op->statut }} {{ ($warn || $petit) ? 'vcard-warn' : '' }} {{ $op->isTransfert() ? 'vcard-transfert' : '' }}" data-op-id="{{ $op->id }}">
                <div class="vcard-main">
                    <div class="vcard-top">
                        <span class="val-order-num">#{{ $i + 1 }}</span>
                        <span class="vcard-time">{{ $op->heure ?: '—' }}</span>
                        <span class="vcard-type">{{ $op->shortLabel() }}</span>
                        <span class="badge badge-{{ Caisse::reglementBadge($op->type_op, $op->reglement) }}">{{ $op->reglementLabel() }}</span>
                    </div>
                    @if ($op->createdBy)<div class="vcard-par">{{ $op->createdBy->nom }}@if ($numCom)<small> · {{ $numCom }}</small>@endif</div>@endif
                    <div class="vcard-target">
                        <span class="val-pdv-number">{{ $op->target() }}</span>
                        @if ($op->pdv?->responsable)<span class="vcard-resp">{{ $op->pdv->responsable }}</span>@endif
                    </div>
                    @if ($sub)<div class="cell-sub">{{ implode(' · ', $sub) }}</div>@endif
                    @if ($op->motif_annulation)<div class="cell-sub">Motif annulation : {{ $op->motif_annulation }}</div>@endif
                    @if ($transfertNote)<div class="vcard-transfert-note">{{ $transfertNote }}</div>@endif
                    @if ($op->motif_modification)<div class="cell-sub">Modifiée après validation : {{ $op->motif_modification }}</div>@endif
                    @if ($petit)<div class="vcard-alert vcard-alert-small">⚠ {{ $petit }}</div>@endif
                    @if ($pending && $warn)<div class="vcard-alert">⚠ {{ $warn }}</div>@endif
                </div>

                <div class="vcard-amount"><span class="val-amount">{{ fcfa($op->montant) }}</span></div>

                <div class="vcard-actions no-print">
                    @if ($pending && $session)
                        <form class="inline-form" data-val-action data-validate method="post" action="{{ route('operations.validate', $op) }}"
                              data-c-type="{{ $op->fullLabel() }}" data-c-cible="{{ $op->target() }}" data-c-resp="{{ $op->pdv?->responsable }}"
                              data-c-par="{{ trim(($op->createdBy?->nom ?? '') . ($numCom ? ' · ' . $numCom : '')) }}" data-c-montant="{{ fcfa($op->montant) }}"
                              data-c-alerte="{{ implode(' · ', array_filter([$petit, $warn])) }}" data-c-libelle="{{ $reception ? 'Accepter' : 'Valider' }}">@csrf
                            <button type="submit" class="btn-val-ok btn-val-big">{{ $reception ? '✓ Accepter' : '✓ Valider' }}</button>
                        </form>
                        <button type="button" class="btn-val-cancel" data-cancel="{{ route('operations.cancel', $op) }}" data-summary="{{ $op->shortLabel() }} · {{ $op->target() }} · {{ fcfa($op->montant) }}{{ $reception ? ' — refus du transfert (l\'envoi sera annulé)' : '' }}">{{ $reception ? 'Refuser' : 'Annuler' }}</button>
                    @else
                        <div class="vcard-status">
                            <span class="badge badge-{{ $meta['badge'] }}">{{ $meta['label'] }}</span>
                            @if ($op->validatedBy)<span class="cell-sub">{{ $op->validatedBy->nom }}@if ($op->validated_at) · {{ $op->validated_at->format('H:i') }}@endif</span>@endif
                        </div>
                        @if ($op->statut === 'validee')
                            <a class="btn btn-sm vcard-ticket" data-ticket href="{{ route('operations.ticket', $op) }}" target="_blank" rel="noopener" title="Imprimer le ticket 80 mm">🖨 Ticket</a>
                            @if ($session)
                                {{-- Une opération validée ne se supprime pas : elle s'annule avec un motif --}}
                                <button type="button" class="btn btn-sm vcard-cancel-validated" data-cancel="{{ route('operations.cancel', $op) }}" data-summary="{{ $op->shortLabel() }} · {{ $op->target() }} · {{ fcfa($op->montant) }} (déjà validée{{ $op->isTransfert() ? ', le transfert lié sera annulé aussi' : '' }})" title="Annuler avec un motif">Annuler…</button>
                            @endif
                        @endif
                    @endif
                </div>
            </article>
        @empty
            @if ($demandes->isEmpty())
            <div class="vcards-empty">
                <strong>{{ $filter === 'en_attente' ? 'Rien à valider pour le moment ✓' : 'Aucune opération dans cette catégorie.' }}</strong>
                @if ($filter === 'en_attente')<span class="hint" style="margin:0">Les nouvelles saisies apparaissent ici automatiquement.</span>@endif
            </div>
            @endif
        @endforelse
    </div>
</div>
</section>


{{-- Mode caisse : confirmation en grand avant chaque validation, puis ticket POS --}}
<dialog id="confirmValModal" class="modal modal-compact confirm-val">
    <div class="modal-body">
        <div class="cv-type" id="cvType"></div>
        <div class="cv-cible"><span id="cvCible"></span> <span id="cvResp" class="cv-resp"></span></div>
        <div class="cv-montant" id="cvMontant"></div>
        <div class="cv-par" id="cvPar"></div>
        <div class="vcard-alert" id="cvAlerte" hidden></div>
        <div class="cv-actions">
            <button type="button" class="btn-val-ok cv-ok" id="cvOk">✓ Confirmer et imprimer</button>
            <button type="button" class="btn-clear-main cv-retour" data-close>Retour</button>
        </div>
    </div>
</dialog>

<dialog id="cancelOpModal" class="modal modal-compact">
    <div class="modal-header">
        <h2>Motif d'annulation</h2>
        <button type="button" class="btn btn-sm" data-close>Fermer</button>
    </div>
    <div class="modal-body">
        <div id="cancelOpSummary" class="cancel-op-summary"></div>
        <p class="hint" style="margin-bottom:8px">Choisissez un motif rapide ou saisissez votre propre raison :</p>
        <div class="motif-presets">
            @foreach (['Erreur de numéro PDV', 'Erreur de montant', 'Doublon de saisie', 'Solde UV insuffisant', 'Espèces non reçues', 'Client a annulé', 'Transfert non confirmé opérateur', "Mauvais type d'opération"] as $m)
                <button type="button" class="motif-chip" data-motif="{{ $m }}">{{ $m }}</button>
            @endforeach
        </div>
        <form id="cancelOpForm" data-val-action method="post" style="margin-top:12px">
            @csrf
            <div class="field">
                <label for="cancelMotifInput">Motif d'annulation (obligatoire)</label>
                <input id="cancelMotifInput" name="motif" type="text" placeholder="Ex. Erreur de numéro PDV, doublon…" required minlength="3" autocomplete="off">
            </div>
            <div class="cancel-modal-actions">
                <button type="submit" class="btn-val-cancel-solid">Confirmer l'annulation</button>
                <button type="button" class="btn-clear-main" style="height:46px" data-close>Retour</button>
            </div>
        </form>
    </div>
</dialog>

<style>
    .vcard-par { display:none; }
    /* ---------- Mode caisse (écran tactile de la tête de pont) : type, commercial, montant, boutons ---------- */
    html.mode-caisse .val-toolbar, html.mode-caisse .val-ticket-chip, html.mode-caisse [data-val-refresh] { display:none !important; }
    html.mode-caisse .vcard-time, html.mode-caisse .val-order-num, html.mode-caisse .vcard-main > .cell-sub { display:none; }
    html.mode-caisse .vcard { border-radius:16px; border:2px solid #000; border-left:10px solid var(--primary, #ff7900); }
    .vcard-demande { border-left-color:#1a56db; }
    .vcard-par small { font-size:.8em; font-weight:700; color:#3d3d3d; }
    html.mode-caisse .val-bal-chip { font-size:18px; padding:8px 14px; }
    html.mode-caisse .vcards { gap:14px; padding-bottom:70px; }
    html.mode-caisse .vcard { grid-template-columns:minmax(0, 1fr) auto 300px; padding:18px 20px; border-left-width:8px; }
    html.mode-caisse .vcard-par { display:block; font-size:20px; font-weight:800; color:var(--primary, #ff7900); margin-bottom:2px; }
    html.mode-caisse .vcard-type { font-size:24px; }
    html.mode-caisse .vcard-target .val-pdv-number { font-size:24px; }
    html.mode-caisse .vcard-resp { font-size:18px; }
    html.mode-caisse .vcard-amount .val-amount { font-size:32px; }
    html.mode-caisse .btn-val-big { min-height:80px; font-size:22px; }
    html.mode-caisse .btn-val-cancel { min-height:80px; font-size:17px; }
    html.mode-caisse .vcard-validee, html.mode-caisse .vcard-annulee { display:none; }
    html.mode-caisse .vcards-empty { padding:80px 12px; }
    html.mode-caisse .vcards-empty strong { font-size:26px; }
    @media (max-width: 900px) { html.mode-caisse .vcard { grid-template-columns:minmax(0, 1fr) auto; } }
    .confirm-val { width:min(560px, 94vw); }
    .confirm-val .modal-body { display:flex; flex-direction:column; gap:10px; text-align:center; padding:22px; }
    .cv-type { font-size:20px; font-weight:800; }
    .cv-cible { font-size:28px; font-weight:800; letter-spacing:.02em; }
    .cv-resp { display:block; font-size:18px; font-weight:600; color:#3d3d3d; letter-spacing:0; }
    .cv-montant { font-size:46px; font-weight:900; line-height:1.1; margin:6px 0; }
    .cv-par { font-size:16px; color:var(--text-muted, #6b6b6b); }
    .cv-actions { display:grid; grid-template-columns:2fr 1fr; gap:12px; margin-top:10px; }
    .cv-ok { min-height:84px; font-size:22px; font-weight:800; }
    .cv-retour { min-height:84px; font-size:18px; }
</style>
@endsection

@push('scripts')
<script src="{{ asset('js/ticket-print.js') }}?v=1" defer></script>
<script src="{{ asset('js/validation.js') }}?v=7" defer></script>
@endpush
