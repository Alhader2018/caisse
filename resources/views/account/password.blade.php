@extends('layouts.app')
@section('title', 'Mot de passe')
@section('content')
<div class="page-head"><div><h1>Changer mon mot de passe</h1><p>8 caractères minimum.</p></div></div>
<form method="post" action="{{ route('account.password.update') }}" class="card stack" style="max-width:480px">
    @csrf @method('PUT')
    <div class="field"><label for="current_password">Mot de passe actuel</label><input id="current_password" name="current_password" type="password" autocomplete="current-password" required></div>
    <div class="field"><label for="password">Nouveau mot de passe</label><input id="password" name="password" type="password" autocomplete="new-password" minlength="8" required></div>
    <div class="field"><label for="password_confirmation">Confirmer le nouveau mot de passe</label><input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" minlength="8" required></div>
    <div><button class="btn btn-primary" type="submit">Enregistrer le mot de passe</button></div>
</form>
@endsection
