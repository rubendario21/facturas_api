<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Vendora</title>
    <link rel="icon" href="{{ asset('assets/brand/favicon.png') }}">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans:wght@400;500;600;700&display=swap">
    @vite(['resources/js/app/main.ts'])
</head>
<body class="bg-paper font-sans text-slate-900 antialiased">
    <div id="app" data-base="{{ rtrim(request()->getBaseUrl(), '/') }}"></div>
</body>
</html>
