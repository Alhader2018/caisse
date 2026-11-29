@extends('layouts.app')
@section('title', 'Mon mot de passe')
@section('content')
<section class="tab-panel">
    @include('partials.settings-tabs')
    <form method="post" action="{{ route('account.password.update') }}">
        @csrf @method('PUT')
        <div class="form-grid-2">
            <div class="field"><label for="current_password">Mot de passe actuel</label><input id="current_password" name="current_password" type="password" autocomplete="current-password" required></div>
            <div></div>
            <div class="field"><label for="password">Nouveau mot de passe (min. 8 car.)</label><input id="password" name="password" type="password" autocomplete="new-password" minlength="8" required></div>
            <div class="field"><label for="password_confirmation">Confirmer le nouveau mot de passe</label><input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" minlength="8" required></div>
        </div>
        <div class="form-actions">
            <button type="submit" class="btn btn-primary btn-sm">Mettre à jour mon mot de passe</button>
        </div>
    </form>
</section>
@endsection
