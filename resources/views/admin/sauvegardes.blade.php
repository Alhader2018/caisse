@extends('layouts.app')
@section('title', 'Sauvegardes')
@section('content')
<section class="tab-panel">
    @include('partials.settings-tabs')

    <div class="backup-status {{ $enRetard ? 'is-late' : 'is-ok' }}">
        <div>
            @if ($derniere)
                <strong>{{ $enRetard ? '⚠ Dernière sauvegarde trop ancienne' : '✓ Base sauvegardée' }}</strong>
                <span>Dernière sauvegarde : {{ $derniere['date']->format('d/m/Y à H:i') }} ({{ $derniere['date']->diffForHumans() }}) · {{ $derniere['format'] }} · {{ \App\Support\Sauvegardes::taille($derniere['taille']) }}</span>
            @else
                <strong>⚠ Aucune sauvegarde</strong>
                <span>La base du registre n'a encore jamais été sauvegardée. Créez une sauvegarde maintenant et planifiez la tâche automatique ci-dessous.</span>
            @endif
        </div>
        <form method="post" action="{{ route('admin.sauvegardes.store') }}" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='Sauvegarde en cours…'">
            @csrf
            <button type="submit" class="btn btn-primary btn-sm">Sauvegarder maintenant</button>
        </form>
    </div>

    <div class="table-wrap">
        <table>
            <thead><tr><th>Fichier</th><th>Date</th><th>Format</th><th class="num">Taille</th><th></th></tr></thead>
            <tbody>
            @forelse ($liste as $b)
                <tr>
                    <td><code>{{ $b['nom'] }}</code></td>
                    <td>{{ $b['date']->format('d/m/Y H:i') }}</td>
                    <td>{{ $b['format'] }}</td>
                    <td class="num">{{ \App\Support\Sauvegardes::taille($b['taille']) }}</td>
                    <td class="cell-actions"><a class="btn-link" href="{{ route('admin.sauvegardes.download', $b['nom']) }}">Télécharger</a></td>
                </tr>
            @empty
                <tr><td colspan="5" class="empty-cell">Aucune sauvegarde pour le moment.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    <div class="ticket-help">
        <strong>Sauvegarde automatique (à faire une fois sur cPanel)</strong>
        <ul>
            <li>cPanel → <strong>Tâches Cron</strong> → paramètre « Une fois par minute », commande :<br><code class="backup-cron">{{ $cron }}</code></li>
            <li>La base est alors sauvegardée chaque jour à 13:00 et à 23:30. Les sauvegardes de plus de {{ config('caisse.sauvegarde.garder_jours') }} jours sont supprimées (les 5 dernières sont toujours gardées).</li>
            <li><strong>Copie hors du serveur :</strong> téléchargez au moins une sauvegarde par semaine sur un autre support (ordinateur, clé USB, Drive). Si le serveur est perdu, les sauvegardes qui s'y trouvent le sont aussi.</li>
            <li>Restauration d'un fichier <code>.sql.gz</code> (PostgreSQL) : <code>gunzip -c fichier.sql.gz | psql -h localhost -U utilisateur base_vide</code>.</li>
        </ul>
    </div>
</section>
@endsection
