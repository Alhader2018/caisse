{{--
    « Mode caisse » de la tête de pont (écran tactile) : deux onglets en gros boutons, Saisie et Opérations
    (à valider) et Banques (opérations rares). Affichés sur les pages Saisie et Validation, seulement quand le mode caisse est actif sur ce poste.
    Paramètres : $actif ('saisie' | 'operations' | 'banque'), $session (session ouverte ou null).
--}}
@if (auth()->user()->canManage())
    @php($nbAttente = ($session ? $session->operations()->where('statut', 'en_attente')->count() : 0)
        + \App\Models\Demande::where('tete_de_pont_id', (int) \App\Support\Context::tdpId(auth()->user()))->where('statut', 'en_attente')->count())
    <script>try { if (localStorage.getItem('modeCaisse') === '1') document.documentElement.classList.add('mode-caisse'); } catch (e) {}</script>
    <div class="mc-barre no-print" data-compte-url="{{ route('validation.compte') }}">
        <button type="button" class="btn btn-sm btn-primary mc-entrer" data-mode-caisse
                title="Plein écran tactile : onglets Saisie / Opérations, confirmation puis ticket à chaque validation">🖐 Mode caisse</button>
        @unless (auth()->user()->isTdp())
        <nav class="mc-onglets" aria-label="Mode caisse">
            <a class="mc-onglet {{ $actif === 'saisie' ? 'active' : '' }}" href="{{ route('saisie') }}">✍ Saisie</a>
            <a class="mc-onglet {{ $actif === 'operations' ? 'active' : '' }}" href="{{ route('validation') }}">📋 Opérations
                <span id="mcNb" class="mc-nb" @if (!$nbAttente) hidden @endif>{{ $nbAttente }}</span></a>
            @unless (auth()->user()->isTdp())
                <a class="mc-onglet {{ $actif === 'banque' ? 'active' : '' }}" href="{{ route('saisie', ['onglet' => 'banque']) }}">🏦 Banques</a>
            @endunless
        </nav>
        @endunless
    </div>
    <button type="button" class="mode-caisse-quitter no-print" data-mode-caisse-off>✕ Quitter le mode caisse</button>

    <style>
        .mc-barre { display:flex; justify-content:flex-end; margin-bottom:8px; }
        .mc-onglets, .mode-caisse-quitter { display:none; }
        html.mode-caisse .orange-header-band, html.mode-caisse .mc-entrer { display:none !important; }
        html.mode-caisse .app-content-wrap { padding-top:10px; }
        html.mode-caisse .mc-barre { display:block; margin-bottom:14px; }
        html.mode-caisse .mc-onglets { display:grid; grid-auto-flow:column; grid-auto-columns:1fr; gap:12px; }
        .mc-onglet { display:flex; align-items:center; justify-content:center; gap:10px; min-height:72px; border:3px solid #000; border-radius:14px;
                     background:#fff; color:#000; font-size:21px; font-weight:800; text-decoration:none; white-space:nowrap; padding:0 8px; }
        @media (max-width: 820px) { .mc-onglet { font-size:18px; gap:6px; min-height:64px; } .mc-nb { min-width:30px; height:30px; font-size:18px; } }
        .mc-onglet.active { background:#000; color:#fff; box-shadow:0 0 0 3px var(--primary, #ff7900); }
        .mc-nb { min-width:38px; height:38px; padding:0 10px; border-radius:999px; background:var(--primary, #ff7900); color:#fff;
                 display:inline-flex; align-items:center; justify-content:center; font-size:22px; }
        .mc-nb[hidden] { display:none; }
        html.mode-caisse .mode-caisse-quitter { display:block; position:fixed; right:12px; bottom:12px; z-index:50; padding:12px 18px; border:0;
                     border-radius:999px; background:#000; color:#fff; font:inherit; font-size:16px; font-weight:700; opacity:.8; }
    </style>
    @unless (auth()->user()->isTdp())<script src="{{ asset('js/mode-caisse.js') }}?v=2" defer></script>@endunless
@endif
