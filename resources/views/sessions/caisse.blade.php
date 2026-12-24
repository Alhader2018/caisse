@extends('layouts.app')
@section('title', 'Session')
@section('content')
{{--
    Tête de pont : caisse façon POS, journées gérées par date.
    - Soldes d'ouverture saisis une seule fois ; ensuite chaque journée s'ouvre toute seule avec les soldes de la veille.
    - Clôture de la plus ancienne journée ouverte : opérations non validées validées, reportées au lendemain ou annulées,
      puis espèces comptées (écart en direct). La journée suivante reprend ces soldes.
--}}
@php
    $d = fn ($iso) => \Illuminate\Support\Carbon::parse($iso)->format('d/m/Y');
    $f0 = fn ($v) => $v !== null ? number_format((int) $v, 0, ',', ' ') : '';
@endphp
<section class="tab-panel pos-session" data-tab-panel="sessions">
    @if (!$tdp)
        <p class="hint">Aucune tête de pont sélectionnée.</p>

    @elseif (!$open)
        {{-- Toute première ouverture : la tête de pont saisit ses soldes une seule fois, ensuite tout se fait par date --}}
        @include('sessions.partials.pos-ouvrir', ['veilleOuverte' => null, 'pendingCount' => 0])

    @elseif ($cible)
        {{-- Journée à clôturer : la plus ancienne encore ouverte (les journées se clôturent dans l'ordre) --}}
        @php
            $enRetard = $cible->journeeIso() < $today;
            $nbACloturer = $aCloturer->count();
        @endphp
        <div class="pos-carte">
            <div class="pos-etat">
                <span class="pos-pastille {{ $enRetard ? 'ferme' : 'ouvert' }}">● {{ $enRetard ? 'À clôturer' : 'Caisse ouverte' }}</span> journée du {{ $d($cible->journeeIso()) }}
                @if ($nbACloturer > 1)<span class="hint">· {{ $nbACloturer }} journées en retard, à clôturer dans l'ordre</span>@endif
            </div>
            @if ($enRetard)
                <p class="pos-note">La saisie continue normalement sur la journée du <strong>{{ $d($open->journeeIso()) }}</strong>. Clôturez cette journée dès que possible : ses soldes passent à la suivante.</p>
            @endif
            <div class="pos-chiffres">
                <div><span>Espèces en caisse (calculé)</span><strong>{{ fcfa($cibleSummary['theorique_esp']) }}</strong></div>
                <div><span>Stock UV (calculé)</span><strong>{{ fcfa($cibleSummary['theorique_uv']) }}</strong></div>
                <div><span>Opérations validées</span><strong>{{ $cibleSummary['ops_count'] }}</strong></div>
            </div>

            @if ($enAttente->isNotEmpty())
                {{-- Avant de clôturer : chaque opération non validée est validée, reportée au lendemain ou annulée --}}
                <div class="pos-attente">
                    <div class="pos-attente-titre">
                        <strong>{{ $enAttente->count() }} opération(s) non validée(s)</strong>
                        <span>à valider, reporter au lendemain ou annuler avant de clôturer</span>
                        <form method="post" action="{{ route('sessions.reporter', $cible) }}" class="pos-inline" onsubmit="return confirm('Reporter les {{ $enAttente->count() }} opération(s) sur la journée suivante ?')">
                            @csrf
                            <button type="submit" class="btn">⏭ Tout reporter au lendemain</button>
                        </form>
                    </div>
                    @foreach ($enAttente as $op)
                        <div class="pos-op">
                            <div class="pos-op-txt">
                                <strong>{{ $op->shortLabel() }}</strong> · {{ $op->target() }}
                                <span class="hint">{{ $op->heure }}@if ($op->createdBy) · {{ $op->createdBy->nom }}@endif</span>
                            </div>
                            <strong class="pos-op-montant">{{ fcfa($op->montant) }}</strong>
                            <div class="pos-op-actions">
                                <form method="post" action="{{ route('operations.validate', $op) }}" class="pos-inline">@csrf<button type="submit" class="btn btn-primary">✓ Valider</button></form>
                                <form method="post" action="{{ route('operations.reporter', $op) }}" class="pos-inline">@csrf<button type="submit" class="btn">⏭ Reporter</button></form>
                                <form method="post" action="{{ route('operations.cancel', $op) }}" class="pos-inline"
                                      onsubmit="var m = prompt('Motif de l\'annulation :'); if (!m || m.trim().length < 3) return false; this.motif.value = m; return true;">
                                    @csrf<input type="hidden" name="motif" value=""><button type="submit" class="btn btn-danger-soft">✕ Annuler</button>
                                </form>
                            </div>
                        </div>
                    @endforeach
                </div>
            @elseif ($cible->especesCloturees())
                {{-- Ancienne clôture en deux temps : espèces déjà comptées --}}
                <p class="pos-note">Espèces déjà comptées ({{ fcfa($cible->solde_ferm_especes) }}) : terminez la clôture.</p>
                <form method="post" action="{{ route('sessions.close', $cible) }}" class="pos-form">
                    @csrf
                    <input type="hidden" name="confirm" value="1">
                    <input type="hidden" name="solde_ferm_especes" value="{{ (int) $cible->solde_ferm_especes }}">
                    <button type="submit" class="pos-gros-bouton rouge">🔒 Clôturer la journée du {{ $d($cible->journeeIso()) }}</button>
                </form>
            @else
                <form method="post" action="{{ route('sessions.close', $cible) }}" id="posFermer" class="pos-form" autocomplete="off">
                    @csrf
                    <input type="hidden" name="confirm" value="1">
                    <label for="posEspeces">Espèces comptées dans le tiroir (F)</label>
                    <input id="posEspeces" name="solde_ferm_especes" type="text" inputmode="numeric" required placeholder="0"
                           data-theo="{{ $cibleSummary['theorique_esp'] }}" value="{{ old('solde_ferm_especes') }}">
                    <div id="posEcart" class="pos-ecart" aria-live="polite"></div>
                    <div id="posNoteZone" hidden>
                        <label for="posNote">Explication de l'écart (obligatoire)</label>
                        <input id="posNote" name="note" type="text" maxlength="1000" placeholder="Ex. erreur de rendu monnaie" value="{{ old('note') }}">
                    </div>
                    <button type="submit" class="pos-gros-bouton rouge">🔒 {{ $enRetard ? 'Clôturer la journée du ' . $d($cible->journeeIso()) : 'Fermer la caisse' }}</button>
                    <p class="pos-note">Le stock UV est celui calculé par les opérations. La journée suivante reprend ces soldes ; après la fermeture du soir, les opérations vont sur le lendemain.</p>
                </form>
            @endif
        </div>

    @else
        {{-- Caisse fermée ce soir : la suite part sur le lendemain --}}
        <div class="pos-carte pos-fermee">
            <div class="pos-etat"><span class="pos-pastille ferme">● Caisse fermée</span>@if ($veille) journée du {{ $d($veille->journeeIso()) }}@endif</div>
            @if ($veille)
                <div class="pos-chiffres">
                    <div><span>Espèces comptées</span><strong>{{ fcfa($veille->solde_ferm_especes) }}</strong>
                        <small class="{{ (int) $veille->ecart_especes === 0 ? 'ok' : 'ko' }}">Écart {{ (int) $veille->ecart_especes === 0 ? '0 F' : fcfa($veille->ecart_especes, true) }}</small></div>
                    <div><span>Stock UV</span><strong>{{ fcfa($veille->solde_ferm_uv) }}</strong></div>
                </div>
                <a class="btn" href="{{ route('sessions.fiche', $veille) }}" target="_blank" rel="noopener">🖨️ Imprimer la fiche de fermeture</a>
            @endif
            <p class="pos-note">Les opérations suivantes, même ce soir depuis la maison, sont enregistrées sur la journée du
                <strong>{{ $d($open->journeeIso()) }}</strong> (espèces {{ fcfa($open->solde_ouv_especes) }}, UV {{ fcfa($open->solde_ouv_uv) }}). Rien à rouvrir demain matin.</p>
            <a class="pos-gros-bouton bleu" href="{{ route('saisie') }}">✍️ Continuer la saisie</a>
        </div>
    @endif

    <p class="pos-liens no-print">
        <a href="{{ route('sessions', ['vue' => 'historique']) }}">Historique des sessions →</a>
        @if ($open)· <a href="{{ route('sessions.fiche', $open) }}" target="_blank" rel="noopener">Fiche de la journée en cours</a>@endif
    </p>
</section>

<style>
    .pos-session { max-width:760px; margin:0 auto; }
    .pos-carte { border:2px solid var(--border, #e5e5e5); border-radius:16px; background:#fff; padding:22px; display:flex; flex-direction:column; gap:16px; }
    .pos-etat { font-size:18px; font-weight:700; display:flex; flex-wrap:wrap; align-items:center; gap:8px; }
    .pos-pastille { padding:4px 12px; border-radius:999px; font-size:15px; font-weight:800; }
    .pos-pastille.ouvert { background:#e7f6ec; color:#1d7a43; }
    .pos-pastille.ferme { background:#fdecec; color:#a61b1b; }
    .pos-chiffres { display:grid; grid-template-columns:repeat(auto-fit, minmax(170px, 1fr)); gap:12px; }
    .pos-chiffres > div { border:1px solid var(--border, #e5e5e5); border-radius:10px; padding:12px 14px; display:flex; flex-direction:column; gap:2px; }
    .pos-chiffres span { font-size:13px; color:var(--text-muted); font-weight:600; }
    .pos-chiffres strong { font-size:24px; }
    .pos-chiffres small.ok, .pos-ecart.ok { color:var(--ok, #1d7a43); font-weight:700; }
    .pos-chiffres small.ko, .pos-ecart.ko { color:#c62828; font-weight:700; }
    .pos-form { display:flex; flex-direction:column; gap:10px; }
    .pos-form label { font-weight:700; font-size:16px; }
    .pos-form input[type=text] { height:60px; font-size:26px; font-weight:800; padding:0 14px; border:2px solid var(--border-strong, #999); border-radius:10px; width:100%; box-sizing:border-box; }
    .pos-form input#posNote, .pos-form input#posMotif { font-size:18px; font-weight:600; height:50px; }
    .pos-deux { display:grid; grid-template-columns:1fr 1fr; gap:12px; }
    .pos-deux > div { display:flex; flex-direction:column; gap:6px; }
    @media (max-width: 560px) { .pos-deux { grid-template-columns:1fr; } }
    .pos-ecart { font-size:16px; min-height:20px; }
    .pos-gros-bouton { display:flex; align-items:center; justify-content:center; min-height:68px; border:0; border-radius:12px; font:inherit; font-size:22px; font-weight:800; color:#fff; cursor:pointer; text-decoration:none; }
    .pos-gros-bouton.vert { background:var(--ok, #1a7f37); }
    .pos-gros-bouton.rouge { background:#c62828; }
    .pos-gros-bouton.bleu { background:#1556c0; }
    .pos-gros-bouton:disabled { opacity:.6; cursor:progress; }
    .pos-note { margin:0; color:var(--text-muted); font-size:14px; }
    .pos-liens { text-align:center; margin:14px 0 0; font-size:14px; }
    .pos-attente { border:2px solid #f0b429; border-radius:12px; background:#fff8e6; padding:12px; display:flex; flex-direction:column; gap:10px; }
    .pos-attente-titre { display:flex; flex-wrap:wrap; align-items:center; gap:6px 12px; }
    .pos-attente-titre strong { font-size:18px; }
    .pos-attente-titre form { margin-left:auto; }
    .pos-op { display:grid; grid-template-columns:minmax(0,1fr) auto; gap:6px 12px; align-items:center; background:#fff; border:1px solid var(--border, #e5e5e5); border-radius:10px; padding:10px 12px; }
    .pos-op-txt .hint { display:block; }
    .pos-op-montant { font-size:20px; }
    .pos-op-actions { grid-column:1 / -1; display:flex; flex-wrap:wrap; gap:8px; }
    .pos-op-actions .btn { min-height:44px; font-size:16px; padding:0 16px; }
    .pos-inline { display:inline; margin:0; }
    .btn-danger-soft { color:#c62828; border-color:#c62828; }
    .pos-carte .settings-alert { display:flex; flex-wrap:wrap; gap:8px; align-items:center; justify-content:space-between; }
</style>

@push('scripts')
<script>
(function () {
  function chiffres(v) { return String(v || '').replace(/\D/g, ''); }
  function fmt(n) { return Math.abs(n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ' '); }
  function signe(n) { return (n > 0 ? '+' : n < 0 ? '−' : '') + fmt(n) + ' F'; }
  function espacer(el) { var d = chiffres(el.value); el.value = d === '' ? '' : fmt(parseInt(d, 10)); }

  // Fermeture : écart en direct, explication exigée s'il y a un écart, confirmation
  var fermer = document.getElementById('posFermer');
  if (fermer) {
    var esp = document.getElementById('posEspeces'), ecart = document.getElementById('posEcart');
    var zone = document.getElementById('posNoteZone'), note = document.getElementById('posNote');
    var theo = parseInt(esp.dataset.theo, 10);
    var maj = function () {
      espacer(esp);
      var d = chiffres(esp.value);
      if (d === '') { ecart.textContent = 'Théorique : ' + fmt(theo) + ' F'; ecart.className = 'pos-ecart'; zone.hidden = true; note.required = false; return; }
      var diff = parseInt(d, 10) - theo;
      ecart.textContent = diff === 0 ? '✓ Aucun écart' : 'Écart : ' + signe(diff);
      ecart.className = 'pos-ecart ' + (diff === 0 ? 'ok' : 'ko');
      zone.hidden = diff === 0;
      note.required = diff !== 0;
    };
    esp.addEventListener('input', maj);
    maj();
    fermer.addEventListener('submit', function (e) {
      if (!confirm('Fermer la caisse avec ' + esp.value + ' F en espèces ?\n\nLa journée sera figée. Les opérations suivantes iront sur la journée suivante.')) { e.preventDefault(); return; }
      fermer.querySelector('button[type=submit]').disabled = true;
    });
  }

  // Ouverture : motif seulement si le fond de caisse diffère de la fermeture précédente
  var ouvrir = document.getElementById('posOuvrir');
  if (ouvrir) {
    var champs = [document.getElementById('posOuvEsp'), document.getElementById('posOuvUv')];
    var zoneM = document.getElementById('posMotifZone'), motif = document.getElementById('posMotif'), report = document.getElementById('posReport');
    var majO = function () {
      var lignes = [];
      champs.forEach(function (el, i) {
        espacer(el);
        if (el.dataset.ref === '' || chiffres(el.value) === '') return;
        var diff = parseInt(chiffres(el.value), 10) - parseInt(el.dataset.ref, 10);
        if (diff !== 0) lignes.push((i ? 'UV' : 'Espèces') + ' : ' + signe(diff));
      });
      zoneM.hidden = !lignes.length;
      motif.required = !!lignes.length;
      report.textContent = lignes.length ? 'Écart avec la fermeture précédente — ' + lignes.join(' · ') : '';
    };
    champs.forEach(function (el) { el.addEventListener('input', majO); });
    majO();
    ouvrir.addEventListener('submit', function () { ouvrir.querySelector('button[type=submit]').disabled = true; });
  }
})();
</script>
@endpush
@endsection
