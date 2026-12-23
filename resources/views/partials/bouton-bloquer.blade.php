{{--
    « Bloquer la journée » (tête de pont, espèces déjà clôturées) : plus aucune saisie sur cette journée ;
    la journée suivante est ouverte aussitôt avec les soldes reportés (ravitaillements du soir depuis la maison).
    Paramètre : $session (session ouverte dont les espèces sont clôturées).
--}}
@if (auth()->user()->canManage() && $session->isOpen() && $session->especesCloturees() && $session->journeeIso() <= \App\Services\CaisseService::today())
    @php
        $jour = \Illuminate\Support\Carbon::parse($session->journeeIso());
        $suite = max($jour->copy()->addDay()->toDateString(), \App\Services\CaisseService::today());
    @endphp
    <form method="post" action="{{ route('sessions.bloquer', $session) }}" class="inline-form no-print"
          onsubmit="return confirm('Bloquer la journée du {{ $jour->format('d/m/Y') }} ?\n\nPlus aucune saisie ne sera possible sur cette journée. Les opérations suivantes (même ce soir depuis la maison) iront sur la journée du {{ \Illuminate\Support\Carbon::parse($suite)->format('d/m/Y') }}, ouverte avec les soldes reportés.')">
        @csrf
        <input type="hidden" name="retour" value="saisie">
        <button type="submit" class="btn btn-sm btn-danger">🔒 Bloquer la journée</button>
    </form>
@endif
