@extends('layouts.app')
@section('title', 'Session')
@section('content')
{{--
    Tête de pont : ouverture et fermeture de la caisse façon POS.
    - Ouvrir : fond de caisse proposé (fermeture précédente), un bouton.
    - Fermer : espèces comptées (écart en direct), un bouton ; la journée est bloquée et la suivante ouverte
      aussitôt avec les soldes reportés (CaisseService::bloquerJournee) : rien à rouvrir le lendemain.
--}}
@php
    $d = fn ($iso) => \Illuminate\Support\Carbon::parse($iso)->format('d/m/Y');
    $f0 = fn ($v) => $v !== null ? number_format((int) $v, 0, ',', ' ') : '';
@endphp
<section class="tab-panel pos-session" data-tab-panel="sessions">
    @if (!$tdp)
        <p class="hint">Aucune tête de pont sélectionnée.</p>

    @elseif ($open && $open->journeeIso() > $today)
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
                <strong>{{ $d($open->journeeIso()) }}</strong> (fond de caisse {{ fcfa($open->solde_ouv_especes) }}, UV {{ fcfa($open->solde_ouv_uv) }}). Rien à rouvrir demain matin.</p>
            <a class="pos-gros-bouton bleu" href="{{ route('saisie') }}">✍️ Continuer la saisie</a>
        </div>

    @elseif ($open && !$open->especesCloturees())
        {{-- Caisse ouverte : fermeture en un écran --}}
        <div class="pos-carte">
            <div class="pos-etat">
                <span class="pos-pastille ouvert">● Caisse ouverte</span> journée du {{ $d($open->journeeIso()) }}
                <span class="hint">· depuis {{ $open->opened_at?->format('H:i') }}</span>
            </div>
            @if ($open->journeeIso() < $today)
                <div class="settings-alert error" role="alert">La journée du {{ $d($open->journeeIso()) }} n'a pas été fermée : fermez la caisse pour continuer la saisie.</div>
            @endif
            <div class="pos-chiffres">
                <div><span>Espèces en caisse (théorique)</span><strong>{{ fcfa($openSummary['theorique_esp']) }}</strong></div>
                <div><span>Stock UV (théorique)</span><strong>{{ fcfa($openSummary['theorique_uv']) }}</strong></div>
                <div><span>Opérations</span><strong>{{ $openSummary['ops_count'] }}</strong></div>
            </div>

            @if ($pendingCount > 0)
                <div class="settings-alert error" role="alert">
                    {{ $pendingCount }} opération(s) en attente de validation : validez-les ou annulez-les avant de fermer la caisse.
                    <a class="btn btn-sm" href="{{ route('validation') }}">📋 Voir les opérations</a>
                </div>
            @else
                <form method="post" action="{{ route('sessions.close', $open) }}" id="posFermer" class="pos-form" autocomplete="off">
                    @csrf
                    <input type="hidden" name="confirm" value="1">
                    <input type="hidden" name="bloquer" value="1">
                    <label for="posEspeces">Espèces comptées dans le tiroir (F)</label>
                    <input id="posEspeces" name="solde_ferm_especes" type="text" inputmode="numeric" required placeholder="0"
                           data-theo="{{ $openSummary['theorique_esp'] }}" value="{{ old('solde_ferm_especes') }}">
                    <div id="posEcart" class="pos-ecart" aria-live="polite"></div>
                    <div id="posNoteZone" hidden>
                        <label for="posNote">Explication de l'écart (obligatoire)</label>
                        <input id="posNote" name="note" type="text" maxlength="1000" placeholder="Ex. erreur de rendu monnaie" value="{{ old('note') }}">
                    </div>
                    <button type="submit" class="pos-gros-bouton rouge">🔒 Fermer la caisse</button>
                    <p class="pos-note">La journée est figée et la suivante s'ouvre aussitôt avec ces soldes : les opérations faites ensuite, même depuis la maison, vont sur le lendemain.</p>
                </form>
            @endif
        </div>

    @elseif ($open && $open->journeeIso() < $today && !$todaySession)
        @include('sessions.partials.pos-ouvrir', ['veilleOuverte' => $open])

    @elseif ($open)
        {{-- Ancienne fermeture en deux temps : espèces déjà comptées, il reste à bloquer la journée --}}
        <div class="pos-carte">
            <div class="pos-etat"><span class="pos-pastille ferme">● Espèces comptées</span> journée du {{ $d($open->journeeIso()) }} à {{ $open->closed_at?->format('H:i') }}</div>
            <div class="pos-chiffres">
                <div><span>Espèces comptées</span><strong>{{ fcfa($open->solde_ferm_especes) }}</strong></div>
                <div><span>Stock UV (théorique)</span><strong>{{ fcfa($openSummary['theorique_uv']) }}</strong></div>
            </div>
            @if ($pendingCount > 0)
                <div class="settings-alert error" role="alert">{{ $pendingCount }} opération(s) en attente : <a href="{{ route('validation') }}">validez-les ou annulez-les</a>, puis terminez la fermeture.</div>
            @endif
            <p class="pos-note">Terminez la fermeture : la journée est figée et la suivante s'ouvre aussitôt.</p>
            @include('partials.bouton-bloquer', ['session' => $open])
        </div>

    @elseif ($todaySession)
        <div class="pos-carte pos-fermee">
            <div class="pos-etat"><span class="pos-pastille ferme">● Caisse fermée</span> journée du {{ $d($today) }}</div>
            <p class="pos-note">La journée du {{ $d($today) }} est terminée. La caisse s'ouvrira demain.</p>
            <a class="btn" href="{{ route('sessions.fiche', $todaySession) }}" target="_blank" rel="noopener">🖨️ Imprimer la fiche</a>
        </div>

    @else
        @include('sessions.partials.pos-ouvrir', ['veilleOuverte' => null])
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
