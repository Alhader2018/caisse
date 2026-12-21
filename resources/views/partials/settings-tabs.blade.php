@php
    $u = auth()->user();
    // Paramètres regroupés en trois blocs ; chacun ne voit que ce que son rôle permet.
    $groupes = array_filter([
        'Réseau' => array_filter([
            $u->isAdmin() ? ['admin.societe', 'Société'] : null,
            $u->isAdmin() ? ['admin.tdps', 'Têtes de pont'] : null,
            $u->isAdmin() ? ['admin.pdvs', 'Annuaire PDV'] : null,
            $u->isAdmin() ? ['admin.portefeuilles', 'Portefeuilles'] : null,
            $u->canManage() ? ['admin.agents', 'Écran de saisie'] : null,
            $u->canManage() ? ['admin.ticket', 'Ticket de caisse'] : null,
            $u->canManage() ? ['admin.relais', 'Relais SMS'] : null,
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
<div class="section-header">
    <div>
        <h2>Paramètres du registre</h2>
        <p class="hint" style="margin:2px 0 0">{{ $u->isAdmin() ? 'Réseau (têtes de pont, PDV, saisie, SMS), comptes utilisateurs, et système (traces, sauvegardes).' : 'Réglages de votre tête de pont et de votre compte.' }}</p>
    </div>
</div>
{{-- Menu vertical à gauche (le contenu de la page à droite) ; en ligne sur téléphone --}}
<nav class="settings-groups no-print" aria-label="Paramètres">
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
    .tab-panel:has(> .settings-groups) { display:grid; grid-template-columns:210px minmax(0, 1fr); column-gap:22px; align-items:start; }
    .tab-panel:has(> .settings-groups) > * { grid-column:2; min-width:0; }
    .tab-panel:has(> .settings-groups) > .section-header { grid-column:1 / -1; }
    .tab-panel > .settings-groups { grid-column:1; grid-row:2 / span 60; position:sticky; top:10px; }
    .settings-groups { display:flex; flex-direction:column; gap:14px; margin:0 0 14px; padding:10px; border:1px solid var(--border, #e5e5e5); border-radius:10px; background:var(--surface, #fff); }
    .settings-group { display:flex; flex-direction:column; gap:2px; }
    .settings-group-titre { font-size:11px; font-weight:700; text-transform:uppercase; letter-spacing:.06em; color:var(--text-muted); padding:0 10px 3px; }
    .settings-lien { display:block; padding:8px 10px; border-radius:7px; color:var(--text, #000); font-size:14.5px; font-weight:600; text-decoration:none; border-left:3px solid transparent; }
    .settings-lien:hover { background:var(--surface-2, #f4f4f4); }
    .settings-lien.active { background:#000; color:#fff; border-left-color:var(--primary, #ff7900); }
    @media (max-width: 800px) {
        .tab-panel:has(> .settings-groups) { display:block; }
        .settings-groups { position:static; flex-direction:row; flex-wrap:wrap; gap:10px 16px; }
        .settings-group { flex-direction:row; flex-wrap:wrap; align-items:center; gap:4px; }
        .settings-group-titre { width:100%; padding:0; }
        .settings-lien { padding:6px 10px; border:1px solid var(--border, #e5e5e5); border-left-width:1px; }
    }
</style>
