<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    {{-- Application SYDRACI des commerciaux, version web installable (iPhone : Safari › Partager › « Sur l'écran d'accueil »).
         Mêmes fonctions que l'application Android, sur la même API /api/commercial. --}}
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, maximum-scale=1">
    <title>SYDRACI</title>
    <meta name="theme-color" content="#022C7B">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="SYDRACI">
    <meta name="format-detection" content="telephone=no">
    <meta name="robots" content="noindex">
    <link rel="manifest" href="{{ asset('pwa/manifest.json') }}">
    <link rel="apple-touch-icon" href="{{ asset('pwa/icone-180.png') }}">
    <link rel="icon" type="image/png" href="{{ asset('pwa/icone-192.png') }}">
    <link rel="stylesheet" href="{{ asset('pwa/app.css') }}?v={{ $version }}">
</head>
<body>
    <div id="app" data-api="{{ url('/api/commercial') }}" data-logo="{{ asset('pwa/icone-512.png') }}" data-version="{{ $version }}">
        <div class="ecran centre"><div class="chargement">SYDRACI…</div></div>
    </div>
    <noscript><p style="padding:20px">Activez JavaScript pour utiliser SYDRACI.</p></noscript>
    <script src="{{ asset('pwa/app.js') }}?v={{ $version }}"></script>
</body>
</html>
