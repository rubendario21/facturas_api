<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Auth;
use App\Domain\BusinessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Negocios de la plataforma por API (solo el superadministrador). */
final class BusinessController extends ApiController
{
    public function list(Request $request): JsonResponse
    {
        $this->superadmin($request);
        return $this->json(['businesses' => array_map([self::class, 'out'], BusinessService::list())]);
    }

    /**
     * {name, include_me?: bool, admin?: {name, username, password}}
     * Crea un negocio para un cliente, con su primer administrador.
     */
    public function create(Request $request): JsonResponse
    {
        $ctx = $this->superadmin($request);
        $body = $this->body($request);
        $admin = is_array($body['admin'] ?? null) ? $body['admin'] : null;
        $business = BusinessService::create(
            $this->str($request, 'name'),
            $ctx,
            (bool) ($body['include_me'] ?? true),
            $admin,
        );
        return $this->json(['business' => self::out($business)]);
    }

    /** {name?, active?} */
    public function update(Request $request, string $id): JsonResponse
    {
        $this->superadmin($request);
        return $this->json(['business' => self::out(BusinessService::update((int) $id, $this->body($request)))]);
    }

    /** {username, role} — añade una cuenta existente al negocio. */
    public function addMember(Request $request, string $id): JsonResponse
    {
        $this->superadmin($request);
        $user = BusinessService::addMemberByUsername(
            (int) $id,
            $this->str($request, 'username'),
            $this->body($request)['role_id'] ?? $this->str($request, 'role', 'member'),
        );
        return $this->json(['user' => Auth::publicUser($user)]);
    }

    private static function out(array $b): array
    {
        return [
            'id' => (int) $b['id'],
            'name' => $b['name'],
            'active' => (bool) $b['active'],
            'members' => isset($b['members']) ? (int) $b['members'] : null,
            'invoices' => isset($b['invoices']) ? (int) $b['invoices'] : null,
        ];
    }
}
