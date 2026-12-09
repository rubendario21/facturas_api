<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BusinessController;
use App\Http\Controllers\Api\IssuerController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\SubscriptionController;
use App\Http\Controllers\Api\SyncController;
use App\Http\Controllers\Api\UserController;
use Illuminate\Support\Facades\Route;

// API de la app (mismas rutas y respuestas que antes de Laravel; sin sesión ni CSRF).
Route::get('/', [AuthController::class, 'status']);
Route::get('/status', [AuthController::class, 'status']);

Route::prefix('auth')->group(function () {
    Route::post('setup', [AuthController::class, 'setup']);
    Route::post('register', [AuthController::class, 'register']);
    Route::post('login', [AuthController::class, 'login']);
    Route::post('refresh', [AuthController::class, 'refresh']);
    Route::get('me', [AuthController::class, 'me']);
    Route::post('password', [AuthController::class, 'changePassword']);
    Route::get('businesses', [AuthController::class, 'businesses']);
    Route::post('switch', [AuthController::class, 'switchBusiness']);
});

Route::get('/users', [UserController::class, 'list']);
Route::post('/users', [UserController::class, 'create']);
Route::patch('/users/{id}', [UserController::class, 'update']);
Route::delete('/users/{id}', [UserController::class, 'remove']);

Route::get('/roles', [RoleController::class, 'list']);
Route::post('/roles', [RoleController::class, 'create']);
Route::patch('/roles/{id}', [RoleController::class, 'update']);
Route::delete('/roles/{id}', [RoleController::class, 'remove']);

Route::get('/businesses', [BusinessController::class, 'list']);
Route::post('/businesses', [BusinessController::class, 'create']);
Route::patch('/businesses/{id}', [BusinessController::class, 'update']);
Route::post('/businesses/{id}/members', [BusinessController::class, 'addMember']);

Route::post('/sync', [SyncController::class, 'sync']);

// Datos del negocio; también con el pago en revisión (configuración inicial).
Route::get('/issuer', [IssuerController::class, 'show']);
Route::patch('/issuer', [IssuerController::class, 'update']);

Route::get('/reports', [ReportController::class, 'list']);
Route::get('/reports/{key}', [ReportController::class, 'show']);

// Suscripción del negocio actual.
Route::get('/subscription/offers', [SubscriptionController::class, 'newClientOffers']); // pública
Route::get('/subscription', [SubscriptionController::class, 'mine']);
Route::get('/subscription/qr', [SubscriptionController::class, 'qr']);
Route::post('/subscription/payments', [SubscriptionController::class, 'pay']);
Route::get('/subscription/payments/{id}/proof', [SubscriptionController::class, 'myProof']);
Route::post('/subscription/onboarding', [SubscriptionController::class, 'onboardingDone']);

// Plataforma: suscripciones de todos los negocios (solo el superadministrador).
Route::prefix('platform')->group(function () {
    Route::get('subscriptions', [SubscriptionController::class, 'overview']);
    Route::patch('subscriptions/{businessId}', [SubscriptionController::class, 'adjust']);
    Route::get('subscription-settings', [SubscriptionController::class, 'settings']);
    Route::patch('subscription-settings', [SubscriptionController::class, 'updateSettings']);
    Route::post('subscription-settings/qr', [SubscriptionController::class, 'uploadQr']);
    Route::get('subscription-settings/qr', [SubscriptionController::class, 'qr']);
    Route::post('offers', [SubscriptionController::class, 'createOffer']);
    Route::patch('offers/{id}', [SubscriptionController::class, 'updateOffer']);
    Route::delete('offers/{id}', [SubscriptionController::class, 'deleteOffer']);
    Route::get('income', [SubscriptionController::class, 'income']);
    Route::get('payments', [SubscriptionController::class, 'payments']);
    Route::get('payments/{id}/proof', [SubscriptionController::class, 'proof']);
    Route::post('payments/{id}/process', [SubscriptionController::class, 'process']);
    Route::post('payments/{id}/reject', [SubscriptionController::class, 'reject']);
});
