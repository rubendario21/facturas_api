<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Auth;
use App\Domain\UserService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Equipo del negocio actual por API (permiso "Gestionar equipo"). Lo normal es
 * gestionarlo desde el portal web, que usa la misma lógica.
 */
final class UserController extends ApiController
{
    public function list(Request $request): JsonResponse
    {
        $editor = $this->permission($request, 'equipo');
        return $this->json(['users' => array_map([Auth::class, 'publicUser'],
            UserService::list((int) $editor['business_id']))]);
    }

    /** {name, username, password, role_id} (o role: 'admin' / 'member', como antes). */
    public function create(Request $request): JsonResponse
    {
        $editor = $this->permission($request, 'equipo');
        $body = $this->body($request);
        $user = UserService::create(
            (int) $editor['business_id'],
            $this->str($request, 'name'),
            $this->str($request, 'username'),
            (string) ($body['password'] ?? ''),
            $body['role_id'] ?? $this->str($request, 'role', 'member'),
            $editor,
        );
        return $this->json(['user' => Auth::publicUser($user)]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $editor = $this->permission($request, 'equipo');
        $user = UserService::update((int) $editor['business_id'], $editor, (int) $id, $this->body($request));
        return $this->json(['user' => Auth::publicUser($user)]);
    }

    /** DELETE /users/{id}: lo quita del negocio actual; su cuenta sigue existiendo. */
    public function remove(Request $request, string $id): JsonResponse
    {
        $editor = $this->permission($request, 'equipo');
        UserService::removeFromBusiness((int) $editor['business_id'], $editor, (int) $id);
        return $this->json(['removed' => true]);
    }
}
