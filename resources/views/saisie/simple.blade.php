{{--
    Interface de Saisie simplifiée (choisie par la tête de pont dans Paramètres › Écran de saisie) :
    Téléphone, Type d'opération (liste déroulante), Montant et un bouton vert « Valider ».
    Mêmes règles que l'interface complète : types autorisés à l'agent, confirmation des montants inhabituels
    et des numéros absents de l'annuaire, envoi unique du formulaire.
--}}
@php
    $typesPdv = collect($tiles)->filter(fn ($t) => $t['needs_pdv'])->keys()->all();
    // Commercial : écran téléphone (ses PDV et des montants en un appui, ses saisies du jour, sans les soldes de la caisse)
    $commercial = $user->isCommercial();
    $portefeuille = $portefeuille ?? collect();
    // Sens de chaque type sur [espèces, UV] (+1, 0, −1) pour l'aperçu « Après cette opération »
    $effets = [];
    foreach ($tuiles as $k) {
        [$dc, $du] = \App\Support\Caisse::deltas($tiles[$k]['type_op'], $tiles[$k]['reglement'], 1);
        $effets[$k] = [$dc <=> 0, $du <=> 0];
    }
@endphp
<section class="tab-panel" data-tab-panel="saisie">
    <div class="saisie-simple no-print">
        @if (!$session)
            <div class="funds-alert-banner">
                <div>
                    @if ($todaySession ?? false)
                        <strong>Journée clôturée</strong>
                        <span class="funds-alert-sub">La session du jour est fermée. Aucune saisie possible jusqu'au lendemain.</span>
                    @elseif ($user->isAgent())
                        <strong>Session non ouverte</strong>
                        <span class="funds-alert-sub">Votre tête de pont n'a pas encore ouvert la session du jour.</span>
                    @else
                        <strong>Aucune session ouverte</strong>
                        <span class="funds-alert-sub">Ouvrez la session du jour avant de saisir une opération.</span>
                    @endif
                </div>
                @if ($user->isAgent())
                    <a class="btn btn-sm btn-primary" href="{{ route('saisie') }}">Actualiser</a>
                @elseif (!($todaySession ?? false))
                    <a class="btn btn-sm btn-primary" href="{{ route('sessions') }}">Ouvrir une session →</a>
                @endif
            </div>
        @endif
        @if ($session && ($especesCloturees ?? false))
            <div class="funds-alert-banner">
                <div>
                    <strong>Espèces clôturées à {{ $session->closed_at?->format('H:i') }}</strong>
                    <span class="funds-alert-sub">{{ $tuiles ? 'Seules les opérations sans espèces (crédit, retour en dette, annulation UV, banque) restent possibles.' : 'Aucune opération sans espèces ne vous est autorisée : saisie possible à l\'ouverture de la journée suivante.' }}</span>
                </div>
                @include('partials.bouton-bloquer', ['session' => $session])
            </div>
        @endif

        <form id="simpleForm" method="post" action="{{ route('operations.store') }}" autocomplete="off"
              data-lookup="{{ route('pdvs.lookup') }}" data-types-pdv='@json($typesPdv)'
              data-petit='@json([\App\Support\Caisse::PETIT_MONTANT_MIN, \App\Support\Caisse::PETIT_MONTANT_MAX])'
              data-eleve="{{ \App\Support\Caisse::montantEleve() }}"
              data-auto="{{ request()->boolean('embed') ? '' : request()->fullUrlWithoutQuery(['type_op', 'reglement', 'pdv', 'montant', 'sms']) }}"
              data-effets='@json($effets)'>
            @csrf
            <input type="hidden" name="cle_envoi" value="{{ \Illuminate\Support\Str::uuid() }}">
            @if ($ongletBanque ?? false)<input type="hidden" name="onglet" value="banque">@endif
            @if ($ongletAutres ?? false)<input type="hidden" name="onglet" value="autres">@endif
            @if (request()->boolean('embed'))<input type="hidden" name="embed" value="1">@endif
            <input type="hidden" name="sms_id" id="smsIdInput" value="{{ ctype_digit((string) request('sms')) ? request('sms') : '' }}">
            <input type="hidden" name="montant_confirme" id="smMontantConfirme" value="">
            <input type="hidden" name="pdv_nouveau_confirme" id="smPdvConfirme" value="">
            {{-- Informations venues d'un préremplissage (SMS, rapprochement) : conservées sans être affichées --}}
            @foreach (array_merge(['heure', 'reference_op', 'commentaire'], ($boutonsTdp ?? false) ? [] : ['compte_libelle']) as $champ)
                @if (old($champ, $prefill[$champ] ?? ''))<input type="hidden" name="{{ $champ }}" value="{{ old($champ, $prefill[$champ]) }}">@endif
            @endforeach

            @if ($available && !$commercial)
                {{-- Soldes de la session ouverte (pour un agent : en comptant les saisies en attente de validation) --}}
                @php
                    $nbAttente = $session && !$user->isAgent() ? $session->operations()->where('statut', 'en_attente')->count() : 0;
                    // Demandes des commerciaux (achat / retour) pas encore validées : elles ne comptent qu'une fois validées
                    $nbDemandes = $session && $user->canManage() ? \App\Models\Demande::where('tete_de_pont_id', $session->tete_de_pont_id)->where('statut', 'en_attente')->count() : 0;
                @endphp
                <div class="sm-soldes" id="smSoldes" aria-label="Soldes de la caisse" aria-live="polite"
                     data-especes="{{ $available['especes'] }}" data-uv="{{ $available['uv'] }}">
                    <div class="sm-solde"><span>Solde espèces</span><strong class="{{ $available['especes'] < 0 ? 'negatif' : '' }}">{{ fcfa($available['especes']) }}</strong></div>
                    <div class="sm-solde"><span>Solde UV</span><strong class="{{ $available['uv'] < 0 ? 'negatif' : '' }}">{{ fcfa($available['uv']) }}</strong></div>
                    @if ($user->isAgent())
                        <p class="hint sm-soldes-note">Saisies en attente de validation comprises.</p>
                    @elseif ($nbAttente || $nbDemandes)
                        <p class="hint sm-soldes-note">Pas encore comptées dans les soldes :
                            {{ collect([$nbAttente ? $nbAttente . ' opération(s)' : null, $nbDemandes ? $nbDemandes . ' demande(s) des commerciaux' : null])->filter()->join(' et ') }}
                            en attente — <a href="{{ route('validation') }}">valider</a>.</p>
                    @endif
                    <p class="sm-soldes-note sm-apres" id="smApres" hidden></p>
                </div>
            @endif

            @if ($locked && $user->canManage())
                <div class="sm-verrou" role="alert">
                    <strong>🔒 Saisie bloquée</strong>
                    <span>@if (!$session) La caisse n'est pas ouverte. @elseif ($stale) La journée du {{ \Illuminate\Support\Carbon::parse($session->journeeIso())->format('d/m') }} n'est pas fermée. @else Aucune opération possible pour le moment. @endif</span>
                    <a class="sm-verrou-btn" href="{{ route('sessions') }}">🗓️ Aller à Session</a>
                </div>
            @endif
            <fieldset @disabled($locked)>
                @if ($boutonsTdp ?? false)
                    @php
                        // Tête de pont : trois gros boutons. Achat (un PDV ou une autre tête de pont, reconnue à son numéro,
                        // lui achète des UV), Retour, Banque (elle achète des UV à la banque et paie en espèces).
                        $boutons = array_filter([
                            ['achat_uv:especes', 'sm-type-blue', '🛒', 'Achat', 'je vends des UV'],
                            ['retour_uv:especes', 'sm-type-red', '↩️', 'Retour', 'je rembourse des UV'],
                            ['appro_uv:especes', 'sm-type-green', '🏦', 'Banque', "j'achète des UV à la banque"],
                        ], fn ($b) => in_array($b[0], $tuiles, true));
                        $compteBanque = old('compte_libelle', $prefill['compte_libelle'] ?? '');
                        // Phrase simple de l'effet sur la caisse et le stock d'UV
                        $explications = [
                            'achat_uv:especes' => "💵 L'argent entre dans la caisse · 📱 Le stock d'UV diminue",
                            'appro_uv:especes' => "💵 L'argent sort de la caisse · 📱 Le stock d'UV augmente",
                            'retour_uv:especes' => "💵 L'argent sort de la caisse · 📱 Le stock d'UV augmente",
                        ];
                    @endphp
                    <div class="sm-champ">
                        <div class="sm-label-ligne">
                            <span class="sm-label">Type d'opération</span>
                            <a class="sm-lien-onglet sm-lien-autres" href="{{ route('saisie', ['onglet' => 'autres']) }}">Autres opérations →</a>
                        </div>
                        <input type="hidden" id="smType" name="tile" value="{{ $sel }}">
                        <div class="sm-types sm-types-gros sm-types-tdp" role="radiogroup" aria-label="Type d'opération" style="--sm-cols:{{ max(1, count($boutons)) }}">
                            @foreach ($boutons as [$tuile, $classe, $ico, $titre, $sous])
                                <button type="button" role="radio" class="sm-type {{ $classe }} {{ $sel === $tuile ? 'active' : '' }}" aria-checked="{{ $sel === $tuile ? 'true' : 'false' }}" data-tile="{{ $tuile }}">
                                    <span class="sm-type-icone" aria-hidden="true">{{ $ico }}</span><span class="sm-type-titre">{{ $titre }}</span><small>{{ $sous }}</small>
                                </button>
                            @endforeach
                        </div>
                    </div>
                    @if (in_array('appro_uv:especes', $tuiles, true))
                        <div class="sm-champ sm-sous-choix {{ $sel === 'appro_uv:especes' ? '' : 'hidden' }}" id="smBanqueZone">
                            <label class="sm-label" for="smBanque">Quelle banque ?</label>
                            @if ($banques)
                                <div class="sm-pastilles" role="radiogroup" aria-label="Banque">
                                    @foreach ($banques as $b)
                                        <button type="button" role="radio" class="sm-pastille sm-banque {{ $compteBanque === $b ? 'active' : '' }}" aria-checked="{{ $compteBanque === $b ? 'true' : 'false' }}" data-banque="{{ $b }}">🏦 {{ $b }}</button>
                                    @endforeach
                                </div>
                                <input type="hidden" name="compte_libelle" id="smBanque" value="{{ $compteBanque }}" @disabled($sel !== 'appro_uv:especes')>
                            @else
                                <input name="compte_libelle" id="smBanque" type="text" maxlength="60" placeholder="Nom de la banque" value="{{ $compteBanque }}" @disabled($sel !== 'appro_uv:especes')>
                                <span class="hint">Enregistrez vos banques dans <a href="{{ route('admin.agents') }}">Paramètres › Écran de saisie</a> pour les choisir d'un clic.</span>
                            @endif
                        </div>
                    @endif
                    <p class="sm-explique" id="smExplique" data-textes='@json($explications)'>{{ $explications[$sel] ?? '' }}</p>
                @else
                {{-- Type d'opération : un gros bouton par type autorisé, au-dessus du téléphone --}}
                <div class="sm-champ">
                    <div class="sm-label-ligne">
                        <span class="sm-label">{{ ($ongletBanque ?? false) ? 'Banques, autre tête de pont, entrées et sorties de caisse' : (($ongletAutres ?? false) ? 'Autres opérations' : "Type d'opération") }}</span>
                        {{-- Hors mode caisse (pas d'onglets en haut) : lien entre opérations courantes et opérations rares --}}
                        @if ($ongletAutres ?? false)
                            <a class="sm-lien-onglet" href="{{ route('saisie') }}">← Achat / Retour</a>
                        @elseif ($user->canManage() && !$user->isTdp())
                            @if ($ongletBanque ?? false)
                                <a class="sm-lien-onglet" href="{{ route('saisie') }}">← Opérations PDV</a>
                            @else
                                <a class="sm-lien-onglet" href="{{ route('saisie', ['onglet' => 'banque']) }}">🏦 Banques, entrées / sorties →</a>
                            @endif
                        @endif
                    </div>
                    <input type="hidden" id="smType" name="tile" value="{{ $sel }}">
                    <div class="sm-types {{ count($tuiles) <= 3 ? 'sm-types-gros' : '' }}" role="radiogroup" aria-label="Type d'opération"
                         style="--sm-cols:{{ count($tuiles) <= 3 ? max(1, count($tuiles)) : max(2, min(5, (int) ceil(count($tuiles) / 2))) }}">
                        @foreach ($tuiles as $cle)
                            @php
                                $t = $tiles[$cle];
                                $ic = \App\Support\Caisse::TILE_ICONES[$cle] ?? null;
                            @endphp
                            <button type="button" role="radio" class="sm-type sm-type-{{ $t['accent'] }} {{ $cle === $sel ? 'active' : '' }}"
                                    aria-checked="{{ $cle === $sel ? 'true' : 'false' }}" data-tile="{{ $cle }}">
                                @if ($ic)<span class="sm-type-icone" aria-hidden="true">{{ $ic['icone'] }}</span>@endif
                                <span class="sm-type-titre">{{ $t['title'] }}</span>
                                @if ($t['subtitle'] !== '')<small>{{ $t['subtitle'] }}</small>@endif
                                @if ($ic)
                                    <span class="sm-sens sm-sens-{{ $ic['fleche'] }}">
                                        {{ $ic['sens'][0] }} <b aria-label="vers">➜</b> {{ $ic['sens'][1] }}@if ($ic['sens'][2] !== '')<i>· {{ $ic['sens'][2] }}</i>@endif
                                    </span>
                                @endif
                            </button>
                        @endforeach
                    </div>
                </div>
                @endif

                <div class="sm-grille">
                <div class="sm-champ" id="smTelWrap">
                    <label for="smTel">Téléphone</label>
                    <input id="smTel" name="pdv_numero" type="text" inputmode="numeric" maxlength="11" placeholder="7x xx xx xx"
                           value="{{ old('pdv_numero', $prefill['pdv_numero'] ? fpdv($prefill['pdv_numero']) : '') }}">
                    <div id="smTelInfo" class="sm-info"></div>
                    @if ($portefeuille->isNotEmpty())
                        <div class="sm-puces" aria-label="Mes PDV">
                            @foreach ($portefeuille as $p)
                                <button type="button" class="sm-puce" data-pdv="{{ $p->numero }}">{{ $p->responsable ?: fpdv($p->numero) }}@if ($p->responsable)<small>{{ fpdv($p->numero) }}</small>@endif</button>
                            @endforeach
                        </div>
                    @endif
                </div>


                <div class="sm-champ">
                    <label for="smMontant">Montant (F)</label>
                    <input id="smMontant" name="montant" type="text" inputmode="numeric" placeholder="0" required
                           value="{{ old('montant', $prefill['montant'] ? number_format($prefill['montant'], 0, ',', ' ') : '') }}">
                    @if ($commercial)
                        <div class="sm-puces" aria-label="Montants rapides">
                            @foreach ([100000 => '100 000', 250000 => '250 000', 500000 => '500 000', 1000000 => '1 M', 2000000 => '2 M', 5000000 => '5 M'] as $v => $l)
                                <button type="button" class="sm-puce" data-montant="{{ $v }}">{{ $l }}</button>
                            @endforeach
                        </div>
                    @endif
                </div>
                </div>

                <button id="smValider" type="submit" class="sm-valider">Valider</button>
                @if ($user->isAgent())
                    <p class="hint" style="margin:8px 0 0;text-align:center">L'opération est envoyée à la tête de pont{{ $user->teteDePont ? ' (' . $user->teteDePont->nom . ')' : '' }} pour validation{{ $commercial ? ' : elle imprime votre ticket.' : '.' }}</p>
                @endif
            </fieldset>
        </form>

        @if ($session)
            @php
                // Journal de la session : achats payés en espèces en bleu, retours en rouge (opérations annulées exclues des totaux)
                $classeLigne = fn ($op) => $op->type_op === 'achat_uv' && $op->reglement === 'especes' ? 'sm-j-achat'
                    : (in_array($op->type_op, ['retour_uv', 'annulation_uv'], true) ? 'sm-j-retour' : '');
                $actives = $ops->where('statut', '<>', 'annulee');
                $totAchats = $actives->filter(fn ($o) => $o->type_op === 'achat_uv' && $o->reglement === 'especes')->sum('montant');
                $totRetours = $actives->filter(fn ($o) => in_array($o->type_op, ['retour_uv', 'annulation_uv'], true))->sum('montant');
            @endphp
            <section class="sm-journal" id="smJournal" aria-label="Journal des saisies de la session">
                <div class="sm-journal-tete">
                    <h3>{{ $commercial ? 'Mes saisies' : 'Journal' }} <span class="hint" style="font-weight:400">· session du {{ \Illuminate\Support\Carbon::parse($session->journeeIso())->format('d/m/Y') }} · {{ $ops->count() }} saisie(s)</span></h3>
                    <div class="sm-journal-totaux">
                        <span class="sm-j-pastille sm-j-achat">Achats espèces : <strong>{{ fcfa($totAchats) }}</strong></span>
                        <span class="sm-j-pastille sm-j-retour">Retours : <strong>{{ fcfa($totRetours) }}</strong></span>
                    </div>
                </div>
                @if ($ops->isEmpty())
                    <p class="hint" style="margin:8px 0 0">Aucune saisie pour cette session.</p>
                @else
                    <div class="table-wrap">
                        <table class="sm-journal-table">
                            <thead><tr><th>Heure</th><th>Opération</th><th>Téléphone / compte</th><th class="num">Montant</th><th>Statut</th>@unless ($commercial)<th>Saisi par</th>@endunless</tr></thead>
                            <tbody>
                            @foreach ($ops->take(100) as $op)
                                <tr class="{{ $classeLigne($op) }} {{ $op->statut === 'annulee' ? 'sm-j-annulee' : '' }}">
                                    <td>{{ $op->heure ? substr($op->heure, 0, 5) : $op->created_at?->format('H:i') }}</td>
                                    <td><strong>{{ $op->fullLabel() }}</strong></td>
                                    <td>{{ $op->target() }}@if ($op->pdv?->responsable)<span class="cell-sub">{{ $op->pdv->responsable }}</span>@endif</td>
                                    <td class="num"><strong>{{ fcfa($op->montant) }}</strong></td>
                                    <td>@include('partials.op-statut', ['op' => $op])</td>
                                    @unless ($commercial)<td>{{ $op->createdBy?->nom ?? '—' }}</td>@endunless
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                    @if ($ops->count() > 100)
                        <p class="hint" style="margin:6px 0 0">Les 100 dernières saisies sont affichées : <a href="{{ route('journal') }}">voir tout le journal</a>.</p>
                    @endif
                @endif
            </section>
        @endif
    </div>
</section>

<style>
    .saisie-simple { max-width:1000px; margin:0 auto; }
    .saisie-simple fieldset { border:0; padding:0; margin:0; min-width:0; display:flex; flex-direction:column; gap:16px; }
    /* Téléphone | Type d'opération | Montant côte à côte ; empilés sur téléphone */
    .sm-grille { display:flex; flex-wrap:wrap; gap:14px; align-items:flex-start; }
    .sm-grille > .sm-champ { flex:1 1 220px; }
    .sm-label { font-weight:700; font-size:16px; }
    .sm-label-ligne { display:flex; justify-content:space-between; align-items:center; gap:8px; flex-wrap:wrap; }
    .sm-lien-onglet { font-weight:700; font-size:14px; padding:6px 12px; border:2px solid var(--border-strong); border-radius:999px; text-decoration:none; color:var(--text); }
    html.mode-caisse .sm-lien-onglet { display:none; }
    html.mode-caisse .sm-lien-autres { display:inline-block; }    /* Deux lignes de boutons : colonnes = moitié du nombre de types (3 colonnes sur téléphone) */
    .sm-types { display:grid; grid-template-columns:repeat(var(--sm-cols, 5), minmax(0, 1fr)); gap:8px; }
    .sm-type { min-height:0; padding:6px 4px; border:2px solid var(--border-strong); border-radius:10px; background:var(--surface); color:var(--text);
               font:inherit; font-size:15px; font-weight:800; cursor:pointer; display:flex; flex-direction:column; align-items:center; justify-content:center; gap:1px; line-height:1.1; text-align:center; }
    .sm-type small { font-size:11px; font-weight:600; color:var(--text-muted); }
    .sm-type-icone { font-size:20px; line-height:1; }
    /* Sens du mouvement : orange quand l'UV / les espèces sortent de la caisse, bleu quand ils reviennent */
    .sm-sens { margin-top:2px; padding:1px 6px; border-radius:999px; font-size:10.5px; font-weight:700; max-width:100%; }
    .sm-sens b { font-size:11.5px; }
    .sm-sens i { font-style:normal; font-weight:600; margin-left:2px; }
    .sm-sens-sort { background:#fff1e6; color:#b45309; }
    .sm-sens-entre { background:#e8f0fe; color:#1a56db; }
    .sm-type.active .sm-sens { background:rgba(255,255,255,.22); color:#fff; }
    .sm-type-green { border-color:#1a7f37; }
    /* Achat en bleu, retour remboursé en rouge : la couleur se voit avant même de toucher le bouton */
    .sm-type-blue { border-color:#1556c0; background:#eaf1fd; color:#0d3f91; }
    .sm-type-red { border-color:#c62828; background:#fdecec; color:#8e1c1c; }
    .sm-type.active { background:#000; border-color:#000; color:#fff; box-shadow:0 0 0 3px var(--primary, #ff7900); }
    .sm-type-green.active { background:#1a7f37; border-color:#1a7f37; }
    .sm-type-blue.active { background:#1556c0; border-color:#1556c0; color:#fff; }
    .sm-type-red.active { background:#c62828; border-color:#c62828; color:#fff; }
    .sm-type.active small { color:#fff; }
    /* Trois types ou moins (tête de pont) : trois gros boutons sur une ligne */
    .sm-types-tdp .sm-type { min-height:110px; font-size:26px; }
    .sm-types-tdp .sm-type-icone { font-size:34px; }
    .sm-pastilles { display:flex; flex-wrap:wrap; gap:10px; }
    .sm-pastille { min-height:52px; padding:0 20px; border:2px solid #1556c0; border-radius:999px; background:#eaf1fd; color:#0d3f91; font:inherit; font-size:18px; font-weight:800; cursor:pointer; }
    .sm-pastille.active { background:#1556c0; color:#fff; box-shadow:0 0 0 3px var(--primary, #ff7900); }
    .sm-sous-choix { max-width:420px; display:flex; flex-direction:column; gap:4px; }
    .sm-sous-choix.hidden, .sm-paye-par.hidden { display:none; }
    .sm-type-green { border-color:#1a7f37; }
    .sm-type-green .sm-type-titre { color:#1a7f37; }
    .sm-type-green.active { background:#1a7f37; border-color:#1a7f37; }
    .sm-type-green.active .sm-type-titre, .sm-type-green.active small { color:#fff; }
    .sm-explique { margin:0; padding:10px 14px; border-radius:10px; background:#f4f7fb; font-size:17px; font-weight:700; color:#1d2b3a; }
    .sm-explique:empty { display:none; }
    .sm-apres { grid-column:1 / -1; margin:0; font-weight:700; font-size:14px; color:var(--text-muted); }
    .sm-apres.alerte { color:#c62828; }
    .sm-types-gros .sm-type { min-height:92px; font-size:21px; gap:4px; border-width:3px; border-radius:14px; }
    .sm-types-gros .sm-type small { font-size:14px; }
    .sm-types-gros .sm-type-icone { font-size:28px; }
    .sm-types-gros .sm-sens { font-size:12px; }
    @media (max-width: 640px) { .sm-types { grid-template-columns:repeat(3, minmax(0, 1fr)); gap:6px; } .sm-type { font-size:14px; }
        .sm-types-gros .sm-type { min-height:80px; font-size:16px; } .sm-types-gros .sm-type small { font-size:12px; } }
    .sm-soldes { display:grid; grid-template-columns:1fr 1fr; gap:12px; margin-bottom:16px; }
    .sm-solde { border:2px solid var(--border); border-radius:8px; padding:10px 14px; display:flex; flex-direction:column; gap:2px; background:var(--surface); }
    .sm-solde span { font-size:13px; font-weight:700; color:var(--text-muted); text-transform:uppercase; letter-spacing:.04em; }
    .sm-solde strong { font-size:26px; font-weight:800; }
    .sm-solde strong.negatif { color:var(--danger); }
    .sm-soldes-note { grid-column:1 / -1; margin:-4px 0 0; }
    .sm-journal { margin-top:28px; padding-top:16px; border-top:2px solid var(--border); }
    .sm-journal-tete { display:flex; flex-wrap:wrap; justify-content:space-between; align-items:center; gap:8px 16px; margin-bottom:8px; }
    .sm-journal-tete h3 { margin:0; }
    .sm-journal-totaux { display:flex; flex-wrap:wrap; gap:8px; }
    .sm-j-pastille { border-radius:999px; padding:4px 12px; font-size:14px; }
    /* Achat payé en espèces : bleu ; retour : rouge */
    .sm-j-achat { --sm-j-fond:#e8f0fe; --sm-j-texte:#1a56db; }
    .sm-j-retour { --sm-j-fond:#fde8e8; --sm-j-texte:#c81e1e; }
    .sm-j-pastille.sm-j-achat, .sm-j-pastille.sm-j-retour { background:var(--sm-j-fond); color:var(--sm-j-texte); }
    .sm-journal-table tr.sm-j-achat td, .sm-journal-table tr.sm-j-retour td { background:var(--sm-j-fond); color:var(--sm-j-texte); }
    .sm-journal-table tr.sm-j-achat td:first-child, .sm-journal-table tr.sm-j-retour td:first-child { box-shadow:inset 4px 0 0 var(--sm-j-texte); }
    .sm-journal-table tr.sm-j-annulee td { opacity:.55; text-decoration:line-through; }
    .sm-champ { display:flex; flex-direction:column; gap:6px; min-width:0; }
    .sm-champ.hidden { display:none; }
    .sm-champ label { font-weight:700; font-size:16px; }
    .sm-champ input:not([type=hidden]), .sm-champ select { height:58px; font-size:24px; font-weight:700; padding:0 14px; border:2px solid var(--border-strong); border-radius:8px; background:var(--surface); color:var(--text); width:100%; box-sizing:border-box; font-family:inherit; }
    .sm-champ select { font-size:20px; }
    .sm-champ input:focus, .sm-champ select:focus { outline:3px solid var(--primary); outline-offset:1px; }
    .sm-info { font-size:14px; min-height:18px; color:var(--text-muted); }
    .sm-info.ok { color:var(--ok); font-weight:600; }
    .sm-info.attention { color:var(--warning, #b45309); font-weight:600; }
    .sm-puces { display:flex; flex-wrap:wrap; gap:8px; margin-top:4px; }
    .sm-puce { min-height:44px; padding:6px 14px; border:2px solid var(--border-strong); border-radius:999px; background:var(--surface); color:var(--text); font:inherit; font-size:16px; font-weight:700; cursor:pointer; display:inline-flex; flex-direction:column; align-items:center; justify-content:center; line-height:1.1; }
    .sm-puce small { font-size:12px; font-weight:500; color:var(--text-muted); }
    .sm-puce:active, .sm-puce.active { border-color:var(--primary); background:var(--primary); color:#fff; }
    .sm-puce.active small { color:#fff; }
    @media (max-width: 640px) {
        .sm-champ input, .sm-champ select { height:56px; }
        .sm-valider { position:sticky; bottom:8px; z-index:5; box-shadow:0 4px 14px rgba(0,0,0,.18); }
        .sm-journal-table th:nth-child(3), .sm-journal-table td:nth-child(3) { white-space:normal; }
    }
    .sm-valider { height:62px; border:0; border-radius:8px; background:var(--ok); color:#fff; font-size:22px; font-weight:800; cursor:pointer; font-family:inherit; }
    .sm-valider:hover { filter:brightness(1.08); }
    .sm-valider:disabled, fieldset:disabled .sm-valider { opacity:.5; cursor:not-allowed; }
    .saisie-simple fieldset:disabled { opacity:.45; }
    .saisie-simple fieldset:disabled * { cursor:not-allowed !important; }
    .sm-verrou { display:flex; flex-wrap:wrap; align-items:center; gap:10px 16px; padding:16px 18px; border-radius:12px; background:#fdecec; border:2px solid #c62828; color:#8e1b1b; font-size:18px; }
    .sm-verrou strong { font-size:20px; }
    .sm-verrou-btn { margin-left:auto; padding:12px 20px; border-radius:10px; background:#c62828; color:#fff; font-weight:800; text-decoration:none; }
</style>

@push('scripts')
<script>
(function () {
  var form = document.getElementById('simpleForm');
  if (!form) return;
  var tel = document.getElementById('smTel'), telWrap = document.getElementById('smTelWrap'), info = document.getElementById('smTelInfo');
  var type = document.getElementById('smType'), montant = document.getElementById('smMontant'), btn = document.getElementById('smValider');
  var typesPdv = JSON.parse(form.dataset.typesPdv), petit = JSON.parse(form.dataset.petit), eleve = parseInt(form.dataset.eleve, 10);
  var annuaire = null;

  function chiffres(v) { return String(v || '').replace(/\D/g, ''); }
  function fmt(n) { return String(n).replace(/\B(?=(\d{3})+(?!\d))/g, ' '); }
  function besoinTel() { return typesPdv.indexOf(type.value) !== -1; }

  function majTel() {
    var b = besoinTel();
    telWrap.classList.toggle('hidden', !b);
    tel.required = b;
    tel.disabled = !b;
    majInfo();
  }
  function majInfo() {
    var n = chiffres(tel.value);
    info.className = 'sm-info';
    if (n.length !== 8) { info.textContent = n.length ? n.length + ' / 8 chiffres' : ''; return; }
    if (!annuaire) { info.textContent = ''; return; }
    if (Object.prototype.hasOwnProperty.call(annuaire, n)) {
      info.textContent = '✓ ' + (annuaire[n] || 'PDV connu');
      info.className = 'sm-info ok';
    } else {
      info.textContent = "Numéro absent de l'annuaire : vous devrez confirmer qu'il s'agit d'un nouveau PDV.";
      info.className = 'sm-info attention';
    }
  }

  fetch(form.dataset.lookup, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
    .then(function (r) { return r.ok ? r.json() : null; })
    .then(function (d) { annuaire = d || null; majInfo(); })
    .catch(function () {});

  tel.addEventListener('input', function () {
    var n = chiffres(tel.value).slice(0, 8);
    tel.value = n.replace(/(\d{2})(?=\d)/g, '$1 ');
    majInfo();
  });
  montant.addEventListener('input', function () {
    var n = chiffres(montant.value);
    montant.value = n ? fmt(parseInt(n, 10)) : '';
  });
  type.addEventListener('change', majTel);
  majTel();

  // Boutons « Type d'opération »
  form.querySelectorAll('.sm-types:not(.sm-types-tdp) .sm-type').forEach(function (b) {
    b.addEventListener('click', function () {
      type.value = b.dataset.tile;
      form.querySelectorAll('.sm-types:not(.sm-types-tdp) .sm-type').forEach(function (x) {
        x.classList.toggle('active', x === b);
        x.setAttribute('aria-checked', x === b ? 'true' : 'false');
      });
      majTel();
      if (!tel.disabled && !tel.value) tel.focus(); else montant.focus();
    });
  });

  // Tête de pont : trois boutons Achat / Retour / Banque ; Banque demande le nom de la banque (pas de téléphone)
  var zoneBanque = document.getElementById('smBanqueZone');
  var champBanque = document.getElementById('smBanque');
  function choisirTuile(tuile) {
    type.value = tuile;
    form.querySelectorAll('.sm-types-tdp .sm-type').forEach(function (x) {
      var on = x.dataset.tile === tuile;
      x.classList.toggle('active', on);
      x.setAttribute('aria-checked', on ? 'true' : 'false');
    });
    if (zoneBanque) {
      var banque = tuile === 'appro_uv:especes';
      zoneBanque.classList.toggle('hidden', !banque);
      champBanque.disabled = !banque;
      champBanque.required = banque && champBanque.type !== 'hidden';
    }
    var explique = document.getElementById('smExplique');
    if (explique) explique.textContent = (JSON.parse(explique.dataset.textes || '{}'))[tuile] || '';
    majTel();
    majApres();
  }
  form.querySelectorAll('.sm-types-tdp .sm-type').forEach(function (b) {
    b.addEventListener('click', function () {
      choisirTuile(b.dataset.tile);
      if (!tel.disabled && !tel.value) tel.focus(); else montant.focus();
    });
  });
  form.querySelectorAll('.sm-banque').forEach(function (b) {
    b.addEventListener('click', function () {
      champBanque.value = b.dataset.banque;
      form.querySelectorAll('.sm-banque').forEach(function (x) {
        x.classList.toggle('active', x === b);
        x.setAttribute('aria-checked', x === b ? 'true' : 'false');
      });
      montant.focus();
    });
  });
  if (form.querySelector('.sm-types-tdp')) {
    form.addEventListener('submit', function (e) {
      if (type.value === 'appro_uv:especes' && champBanque && !champBanque.value.trim()) {
        e.preventDefault(); e.stopImmediatePropagation();
        alert('Choisissez la banque.');
      }
    }, true);
    choisirTuile(type.value);
  }

  // Aperçu « Après cette opération » : soldes de la caisse et effet du type choisi
  var soldes = document.getElementById('smSoldes');
  var effets = JSON.parse(form.dataset.effets || '{}');
  function majApres() {
    var apres = document.getElementById('smApres');
    if (!soldes || !apres) return;
    var m = parseInt(chiffres(montant.value), 10) || 0, e = effets[type.value];
    if (!m || !e) { apres.hidden = true; return; }
    var esp = parseInt(soldes.dataset.especes, 10) + e[0] * m, uv = parseInt(soldes.dataset.uv, 10) + e[1] * m;
    apres.hidden = false;
    apres.textContent = 'Après cette opération : espèces ' + (esp < 0 ? '−' : '') + fmt(Math.abs(esp)) + ' F · UV ' + (uv < 0 ? '−' : '') + fmt(Math.abs(uv)) + ' F'
      + (esp < 0 || uv < 0 ? ' — solde insuffisant' : '');
    apres.classList.toggle('alerte', esp < 0 || uv < 0);
  }
  montant.addEventListener('input', majApres);
  form.querySelectorAll('.sm-type[data-tile]').forEach(function (b) { b.addEventListener('click', majApres); });

  // Puces « Mes PDV » et « Montants rapides » (écran commercial)
  form.addEventListener('click', function (e) {
    var b = e.target.closest('.sm-puce');
    if (!b) return;
    if (b.dataset.pdv) {
      tel.value = b.dataset.pdv.replace(/(\d{2})(?=\d)/g, '$1 ');
      majInfo();
      montant.focus();
    } else if (b.dataset.montant) {
      montant.value = fmt(parseInt(b.dataset.montant, 10));
    }
    b.parentNode.querySelectorAll('.sm-puce').forEach(function (x) { x.classList.toggle('active', x === b); });
  });

  // Soldes et journal à jour seuls toutes les 15 s et au retour sur l'onglet (validations faites ailleurs,
  // saisies des agents et des commerciaux) ; commercial : ses saisies passent de « en attente » à « validée »
  var journal = document.getElementById('smJournal');
  var urlAuto = form.dataset.auto;
  function actualiser() {
    if (document.hidden || !urlAuto || !window.fetch || !window.DOMParser) return;
    fetch(urlAuto, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'text/html' } })
      .then(function (r) { return r.ok && !r.redirected ? r.text() : null; })
      .then(function (html) {
        if (!html) return;
        var doc = new DOMParser().parseFromString(html, 'text/html');
        var j = doc.getElementById('smJournal'), so = doc.getElementById('smSoldes');
        if (j && journal) journal.innerHTML = j.innerHTML;
        if (so && soldes) {
          soldes.dataset.especes = so.dataset.especes;
          soldes.dataset.uv = so.dataset.uv;
          soldes.innerHTML = so.innerHTML;
          majApres();
        }
      })
      .catch(function () {});
  }
  if (urlAuto) {
    setInterval(actualiser, 15000);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) actualiser(); });
  }

  form.addEventListener('submit', function (e) {
    var m = parseInt(chiffres(montant.value), 10) || 0;
    if (m <= 0) { e.preventDefault(); montant.focus(); return; }
    var n = chiffres(tel.value);
    if (besoinTel() && n.length !== 8) { e.preventDefault(); alert('Le téléphone doit contenir 8 chiffres.'); tel.focus(); return; }

    // Garde-fous identiques à l'interface complète (le serveur les vérifie aussi)
    if (m >= petit[0] && m <= petit[1]) {
      if (!confirm('Montant de ' + fmt(m) + ' F : ne s\'agit-il pas de ' + fmt(m * 1000) + ' F ?\n\nOK = le montant ' + fmt(m) + ' F est exact\nAnnuler = corriger')) { e.preventDefault(); montant.focus(); return; }
      document.getElementById('smMontantConfirme').value = m;
    } else if (m >= eleve) {
      if (!confirm('Montant très élevé : ' + fmt(m) + ' F.\nVérifiez le nombre de zéros.\n\nOK = le montant est exact')) { e.preventDefault(); montant.focus(); return; }
      document.getElementById('smMontantConfirme').value = m;
    }
    if (besoinTel() && annuaire && !Object.prototype.hasOwnProperty.call(annuaire, n)) {
      if (!confirm('Le numéro ' + tel.value + " n'est pas dans l'annuaire.\n\nOK = c'est bien un nouveau PDV\nAnnuler = corriger le numéro")) { e.preventDefault(); tel.focus(); return; }
      document.getElementById('smPdvConfirme').value = n;
    }
    // Un seul envoi (double appui, connexion lente)
    btn.disabled = true;
    btn.textContent = 'Envoi…';
  });
})();
</script>
@endpush
