@extends('layouts.app')
@section('title', 'SMS reçus')
@section('content')
@include('partials.settings-tabs', ['compact' => true])
@php
    $fr = fn (string $d) => \Illuminate\Support\Carbon::parse($d)->locale('fr')->isoFormat('dddd D MMMM YYYY');
    $seuilRecent = now()->subMinutes(10);
    // Relais en panne : un téléphone n'a plus contacté la caisse (SMS ou signal de vie toutes les 15 min) depuis 2 h
    $relaisConfigure = $telephones->isNotEmpty();
    $enPanne = $telephones->filter->enRetard();
    $retard = $enPanne->isNotEmpty();
@endphp
<style>
    .sms-toolbar { display:flex; gap:8px; flex-wrap:wrap; align-items:center; margin-bottom:14px; }
    .sms-toolbar input[type=search] { max-width:280px; }
    .sms-export { margin-top:-6px; padding:8px 12px; border:1px solid var(--border); border-radius:var(--radius-sm); background:var(--surface); font-size:14px; }
    .sms-export label { display:inline-flex; align-items:center; gap:6px; margin:0; }
    .sms-export input[type=date] { width:auto; }
    .sms-list { display:flex; flex-direction:column; gap:8px; }
    .sms-item { display:grid; grid-template-columns:96px 1fr; gap:14px; align-items:start; padding:12px 14px; border:1px solid var(--border); border-radius:var(--radius-sm); background:var(--surface); }
    .sms-item.recent { background:var(--primary-soft); border-color:var(--primary); border-left:5px solid var(--primary); }
    .sms-heure { font-size:26px; font-weight:800; line-height:1.1; font-variant-numeric:tabular-nums; }
    .sms-heure small { display:block; font-size:12px; font-weight:600; color:var(--text-muted); }
    .sms-entete { display:flex; gap:8px; flex-wrap:wrap; align-items:center; margin-bottom:4px; font-size:13px; color:var(--text-muted); }
    .sms-entete strong { color:var(--text); font-size:14px; }
    .sms-message { white-space:pre-wrap; word-break:break-word; font-size:15px; line-height:1.45; }
    .sms-vide { text-align:center; color:var(--text-muted); padding:32px 12px; border:1px dashed var(--border); border-radius:var(--radius-sm); }
    @media (max-width:560px) { .sms-item { grid-template-columns:1fr; gap:4px; } }
