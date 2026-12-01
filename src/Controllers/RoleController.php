<?php

declare(strict_types=1);

namespace App\Controllers;

use App\ApiException;
use App\Auth;
use App\Permissions;
use App\Request;
use App\RoleService;

/** Roles del negocio actual por API (permiso "Gestionar roles"). */
final class RoleController
{
    /** GET /roles: roles del negocio y catálogo de permisos (también con "Gestionar equipo", para asignarlos). */
    public static function list(Request $request): array
    {
        $ctx = Auth::requireUser($request);
        if (!Auth::can($ctx, 'roles') && !Auth::can($ctx, 'equipo')) {
            throw new ApiException(403, 'Tu rol no tiene permiso para ver los roles.');
        }
        return [
            'roles' => RoleService::list((int) $ctx['business_id']),
            'permissions' => array_map(
                fn($group, $items) => ['group' => $group, 'items' => array_map(
                    fn($key, $label) => ['key' => $key, 'label' => $label], array_keys($items), $items)],
                array_keys(Permissions::catalog()), Permissions::catalog()),
        ];
    }

    /** {name, permissions: [...]} */
    public static function create(Request $request): array
    {
        $ctx = Auth::requirePermission($request, 'roles');
        return ['role' => RoleService::create((int) $ctx['business_id'], $request->body['name'] ?? '',
            $request->body['permissions'] ?? [])];
    }

    public static function update(Request $request): array
    {
        $ctx = Auth::requirePermission($request, 'roles');
        return ['role' => RoleService::update((int) $ctx['business_id'], (int) $request->params['id'],
            $request->body['name'] ?? '', $request->body['permissions'] ?? [])];
    }

    public static function remove(Request $request): array
    {
        $ctx = Auth::requirePermission($request, 'roles');
        RoleService::delete((int) $ctx['business_id'], (int) $request->params['id']);
        return ['removed' => true];
    }
}
