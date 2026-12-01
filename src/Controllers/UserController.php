<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Auth;
use App\Request;
use App\UserService;

/**
 * Equipo del negocio actual por API (permiso "Gestionar equipo"). Lo normal es
 * gestionarlo desde el portal web, que usa la misma lógica.
 */
final class UserController
{
    public static function list(Request $request): array
    {
        $editor = Auth::requirePermission($request, 'equipo');
        return ['users' => array_map([Auth::class, 'publicUser'], UserService::list((int) $editor['business_id']))];
    }

    /** {name, username, password, role_id} (o role: 'admin' / 'member', como antes). */
    public static function create(Request $request): array
    {
        $editor = Auth::requirePermission($request, 'equipo');
        $user = UserService::create(
            (int) $editor['business_id'],
            $request->string('name'),
            $request->string('username'),
            (string) ($request->body['password'] ?? ''),
            $request->body['role_id'] ?? $request->string('role', 'member'),
            $editor,
        );
        return ['user' => Auth::publicUser($user)];
    }

    public static function update(Request $request): array
    {
        $editor = Auth::requirePermission($request, 'equipo');
        $user = UserService::update((int) $editor['business_id'], $editor, (int) $request->params['id'], $request->body);
        return ['user' => Auth::publicUser($user)];
    }

    /** DELETE /users/{id}: lo quita del negocio actual; su cuenta sigue existiendo. */
    public static function remove(Request $request): array
    {
        $editor = Auth::requirePermission($request, 'equipo');
        UserService::removeFromBusiness((int) $editor['business_id'], $editor, (int) $request->params['id']);
        return ['removed' => true];
    }
}
