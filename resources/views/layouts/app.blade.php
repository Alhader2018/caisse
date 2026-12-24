<!doctype html>
<html lang="fr" class="{{ auth()->user()?->isTdp() ? 'tdp-pos' : '' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#000000">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="csrf-refresh-url" content="{{ route('csrf.refresh') }}">
    <title>@yield('title', 'Caisse UV') · Caisse UV de la tête de pont</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('icons/icon.svg') }}">
    <link rel="stylesheet" href="{{ asset('css/app.css') }}?v=45">
    @php $modeIntegre = request()->boolean('embed'); @endphp
    @if ($modeIntegre)
        {{-- Page affichée dans une fenêtre d'une autre page (ex. Saisie depuis « SMS reçus ») : sans en-tête ni menus --}}
        <style>
            .mode-integre .orange-header-band { display: none !important; }
            .mode-integre .app-content-wrap { padding-top: 8px; }
            .mode-integre .tab-surface { box-shadow: none; border: 0; }
        </style>
    @endif
    <script>try { if (localStorage.getItem('caisse_menu_reduit') === '1') document.documentElement.classList.add('cp-reduit'); } catch (e) {}</script>
</head>
<body class="{{ $modeIntegre ? 'mode-integre' : '' }}" data-succes="{{ session('success') ? '1' : '0' }}">
<div class="app-shell cp-shell">
    @php
        // Menu latéral façon cPanel : une icône par page
        $iconesMenu = ['saisie' => '✍️', 'demandes' => '📨', 'validation' => '✅', 'sessions' => '🗓️', 'pdv' => '👥', 'bilan' => '📊',
            'tableau' => '📈', 'journal' => '📒', 'sms' => '💬', 'rapprochement' => '🔁', 'reclamations' => '⚠️'];
        $lienParametres = $authUser->isAdmin() ? route('admin.tdps') : ($authUser->canManage() ? route('admin.ticket') : route('account.password'));
        $surParametres = request()->routeIs('admin.*', 'account.*');
    @endphp

    {{-- Menu latéral sombre (façon cPanel) : logo, pages, Paramètres et Quitter --}}
    <aside id="cpSidebar" class="cp-sidebar orange-header-band no-print" aria-label="Menu principal">
        <div class="cp-brand">
            @php $logoSociete = \App\Support\Societe::logoUrl(); @endphp
            @if ($logoSociete)
                <img class="slim-logo" src="{{ $logoSociete }}" alt="">
            @else
                <span class="cp-brand-carre" aria-hidden="true">UV</span>
            @endif
            <span class="cp-brand-nom">{{ \App\Support\Societe::nom() ?: 'Caisse UV' }}</span>
        </div>
        <nav class="main-tabs cp-nav" role="tablist">
            <span class="cp-nav-titre">Caisse</span>
            @foreach ($navTabs as $tab)
                <a class="main-tab {{ request()->routeIs($tab['route'], $tab['route'].'.*') ? 'active' : '' }}" href="{{ route($tab['route']) }}" role="tab"
                   data-tab="{{ $tab['route'] }}" title="{{ $tab['label'] }}">
                    <span class="cp-ico" aria-hidden="true">{{ $iconesMenu[$tab['route']] ?? '•' }}</span>
                    <span class="cp-lib">{{ $tab['label'] }}</span>
                    @if ($tab['count'] > 0)<span class="nav-count-badge">{{ $tab['count'] }}</span>@endif
                </a>
            @endforeach
            <span class="cp-nav-titre">Compte</span>
            <a class="cp-lien {{ $surParametres ? 'active' : '' }}" href="{{ $lienParametres }}" title="Paramètres">
                <span class="cp-ico" aria-hidden="true">⚙️</span><span class="cp-lib">Paramètres</span>
            </a>
            <button type="button" class="cp-lien" onclick="window.print()" title="Imprimer">
                <span class="cp-ico" aria-hidden="true">🖨️</span><span class="cp-lib">Imprimer</span>
            </button>
            <form method="post" action="{{ route('logout') }}">@csrf
                <button type="submit" class="cp-lien" title="Quitter"><span class="cp-ico" aria-hidden="true">⏻</span><span class="cp-lib">Quitter</span></button>
            </form>
        </nav>
        <button id="cpReduire" type="button" class="cp-reduire" title="Réduire / agrandir le menu" aria-expanded="true">«</button>
    </aside>
    <div id="cpVoile" class="cp-voile no-print" hidden></div>

    <div class="cp-main">
    {{-- Barre du haut : bouton menu (téléphone), journée, tête de pont, session, utilisateur --}}
    <div class="cp-topbar orange-header-band no-print">
        <button id="cpMenuBtn" type="button" class="cp-menu-btn" aria-controls="cpSidebar" aria-expanded="false" title="Menu">☰</button>
        <header id="slimTopbar" class="slim-topbar">
            <form class="slim-left" method="post" action="{{ route('context.update') }}">
                @csrf
                @unless ($authUser->isAgent())
                    <input class="slim-control" type="date" name="journee" value="{{ $ctxJournee }}" onchange="this.form.submit()" aria-label="Journée" title="Journée">
                @endunless
                @if ($authUser->isScoped())
                    <span class="slim-control" title="Tête de pont">{{ $ctxTdp?->nom ?? 'Aucune tête de pont' }}</span>
                @else
                    <select class="slim-control" name="tdp_id" onchange="this.form.submit()" aria-label="Tête de pont" title="Tête de pont">
                        @forelse ($ctxTdps as $t)
                            <option value="{{ $t->id }}" @selected($ctxTdp?->id === $t->id)>{{ $t->nom }}</option>
                        @empty
                            <option value="">Aucune tête de pont</option>
                        @endforelse
                    </select>
                @endif
                @if (!empty($ctxACloturer) && !request()->routeIs('sessions'))
            <div class="a-cloturer-bar no-print" role="status">
                <span>📅 Journée du <strong>{{ \Illuminate\Support\Carbon::parse($ctxACloturer->journeeIso())->format('d/m/Y') }}</strong> à clôturer — la saisie continue sur la journée du {{ \Illuminate\Support\Carbon::parse($ctxOpen->journeeIso())->format('d/m') }}.</span>
                <a href="{{ route('sessions') }}">Clôturer →</a>
            </div>
        @endif
        @if ($ctxOpen && $ctxStale)
                    <a class="slim-session-pill stale" href="{{ $authUser->isAgent() ? route('saisie') : route('sessions') }}" title="Session d'un jour précédent">Session du {{ \Illuminate\Support\Carbon::parse($ctxOpen->journeeIso())->format('d/m') }} · {{ $ctxOpen->especesCloturees() ? 'Ouvrir la journée' : 'À clôturer' }}</a>
                @elseif ($ctxOpen && $ctxOpen->especesCloturees())
                    <a class="slim-session-pill closed" href="{{ $authUser->isAgent() ? route('saisie') : route('sessions') }}" title="Caisse comptée : opérations sans espèces seulement">Session du {{ \Illuminate\Support\Carbon::parse($ctxOpen->journeeIso())->format('d/m') }} · Espèces clôturées</a>
                @elseif ($ctxOpen)
                    <a class="slim-session-pill open" href="{{ $authUser->isAgent() ? route('saisie') : route('sessions') }}" title="Gérer les sessions">Session du {{ \Illuminate\Support\Carbon::parse($ctxOpen->journeeIso())->format('d/m') }} · Ouverte</a>
                @elseif ($ctxTodaySession)
                    <span class="slim-session-pill closed">Journée clôturée</span>
                @else
                    <span class="slim-session-pill closed">Aucune session</span>
                @endif
            </form>
            <div class="slim-right">
                <span class="cp-avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($authUser->nom, 0, 1)) }}</span>
                <span class="slim-user">{{ $authUser->nom }} <small>{{ $authUser->roleLabel() }}</small></span>
            </div>
        </header>
    </div>
    <div class="app-content-wrap">
        @if ($authUser->isTdp() && !$modeIntegre)
            @php
                // Tête de pont : trois gros onglets façon caisse (le reste du menu est derrière ☰)
                $nbOperations = collect($navTabs)->whereIn('route', ['validation', 'demandes'])->sum('count');
                $ongletsPos = [
                    ['saisie', '✍️', 'Saisie', request()->routeIs('saisie')],
                    ['validation', '📋', 'Opérations', request()->routeIs('validation*', 'demandes*')],
                    ['sessions', '🗓️', 'Session', request()->routeIs('sessions*')],
                ];
            @endphp
            <nav class="pos-onglets no-print" aria-label="Caisse" data-compte-url="{{ route('validation.compte') }}">
                @foreach ($ongletsPos as [$route, $ico, $libelle, $actif])
                    <a class="pos-onglet {{ $actif ? 'active' : '' }}" href="{{ route($route) }}" @if ($actif) aria-current="page" @endif>
                        <span aria-hidden="true">{{ $ico }}</span> {{ $libelle }}
                        @if ($route === 'validation')<span id="mcNb" class="mc-nb" @if (!$nbOperations) hidden @endif>{{ $nbOperations }}</span>@endif
                    </a>
                @endforeach
            </nav>
        @endif
        <div class="print-only" style="margin-bottom:12px;font-size:13px;border-bottom:2px solid #000000;padding-bottom:8px">
            @yield('title') · {{ $ctxTdp?->label() }} · Journée {{ $ctxJournee }} · Imprimé le {{ now()->format('d/m/Y H:i') }}
        </div>
        @if (!empty($ctxACloturer) && !request()->routeIs('sessions'))
            <div class="a-cloturer-bar no-print" role="status">
                <span>📅 Journée du <strong>{{ \Illuminate\Support\Carbon::parse($ctxACloturer->journeeIso())->format('d/m/Y') }}</strong> à clôturer — la saisie continue sur la journée du {{ \Illuminate\Support\Carbon::parse($ctxOpen->journeeIso())->format('d/m') }}.</span>
                <a href="{{ route('sessions') }}">Clôturer →</a>
            </div>
        @endif
        @if (!empty($ctxACloturer) && !request()->routeIs('sessions'))
            <div class="a-cloturer-bar no-print" role="status">
                <span>📅 Journée du <strong>{{ \Illuminate\Support\Carbon::parse($ctxACloturer->journeeIso())->format('d/m/Y') }}</strong> à clôturer — la saisie continue sur la journée du {{ \Illuminate\Support\Carbon::parse($ctxOpen->journeeIso())->format('d/m') }}.</span>
                <a href="{{ route('sessions') }}">Clôturer →</a>
            </div>
        @endif
        @if ($ctxOpen && $ctxStale)
            <div class="stale-session-bar no-print" role="alert">
                <div>
                @if ($ctxOpen->especesCloturees())
                    <strong>Journée du {{ \Illuminate\Support\Carbon::parse($ctxOpen->journeeIso())->format('d/m/Y') }} terminée — saisie bloquée</strong>
                    <span>
                        @if ($authUser->canManage())
                            Ouvrez la session du jour : celle du {{ \Illuminate\Support\Carbon::parse($ctxOpen->journeeIso())->format('d/m') }} (espèces déjà clôturées) sera fermée automatiquement.
                        @else
                            La tête de pont doit ouvrir la session du jour avant toute nouvelle saisie.
                        @endif
                    </span>
                @else
                    <strong>Session du {{ \Illuminate\Support\Carbon::parse($ctxOpen->journeeIso())->format('d/m/Y') }} non clôturée — saisie bloquée</strong>
                    <span>
                        @if ($authUser->canManage())
                            Validez ou annulez les opérations en attente, clôturez les espèces de cette session, puis ouvrez celle du jour.
                        @else
                            La tête de pont doit clôturer cette session et ouvrir celle du jour avant toute nouvelle saisie.
                        @endif
                    </span>
                @endif
                </div>
                @if ($authUser->canManage())<a class="btn btn-sm" href="{{ route('sessions') }}">{{ $authUser->isTdp() ? ($ctxOpen->especesCloturees() ? 'Ouvrir la caisse →' : 'Fermer la caisse →') : ($ctxOpen->especesCloturees() ? 'Ouvrir la session du jour →' : 'Clôturer les espèces →') }}</a>@endif
            </div>
        @endif
        @include('partials.flash')
        <div class="tab-surface">
            @yield('content')
        </div>
    </div>
    </div>
</div>

<div id="toast" class="toast" role="status" aria-live="polite"></div>

<script>
(function () {
  // Menu latéral : réduit aux icônes (préférence de l'appareil) ; sur téléphone, ouvert par ☰ par-dessus la page
  var html = document.documentElement;
  var reduire = document.getElementById('cpReduire');
  var menuBtn = document.getElementById('cpMenuBtn');
  var voile = document.getElementById('cpVoile');
  function appliquerReduit(r) {
    html.classList.toggle('cp-reduit', r);
    reduire.textContent = r ? '»' : '«';
    reduire.setAttribute('aria-expanded', r ? 'false' : 'true');
  }
  var reduit = false;
  try { reduit = localStorage.getItem('caisse_menu_reduit') === '1'; } catch (e) {}
  appliquerReduit(reduit);
  reduire.addEventListener('click', function () {
    var r = !html.classList.contains('cp-reduit');
    try { localStorage.setItem('caisse_menu_reduit', r ? '1' : '0'); } catch (e) {}
    appliquerReduit(r);
  });
  function ouvrirMenu(o) {
    html.classList.toggle('cp-menu-ouvert', o);
    voile.hidden = !o;
    menuBtn.setAttribute('aria-expanded', o ? 'true' : 'false');
  }
  menuBtn.addEventListener('click', function () { ouvrirMenu(!html.classList.contains('cp-menu-ouvert')); });
  voile.addEventListener('click', function () { ouvrirMenu(false); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') ouvrirMenu(false); });

  // Message de confirmation (toast), comme dans l'application d'origine
  window.showToast = function (msg, type) {
    var el = document.getElementById('toast');
    el.textContent = msg;
    el.className = 'toast show ' + (type === 'error' ? 'error' : '');
    clearTimeout(window.__toastTimer);
    window.__toastTimer = setTimeout(function () { el.className = 'toast'; }, 3600);
  };
  @if (session('success'))
    window.showToast(@json(session('success')));
    @if ($modeIntegre)
      // Fenêtre de saisie ouverte depuis une autre page : on prévient la page parente (même site uniquement)
      try { window.parent.postMessage({ type: 'caisse-saisie-ok', message: @json(session('success')) }, window.location.origin); } catch (e) {}
    @endif
  @endif
})();
</script>
@stack('scripts')
<script src="{{ asset('js/jeton.js') }}?v=1"></script>
@if ($authUser->isTdp() && !$modeIntegre)<script src="{{ asset('js/mode-caisse.js') }}?v=2" defer></script>@endif
@if (!$modeIntegre && \App\Support\Caisse::accesSms($authUser->role))
    {{-- Alerte rouge « Nouveau SMS » sur toutes les pages (agent, tête de pont, admin) --}}
    <script src="{{ asset('js/sms-alerte.js') }}?v=1" data-url="{{ route('sms.nouveaux') }}" data-page="{{ route('sms') }}"
            data-user="{{ $authUser->id }}" data-sur-page-sms="{{ request()->routeIs('sms') ? '1' : '0' }}"></script>
@endif
</body>
</html>
