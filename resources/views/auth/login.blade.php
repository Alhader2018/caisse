<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Connexion · Caisse UV</title>
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    <link rel="stylesheet" href="{{ asset('css/app.css') }}?v=1">
</head>
<body>
<div class="auth-wrap">
    <div class="card auth-card stack">
        <div class="row"><span class="brand-mark">UV</span><h1>Caisse UV</h1></div>
        <p class="muted">Connectez-vous avec l'identifiant fourni par votre administrateur.</p>
        @include('partials.flash')
        <form method="post" action="{{ route('login.post') }}" class="stack">
            @csrf
            <div class="field">
                <label for="username">Identifiant</label>
                <input id="username" name="username" value="{{ old('username') }}" autocomplete="username" autocapitalize="none" required autofocus>
            </div>
            <div class="field">
                <label for="password">Mot de passe</label>
                <input id="password" name="password" type="password" autocomplete="current-password" required>
            </div>
            <label class="check"><input type="checkbox" name="remember" value="1"> Rester connecté sur cet appareil</label>
            <button class="btn btn-primary btn-lg" type="submit">Se connecter</button>
        </form>
        <p class="small muted">Une connexion internet est nécessaire : chaque saisie est enregistrée directement sur le serveur.</p>
    </div>
</div>
</body>
</html>