</style>
<section class="tab-panel" data-tab-panel="sms">
    <form method="get" action="{{ route('sms') }}" class="sms-toolbar no-print">
        <input name="date" type="date" value="{{ $date }}" max="{{ now()->toDateString() }}" aria-label="Journée">
        <input name="q" type="search" value="{{ $q }}" placeholder="Rechercher un numéro, un montant…" aria-label="Recherche">
        @if ($tous)<input type="hidden" name="tous" value="1">@endif
        <input type="hidden" name="statut" value="{{ $statut }}">
        <button type="submit" class="btn btn-sm btn-primary">Filtrer</button>
        @if ($q !== '' || !$estAujourdhui)<a class="btn btn-sm" href="{{ route('sms') }}">Aujourd'hui</a>@endif
    </form>
    {{-- Export Excel : période au choix, avec la recherche et le filtre « annuaire » de la page --}}
    <form method="get" action="{{ route('sms.export') }}" class="sms-toolbar sms-export no-print">
        <strong style="font-size:14px">Exporter en Excel</strong>
        <label>du <input name="du" type="date" value="{{ $date }}" max="{{ now()->toDateString() }}" required></label>
        <label>au <input name="au" type="date" value="{{ $date }}" max="{{ now()->toDateString() }}" required></label>
        @if ($q !== '')<input type="hidden" name="q" value="{{ $q }}">@endif
        <label class="sms-export-tous"><input type="checkbox" name="tous" value="1" @checked($tous)> Inclure les numéros hors annuaire</label>
        <button type="submit" class="btn btn-sm">⬇ Télécharger (.xlsx)</button>
        @if ($q !== '')<span class="hint" style="margin:0">Recherche « {{ $q }} » appliquée</span>@endif
    </form>
    <div id="smsZone">
        <div class="section-header">
            <div>
                <h2>SMS reçus <span class="badge badge-muted" style="margin-left:6px">{{ $compteurs['tous'] }}</span></h2>
                <p class="hint" style="margin:2px 0 0">SMS de l'opérateur relayés depuis le téléphone de la tête de pont {{ $tdpNom }} · {{ $fr($date) }} · consultation seule</p>
            </div>
            <div style="text-align:right">
                @if (!$relaisConfigure)
                    <span class="badge badge-muted" style="font-size:13px;padding:4px 10px">Relais SMS non configuré pour cette tête de pont</span>
                @elseif ($dernier)
                    <span class="badge {{ $retard ? 'badge-danger' : 'badge-ok' }}" style="font-size:13px;padding:4px 10px" title="{{ $dernier->format('d/m/Y H:i:s') }}">
                        Dernier SMS reçu {{ $dernier->locale('fr')->diffForHumans() }}
                    </span>
                @else
                    <span class="badge {{ $retard ? 'badge-danger' : 'badge-muted' }}" style="font-size:13px;padding:4px 10px">Aucun SMS reçu pour l'instant</span>
                @endif
                @foreach ($telephones as $t)
                    <span class="cell-sub" style="margin-top:4px" title="{{ $t->dernier_contact_le?->format('d/m/Y H:i:s') }}">
                        {{ $t->nom }} : {{ $t->dernier_contact_le ? ($t->enRetard() ? 'injoignable' : 'en ligne') . ' · dernier contact ' . $t->dernier_contact_le->locale('fr')->diffForHumans() : 'jamais connecté' }}
                    </span>
                @endforeach
            </div>
        </div>
        @if ($retard)
            <p class="hint no-print" style="color:var(--danger);margin:-6px 0 12px">
                @foreach ($enPanne as $t)
                    {{ $t->dernier_contact_le ? '« ' . $t->nom . ' » ne contacte plus la caisse depuis plus de 2 h' : '« ' . $t->nom . ' » n\'a encore jamais contacté la caisse' }}{{ $loop->last ? '' : ' ; ' }}
                @endforeach
                : vérifiez qu'il est allumé, connecté à Internet et que l'application « Relais SMS » fonctionne. Des SMS peuvent manquer.
            </p>
        @endif
        @php $ignores = $telephones->flatMap(fn ($t) => $t->ignoresEnAttente())->pluck('expediteur')->unique()->values(); @endphp
        @if ($ignores->isNotEmpty())
            <p class="hint no-print" style="color:var(--danger);margin:-6px 0 12px">
                Des SMS de <strong>{{ $ignores->take(5)->map(fn ($e) => '« ' . $e . ' »')->implode(', ') }}</strong> sont ignorés par le filtre du téléphone.
                @if (auth()->user()->canManage())
                    <a href="{{ route('admin.relais') }}">Autoriser cet expéditeur</a> s'il s'agit de l'opérateur Mobile Money.
                @else
                    Prévenez la tête de pont s'il s'agit de l'opérateur Mobile Money.
                @endif
            </p>
        @endif
        @if ($nbHorsAnnuaire > 0)
            <p class="hint no-print" style="margin:-6px 0 12px">
                @if ($tous)
                    Tous les expéditeurs sont affichés, y compris {{ $nbHorsAnnuaire }} SMS de numéros absents de l'annuaire.
                    <a href="{{ route('sms', array_filter(['date' => $estAujourdhui ? null : $date, 'q' => $q ?: null])) }}">N'afficher que l'annuaire</a>
                @else
                    Seuls les SMS des numéros de l'annuaire (PDV, commerciaux, têtes de pont) sont affichés :
                    {{ $nbHorsAnnuaire }} SMS d'autres expéditeurs masqué(s).
                    <a href="{{ route('sms', array_filter(['date' => $estAujourdhui ? null : $date, 'q' => $q ?: null, 'tous' => 1])) }}">Les afficher</a>
                @endif
            </p>
        @endif

        {{-- Statut : non traités (à saisir), traités (opération saisie depuis le SMS ou marqué à la main), tous --}}
        @php
            $lienStatut = fn (string $s) => route('sms', array_filter(['date' => $estAujourdhui ? null : $date, 'q' => $q ?: null, 'tous' => $tous ? 1 : null, 'statut' => $s]));
            $libellesStatut = ['non_traites' => 'Non traités', 'traites' => 'Traités', 'tous' => 'Tous'];
            $peutMarquer = !auth()->user()->isConsulter();
        @endphp
        <nav class="sms-statuts no-print" aria-label="Statut des SMS">
            @foreach ($libellesStatut as $cle => $libelle)
                <a href="{{ $lienStatut($cle) }}" class="sms-statut {{ $statut === $cle ? 'actif' : '' }} sms-statut-{{ $cle }}" @if ($statut === $cle) aria-current="page" @endif>
                    {{ $libelle }} <span class="sms-statut-nb">{{ $compteurs[$cle] }}</span>
                </a>
            @endforeach
        </nav>

        <div class="sms-list">
            @forelse ($groupes as $g)
                <details class="sms-groupe {{ $g['non_traites'] > 0 ? 'a-traiter' : 'tout-traite' }}" data-contact="{{ $g['cle'] }}" open>
                    <summary>
                        <span class="sms-groupe-nom">{{ $g['nom'] ?? $g['numero'] }}</span>
                        @if ($g['nom'])<span class="sms-groupe-num">{{ $g['numero'] }}</span>@endif
                        <span class="sms-groupe-compte">
                            {{ $g['sms']->count() }} SMS
                            @if ($g['non_traites'] > 0)<span class="badge badge-warn">{{ $g['non_traites'] }} à traiter</span>@else<span class="badge badge-ok">Tout traité</span>@endif
                        </span>
                    </summary>
                    @foreach ($g['sms'] as $sms)
                        <article class="sms-item {{ $sms->recu_le->gte($seuilRecent) ? 'recent' : '' }} {{ $sms->estTraite() ? 'traite' : '' }}" data-id="{{ $sms->id }}">
                            <div class="sms-heure">
                                {{ $sms->recu_le->format('H:i') }}
                                <small>{{ $sms->recu_le->format('s') }} s</small>
                            </div>
                            <div>
                                <div class="sms-entete">
                                    @if ($sms->estTraite())
                                        <span class="sms-badge-saisi" title="{{ $sms->traite_le->format('d/m/Y H:i') }}{{ $sms->traitePar ? ' · ' . $sms->traitePar->nom : '' }}">✓ Traité{{ $sms->operation_id ? ' (opération saisie)' : '' }}</span>
                                    @else
                                        <span class="badge badge-warn">À traiter</span>
                                    @endif
                                    @if ($sms->recu_le->gte($seuilRecent))<span class="badge badge-warn">Nouveau</span>@endif
                                    @if ($sms->appareil)<span>· {{ $sms->appareil }}</span>@endif
                                    @if (!$sms->tete_de_pont_id)<span class="badge badge-muted" title="Reçu avec le jeton global SMS_RELAIS_TOKEN : visible par l'administrateur seulement">Jeton global</span>@endif
                                </div>
                                <div class="sms-message">{{ $sms->message }}</div>
                                @php
                                    // Numéro de l'expéditeur sur 8 chiffres (« +22376000001 » → « 76000001 ») pour préremplir la saisie
                                    $chiffresExp = preg_replace('/\D/', '', $sms->expediteur);
                                @endphp
                                {{-- Les opérations proposées (lues dans le SMS) sont ajoutées par le script avant ce bouton --}}
                                <div class="sms-actions no-print" data-id="{{ $sms->id }}" data-expediteur="{{ $sms->expediteur }}"
                                     data-heure="{{ $sms->recu_le->format('H:i') }}" data-message="{{ $sms->message }}" data-traite="{{ $sms->estTraite() ? 1 : 0 }}">
                                    <button type="button" class="btn btn-sm {{ $sms->estTraite() ? '' : 'btn-primary' }} btn-saisir-sms btn-saisie-libre"
                                            data-id="{{ $sms->id }}" data-pdv="{{ strlen($chiffresExp) >= 8 ? substr($chiffresExp, -8) : '' }}"
                                            data-titre="{{ $sms->recu_le->format('H:i') }} · {{ $sms->expediteur }}" data-message="{{ $sms->message }}">{{ $sms->estTraite() ? 'Saisir une autre opération' : "Saisir l'opération" }}</button>
                                    @if ($peutMarquer)
                                        <form method="post" action="{{ route('sms.traiter', $sms) }}" class="sms-marquer">
                                            @csrf
                                            <input type="hidden" name="traite" value="{{ $sms->estTraite() ? 0 : 1 }}">
                                            <button type="submit" class="btn btn-sm">{{ $sms->estTraite() ? 'Remettre à traiter' : 'Marquer traité' }}</button>
                                        </form>
                                    @endif
                                </div>
                            </div>
                        </article>
                    @endforeach
                </details>
            @empty
                <div class="sms-vide">
                    @if ($q !== '')
                        Aucun SMS ne correspond à « {{ $q }} » pour cette journée.
                    @elseif ($statut === 'non_traites' && $compteurs['tous'] > 0)
                        Tous les SMS de cette journée sont traités. <a href="{{ $lienStatut('tous') }}">Voir tous les SMS</a>
                    @elseif ($statut === 'traites' && $compteurs['tous'] > 0)
                        Aucun SMS traité pour cette journée.
                    @else
                        Aucun SMS reçu pour cette journée.
                    @endif
                </div>
            @endforelse
        </div>
        @if ($compteurs[$statut] > 500)
            <p class="hint">Seuls les 500 SMS les plus récents sont affichés : affinez la recherche.</p>
        @endif
    </div>

    {{-- Fenêtre « Saisir l'opération » : la page Saisie complète (mêmes champs et contrôles), numéro prérempli --}}
    <div id="saisieModal" class="saisie-modal" hidden role="dialog" aria-modal="true" aria-labelledby="saisieModalTitre">
        <div class="saisie-modal-boite">
            <div class="saisie-modal-entete">
                <div>
                    <strong id="saisieModalTitre">Saisir l'opération</strong>
                    <div id="saisieModalSms" class="saisie-modal-sms"></div>
                </div>
                <button type="button" class="saisie-modal-fermer" data-fermer-saisie title="Fermer (Échap)">×</button>
            </div>
            <iframe id="saisieModalCadre" title="Saisie de l'opération" src="about:blank"></iframe>
        </div>
    </div>
</section>

<style>
    .sms-actions { margin-top:8px; }
    .sms-item.saisi, .sms-item.traite { opacity:.75; }
    .sms-item.traite { border-left:5px solid var(--ok); }
    .sms-marquer { display:inline; margin:0; }
    .sms-statuts { display:flex; gap:6px; flex-wrap:wrap; margin:0 0 12px; }
    .sms-statut { display:inline-flex; align-items:center; gap:6px; padding:6px 14px; border:1px solid var(--border); border-radius:999px; background:var(--surface); color:var(--text); text-decoration:none; font-weight:600; font-size:14px; }
    .sms-statut.actif { background:var(--primary); border-color:var(--primary); color:#fff; }
    .sms-statut-nb { min-width:22px; text-align:center; padding:0 6px; border-radius:999px; background:rgba(0,0,0,.08); font-size:12px; }
    .sms-statut.actif .sms-statut-nb { background:rgba(255,255,255,.25); }
    .sms-groupe { border:1px solid var(--border); border-radius:var(--radius-sm); background:var(--surface-2, var(--surface)); }
    .sms-groupe.a-traiter { border-left:5px solid var(--warning); }
    .sms-groupe.tout-traite { border-left:5px solid var(--ok); }
    .sms-groupe > summary { display:flex; flex-wrap:wrap; align-items:center; gap:8px; padding:10px 14px; cursor:pointer; font-size:15px; }
    .sms-groupe-nom { font-weight:800; }
    .sms-groupe-num { color:var(--text-muted); font-size:13px; }
    .sms-groupe-compte { margin-left:auto; display:inline-flex; gap:6px; align-items:center; font-size:13px; color:var(--text-muted); }
    .sms-groupe > .sms-item { margin:0 10px 10px; }
    .sms-actions { display:flex; flex-wrap:wrap; gap:6px; }
    .btn-prop-attention { background:var(--warning-soft); border-color:var(--warning); color:var(--text); }
    .sms-badge-saisi { background:var(--ok-soft); color:var(--ok); border-radius:999px; padding:2px 8px; font-size:12px; font-weight:700; }
    .saisie-modal { position:fixed; inset:0; z-index:9000; background:rgba(0,0,0,.55); display:flex; align-items:center; justify-content:center; padding:12px; }
    .saisie-modal[hidden] { display:none; }
    .saisie-modal-boite { background:var(--surface); border-radius:var(--radius); width:min(1100px,100%); height:min(94vh,1000px); display:flex; flex-direction:column; overflow:hidden; box-shadow:0 12px 40px rgba(0,0,0,.4); }
    .saisie-modal-entete { display:flex; justify-content:space-between; align-items:flex-start; gap:12px; padding:10px 14px; border-bottom:1px solid var(--border); background:var(--primary-soft); }
    .saisie-modal-sms { font-size:14px; white-space:pre-wrap; word-break:break-word; margin-top:4px; max-height:5.5em; overflow:auto; }
    .saisie-modal-fermer { border:0; background:transparent; font-size:28px; line-height:1; cursor:pointer; padding:0 6px; }
    #saisieModalCadre { flex:1; width:100%; border:0; }
</style>

@push('scripts')
<script src="{{ asset('js/sms-analyse.js') }}?v=1"></script>
<script>
(function () {
  var modal = document.getElementById('saisieModal');
  var cadre = document.getElementById('saisieModalCadre');
  var URL_SAISIE = @json(route('saisie'));
  var CLE_SAISIS = 'caisse_sms_saisis_' + @json(auth()->id());
  var smsOuvert = null;

  function lireSaisis() {
    try { return JSON.parse(localStorage.getItem(CLE_SAISIS) || '[]'); } catch (e) { return []; }
  }
  function noterSaisi(id) {
    var l = lireSaisis();
    if (l.indexOf(id) < 0) l.push(id);
    try { localStorage.setItem(CLE_SAISIS, JSON.stringify(l.slice(-1000))); } catch (e) {}
  }
  // Opérations lues dans chaque SMS (sms-analyse.js) : un bouton par opération, qui ouvre la saisie préremplie
  function ajouterPropositions() {
    if (!window.SmsAnalyse) return;
    document.querySelectorAll('.sms-actions[data-id]:not([data-analyse])').forEach(function (zone) {
      zone.setAttribute('data-analyse', '1');
      var props = window.SmsAnalyse.analyser({
        expediteur: zone.getAttribute('data-expediteur'), message: zone.getAttribute('data-message'), heure: zone.getAttribute('data-heure'),
      });
      var libre = zone.querySelector('.btn-saisie-libre');
      props.forEach(function (p, i) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'btn btn-sm btn-saisir-sms btn-prop' + (p.rectification || p.aVerifier ? ' btn-prop-attention' : ' btn-primary');
        b.setAttribute('data-id', zone.getAttribute('data-id'));
        b.setAttribute('data-cle', zone.getAttribute('data-id') + ':' + i);
        b.setAttribute('data-params', window.SmsAnalyse.parametresSaisie(p));
        b.setAttribute('data-titre', libre.getAttribute('data-titre'));
        b.setAttribute('data-message', zone.getAttribute('data-message'));
        b.textContent = 'Saisir : ' + p.libelle;
        zone.insertBefore(b, libre);
      });
      if (props.length) { libre.textContent = 'Autre saisie'; libre.classList.remove('btn-primary'); }
    });
  }

  // Le statut « Traité » vient du serveur (partagé par tous les postes). Ici, seules les opérations proposées
  // déjà saisies depuis ce poste sont cochées « ✓ » (utile pour un SMS qui annonce plusieurs opérations).
  function marquerSaisis() {
    ajouterPropositions();
    var l = lireSaisis();
    document.querySelectorAll('.sms-actions[data-id]').forEach(function (zone) {
      var traite = zone.getAttribute('data-traite') === '1';
      zone.querySelectorAll('.btn-prop').forEach(function (b) {
        if (l.indexOf(b.getAttribute('data-cle')) >= 0 && b.textContent.indexOf('✓') !== 0) {
          b.textContent = '✓ ' + b.textContent.replace(/^Saisir : /, '');
          b.classList.remove('btn-primary');
        } else if (traite) {
          b.classList.remove('btn-primary');
        }
      });
    });
  }
  window.smsMarquerSaisis = marquerSaisis;

  function ouvrir(bouton) {
    smsOuvert = bouton.getAttribute('data-cle') || bouton.getAttribute('data-id');
    document.getElementById('saisieModalTitre').textContent = "Saisir l'opération — SMS de " + bouton.getAttribute('data-titre');
    document.getElementById('saisieModalSms').textContent = bouton.getAttribute('data-message');
    var params = bouton.getAttribute('data-params');
    var pdv = bouton.getAttribute('data-pdv');
    // sms= : le SMS passe en « traité » dès que l'opération est enregistrée
    cadre.src = URL_SAISIE + '?embed=1&sms=' + encodeURIComponent(bouton.getAttribute('data-id') || '')
      + (params ? '&' + params : (pdv ? '&pdv=' + encodeURIComponent(pdv) : ''));
    modal.hidden = false;
    document.body.style.overflow = 'hidden';
  }
  function fermer() {
    modal.hidden = true;
    cadre.src = 'about:blank';
    document.body.style.overflow = '';
    smsOuvert = null;
  }
  window.saisieModalOuverte = function () { return !modal.hidden; };

  document.addEventListener('click', function (e) {
    var b = e.target.closest('.btn-saisir-sms');
    if (b) { ouvrir(b); return; }
    if (e.target.closest('[data-fermer-saisie]') || e.target === modal) fermer();
  });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !modal.hidden) fermer(); });
  // Opération enregistrée dans la fenêtre (message de la page Saisie, même site uniquement)
  window.addEventListener('message', function (e) {
    if (e.origin !== window.location.origin || !e.data || e.data.type !== 'caisse-saisie-ok') return;
    if (smsOuvert) noterSaisi(smsOuvert);
    fermer();
    marquerSaisis();
    if (window.smsRafraichir) window.smsRafraichir(); // statut « Traité » enregistré par le serveur
    if (window.showToast) window.showToast(e.data.message || 'Opération enregistrée.');
  });
  marquerSaisis();
})();

