<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Vendora</title>
    <link rel="icon" href="{{ asset('assets/brand/favicon.png') }}">
    @vite(['resources/js/app/main.ts'])
</head>
<body class="bg-paper font-sans text-slate-900 antialiased">
    <div id="app" data-base="{{ rtrim(request()->getBaseUrl(), '/') }}"></div>
</body>
</html>
