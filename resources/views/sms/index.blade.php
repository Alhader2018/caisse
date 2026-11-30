@extends('layouts.app')
@section('title', 'SMS reçus')
@section('content')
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
        <button type="submit" class="btn btn-sm btn-primary">Filtrer</button>
        @if ($q !== '' || !$estAujourdhui)<a class="btn btn-sm" href="{{ route('sms') }}">Aujourd'hui</a>@endif
    </form>
    <div id="smsZone">
        <div class="section-header">
            <div>
                <h2>SMS reçus <span class="badge badge-muted" style="margin-left:6px">{{ $smsList->count() }}</span></h2>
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

        <div class="sms-list">
            @forelse ($smsList as $sms)
                <article class="sms-item {{ $sms->recu_le->gte($seuilRecent) ? 'recent' : '' }}" data-id="{{ $sms->id }}">
                    <div class="sms-heure">
                        {{ $sms->recu_le->format('H:i') }}
                        <small>{{ $sms->recu_le->format('s') }} s</small>
                    </div>
                    <div>
                        <div class="sms-entete">
                            <strong>{{ $sms->expediteur }}</strong>
                            @if ($sms->recu_le->gte($seuilRecent))<span class="badge badge-warn">Nouveau</span>@endif
                            @if ($sms->appareil)<span>· {{ $sms->appareil }}</span>@endif
                            @if (!$sms->tete_de_pont_id)<span class="badge badge-muted" title="Reçu avec le jeton global SMS_RELAIS_TOKEN : visible par l'administrateur seulement">Jeton global</span>@endif
                        </div>
                        <div class="sms-message">{{ $sms->message }}</div>
                    </div>
                </article>
            @empty
                <div class="sms-vide">
                    {{ $q !== '' ? 'Aucun SMS ne correspond à « ' . $q . ' » pour cette journée.' : 'Aucun SMS reçu pour cette journée.' }}
                </div>
            @endforelse
        </div>
        @if ($smsList->count() >= 500)
            <p class="hint">Seuls les 500 SMS les plus récents sont affichés : affinez la recherche.</p>
        @endif
    </div>
</section>

@push('scripts')
<script>
(function () {
  // Rafraîchissement automatique toutes les 20 s, sauf pendant une saisie (champ actif)
  // ou quand l'onglet est caché. Seule la liste est remplacée : les champs du filtre ne bougent pas.
  function enSaisie() {
    var el = document.activeElement;
    return el && /^(INPUT|TEXTAREA|SELECT)$/.test(el.tagName);
  }
  setInterval(function () {
    if (document.hidden || enSaisie()) return;
    fetch(window.location.href, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
      .then(function (r) {
        if (r.redirected || !r.ok) throw new Error('session');
        return r.text();
      })
      .then(function (html) {
        var neuf = new DOMParser().parseFromString(html, 'text/html').getElementById('smsZone');
        var zone = document.getElementById('smsZone');
        if (neuf && zone && !enSaisie()) {
          zone.innerHTML = neuf.innerHTML;
          if (window.smsAlerteMarquerPage) window.smsAlerteMarquerPage(); // nouveaux SMS en rouge
        }
      })
      .catch(function () { /* réseau coupé ou session expirée : on réessaiera au prochain tour */ });
  }, 20000);
})();
</script>
@endpush
@endsection
