@extends('layouts.app')
@section('title', "Journal d'audit")
@section('content')
<div class="page-head"><div><h1>Journal d'audit</h1><p>Toutes les actions sensibles : connexions, saisies, validations, annulations, ouvertures et clôtures.</p></div></div>

<form class="card filters" method="get" action="{{ route('admin.audit') }}">
    <div class="field"><label for="username">Utilisateur</label><input id="username" name="username" value="{{ $filters['username'] }}"></div>
    <div class="field"><label for="categorie">Catégorie</label>
        <select id="categorie" name="categorie">
            <option value="">Toutes</option>
            @foreach (['operation' => 'Opérations', 'session' => 'Sessions', 'auth' => 'Connexions', 'user' => 'Utilisateurs', 'pdv' => 'PDV', 'tete_de_pont' => 'Têtes de pont', 'reclamation' => 'Réclamations'] as $k => $l)
                <option value="{{ $k }}" @selected($filters['categorie'] === $k)>{{ $l }}</option>
            @endforeach
        </select></div>
    <div class="field"><label for="from">Du</label><input id="from" type="date" name="from" value="{{ $filters['from'] }}"></div>
    <div class="field"><label for="to">Au</label><input id="to" type="date" name="to" value="{{ $filters['to'] }}"></div>
    <div class="field grow"><label for="q">Recherche</label><input id="q" name="q" value="{{ $filters['q'] }}"></div>
    <button class="btn btn-primary" type="submit">Filtrer</button>
</form>

<div class="table-wrap">
    <table>
        <thead><tr><th>Date</th><th>Utilisateur</th><th>Action</th><th>Détail</th><th>Adresse IP</th></tr></thead>
        <tbody>
        @forelse ($logs as $l)
            <tr>
                <td class="small">{{ $l->created_at?->format('d/m/Y H:i:s') }}</td>
                <td><strong>{{ $l->user_nom ?: $l->username }}</strong><span class="sub">{{ $l->username }} · {{ $l->user_role }}</span></td>
                <td><code>{{ $l->action }}</code></td>
                <td class="small">{{ $l->summary }}</td>
                <td class="small">{{ $l->ip_address }}</td>
            </tr>
        @empty
            <tr><td colspan="5" class="empty">Aucune entrée.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
{{ $logs->links() }}
@endsection
