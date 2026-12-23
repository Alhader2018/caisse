@php
    $u = auth()->user();
    // Pages de suivi (SMS reçus, journal, rapprochement, réclamations) : ouvertes avec ce bandeau compact, sans le titre « Paramètres »
    $compact = $compact ?? false;
    // Paramètres regroupés en blocs ; chacun ne voit que ce que son rôle permet.
    $groupes = array_filter([
        'Suivi' => array_values(array_filter(\App\Support\Caisse::pagesSuivi($u->role), fn ($p) => \Illuminate\Support\Facades\Route::has($p[0]))),
        'Réseau' => array_filter([
            $u->isAdmin() ? ['admin.societe', 'Société'] : null,
            $u->isAdmin() ? ['admin.tdps', 'Têtes de pont'] : null,
            $u->isAdmin() ? ['admin.pdvs', 'Annuaire PDV'] : null,
            $u->isAdmin() ? ['admin.portefeuilles', 'Portefeuilles'] : null,
            $u->canManage() ? ['admin.agents', 'Écran de saisie'] : null,
            $u->canManage() ? ['admin.ticket', 'Ticket de caisse'] : null,
            $u->canManage() ? ['admin.relais', 'Relais SMS'] : null,
            $u->canManage() ? ['admin.app-commerciaux', 'App commerciaux'] : null,
            $u->isAdmin() ? ['admin.sms-orange', 'SMS Orange'] : null,
        ]),
        'Comptes' => array_filter([
            $u->isAdmin() ? ['admin.users', 'Utilisateurs'] : null,
            ['account.simplifier', 'Mon menu'],
            ['account.password', 'Mon mot de passe'],
        ]),
        'Système' => array_filter([
            $u->isAdmin() ? ['admin.audit', 'Traces / Audit'] : null,
            $u->isAdmin() ? ['admin.sauvegardes', 'Sauvegardes'] : null,
            $u->isAdmin() ? ['admin.formation', 'Données de formation'] : null,
        ]),
    ]);
@endphp
@unless ($compact)
<div class="section-header">
    <div>
        <h2>Paramètres du registre</h2>
        <p class="hint" style="margin:2px 0 0">{{ $u->isAdmin() ? 'Suivi (SMS reçus, journal, rapprochement, réclamations), réseau (têtes de pont, PDV, saisie, SMS), comptes utilisateurs, et système (traces, sauvegardes).' : 'Suivi de l’activité, réglages de votre tête de pont et de votre compte.' }}</p>
    </div>
</div>
@endunless
{{-- Menu vertical à gauche (le contenu de la page à droite) ; en ligne sur téléphone et sur les pages de suivi (compact) --}}
<nav class="settings-groups {{ $compact ? 'settings-compact' : '' }} no-print" aria-label="Paramètres">
    @foreach ($groupes as $titre => $onglets)
        <div class="settings-group">
            @if (count($groupes) > 1)<span class="settings-group-titre">{{ $titre }}</span>@endif
            @foreach ($onglets as [$route, $libelle])
                <a class="settings-lien {{ request()->routeIs($route . '*') ? 'active' : '' }}" href="{{ route($route) }}"
                   @if (request()->routeIs($route . '*')) aria-current="page" @endif>{{ $libelle }}</a>
            @endforeach
        </div>
    @endforeach
</nav>
<style>
    /* La page de paramètres devient deux colonnes : menu à gauche, contenu à droite */
    .tab-panel:has(> .settings-groups:not(.settings-compact)) { display:grid; grid-template-columns:210px minmax(0, 1fr); column-gap:22px; align-items:start; }
    .tab-panel:has(> .settings-groups:not(.settings-compact)) > * { grid-column:2; min-width:0; }
    .tab-panel:has(> .settings-groups:not(.settings-compact)) > .section-header { grid-column:1 / -1; }
    /* Même spécificité que la règle « > * » ci-dessus (sinon le menu passe dans la colonne de droite) */
    .tab-panel:has(> .settings-groups:not(.settings-compact)) > .settings-groups { grid-column:1; grid-row:2 / span 60; position:sticky; top:68px; }
    .settings-groups { display:flex; flex-direction:column; gap:14px; margin:0 0 14px; padding:10px; border:1px solid var(--border, #e5e5e5); border-radius:10px; background:var(--surface, #fff); }
    .settings-group { display:flex; flex-direction:column; gap:2px; }
    .settings-group-titre { font-size:11px; font-weight:700; text-transform:uppercase; letter-spacing:.06em; color:var(--text-muted); padding:0 10px 3px; }
    .settings-lien { display:block; padding:8px 10px; border-radius:7px; color:var(--text, #000); font-size:14.5px; font-weight:600; text-decoration:none; border-left:3px solid transparent; }
    .settings-lien:hover { background:var(--surface-2, #f4f4f4); }
    .settings-lien.active { background:#000; color:#fff; border-left-color:var(--primary, #ff7900); }
    /* Pages de suivi (journal, SMS…) : bandeau compact en ligne au-dessus de la page */
    .settings-groups.settings-compact { position:static; flex-direction:row; flex-wrap:wrap; gap:8px 16px; padding:8px 10px; }
    .settings-compact .settings-group { flex-direction:row; flex-wrap:wrap; align-items:center; gap:4px; }
    .settings-compact .settings-group-titre { padding:0 4px 0 0; }
    .settings-compact .settings-lien { padding:5px 10px; font-size:13.5px; }
    @media (max-width: 900px) {
        .tab-panel:has(> .settings-groups), .tab-panel:has(> .settings-groups:not(.settings-compact)) { display:block; }
        .tab-panel:has(> .settings-groups:not(.settings-compact)) > .settings-groups, .settings-groups { position:static; flex-direction:row; flex-wrap:wrap; gap:10px 16px; }
        .settings-group { flex-direction:row; flex-wrap:wrap; align-items:center; gap:4px; }
        .settings-group-titre { width:100%; padding:0; }
        .settings-lien { padding:6px 10px; border:1px solid var(--border, #e5e5e5); border-left-width:1px; }
    }
</style>
