@extends('layouts.app')
@section('title', 'Sessions')
@section('content')
@php $canManage = auth()->user()->canManage(); @endphp
<div class="page-head">
    <div>
        <h1>Sessions de caisse</h1>
        <p>{{ $tdp?->label() }} · une seule session par jour. La clôture du soir est définitive.</p>
    </div>
</div>

@if ($open)
    <div class="card stack">
        <div class="row between">
            <div>
                <h2>Session du {{ $open->journeeIso() }} — ouverte</h2>
                <p class="small muted">Ouverte à {{ $open->opened_at?->format('H:i') }}@if ($open->openedBy) par {{ $open->openedBy->nom }}@endif</p>
            </div>
            <a class="btn btn-sm" href="{{ route('sessions.fiche', $open) }}" target="_blank" rel="noopener">Fiche provisoire</a>
        </div>
        @if ($open->journeeIso() !== $today)
            <div class="alert alert-warning">Cette session date du {{ $open->journeeIso() }} et n'a pas été clôturée. Clôturez-la pour pouvoir ouvrir la journée du {{ $today }}.</div>
        @endif
        <div class="kpis">
            <div class="kpi accent"><div class="lbl">Espèces théoriques</div><div class="val">{{ fcfa($openSummary['theorique_esp']) }}</div>
                <div class="meta">Ouverture {{ fcfa($openSummary['fond']) }} · +{{ fcfa($openSummary['entrees_esp']) }} · −{{ fcfa($openSummary['sorties_esp']) }}</div></div>
            <div class="kpi accent"><div class="lbl">UV théoriques</div><div class="val">{{ fcfa($openSummary['theorique_uv']) }}</div>
                <div class="meta">Ouverture {{ fcfa($openSummary['uv_debut']) }} · +{{ fcfa($openSummary['entrees_uv']) }} · −{{ fcfa($openSummary['sorties_uv']) }}</div></div>
            <div class="kpi"><div class="lbl">Opérations validées</div><div class="val">{{ $openSummary['ops_count'] }}</div><div class="meta">{{ $pendingCount }} en attente</div></div>
        </div>

        @if ($canManage)
            <form method="post" action="{{ route('sessions.close', $open) }}" class="stack" id="closeForm" style="border-top:1px solid var(--border);padding-top:14px">
                @csrf
                <h3>Clôturer la journée</h3>
                @if ($pendingCount > 0)
                    <div class="alert alert-error">Clôture impossible : {{ $pendingCount }} opération(s) en attente. <a href="{{ route('validation') }}">Validez-les ou annulez-les</a> d'abord.</div>
                @endif
                <fieldset class="stack" style="border:0;padding:0;margin:0" @disabled($pendingCount > 0)>
                    <div class="grid-2">
                        <div class="field">
                            <label for="ferm_esp">Espèces comptées dans le tiroir (F)</label>
                            <input id="ferm_esp" name="solde_ferm_especes" inputmode="numeric" required data-theo="{{ $openSummary['theorique_esp'] }}" value="{{ old('solde_ferm_especes') }}">
                            <span class="help" data-ecart-for="ferm_esp">Théorique : {{ fcfa($openSummary['theorique_esp']) }}</span>
                        </div>
                        <div class="field">
                            <label for="ferm_uv">Solde UV chez l'opérateur (F)</label>
                            <input id="ferm_uv" name="solde_ferm_uv" inputmode="numeric" required data-theo="{{ $openSummary['theorique_uv'] }}" value="{{ old('solde_ferm_uv') }}">
                            <span class="help" data-ecart-for="ferm_uv">Théorique : {{ fcfa($openSummary['theorique_uv']) }}</span>
                        </div>
                    </div>
                    <div class="field">
                        <label for="note">Observation <span class="muted">(obligatoire s'il y a un écart)</span></label>
                        <input id="note" name="note" maxlength="1000" placeholder="Ex. RAS, écart expliqué par…" value="{{ old('note') }}">
                    </div>
                    <label class="check"><input type="checkbox" name="confirm" value="1" required> Je confirme la clôture définitive de la journée du {{ $open->journeeIso() }} : plus aucune saisie ni correction ne sera possible.</label>
                    <div><button class="btn btn-danger" type="submit">Clôturer la journée</button></div>
                </fieldset>
            </form>
        @endif
    </div>
@elseif ($todaySession)
    <div class="alert alert-info"><strong>Journée du {{ $today }} clôturée</strong>
        Écart espèces : <span class="{{ ecart_class($todaySession->ecart_especes) }}">{{ fcfa($todaySession->ecart_especes, true) }}</span> ·
        Écart UV : <span class="{{ ecart_class($todaySession->ecart_uv) }}">{{ fcfa($todaySession->ecart_uv, true) }}</span>.
        La prochaine session pourra être ouverte demain. <a href="{{ route('sessions.fiche', $todaySession) }}" target="_blank" rel="noopener">Fiche de la journée</a>
    </div>
@elseif ($canManage)
    <form method="post" action="{{ route('sessions.open') }}" class="card stack" id="openForm" style="max-width:720px">
        @csrf
        <h2>Ouvrir la session du {{ $today }}</h2>
        <p class="small muted">Comptez les espèces du tiroir et relevez le solde UV chez l'opérateur.
            @if ($prev) Montants pré-remplis avec la clôture du {{ $prev->journeeIso() }}.@endif</p>
        <div class="grid-2">
            <div class="field">
                <label for="ouv_esp">Espèces à l'ouverture (F)</label>
                <input id="ouv_esp" name="solde_ouv_especes" inputmode="numeric" required data-ref="{{ $prev?->solde_ferm_especes ?? '' }}"
                       value="{{ old('solde_ouv_especes', $prev?->solde_ferm_especes !== null ? number_format($prev->solde_ferm_especes, 0, ',', ' ') : '') }}">
            </div>
            <div class="field">
                <label for="ouv_uv">Solde UV à l'ouverture (F)</label>
                <input id="ouv_uv" name="solde_ouv_uv" inputmode="numeric" required data-ref="{{ $prev?->solde_ferm_uv ?? '' }}"
                       value="{{ old('solde_ouv_uv', $prev?->solde_ferm_uv !== null ? number_format($prev->solde_ferm_uv, 0, ',', ' ') : '') }}">
            </div>
        </div>
        <div id="reportBox" class="alert alert-error hidden">
            <strong>Écart de report par rapport à la clôture du {{ $prev?->journeeIso() }}</strong>
            <div id="reportText"></div>
            <div class="field" style="margin-top:8px">
                <label for="motif_report">Motif de l'écart (obligatoire)</label>
                <input id="motif_report" name="motif_report" maxlength="500" placeholder="Ex. Versement banque du soir, prélèvement autorisé par…" value="{{ old('motif_report') }}">
            </div>
        </div>
        <div><button class="btn btn-primary" type="submit">Ouvrir la session du jour</button></div>
    </form>
@else
    <div class="alert alert-info">Aucune session ouverte aujourd'hui sur cette tête de pont.</div>
@endif

<div class="row between"><h2>Registre des sessions</h2><button class="btn btn-sm no-print" type="button" onclick="window.print()">Imprimer le registre</button></div>
<div class="table-wrap">
    <table>
        <thead><tr><th>Journée</th><th class="num">Ouv. espèces</th><th class="num">Ouv. UV</th><th class="num">Compté espèces</th><th class="num">Compté UV</th><th class="num">Écart espèces</th><th class="num">Écart UV</th><th class="actions no-print">Fiche</th></tr></thead>
        <tbody>
        @forelse ($history ?? [] as $s)
            @php $sum = $summaries[$s->id]; @endphp
            <tr>
                <td>
                    <strong>{{ $s->journeeIso() }}</strong>
                    <span class="badge {{ $s->isOpen() ? 'badge-ok' : 'badge-muted' }}">{{ $s->isOpen() ? 'Ouverte' : 'Clôturée' }}</span>
                    <span class="sub">{{ $s->opened_at?->format('H:i') }} → {{ $s->closed_at?->format('H:i') ?? 'en cours' }}@if ($s->closedBy) · {{ $s->closedBy->nom }}@elseif ($s->openedBy) · {{ $s->openedBy->nom }}@endif</span>
                    @if ($s->note)<span class="sub">« {{ $s->note }} »</span>@endif
                </td>
                <td class="num">{{ fcfa($s->solde_ouv_especes) }}
                    @if ((int) $s->ecart_report_especes !== 0)<span class="sub neg" title="{{ $s->motif_report }}">Report {{ fcfa($s->ecart_report_especes, true) }}</span>@endif</td>
                <td class="num">{{ fcfa($s->solde_ouv_uv) }}
                    @if ((int) $s->ecart_report_uv !== 0)<span class="sub neg" title="{{ $s->motif_report }}">Report {{ fcfa($s->ecart_report_uv, true) }}</span>@endif</td>
                <td class="num">{{ $s->solde_ferm_especes !== null ? fcfa($s->solde_ferm_especes) : '—' }}<span class="sub">Théo. {{ fcfa($s->isOpen() ? $sum['theorique_esp'] : $s->theorique_especes) }}</span></td>
                <td class="num">{{ $s->solde_ferm_uv !== null ? fcfa($s->solde_ferm_uv) : '—' }}<span class="sub">Théo. {{ fcfa($s->isOpen() ? $sum['theorique_uv'] : $s->theorique_uv) }}</span></td>
                <td class="num"><strong class="{{ ecart_class($s->ecart_especes) }}">{{ $s->ecart_especes !== null ? fcfa($s->ecart_especes, true) : '—' }}</strong></td>
                <td class="num"><strong class="{{ ecart_class($s->ecart_uv) }}">{{ $s->ecart_uv !== null ? fcfa($s->ecart_uv, true) : '—' }}</strong></td>
                <td class="actions no-print"><a class="link-btn" href="{{ route('sessions.fiche', $s) }}" target="_blank" rel="noopener">Imprimer</a></td>
            </tr>
        @empty
            <tr><td colspan="8" class="empty">Aucune session enregistrée.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
@if ($history){{ $history->links() }}@endif
@endsection

@push('scripts')
<script>
(function () {
  const digits = (s) => String(s || '').replace(/\D/g, '');
  const fmt = (n) => Math.round(Math.abs(n)).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
  const fcfa = (n, s = false) => (n < 0 ? '−' : s && n > 0 ? '+' : '') + fmt(n) + ' F';
  const formatField = (el) => { const d = digits(el.value); el.value = d === '' ? '' : parseInt(d, 10).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ' '); };

  // Clôture : écart en direct
  document.querySelectorAll('#closeForm input[data-theo]').forEach((el) => {
    const help = document.querySelector(`[data-ecart-for="${el.id}"]`);
    const upd = () => {
      formatField(el);
      const theo = parseInt(el.dataset.theo, 10);
      const d = digits(el.value);
      if (d === '') { help.textContent = 'Théorique : ' + fcfa(theo); help.className = 'help'; return; }
      const diff = parseInt(d, 10) - theo;
      help.textContent = diff === 0 ? 'Écart : 0 F (OK)' : 'Écart : ' + fcfa(diff, true) + ' · théorique ' + fcfa(theo);
      help.className = diff === 0 ? 'help' : 'help error';
    };
    el.addEventListener('input', upd);
    upd();
  });

  // Ouverture : écart de report par rapport à la clôture précédente
  const box = document.getElementById('reportBox');
  if (box) {
    const esp = document.getElementById('ouv_esp');
    const uv = document.getElementById('ouv_uv');
    const motif = document.getElementById('motif_report');
    const upd = () => {
      [esp, uv].forEach(formatField);
      const lines = [];
      let gap = false;
      [[esp, 'Espèces'], [uv, 'UV']].forEach(([el, lbl]) => {
        if (el.dataset.ref === '' || digits(el.value) === '') return;
        const diff = parseInt(digits(el.value), 10) - parseInt(el.dataset.ref, 10);
        if (diff !== 0) { gap = true; lines.push(`${lbl} : ${fcfa(diff, true)} (clôture comptée : ${fcfa(parseInt(el.dataset.ref, 10))})`); }
      });
      box.classList.toggle('hidden', !gap);
      document.getElementById('reportText').textContent = lines.join(' · ');
      motif.required = gap;
    };
    [esp, uv].forEach((el) => el.addEventListener('input', upd));
    upd();
  }
})();
</script>
@endpush
