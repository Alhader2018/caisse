@extends('layouts.app')
@section('title', 'Traces / Audit')
@section('content')
<section class="tab-panel">
    @include('partials.settings-tabs')

    <p class="hint">Historique complet des connexions (réussies et échouées), saisies, validations, annulations, sessions, réclamations et modifications d'utilisateurs.</p>
    <form method="get" action="{{ route('admin.audit') }}" class="inline-controls">
        <div class="field" style="min-width:140px">
            <label for="auditCategorySelect">Type</label>
            <select id="auditCategorySelect" name="categorie">
                @foreach (['' => 'Toutes les actions', 'auth' => 'Connexions / Sécurité', 'operation' => 'Opérations (saisie / validation)', 'session' => 'Sessions (ouv. / ferm.)', 'reclamation' => 'Réclamations', 'user' => 'Utilisateurs', 'pdv' => 'PDV', 'tete_de_pont' => 'Têtes de pont'] as $k => $l)
                    <option value="{{ $k }}" @selected($filters['categorie'] === $k)>{{ $l }}</option>
                @endforeach
            </select>
        </div>
        <div class="field"><label for="auditFrom">Du</label><input id="auditFrom" name="from" type="date" value="{{ $filters['from'] }}"></div>
        <div class="field"><label for="auditTo">Au</label><input id="auditTo" name="to" type="date" value="{{ $filters['to'] }}"></div>
        <div class="field" style="flex:1;min-width:160px">
            <label for="auditSearchInput">Recherche</label>
            <input id="auditSearchInput" name="q" type="search" value="{{ $filters['q'] }}" placeholder="Utilisateur, PDV, montant, IP…">
        </div>
        <button type="submit" class="btn btn-primary btn-sm">Actualiser</button>
    </form>

    <div class="table-wrap">
        <table>
            <thead><tr><th>Date / Heure</th><th>Utilisateur</th><th>Action</th><th>Détail</th><th>IP</th></tr></thead>
            <tbody>
            @forelse ($logs as $l)
                <tr>
                    <td><strong>{{ $l->created_at?->format('d/m/Y') }}</strong><span class="cell-sub">{{ $l->created_at?->format('H:i:s') }}</span></td>
                    <td><strong>{{ $l->user_nom ?: $l->username }}</strong><span class="cell-sub">{{ $l->username }} · {{ $l->user_role }}</span></td>
                    <td><code>{{ $l->action }}</code></td>
                    <td>{{ $l->summary }}</td>
                    <td><span class="cell-sub">{{ $l->ip_address }}</span></td>
                </tr>
            @empty
                <tr><td colspan="5" class="empty-cell">Aucune trace pour ces critères.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    {{ $logs->links() }}
</section>
@endsection
