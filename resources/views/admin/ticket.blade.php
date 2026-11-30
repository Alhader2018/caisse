@extends('layouts.app')
@section('title', 'Ticket de caisse')
@section('content')
<section class="tab-panel">
    @include('partials.settings-tabs')

    @if (!$tdp)
        <p class="hint">Aucune tête de pont sélectionnée.</p>
    @else
        <form method="post" action="{{ route('admin.ticket.update') }}" class="ticket-settings">
            @csrf @method('PUT')
            <p class="hint" style="margin:0 0 12px">Réglage de la tête de pont <strong>{{ $tdp->label() }}</strong>.</p>

            <label class="ticket-toggle">
                <input type="checkbox" name="ticket_auto" value="1" @checked(old('ticket_auto', $tdp->ticket_auto))>
                <span class="ticket-toggle-text">
                    <strong>Imprimer le ticket automatiquement après chaque validation</strong>
                    <span class="hint" style="margin:0">Ticket POS 80 mm. Décochez pour ne plus l'imprimer : le bouton « Ticket » reste disponible sur chaque opération validée pour une impression à la demande.</span>
                </span>
            </label>

            <div class="field" style="margin-top:14px;max-width:520px">
                <label for="ticketPied">Message en bas du ticket (facultatif)</label>
                <input id="ticketPied" name="ticket_pied" type="text" maxlength="160" placeholder="Ex. Merci de votre confiance · Service client : 70 00 00 00" value="{{ old('ticket_pied', $tdp->ticket_pied) }}">
            </div>

            <div class="form-actions">
                <button type="submit" class="btn btn-primary btn-sm">Enregistrer</button>
                <a class="btn btn-sm" href="{{ route('admin.ticket.test') }}" target="_blank" rel="noopener">Imprimer un ticket d'essai</a>
            </div>

            <div class="ticket-help">
                <strong>Réglage de l'imprimante ticket</strong>
                <ul>
                    <li>Dans la fenêtre d'impression, choisissez l'imprimante ticket (80 mm), marges « Aucune », échelle 100 %, et décochez « En-têtes et pieds de page ».</li>
                    <li>Pour imprimer <strong>sans fenêtre de confirmation</strong> sur le poste de caisse : lancez Chrome avec l'option <code>--kiosk-printing</code> et faites de l'imprimante ticket l'imprimante par défaut.</li>
                </ul>
            </div>
        </form>
    @endif
</section>
@endsection
