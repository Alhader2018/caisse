@php $u = auth()->user(); @endphp
<div class="section-header">
    <div>
        <h2>Paramètres du registre</h2>
        <p class="hint" style="margin:2px 0 0">{{ $u->isAdmin() ? 'Têtes de pont, annuaire des PDV, portefeuilles, comptes utilisateurs, traces et sauvegardes.' : 'Réglages de votre tête de pont et de votre compte.' }}</p>
    </div>
</div>
<div class="tabs-row no-print" style="margin-top:0">
    @if ($u->isAdmin())
        <a class="tab-btn {{ request()->routeIs('admin.tdps*') ? 'active' : '' }}" href="{{ route('admin.tdps') }}">Têtes de pont</a>
    @endif
    @if ($u->isAdmin())
        <a class="tab-btn {{ request()->routeIs('admin.pdvs*') ? 'active' : '' }}" href="{{ route('admin.pdvs') }}">Annuaire PDV</a>
        <a class="tab-btn {{ request()->routeIs('admin.portefeuilles*') ? 'active' : '' }}" href="{{ route('admin.portefeuilles') }}">Portefeuilles</a>
    @endif
    @if ($u->canManage())
        <a class="tab-btn {{ request()->routeIs('admin.ticket*') ? 'active' : '' }}" href="{{ route('admin.ticket') }}">Ticket de caisse</a>
        <a class="tab-btn {{ request()->routeIs('admin.relais*') ? 'active' : '' }}" href="{{ route('admin.relais') }}">Relais SMS</a>
    @endif
    @if ($u->isAdmin())
        <a class="tab-btn {{ request()->routeIs('admin.users*') ? 'active' : '' }}" href="{{ route('admin.users') }}">Utilisateurs</a>
        <a class="tab-btn {{ request()->routeIs('admin.audit*') ? 'active' : '' }}" href="{{ route('admin.audit') }}">Traces / Audit</a>
        <a class="tab-btn {{ request()->routeIs('admin.sauvegardes*') ? 'active' : '' }}" href="{{ route('admin.sauvegardes') }}">Sauvegardes</a>
        <a class="tab-btn {{ request()->routeIs('admin.formation*') ? 'active' : '' }}" href="{{ route('admin.formation') }}">Données de formation</a>
    @endif
    <a class="tab-btn {{ request()->routeIs('account.password*') ? 'active' : '' }}" href="{{ route('account.password') }}">Mon mot de passe</a>
</div>
