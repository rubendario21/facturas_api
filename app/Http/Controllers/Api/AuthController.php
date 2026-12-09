<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\ApiException;
use App\Domain\Auth;
use App\Domain\BusinessService;
use App\Domain\Database;
use App\Domain\RoleService;
use App\Domain\SubscriptionService;
use App\Domain\UserService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AuthController extends ApiController
{
    private const MAX_ATTEMPTS = 5;
    private const LOCK_MINUTES = 15;
    /** Altas por hora desde una misma IP (los celulares pueden compartirla). */
    private const MAX_REGISTRATIONS = 20;
    /** Marca de las altas en login_attempts; '#' no vale en un usuario real. */
    private const REGISTER_KEY = '#registro';

    /** Estado del servidor; indica si falta crear el primer administrador. */
    public function status(): JsonResponse
    {
        $users = (int) Database::one('SELECT COUNT(*) AS n FROM users')['n'];
        return $this->json(['ok' => true, 'needs_setup' => $users === 0]);
    }

    /**
     * Alta inicial: crea el primer negocio y el superadministrador de la
     * plataforma. Solo funciona con el servidor vacío.
     */
    public function setup(Request $request): JsonResponse
    {
        $businessName = $this->str($request, 'business_name');
        $name = $this->str($request, 'name');
        $username = $this->str($request, 'username');
        $password = (string) ($this->body($request)['password'] ?? '');
        if ($businessName === '' || $name === '') {
            throw new ApiException(422, 'Indica el nombre del negocio y tu nombre.');
        }
        Auth::validateUsername($username);
        Auth::validatePassword($password);

        $ctx = Database::transaction(function () use ($businessName, $name, $username, $password) {
            // Bloqueo para que dos altas simultáneas no creen dos plataformas.
            Database::one('SELECT GET_LOCK(\'facturas_setup\', 10)');
            if ((int) Database::one('SELECT COUNT(*) AS n FROM users')['n'] > 0) {
                throw new ApiException(409, 'El servidor ya está configurado. Inicia sesión.');
            }
            Database::exec('INSERT INTO businesses (name) VALUES (?)', [$businessName]);
            $businessId = (int) Database::pdo()->lastInsertId();
            Database::exec('INSERT INTO issuer (business_id, name, rev) VALUES (?, ?, ?)',
                [$businessId, $businessName, Database::nextRev($businessId)]);
            Database::exec(
                'INSERT INTO users (name, username, password_hash, is_superadmin, last_business_id) VALUES (?, ?, ?, 1, ?)',
                [$name, $username, Auth::hashPassword($password), $businessId],
            );
            $userId = (int) Database::pdo()->lastInsertId();
            [$adminRoleId] = RoleService::createDefaults($businessId);
            Database::exec('INSERT INTO memberships (user_id, business_id, role_id) VALUES (?, ?, ?)',
                [$userId, $businessId, $adminRoleId]);
            // El negocio del dueño de la plataforma no paga suscripción.
            Database::exec('INSERT INTO subscriptions (business_id, exempt, activated_at) VALUES (?, 1, NOW())', [$businessId]);
            Database::one('SELECT RELEASE_LOCK(\'facturas_setup\')');
            return Auth::context(Database::one('SELECT * FROM users WHERE id = ?', [$userId]), $businessId);
        });
        return $this->json(Auth::session($ctx));
    }

    /**
     * "Crear cuenta": {business_name, name, username, password} →
     * negocio nuevo sin activar y sesión de su usuario, que debe pagar.
     */
    public function register(Request $request): JsonResponse
    {
        $password = $this->body($request)['password'] ?? '';
        [$user, $businessId] = self::createAccount((string) $request->ip(), $this->str($request, 'business_name'),
            $this->str($request, 'name'), $this->str($request, 'username'), is_string($password) ? $password : '');
        return $this->json(Auth::session(Auth::context($user, $businessId)), 201);
    }

    /** Alta con límite por conexión; la usan la API y el portal. Devuelve [cuenta, id negocio]. */
    public static function createAccount(string $ip, string $businessName, string $name, string $username, string $password): array
    {
        if (Database::one('SELECT id FROM users LIMIT 1') === null) {
            throw new ApiException(409, 'El servidor aún no está configurado.');
        }
        if (trim($businessName) === '' || trim($name) === '') {
            throw new ApiException(422, 'Indica el nombre del negocio y tu nombre.');
        }
        Auth::validateUsername($username);
        Auth::validatePassword($password);

        $recent = (int) Database::one('SELECT COUNT(*) AS n FROM login_attempts
            WHERE ip = ? AND username = ? AND created_at > NOW() - INTERVAL 60 MINUTE', [$ip, self::REGISTER_KEY])['n'];
        if ($recent >= self::MAX_REGISTRATIONS) {
            throw new ApiException(429, 'Se crearon demasiadas cuentas desde esta conexión. Inténtalo más tarde.');
        }
        Database::exec('INSERT INTO login_attempts (ip, username) VALUES (?, ?)', [$ip, self::REGISTER_KEY]);

        [$businessId, $userId] = BusinessService::register($businessName, $name, $username, $password);
        return [Database::one('SELECT * FROM users WHERE id = ?', [$userId]), $businessId];
    }

    /** {username, password, business_id?} → sesión en ese negocio (o el último usado). */
    public function login(Request $request): JsonResponse
    {
        $body = $this->body($request);
        $user = self::checkCredentials((string) $request->ip(), $this->str($request, 'username'),
            (string) ($body['password'] ?? ''));

        $requested = isset($body['business_id']) ? (int) $body['business_id'] : null;
        $ctx = Auth::defaultContext($user, $requested);
        if ($ctx === null) {
            throw new ApiException(403, $user['is_superadmin']
                ? 'No perteneces a ningún negocio activo. Entra al portal web (/admin/login?clasico=1) para crear uno o añadirte.'
                : 'No tienes acceso a ningún negocio activo. Habla con tu administrador.');
        }
        return $this->json(Auth::session($ctx));
    }

    /** Usuario y contraseña con límite de intentos; devuelve la cuenta. */
    public static function checkCredentials(string $ip, string $username, string $password): array
    {
        $attempts = (int) Database::one(
            'SELECT COUNT(*) AS n FROM login_attempts
             WHERE ip = ? AND username = ? AND created_at > NOW() - INTERVAL ? MINUTE',
            [$ip, $username, self::LOCK_MINUTES],
        )['n'];
        if ($attempts >= self::MAX_ATTEMPTS) {
            throw new ApiException(429, 'Demasiados intentos fallidos. Espera ' . self::LOCK_MINUTES . ' minutos.');
        }
        $user = Database::one('SELECT * FROM users WHERE username = ?', [$username]);
        if ($user === null || !password_verify($password, $user['password_hash'])) {
            Database::exec('INSERT INTO login_attempts (ip, username) VALUES (?, ?)', [$ip, $username]);
            throw new ApiException(401, 'Usuario o contraseña incorrectos.');
        }
        if (!$user['active']) {
            throw new ApiException(403, 'Tu usuario está desactivado. Habla con el administrador.');
        }
        Database::exec('DELETE FROM login_attempts WHERE ip = ? AND username = ?', [$ip, $username]);
        return $user;
    }

    public function refresh(Request $request): JsonResponse
    {
        return $this->json(Auth::session(Auth::userFromToken($this->str($request, 'refresh_token'), 'refresh')));
    }

    public function me(Request $request): JsonResponse
    {
        $ctx = $this->user($request);
        return $this->json([
            'user' => Auth::publicUser($ctx),
            'business' => ['id' => (int) $ctx['business_id'], 'name' => $ctx['business_name']],
            'businesses' => Auth::businessesOf((int) $ctx['id']),
            'subscription' => SubscriptionService::forUser($ctx),
        ]);
    }

    /** Negocios en los que el usuario puede trabajar. */
    public function businesses(Request $request): JsonResponse
    {
        $ctx = $this->user($request);
        return $this->json(['businesses' => Auth::businessesOf((int) $ctx['id'])]);
    }

    /** {business_id} → nueva sesión en otro negocio del mismo usuario. */
    public function switchBusiness(Request $request): JsonResponse
    {
        $ctx = $this->user($request);
        $user = Database::one('SELECT * FROM users WHERE id = ?', [$ctx['id']]);
        $target = Auth::context($user, (int) ($this->body($request)['business_id'] ?? 0));
        if ($target === null) {
            throw new ApiException(403, 'No tienes acceso a ese negocio.');
        }
        return $this->json(Auth::session($target));
    }

    /** Cambio de la propia contraseña; cierra las sesiones en otros dispositivos. */
    public function changePassword(Request $request): JsonResponse
    {
        $ctx = $this->user($request);
        $body = $this->body($request);
        $user = UserService::changeOwnPassword(
            (int) $ctx['id'],
            (string) ($body['current_password'] ?? ''),
            (string) ($body['new_password'] ?? ''),
        );
        return $this->json(Auth::session(Auth::context($user, (int) $ctx['business_id'])));
    }
}
