<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\ApiException;
use App\Domain\SubscriptionService;
use App\Domain\SyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Datos del negocio (emisor y logo) sin pasar por la sincronización. Los usa
 * quien acaba de crear su cuenta: tras enviar el comprobante configura su
 * negocio aunque el pago siga en revisión y lo demás esté bloqueado.
 */
final class IssuerController extends ApiController
{
    public function show(Request $request): JsonResponse
    {
        $ctx = $this->permission($request, 'emisor');
        SubscriptionService::assertCanConfigure($ctx);
        return $this->json(['issuer' => (new SyncService($ctx))->issuer()]);
    }

    /** Mismos campos que el cambio "issuer_update" de /sync. */
    public function update(Request $request): JsonResponse
    {
        $ctx = $this->permission($request, 'emisor');
        SubscriptionService::assertCanConfigure($ctx);
        $result = (new SyncService($ctx))->push([['type' => 'issuer_update', 'data' => $this->body($request)]])[0];
        if ($result['status'] !== 'ok') {
            throw new ApiException(422, $result['message'] ?? 'No se pudieron guardar los datos del negocio.');
        }
        return $this->json(['issuer' => $result['issuer'], 'subscription' => SubscriptionService::forUser($ctx)]);
    }
}
