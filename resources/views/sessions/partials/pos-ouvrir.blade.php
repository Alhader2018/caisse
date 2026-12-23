{{-- Ouverture de la caisse (tête de pont, écran POS). Paramètres : $prev, $today, $d, $f0, $veilleOuverte, $pendingCount. --}}
        {{-- Ouverture : fond de caisse proposé depuis la fermeture précédente --}}
        <div class="pos-carte">
            <div class="pos-etat"><span class="pos-pastille ferme">● Caisse fermée</span> journée du {{ $d($today) }}</div>
            @if ($veilleOuverte)
                <p class="pos-note">Espèces du {{ $d($veilleOuverte->journeeIso()) }} déjà comptées : l'ouverture ferme cette journée.@if ($pendingCount > 0) <strong>Validez d'abord les {{ $pendingCount }} opération(s) en attente.</strong>@endif</p>
            @endif
            <form method="post" action="{{ route('sessions.open') }}" id="posOuvrir" class="pos-form" autocomplete="off">
                @csrf
                <div class="pos-deux">
                    <div>
                        <label for="posOuvEsp">Fond de caisse — espèces (F)</label>
                        <input id="posOuvEsp" name="solde_ouv_especes" type="text" inputmode="numeric" required placeholder="0"
                               data-ref="{{ $prev?->solde_ferm_especes ?? '' }}" value="{{ old('solde_ouv_especes', $f0($prev?->solde_ferm_especes)) }}">
                    </div>
                    <div>
                        <label for="posOuvUv">Stock UV (F)</label>
                        <input id="posOuvUv" name="solde_ouv_uv" type="text" inputmode="numeric" required placeholder="0"
                               data-ref="{{ $prev?->solde_ferm_uv ?? '' }}" value="{{ old('solde_ouv_uv', $f0($prev?->solde_ferm_uv)) }}">
                    </div>
                </div>
                @if ($prev)<p class="pos-note">Repris de la fermeture du {{ $d($prev->journeeIso()) }}.</p>@endif
                <div id="posMotifZone" hidden>
                    <div id="posReport" class="pos-ecart ko"></div>
                    <label for="posMotif">Motif de l'écart avec la fermeture précédente (obligatoire)</label>
                    <input id="posMotif" name="motif_report" type="text" maxlength="500" placeholder="Ex. versement banque du soir" value="{{ old('motif_report') }}">
                </div>
                <button type="submit" class="pos-gros-bouton vert">🔓 Ouvrir la caisse</button>
            </form>
        </div>
