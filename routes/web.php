<?php

use App\Legacy\Portal\Portal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
 * Portal web antiguo (/admin), tal cual, mientras se construye el nuevo en
 * Vue. Lleva su propia sesión PHP, CSRF y cabeceras, y termina la petición
 * él mismo; por eso va sin el grupo "web" de Laravel.
 */
Route::any('/admin/{path?}', function (Request $request, ?string $path = null) {
    $route = '/admin' . ($path !== null && $path !== '' ? '/' . trim($path, '/') : '');
    try {
        Portal::handle($request->getMethod(), $route, $request->getBaseUrl());
    } catch (\Throwable $e) {
        report($e);
        http_response_code(500);
        echo '<!doctype html><meta charset="utf-8"><title>Error</title><p>Error interno del portal. Revisa el log del servidor.</p>';
    }
    exit;
})->where('path', '.*');

// Frontend web nuevo (Vue 3 + TypeScript). Habla con la misma API que la app.
Route::get('/app/{path?}', fn () => view('app'))->where('path', '.*');
