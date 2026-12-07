<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\ApiException;
use App\Domain\Auth;
use App\Domain\Permissions;
use App\Domain\RoleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Roles del negocio actual por API (permiso "Gestionar roles"). */
final class RoleController extends ApiController
{
    /** GET /roles: roles del negocio y catálogo de permisos (también con "Gestionar equipo", para asignarlos). */
    public function list(Request $request): JsonResponse
    {
        $ctx = $this->user($request);
        if (!Auth::can($ctx, 'roles') && !Auth::can($ctx, 'equipo')) {
            throw new ApiException(403, 'Tu rol no tiene permiso para ver los roles.');
        }
        return $this->json([
            'roles' => RoleService::list((int) $ctx['business_id']),
            'permissions' => array_map(
                fn($group, $items) => ['group' => $group, 'items' => array_map(
                    fn($key, $label) => ['key' => $key, 'label' => $label], array_keys($items), $items)],
                array_keys(Permissions::catalog()), Permissions::catalog()),
        ]);
    }

    /** {name, permissions: [...]} */
    public function create(Request $request): JsonResponse
    {
        $ctx = $this->permission($request, 'roles');
        $body = $this->body($request);
        return $this->json(['role' => RoleService::create((int) $ctx['business_id'], $body['name'] ?? '',
            $body['permissions'] ?? [])]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $ctx = $this->permission($request, 'roles');
        $body = $this->body($request);
        return $this->json(['role' => RoleService::update((int) $ctx['business_id'], (int) $id,
            $body['name'] ?? '', $body['permissions'] ?? [])]);
    }

    public function remove(Request $request, string $id): JsonResponse
    {
        $ctx = $this->permission($request, 'roles');
        RoleService::delete((int) $ctx['business_id'], (int) $id);
        return $this->json(['removed' => true]);
    }
}
