<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') · Caisse UV</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('icons/icon.svg') }}">
    <link rel="stylesheet" href="{{ asset('css/app.css') }}?v=35">
</head>
<body class="print-page">
<div class="print-toolbar">
    <button class="btn btn-primary" type="button" onclick="window.print()">Imprimer</button>
    <button class="btn" type="button" onclick="window.close()">Fermer</button>
</div>
<section class="session-print-sheet">
    @yield('content')
</section>
</body>
</html>
