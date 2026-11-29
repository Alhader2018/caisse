<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Caisse UV') · Caisse UV</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    <link rel="stylesheet" href="{{ asset('css/app.css') }}?v=1">
</head>
<body>
<header class="topbar no-print">
    <div class="topbar-inner">
        <a class="brand" href="{{ route('home') }}"><span class="brand-mark">UV</span> Caisse UV</a>

        <form class="ctx-form" method="post" action="{{ route('context.update') }}">
            @csrf
            @if ($authUser->isScoped())
                <span class="pill">{{ $ctxTdp?->nom ?? 'Aucune tête de pont' }}</span>
            @else
                <label class="hidden" for="ctxTdp">Tête de pont</label>
                <select id="ctxTdp" name="tdp_id" onchange="this.form.submit()" aria-label="Tête de pont">
                    @forelse ($ctxTdps as $t)
                        <option value="{{ $t->id }}" @selected($ctxTdp?->id === $t->id)>{{ $t->nom }}</option>
                    @empty
                        <option value="">Aucune tête de pont</option>
                    @endforelse
                </select>
            @endif
            @unless ($authUser->isAgent())
                <input type="date" name="journee" value="{{ $ctxJournee }}" onchange="this.form.submit()" aria-label="Journée consultée">
            @endunless
        </form>

        @if ($ctxOpen)
            <a class="pill open" href="{{ $authUser->isAgent() ? route('saisie') : route('sessions') }}">Session du {{ $ctxOpen->journeeIso() }} ouverte</a>
        @elseif ($ctxTodaySession)
            <span class="pill closed">Journée clôturée</span>
        @else
            <span class="pill closed">Aucune session ouverte</span>
        @endif

        <div class="user-box">
            <span><strong>{{ $authUser->nom }}</strong> <span class="muted">· {{ $authUser->roleLabel() }}</span></span>
            <a href="{{ route('account.password') }}">Mot de passe</a>
            <form class="inline-form" method="post" action="{{ route('logout') }}">@csrf<button class="link-btn" type="submit">Déconnexion</button></form>
        </div>
    </div>
    <nav class="tabs" aria-label="Navigation principale">
        @foreach ($navTabs as $tab)
            <a class="tab {{ request()->routeIs($tab['route'].'*') ? 'active' : '' }}" href="{{ route($tab['route']) }}">
                {{ $tab['label'] }} @if ($tab['count'] > 0)<span class="count">{{ $tab['count'] }}</span>@endif
            </a>
        @endforeach
        @if ($authUser->isAdmin())
            <a class="tab {{ request()->routeIs('admin.tdps*') ? 'active' : '' }}" href="{{ route('admin.tdps') }}">Têtes de pont</a>
            <a class="tab {{ request()->routeIs('admin.users*') ? 'active' : '' }}" href="{{ route('admin.users') }}">Utilisateurs</a>
        @endif
        @if ($authUser->canManage())
            <a class="tab {{ request()->routeIs('admin.pdvs*') ? 'active' : '' }}" href="{{ route('admin.pdvs') }}">Annuaire PDV</a>
        @endif
        @if ($authUser->isAdmin())
            <a class="tab {{ request()->routeIs('admin.audit*') ? 'active' : '' }}" href="{{ route('admin.audit') }}">Audit</a>
        @endif
    </nav>
</header>

<main class="page">
    @include('partials.flash')
    @yield('content')
</main>

@stack('scripts')
</body>
</html>