(function () {
  // Rafraîchissement automatique toutes les 20 s, sauf pendant une saisie (champ actif, fenêtre de saisie ouverte)
  // ou quand l'onglet est caché. Seule la liste est remplacée : les champs du filtre ne bougent pas.
  function enSaisie() {
    if (window.saisieModalOuverte && window.saisieModalOuverte()) return true;
    var el = document.activeElement;
    return el && /^(INPUT|TEXTAREA|SELECT|IFRAME)$/.test(el.tagName);
  }
  function rafraichir(force) {
    if (!force && (document.hidden || enSaisie())) return;
    fetch(window.location.href, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
      .then(function (r) {
        if (r.redirected || !r.ok) throw new Error('session');
        return r.text();
      })
      .then(function (html) {
        var neuf = new DOMParser().parseFromString(html, 'text/html').getElementById('smsZone');
        var zone = document.getElementById('smsZone');
        if (neuf && zone && (force || !enSaisie())) {
          // Les contacts repliés par l'utilisateur le restent
          var replies = Array.prototype.map.call(zone.querySelectorAll('.sms-groupe:not([open])'), function (d) { return d.getAttribute('data-contact'); });
          zone.innerHTML = neuf.innerHTML;
          replies.forEach(function (c) {
            var d = zone.querySelector('.sms-groupe[data-contact="' + (window.CSS && CSS.escape ? CSS.escape(c) : c) + '"]');
            if (d) d.removeAttribute('open');
          });
          if (window.smsAlerteMarquerPage) window.smsAlerteMarquerPage(); // nouveaux SMS en rouge
          if (window.smsMarquerSaisis) window.smsMarquerSaisis();         // opérations proposées déjà saisies
        }
      })
      .catch(function () { /* réseau coupé ou session expirée : on réessaiera au prochain tour */ });
  }
  window.smsRafraichir = function () { rafraichir(true); };
  setInterval(rafraichir, 20000);

  // « Marquer traité » / « Remettre à traiter » sans recharger la page
  document.addEventListener('submit', function (e) {
    var form = e.target.closest('.sms-marquer');
    if (!form) return;
    e.preventDefault();
    var bouton = form.querySelector('button');
    if (bouton) bouton.disabled = true;
    fetch(form.action, { method: 'POST', body: new FormData(form), credentials: 'same-origin',
      headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
      .then(function (r) { if (!r.ok) throw new Error(String(r.status)); return r.json(); })
      .then(function (d) {
        if (window.showToast) window.showToast(d.traite ? 'SMS marqué traité.' : 'SMS remis dans les SMS à traiter.');
        rafraichir(true);
      })
      .catch(function () { form.submit(); }); // jeton expiré ou réseau : envoi classique
  });
})();
</script>
@endpush
@endsection
