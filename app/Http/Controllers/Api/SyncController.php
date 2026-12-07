<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\ApiException;
use App\Domain\Auth;
use App\Domain\SubscriptionService;
use App\Domain\SyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SyncController extends ApiController
{
    private const MAX_CHANGES = 500;

    /**
     * POST /sync  { "cursor": 0, "changes": [ {"type": "...", "data": {...}} ] }
     * Aplica los cambios del dispositivo y devuelve los del servidor.
     */
    public function sync(Request $request): JsonResponse
    {
        $user = $this->user($request);
        SubscriptionService::assertUsable($user);
        $body = $this->body($request);
        $changes = $body['changes'] ?? [];
        if (!is_array($changes) || count($changes) > self::MAX_CHANGES) {
            throw new ApiException(422, 'Envía como mucho ' . self::MAX_CHANGES . ' cambios por petición.');
        }
        $cursor = max(0, (int) ($body['cursor'] ?? 0));

        $service = new SyncService($user);
        $results = $service->push($changes);
        // Con el usuario, la app se entera de los cambios de rol o de permisos.
        return $this->json(['results' => $results, 'user' => Auth::publicUser($user), 'subscription' => SubscriptionService::forUser($user)] + $service->pull($cursor));
    }
}
