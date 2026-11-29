<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') · Caisse UV</title>
    <link rel="stylesheet" href="{{ asset('css/app.css') }}?v=1">
    <style>body { background: #fff; color: #000; color-scheme: light; }</style>
</head>
<body>
<div class="row no-print" style="max-width:900px;margin:16px auto 0;padding:0 24px">
    <button class="btn btn-primary" type="button" onclick="window.print()">Imprimer</button>
    <button class="btn" type="button" onclick="window.close()">Fermer</button>
</div>
<div class="sheet">
    @yield('content')
    <p class="small" style="color:#555">Imprimé le {{ now()->format('d/m/Y à H:i') }} par {{ auth()->user()?->nom }}</p>
</div>
</body>
</html>
