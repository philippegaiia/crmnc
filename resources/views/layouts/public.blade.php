<!DOCTYPE html>
<html lang="fr">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Registre des adhérents et des produits | Nouvelle Cosmétique</title>
        <meta name="description" content="Vérifiez qu’un cosmétique est enregistré par l’association Nouvelle Cosmétique, et consultez ses adhérents et leurs produits.">
        @if ($isIndexed)
            <link rel="canonical" href="{{ route('public-register') }}">
        @else
            <meta name="robots" content="noindex">
        @endif
        <link rel="icon" href="/favicon.ico" sizes="any">
        <link rel="icon" href="/favicon.svg" type="image/svg+xml">
        <link rel="apple-touch-icon" href="/apple-touch-icon.png">
        @fonts
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="bg-white font-sans text-[17px]/normal text-ink antialiased">
        {{ $slot }}
    </body>
</html>
