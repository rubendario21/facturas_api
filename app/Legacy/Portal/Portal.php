<?php

declare(strict_types=1);

namespace App\Legacy\Portal;

use App\Domain\AccountStatement;
use App\Domain\ApiException;
use App\Domain\Auth;
use App\Domain\BusinessService;
use App\Http\Controllers\Api\AuthController;
use App\Domain\Database;
use App\Domain\Inventory;
use App\Domain\Permissions;
use App\Domain\Receipts\ReceiptReader;
use App\Domain\ReportService;
use App\Domain\RoleService;
use App\Domain\SubscriptionService;
use App\Domain\SyncService;
use App\Domain\UserService;

/**
 * Portal web (/admin): versión web de la app más la administración.
 *
 * - Cada persona ve las secciones que permite su rol en el negocio (permiso
 *   "Usar el portal web" para entrar; ver App\Permissions).
 * - Superadministrador: además los negocios de la plataforma, y puede entrar
 *   en cualquiera.
 *
 * Sesión con cookie HttpOnly, CSRF en todos los formularios y las mismas
 * reglas que la API (los cambios llegan a la app al sincronizar).
 */
final class Portal
{
    private const IDLE_MINUTES = 120;
    private const PAGE_SIZE = 50;

    /** Cuenta del usuario (fila de users). */
    private ?array $account = null;

    /** Contexto: cuenta + negocio actual + rol en él. Null si no hay negocio. */
    private ?array $user = null;
    private ?array $business = null;
    private ?array $issuer = null;
    private array $businesses = [];

    /** Estado de la suscripción del negocio actual (null sin negocio). */
    private ?array $subscription = null;

    public static function handle(string $method, string $path, string $root): void
    {
        View::$root = $root;
        header('Content-Type: text/html; charset=utf-8');
        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
        (new self())->dispatch($method, substr($path, strlen('/admin')) ?: '/');
    }

    private function dispatch(string $method, string $path): void
    {
        $this->startSession();
        if ($path === '/sesion') {
            $this->appSession($method);
        }
        if ($method === 'POST') {
            $this->checkCsrf();
        }
        if ($path === '/login') {
            if ($method !== 'POST' && !isset($_GET['clasico']) && !$this->loadUser()) {
                $this->toLogin();
            }
            $method === 'POST' ? $this->login() : $this->loginForm();
            return;
        }
        if ($path === '/crear-cuenta') {
            $method === 'POST' ? $this->register() : $this->registerForm();
            return;
        }
        if (!$this->loadUser()) {
            $query = (string) ($_SERVER['QUERY_STRING'] ?? '');
            $this->toLogin($method === 'GET' ? $path . ($query !== '' ? '?' . $query : '') : '/');
        }

        $uuid = '([0-9a-f-]{36})';
        // [método, ruta, acción, requisito]. Requisito: null (solo sesión),
        // 'super', 'negocio' (estar en un negocio) o un permiso del rol
        // (ver App\Permissions), que también exige estar en un negocio.
        $routes = [
            ['GET', '#^/$#', fn() => $this->redirect($this->user ? '/resumen' : '/negocios'), null],
            ['POST', '#^/salir$#', fn() => $this->logout(), null],
            ['GET', '#^/cuenta$#', fn() => $this->account(), null],
            ['POST', '#^/cuenta$#', fn() => $this->changePassword(), null],
            ['POST', '#^/negocio-actual$#', fn() => $this->switchBusiness(), null],
            // Pago de la suscripción: abierto aunque la cuenta esté inactiva.
            ['GET', '#^/suscripcion$#', fn() => $this->subscriptionPage(), null],
            ['GET', '#^/suscripcion/qr$#', fn() => $this->subscriptionQr(), null],
            ['POST', '#^/suscripcion/pagar$#', fn() => $this->paySubscription(), null],

            ['GET', '#^/resumen$#', fn() => $this->dashboard(), 'negocio'],
            ['GET', '#^/facturas$#', fn() => $this->invoices(), 'negocio'],
            ['GET', '#^/facturas/nueva$#', fn() => $this->invoiceForm(null), 'facturas'],
            ['POST', '#^/facturas/nueva$#', fn() => $this->saveInvoice(null), 'facturas'],
            ['GET', "#^/facturas/$uuid$#", fn($id) => $this->invoice($id), 'negocio'],
            ['GET', "#^/facturas/$uuid/editar$#", fn($id) => $this->invoiceForm($id), 'facturas'],
            ['POST', "#^/facturas/$uuid/editar$#", fn($id) => $this->saveInvoice($id), 'facturas'],
            ['GET', "#^/facturas/$uuid/imprimir$#", fn($id) => $this->printInvoice($id), 'negocio'],
            ['POST', "#^/facturas/$uuid/pagos$#", fn($id) => $this->addPayment($id), 'pagos'],
            ['POST', "#^/facturas/$uuid/anular$#", fn($id) => $this->voidInvoice($id), 'anular'],
            ['GET', '#^/clientes$#', fn() => $this->clients(), 'negocio'],
            ['GET', '#^/clientes/estado$#', fn() => $this->printStatement(), 'negocio'],
            ['GET', "#^/pagos/$uuid/recibo$#", fn($id) => $this->printReceipt($id), 'negocio'],
            ['POST', "#^/pagos/$uuid/anular$#", fn($id) => $this->voidPayment($id), 'anular'],

            ['GET', '#^/inventario$#', fn() => $this->inventory(), 'inventario'],
            ['GET', '#^/inventario/nuevo$#', fn() => $this->productForm(null), 'articulos'],
            ['POST', '#^/inventario/nuevo$#', fn() => $this->saveProduct(null), 'articulos'],
            ['GET', '#^/inventario/plantilla$#', fn() => $this->productTemplate(), 'articulos'],
            ['GET', '#^/inventario/importar$#', fn() => $this->importForm(), 'articulos'],
            ['POST', '#^/inventario/importar$#', fn() => $this->importProducts(), 'articulos'],
            ['GET', "#^/inventario/$uuid$#", fn($id) => $this->productForm($id), 'articulos'],
            ['POST', "#^/inventario/$uuid$#", fn($id) => $this->saveProduct($id), 'articulos'],
            ['GET', '#^/compras$#', fn() => $this->purchases(), 'negocio'],
            ['GET', '#^/compras/nueva$#', fn() => $this->purchaseForm(), 'compras'],
            ['POST', '#^/compras/nueva$#', fn() => $this->savePurchase(), 'compras'],
            ['GET', "#^/compras/$uuid$#", fn($id) => $this->purchase($id), 'negocio'],
            ['POST', "#^/compras/$uuid/anular$#", fn($id) => $this->voidPurchase($id), 'anular_compras'],

            ['GET', '#^/informes$#', fn() => $this->reports(), 'negocio'],
            ['GET', '#^/informes/([a-z-]+)$#', fn($key) => $this->report($key), 'negocio'],

            ['GET', '#^/equipo$#', fn() => $this->team(), 'equipo'],
            ['GET', '#^/equipo/nuevo$#', fn() => $this->userForm(null), 'equipo'],
            ['POST', '#^/equipo/nuevo$#', fn() => $this->createUser(), 'equipo'],
            ['GET', '#^/equipo/(\d+)$#', fn($id) => $this->userForm((int) $id), 'equipo'],
            ['POST', '#^/equipo/(\d+)$#', fn($id) => $this->updateUser((int) $id), 'equipo'],
            ['POST', '#^/equipo/(\d+)/quitar$#', fn($id) => $this->removeUser((int) $id), 'equipo'],
            ['GET', '#^/roles$#', fn() => $this->roles(), 'roles'],
            ['GET', '#^/roles/nuevo$#', fn() => $this->roleForm(null), 'roles'],
            ['POST', '#^/roles/nuevo$#', fn() => $this->saveRole(null), 'roles'],
            ['GET', '#^/roles/(\d+)$#', fn($id) => $this->roleForm((int) $id), 'roles'],
            ['POST', '#^/roles/(\d+)$#', fn($id) => $this->saveRole((int) $id), 'roles'],
            ['POST', '#^/roles/(\d+)/eliminar$#', fn($id) => $this->deleteRole((int) $id), 'roles'],
            ['GET', '#^/emisor$#', fn() => $this->issuerForm(), 'emisor'],
            ['POST', '#^/emisor$#', fn() => $this->saveIssuer(), 'emisor'],

            ['GET', '#^/negocios$#', fn() => $this->businessList(), 'super'],
            ['GET', '#^/negocios/nuevo$#', fn() => $this->businessForm(), 'super'],
            ['POST', '#^/negocios/nuevo$#', fn() => $this->createBusiness(), 'super'],
            ['GET', '#^/negocios/(\d+)$#', fn($id) => $this->businessEdit((int) $id), 'super'],
            ['POST', '#^/negocios/(\d+)$#', fn($id) => $this->updateBusiness((int) $id), 'super'],
            ['GET', '#^/negocios/(\d+)/copia$#', fn($id) => $this->downloadBusiness((int) $id), 'super'],
            ['POST', '#^/negocios/(\d+)/eliminar$#', fn($id) => $this->deleteBusiness((int) $id), 'super'],
            ['POST', '#^/negocios/(\d+)/miembros$#', fn($id) => $this->addMember((int) $id), 'super'],
            ['POST', '#^/negocios/(\d+)/miembros/(\d+)/quitar$#', fn($id, $uid) => $this->removeMember((int) $id, (int) $uid), 'super'],
        ];
        foreach ($routes as [$verb, $regex, $handler, $needs]) {
            if ($verb !== $method || !preg_match($regex, $path, $m)) {
                continue;
            }
            if ($needs === 'super' && !$this->account['is_superadmin']) {
                $this->forbidden();
            }
            if ($needs !== null && $needs !== 'super' && $this->user === null) {
                $this->redirect('/negocios');
            }
            // Cuenta inactiva (nueva sin pagar o vencida): solo queda el pago y,
            // con el comprobante en revisión, los datos del negocio.
            if ($needs !== null && $needs !== 'super' && $this->isBlocked()
                && !($needs === 'emisor' && $this->subscription['can_configure'])) {
                $this->redirect('/suscripcion');
            }
            if ($needs !== null && $needs !== 'super' && $needs !== 'negocio' && !$this->can($needs)) {
                $this->forbidden();
            }
            $handler(...array_slice($m, 1));
            return;
        }
        http_response_code(404);
        $this->page('error', 'Página no encontrada', ['message' => 'Esta página no existe.']);
    }

    /** ¿La cuenta del negocio actual está inactiva por la suscripción? */
    private function isBlocked(): bool
    {
        if ($this->user === null) {
            return false;
        }
        $this->subscription ??= SubscriptionService::forUser($this->user);
        return $this->subscription['blocked'];
    }

    /** Página única mientras la cuenta está inactiva: lleva al módulo de pago. */
    /**
     * "Mi suscripción": cualquier usuario del negocio ve el valor, escanea el
     * QR de pago (también si es PDF), adjunta el comprobante y lo envía. La IA
     * compara el valor del comprobante; si no puede verificarlo, el pago queda
     * adjunto para que lo apruebe el administrador del aplicativo.
     */
    private function subscriptionPage(): void
    {
        // El superadministrador no paga: gestiona las de todos en Plataforma.
        if ($this->account['is_superadmin']) {
            header('Location: ' . View::$root . '/app/plataforma/suscripciones');
            exit;
        }
        if ($this->user === null) {
            $this->redirect('/negocios');
        }
        $businessId = (int) $this->user['business_id'];
        $data = SubscriptionService::forBusiness($businessId);
        $data['subscription'] = SubscriptionService::forUser($this->user);
        unset($data['business']); // el layout usa $business (la fila del negocio)
        $this->page('subscription', 'Mi suscripción', $data + [
            'plan' => $_SESSION['sub_plan'] ?? 'monthly',
        ]);
    }

    private function subscriptionQr(): void
    {
        if ($this->user === null) {
            $this->redirect('/negocios');
        }
        $file = SubscriptionService::qrFile();
        if ($file === null) {
            http_response_code(404);
            exit;
        }
        [$path, $mime] = $file;
        header_remove('X-Frame-Options');
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, no-store');
        header('Content-Disposition: inline; filename="qr-pago.' . (str_contains($mime, 'pdf') ? 'pdf' : 'png') . '"');
        readfile($path);
        exit;
    }

    private function paySubscription(): void
    {
        if ($this->user === null) {
            $this->redirect('/negocios');
        }
        $plan = (string) ($_POST['plan'] ?? '');
        $_SESSION['sub_plan'] = $plan;
        $file = $_FILES['proof'] ?? null;
        if ($file === null || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $this->flash('error', ($file['error'] ?? null) === UPLOAD_ERR_INI_SIZE || ($file['error'] ?? null) === UPLOAD_ERR_FORM_SIZE
                ? 'El comprobante es demasiado grande (máximo 8 MB).'
                : 'Adjunta el comprobante del pago (obligatorio).');
            $this->redirect('/suscripcion');
        }
        $mime = (string) (mime_content_type($file['tmp_name']) ?: '');
        try {
            $payment = SubscriptionService::submitPayment($this->user, $plan, $file['tmp_name'], $mime,
                app(ReceiptReader::class));
        } catch (ApiException $e) {
            $this->flash('error', $e->getMessage());
            $this->redirect('/suscripcion');
        }
        $this->flash($payment['read_status'] === 'match' ? 'ok' : 'warn', SubscriptionService::paymentMessage($payment));
        // Cliente nuevo: mientras se revisa el pago, configura su negocio.
        $state = SubscriptionService::forUser($this->user);
        $this->redirect($state['onboarding_pending'] && $this->can('emisor') ? '/emisor' : '/suscripcion');
    }

    /** ¿Tiene el rol actual este permiso en el negocio actual? */
    private function can(string $permission): bool
    {
        return Auth::can($this->user, $permission);
    }

    private function forbidden(): never
    {
        http_response_code(403);
        $this->page('error', 'Sin permiso', ['message' => 'Tu usuario no tiene permiso para esta sección.']);
        exit;
    }

    // ---------------------------------------------------------------- sesión

    private function startSession(): void
    {
        $https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
        session_name('FACTURAS_PORTAL');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => View::url('/'),
            'httponly' => true,
            'secure' => $https,
            'samesite' => 'Lax',
        ]);
        session_start();
        $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    }

    private function checkCsrf(): void
    {
        if (!hash_equals($_SESSION['csrf'], (string) ($_POST['_csrf'] ?? ''))) {
            http_response_code(403);
            echo View::render('error', ['title' => 'Formulario caducado',
                'message' => 'El formulario caducó. Vuelve atrás, recarga la página e inténtalo de nuevo.'], 'bare');
            exit;
        }
    }

    /** Negocios en los que la cuenta puede usar el portal. */
    private static function portalBusinesses(array $account): array
    {
        if ($account['is_superadmin']) {
            return Database::all('SELECT id, name, active FROM businesses ORDER BY active DESC, name');
        }
        return Database::all(
            'SELECT b.id, b.name, b.active
             FROM memberships m JOIN businesses b ON b.id = m.business_id JOIN roles r ON r.id = m.role_id
             WHERE m.user_id = ? AND m.active = 1 AND b.active = 1 AND (r.is_admin = 1 OR FIND_IN_SET(\'web\', r.permissions))
             ORDER BY b.name',
            [$account['id']],
        );
    }

    /** Contexto en un negocio si la cuenta puede usarlo desde la web. */
    private static function portalContext(array $account, int $businessId): ?array
    {
        $ctx = Auth::context($account, $businessId);
        if ($ctx !== null && $ctx['web_access']) {
            return $ctx;
        }
        // El superadministrador gestiona cualquier negocio, aunque no sea miembro.
        if ($account['is_superadmin']) {
            $b = Database::one('SELECT id, name FROM businesses WHERE id = ?', [$businessId]);
            if ($b) {
                return array_merge($account, ['business_id' => (int) $b['id'], 'business_name' => $b['name']],
                    Auth::rolePart(null, 'Superadministrador', true, null));
            }
        }
        return null;
    }

    /** Carga la cuenta de la sesión y su negocio actual. */
    private function loadUser(): bool
    {
        $id = $_SESSION['uid'] ?? null;
        if ($id === null || (time() - ($_SESSION['last'] ?? 0)) > self::IDLE_MINUTES * 60) {
            return false;
        }
        $account = Database::one('SELECT * FROM users WHERE id = ?', [$id]);
        // Contraseña cambiada o cuenta desactivada: fuera.
        if ($account === null || !$account['active'] || (int) $account['token_version'] !== (int) ($_SESSION['ver'] ?? -1)) {
            $_SESSION = ['csrf' => $_SESSION['csrf']];
            return false;
        }
        $this->businesses = self::portalBusinesses($account);
        $ctx = isset($_SESSION['bid']) ? self::portalContext($account, (int) $_SESSION['bid']) : null;
        if ($ctx === null && $this->businesses !== []) {
            $ctx = self::portalContext($account, (int) $this->businesses[0]['id']);
        }
        if ($ctx === null && !$account['is_superadmin']) {
            // Le quitaron el acceso web o el negocio: se cierra su sesión.
            $_SESSION = ['csrf' => $_SESSION['csrf']];
            return false;
        }
        $_SESSION['last'] = time();
        $_SESSION['bid'] = $ctx['business_id'] ?? null;
        $this->account = $account;
        $this->user = $ctx;
        if ($ctx !== null) {
            $this->business = Database::one('SELECT * FROM businesses WHERE id = ?', [$ctx['business_id']]);
            $this->issuer = Database::one('SELECT * FROM issuer WHERE business_id = ?', [$ctx['business_id']]);
        }
        return true;
    }

    /** Lleva al login de /app, que al entrar vuelve a esta página del portal. */
    private function toLogin(string $back = '/'): never
    {
        header('Location: ' . View::$root . '/app/entrar?volver=' . rawurlencode($back));
        exit;
    }

    /**
     * /admin/sesion: el login de /app abre (POST) y cierra (DELETE) también la
     * sesión del portal. No lleva CSRF: exige el token de la API en la cabecera
     * Authorization, o el método DELETE, que otro sitio no puede enviar porque
     * /admin no responde a CORS.
     */
    private function appSession(string $method): never
    {
        $status = 405;
        if ($method === 'DELETE') {
            $_SESSION = [];
            session_destroy();
            $status = 204;
        } elseif ($method === 'POST') {
            // La sesión anterior, quizá de otra cuenta, no sigue abierta.
            $_SESSION = ['csrf' => bin2hex(random_bytes(32))];
            try {
                $user = Auth::requireUser(request()->bearerToken());
                $account = Database::one('SELECT * FROM users WHERE id = ?', [$user['id']]);
                $status = $this->open($account) ? 204 : 403;
            } catch (ApiException $e) {
                $status = $e->status;
            }
        }
        http_response_code($status);
        exit;
    }

    /** Login propio del portal: solo con ?clasico=1, por si /app no está disponible. */
    private function loginForm(?string $error = null, string $username = ''): void
    {
        if ($this->loadUser()) {
            $this->redirect('/');
        }
        echo View::render('login', ['error' => $error, 'username' => $username,
            'csrf' => $_SESSION['csrf'], 'title' => 'Iniciar sesión'], 'bare');
    }

    private function login(): void
    {
        $username = trim((string) ($_POST['username'] ?? ''));
        try {
            $account = AuthController::checkCredentials(
                $_SERVER['REMOTE_ADDR'] ?? '', $username, (string) ($_POST['password'] ?? ''));
        } catch (ApiException $e) {
            $this->loginForm($e->getMessage(), $username);
            return;
        }
        if (!$this->open($account)) {
            $this->loginForm('Tu usuario no tiene acceso web. Usa la app o pide a tu administrador que lo active.', $username);
            return;
        }
        $this->redirect('/');
    }

    /** Abre la sesión en el último negocio que usó, si puede; false si no tiene acceso web. */
    private function open(array $account): bool
    {
        $businesses = self::portalBusinesses($account);
        if ($businesses === [] && !$account['is_superadmin']) {
            return false;
        }
        $last = (int) ($account['last_business_id'] ?? 0);
        $this->enter($account, in_array($last, array_map('intval', array_column($businesses, 'id')), true)
            ? $last : ($businesses[0]['id'] ?? null));
        return true;
    }

    /** Abre la sesión de la cuenta en un negocio. */
    private function enter(array $account, mixed $businessId): void
    {
        session_regenerate_id(true);
        $_SESSION['uid'] = (int) $account['id'];
        $_SESSION['ver'] = (int) $account['token_version'];
        $_SESSION['last'] = time();
        $_SESSION['bid'] = $businessId;
    }

    private function registerForm(?string $error = null, array $values = []): void
    {
        if ($this->loadUser()) {
            $this->redirect('/');
        }
        echo View::render('register', ['error' => $error, 'values' => $values,
            'offers' => SubscriptionService::newClientOffers(),
            'csrf' => $_SESSION['csrf'], 'title' => 'Crear cuenta'], 'bare');
    }

    /** "Crear cuenta": negocio nuevo y su usuario, que pasa a pagar la suscripción. */
    private function register(): void
    {
        $post = fn(string $key) => is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
        $values = ['business_name' => trim($post('business_name')), 'name' => trim($post('name')),
            'username' => trim($post('username'))];
        try {
            if ($post('password') !== $post('password2')) {
                throw new ApiException(422, 'Las contraseñas no coinciden.');
            }
            [$account, $businessId] = AuthController::createAccount($_SERVER['REMOTE_ADDR'] ?? '',
                $values['business_name'], $values['name'], $values['username'], $post('password'));
        } catch (ApiException $e) {
            $this->registerForm($e->getMessage(), $values);
            return;
        }
        $this->enter($account, $businessId);
        $this->flash('ok', 'Cuenta creada. Paga la suscripción y adjunta el comprobante para continuar.');
        $this->redirect('/suscripcion');
    }

    private function logout(): void
    {
        $_SESSION = [];
        session_destroy();
        $this->toLogin();
    }

    private function switchBusiness(): void
    {
        $id = (int) ($_POST['business_id'] ?? 0);
        if (self::portalContext($this->account, $id) === null) {
            $this->forbidden();
        }
        $_SESSION['bid'] = $id;
        Database::exec('UPDATE users SET last_business_id = ? WHERE id = ?', [$id, $this->account['id']]);
        $this->redirect('/resumen');
    }

    // --------------------------------------------------------------- resumen

    private function dashboard(): void
    {
        $invoices = $this->loadInvoices();
        $today = date('Y-m-d');
        $open = array_filter($invoices, fn($i) => !$i['paid'] && !$i['voided']);
        $overdue = array_filter($open, fn($i) => $i['overdue']);
        usort($overdue, fn($a, $b) => strcmp($a['due_date'], $b['due_date']));

        $collected = (float) Database::one(
            'SELECT COALESCE(SUM(amount), 0) AS t FROM payments
             WHERE business_id = ? AND deleted_at IS NULL AND voided_at IS NULL AND date >= ? AND date <= ?',
            [$this->user['business_id'], date('Y-m-01'), $today],
        )['t'];
        $recentPayments = Database::all(
            'SELECT p.*, i.client_name, i.number FROM payments p JOIN invoices i ON i.id = p.invoice_id
             WHERE p.business_id = ? AND p.deleted_at IS NULL AND p.voided_at IS NULL
             ORDER BY p.date DESC, p.created_at DESC LIMIT 8',
            [$this->user['business_id']],
        );
        $this->page('dashboard', 'Resumen', [
            'receivable' => array_sum(array_column($open, 'balance')),
            'overdueTotal' => array_sum(array_column($overdue, 'balance')),
            'openCount' => count($open),
            'overdueCount' => count($overdue),
            'collected' => $collected,
            'overdue' => array_slice($overdue, 0, 8),
            'recentPayments' => $recentPayments,
            'issuerReady' => $this->issuerReady(),
        ]);
    }

    private function issuerReady(): bool
    {
        return $this->issuer && $this->issuer['name'] !== '' && $this->issuer['tax_id'] !== '';
    }

    // -------------------------------------------------------------- informes

    private function reports(): void
    {
        $reports = ReportService::available($this->user);
        if ($reports === []) {
            $this->forbidden();
        }
        $this->page('reports', 'Informes', ['reports' => $reports]);
    }

    private function report(string $key): void
    {
        try {
            ReportService::assertAllowed($this->user, $key);
        } catch (ApiException $e) {
            if ($e->status === 403) {
                $this->forbidden();
            }
            http_response_code(404);
            $this->page('error', 'Informe no encontrado', ['message' => $e->getMessage()]);
            return;
        }
        $error = null;
        try {
            [$from, $to] = ReportService::period($_GET['desde'] ?? null, $_GET['hasta'] ?? null);
        } catch (ApiException $e) {
            $error = $e->getMessage();
            [$from, $to] = ReportService::period(null, null);
        }
        $report = ReportService::build((int) $this->user['business_id'], $key, $from, $to);
        $this->page('report', $report['title'], ['report' => $report, 'error' => $error]);
    }

    // -------------------------------------------------------------- facturas

    private function invoices(): void
    {
        $status = (string) ($_GET['estado'] ?? 'todas');
        $q = trim((string) ($_GET['q'] ?? ''));
        $filtered = array_values(array_filter($this->loadInvoices($q), fn($i) => match ($status) {
            'por-cobrar' => !$i['paid'] && !$i['voided'],
            'vencidas' => $i['overdue'],
            'pagadas' => $i['paid'],
            'anuladas' => $i['voided'],
            default => true,
        }));
        $pages = max(1, (int) ceil(count($filtered) / self::PAGE_SIZE));
        $page = min(max(1, (int) ($_GET['pagina'] ?? 1)), $pages);
        $this->page('invoices', 'Facturas', [
            'invoices' => array_slice($filtered, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE),
            'total' => count($filtered),
            'status' => $status,
            'q' => $q,
            'page' => $page,
            'pages' => $pages,
            'issuerReady' => $this->issuerReady(),
        ]);
    }

    private function findInvoice(string $id): array
    {
        $row = Database::one(
            'SELECT * FROM invoices WHERE id = ? AND business_id = ? AND deleted_at IS NULL',
            [$id, $this->user['business_id']],
        );
        if ($row === null) {
            http_response_code(404);
            $this->page('error', 'Factura no encontrada', ['message' => 'La factura no existe o fue eliminada.']);
            exit;
        }
        return $row;
    }

    private function invoicePayments(string $id): array
    {
        return Database::all(
            'SELECT p.*, u.name AS created_by_name, v.name AS voided_by_name
             FROM payments p
             LEFT JOIN users u ON u.id = p.created_by
             LEFT JOIN users v ON v.id = p.voided_by
             WHERE p.invoice_id = ? AND p.deleted_at IS NULL ORDER BY p.date, p.created_at',
            [$id],
        );
    }

    private function invoice(string $id): void
    {
        $row = $this->findInvoice($id);
        $payments = $this->invoicePayments($id);
        $creator = $row['created_by'] ? Database::one('SELECT name FROM users WHERE id = ?', [$row['created_by']]) : null;
        $voider = $row['voided_by'] ? Database::one('SELECT name FROM users WHERE id = ?', [$row['voided_by']]) : null;
        $summary = self::summarize($row, $payments);
        $this->page('invoice', 'Factura ' . $row['number'], [
            'invoice' => $summary,
            'items' => json_decode($row['items'], true) ?: [],
            'payments' => $payments,
            'creator' => $creator['name'] ?? null,
            'voider' => $voider['name'] ?? null,
            'canVoid' => $this->can('anular'),
            'canPay' => $this->can('pagos'),
            'canEdit' => $this->can('facturas'),
            'paymentError' => $_SESSION['payment_error'] ?? null,
            'paymentValues' => $_SESSION['payment_values'] ?? null,
            'methods' => ['Efectivo', 'Transferencia', 'Tarjeta', 'Otro'],
        ]);
        unset($_SESSION['payment_error'], $_SESSION['payment_values']);
    }

    private function invoiceForm(?string $id, ?string $error = null, ?array $values = null): void
    {
        $row = $id ? $this->findInvoice($id) : null;
        if ($row && $row['voided_at'] !== null) {
            $this->flash('error', 'La factura está anulada y no se puede modificar.');
            $this->redirect("/facturas/$id");
        }
        $activePayments = $row ? array_filter($this->invoicePayments($id), fn($p) => $p['voided_at'] === null) : [];
        if ($row && ($row['paid'] || $activePayments)) {
            $this->flash('error', 'La factura tiene pagos registrados y ya no se puede modificar.');
            $this->redirect("/facturas/$id");
        }
        if (!$row && !$this->issuerReady()) {
            $this->flash('error', $this->can('emisor')
                ? 'Completa primero los datos del emisor: nombre e identificación fiscal.'
                : 'Un administrador debe completar antes los datos del emisor.');
            $this->redirect($this->can('emisor') ? '/emisor' : '/facturas');
        }
        if ($values === null) {
            $values = $row ? $row + ['items_list' => json_decode($row['items'], true) ?: []] : [
                'issue_date' => date('Y-m-d'),
                'due_date' => date('Y-m-d', strtotime('+30 days')),
                'tax_rate' => (float) ($this->issuer['default_tax_rate'] ?? 19),
                'items_list' => [['description' => '', 'quantity' => 1, 'unit_price' => '']],
            ];
        }
        $this->page('invoice_form', $row ? 'Editar ' . $row['number'] : 'Nueva factura', [
            'invoiceRow' => $row, 'values' => $values, 'error' => $error,
            'products' => $this->saleProducts($row),
        ]);
    }

    /**
     * Artículos que se pueden facturar, con lo disponible para esta factura:
     * su stock más lo que ya tiene reservado la factura que se edita.
     */
    private function saleProducts(?array $invoiceRow): array
    {
        $reserved = $invoiceRow && $invoiceRow['voided_at'] === null
            ? Inventory::quantities(json_decode($invoiceRow['items'], true) ?: []) : [];
        $out = [];
        foreach (Inventory::products((int) $this->user['business_id']) as $p) {
            if (!$p['active'] && !isset($reserved[$p['id']])) {
                continue;
            }
            $out[] = ['id' => $p['id'], 'code' => $p['code'], 'name' => $p['name'], 'unit' => $p['unit'],
                'price' => $p['price'], 'available' => round($p['stock'] + ($reserved[$p['id']] ?? 0), 3)];
        }
        return $out;
    }

    private function saveInvoice(?string $id): void
    {
        $num = [self::class, 'decimal'];
        $items = [];
        foreach ((array) ($_POST['items'] ?? []) as $it) {
            $desc = trim((string) ($it['description'] ?? ''));
            if ($desc === '' && trim((string) ($it['unit_price'] ?? '')) === '') {
                continue;  // fila vacía
            }
            $line = ['description' => $desc, 'quantity' => $num($it['quantity'] ?? ''), 'unit_price' => $num($it['unit_price'] ?? '')];
            if (preg_match('/^[0-9a-f-]{36}$/', (string) ($it['product_id'] ?? ''))) {
                $line['product_id'] = (string) $it['product_id'];
            }
            $items[] = $line;
        }
        // En la web siempre se sabe el stock: no se vende más de lo que hay.
        $stockError = $this->stockError($id ? $this->findInvoice($id) : null, $items);
        if ($stockError !== null) {
            $this->invoiceForm($id, $stockError, $_POST + ['items_list' => $items ?: [['description' => '', 'quantity' => 1, 'unit_price' => '']]]);
            return;
        }
        $data = [
            'id' => $id ?? self::uuid(),
            'issue_date' => (string) ($_POST['issue_date'] ?? ''),
            'due_date' => (string) ($_POST['due_date'] ?? ''),
            'client_name' => (string) ($_POST['client_name'] ?? ''),
            'client_tax_id' => (string) ($_POST['client_tax_id'] ?? ''),
            'client_address' => (string) ($_POST['client_address'] ?? ''),
            'client_email' => (string) ($_POST['client_email'] ?? ''),
            'tax_rate' => $num($_POST['tax_rate'] ?? ''),
            'notes' => (string) ($_POST['notes'] ?? ''),
            'items' => $items,
        ];
        $result = $this->push('invoice_upsert', $data);
        if ($result['status'] !== 'ok') {
            $this->invoiceForm($id, $result['message'], $data + ['items_list' => $items ?: [['description' => '', 'quantity' => 1, 'unit_price' => '']]]);
            return;
        }
        $number = $result['invoice']['number'];
        $this->flash('ok', $id ? "Factura $number guardada." : "Factura $number creada.");
        $this->redirect('/facturas/' . $data['id']);
    }

    /** Mensaje si algún artículo pide más de lo disponible; null si alcanza. */
    private function stockError(?array $invoiceRow, array $items): ?string
    {
        $wanted = Inventory::quantities(array_filter($items, fn($i) => is_numeric($i['quantity'])));
        if ($wanted === []) {
            return null;
        }
        $available = array_column($this->saleProducts($invoiceRow), null, 'id');
        foreach ($wanted as $productId => $qty) {
            $p = $available[$productId] ?? null;
            if ($p === null) {
                return 'Uno de los artículos ya no existe en el inventario. Elígelo de nuevo.';
            }
            if ($qty > $p['available'] + 0.0005) {
                return $p['available'] <= 0
                    ? "«{$p['name']}» no tiene stock. Registra una compra antes de venderlo."
                    : "Stock insuficiente de «{$p['name']}»: hay " . View::qty($p['available']) . " {$p['unit']} y pides " . View::qty($qty) . '.';
            }
        }
        return null;
    }

    private function addPayment(string $invoiceId): void
    {
        $data = [
            'id' => self::uuid(),
            'invoice_id' => $invoiceId,
            'amount' => self::decimal($_POST['amount'] ?? ''),
            'date' => (string) ($_POST['date'] ?? ''),
            'method' => (string) ($_POST['method'] ?? ''),
            'note' => (string) ($_POST['note'] ?? ''),
        ];
        $result = $this->push('payment_add', $data);
        if ($result['status'] !== 'ok') {
            $_SESSION['payment_error'] = $result['message'];
            $_SESSION['payment_values'] = $_POST;
        } else {
            $p = $result['payment'];
            $this->flash('ok', ($result['invoice']['paid'] ?? false)
                ? "Pago registrado con el recibo {$p['receipt_number']}. La factura queda pagada."
                : "Abono registrado con el recibo {$p['receipt_number']}.");
            $_SESSION['last_receipt'] = $p['id'];
        }
        $this->redirect("/facturas/$invoiceId");
    }

    /** Anula la factura y todos sus pagos (quedan en el historial con el motivo). */
    private function voidInvoice(string $id): void
    {
        $result = $this->push('invoice_void', ['id' => $id, 'reason' => (string) ($_POST['reason'] ?? '')]);
        $this->flash($result['status'] === 'ok' ? 'ok' : 'error', $result['status'] === 'ok'
            ? 'Factura anulada junto con sus pagos. La app lo verá al sincronizar.'
            : $result['message']);
        $this->redirect("/facturas/$id");
    }

    /** Anula un pago: deja de contar y el saldo de la factura vuelve a subir. */
    private function voidPayment(string $id): void
    {
        $result = $this->push('payment_void', ['id' => $id, 'reason' => (string) ($_POST['reason'] ?? '')]);
        $invoiceId = $result['payment']['invoice_id'] ?? ($_POST['invoice_id'] ?? null);
        $this->flash($result['status'] === 'ok' ? 'ok' : 'error', $result['status'] === 'ok'
            ? 'Pago anulado. El saldo de la factura se actualizó.'
            : $result['message']);
        $this->redirect($invoiceId && preg_match('/^[0-9a-f-]{36}$/', (string) $invoiceId) ? "/facturas/$invoiceId" : '/facturas');
    }

    /** Factura lista para imprimir o guardar como PDF desde el navegador. */
    private function printInvoice(string $id): void
    {
        $row = $this->findInvoice($id);
        echo View::render('print_invoice', [
            'title' => 'Factura ' . $row['number'],
            'invoice' => self::summarize($row, $this->invoicePayments($id)),
            'items' => json_decode($row['items'], true) ?: [],
            'issuerRow' => $this->issuer,
            'currency' => $this->issuer['currency'] ?? '$',
        ], 'print');
    }

    /** Recibo de un pago, listo para imprimir o guardar como PDF. */
    private function printReceipt(string $paymentId): void
    {
        $p = Database::one(
            'SELECT * FROM payments WHERE id = ? AND business_id = ? AND deleted_at IS NULL',
            [$paymentId, $this->user['business_id']],
        );
        if ($p === null) {
            http_response_code(404);
            $this->page('error', 'Recibo no encontrado', ['message' => 'El pago no existe o fue eliminado.']);
            return;
        }
        $row = $this->findInvoice($p['invoice_id']);
        $payments = $this->invoicePayments($p['invoice_id']);
        // Pagos anteriores a este (por fecha y orden de registro), como en la app.
        $previous = 0;
        foreach ($payments as $other) {
            if ($other['id'] === $p['id']) {
                break;
            }
            if ($other['voided_at'] === null) {
                $previous += (int) round($other['amount'] * 100);
            }
        }
        echo View::render('print_receipt', [
            'title' => 'Recibo ' . $p['receipt_number'],
            'payment' => $p,
            'invoice' => self::summarize($row, $payments),
            'previous' => $previous / 100,
            'issuerRow' => $this->issuer,
            'currency' => $this->issuer['currency'] ?? '$',
        ], 'print');
    }

    // ------------------------------------------------------- estados de cuenta

    /** Buscador de clientes para sacar su estado de cuenta. */
    private function clients(): void
    {
        $q = trim((string) ($_GET['q'] ?? ''));
        $this->page('clients', 'Estados de cuenta', [
            'clients' => AccountStatement::clients((int) $this->user['business_id'], $q),
            'q' => $q,
        ]);
    }

    /** Estado de cuenta de un cliente, listo para imprimir o guardar como PDF. */
    private function printStatement(): void
    {
        $key = (string) ($_GET['c'] ?? '');
        $statement = $key === '' ? null : AccountStatement::forClient((int) $this->user['business_id'], $key);
        if ($statement === null) {
            http_response_code(404);
            $this->page('error', 'Cliente no encontrado', ['message' => 'No hay facturas vigentes de ese cliente.']);
            return;
        }
        echo View::render('print_statement', [
            'title' => 'Estado de cuenta ' . $statement['client']['name'],
            'statement' => $statement,
            'issuerRow' => $this->issuer,
            'currency' => $this->issuer['currency'] ?? '$',
        ], 'print');
    }

    // ------------------------------------------------------------ inventario

    private function inventory(): void
    {
        $q = trim((string) ($_GET['q'] ?? ''));
        $products = Inventory::products((int) $this->user['business_id']);
        if ($q !== '') {
            $products = array_values(array_filter($products, fn($p) => self::matches($q, $p['name'] . ' ' . $p['code'])));
        }
        $this->page('inventory', 'Inventario', [
            'products' => $products,
            'q' => $q,
            'globalFactor' => Inventory::globalFactor((int) $this->user['business_id']),
        ]);
    }

    private function productForm(?string $id, ?string $error = null, ?array $values = null): void
    {
        $product = null;
        if ($id !== null) {
            $row = Database::one('SELECT * FROM products WHERE id = ? AND business_id = ?', [$id, $this->user['business_id']]);
            if ($row === null) {
                http_response_code(404);
                $this->page('error', 'Artículo no encontrado', ['message' => 'Ese artículo no existe en este negocio.']);
                return;
            }
            $product = Inventory::productOut($row, Inventory::globalFactor((int) $this->user['business_id']));
        }
        $this->page('product_form', $product ? $product['name'] : 'Nuevo artículo', [
            'product' => $product,
            'error' => $error,
            'values' => $values ?? ($product ?? ['name' => '', 'unit' => Inventory::DEFAULT_UNIT, 'factor' => null,
                'active' => true, 'code' => '', 'code_auto' => true, 'auto_code' => Inventory::randomCode()]),
            'globalFactor' => Inventory::globalFactor((int) $this->user['business_id']),
            'history' => $product ? Database::all(
                'SELECT p.id, p.number, p.date, p.supplier, p.voided_at, pi.quantity, pi.unit_cost
                 FROM purchase_items pi JOIN purchases p ON p.id = pi.purchase_id
                 WHERE pi.product_id = ? AND p.business_id = ? ORDER BY p.date DESC, p.created_at DESC LIMIT 10',
                [$product['id'], $this->user['business_id']]) : [],
        ]);
    }

    private function saveProduct(?string $id): void
    {
        $data = [
            'id' => $id ?? self::uuid(),
            'code' => strtoupper(trim((string) ($_POST['code'] ?? ''))),
            'name' => (string) ($_POST['name'] ?? ''),
            'unit' => (string) ($_POST['unit'] ?? ''),
            'factor' => trim((string) ($_POST['factor'] ?? '')) === '' ? null : self::decimal($_POST['factor']),
            'active' => $id === null || isset($_POST['active']),
        ];
        if ($id === null) {
            // Marcada: el código propuesto (o uno aleatorio si se ocupó). Desmarcada: el escrito, o error.
            $data['code_auto'] = isset($_POST['code_auto']);
            if ($data['code_auto']) {
                $data['code'] = (string) ($_POST['auto_code'] ?? '');
            }
        }
        $result = $this->push('product_upsert', $data);
        if ($result['status'] !== 'ok') {
            $this->productForm($id, $result['message'], $data + ['auto_code' => (string) ($_POST['auto_code'] ?? '')]);
            return;
        }
        $p = $result['product'];
        $this->flash('ok', $id ? "Artículo «{$p['name']}» guardado." : "Artículo «{$p['name']}» creado con el código {$p['code']}. Su stock sube al registrar una compra.");
        $this->redirect('/inventario');
    }

    /** Plantilla de Excel vacía para crear artículos en lote. */
    private function productTemplate(): void
    {
        [$fileName, $content] = ProductImport::template(Inventory::globalFactor((int) $this->user['business_id']));
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $fileName . '"');
        header('Content-Length: ' . strlen($content));
        header('Cache-Control: private, no-store');
        echo $content;
    }

    private function importForm(?string $error = null, ?array $result = null): void
    {
        $this->page('product_import', 'Importar artículos', [
            'error' => $error,
            'result' => $result,
            'globalFactor' => Inventory::globalFactor((int) $this->user['business_id']),
        ]);
    }

    /**
     * Crea los artículos de la plantilla rellena, fila por fila con el mismo
     * cambio que el formulario. Las filas válidas se crean aunque otras fallen;
     * se muestra cuáles fallaron y por qué.
     */
    private function importProducts(): void
    {
        $file = $_FILES['file'] ?? null;
        $status = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($status === UPLOAD_ERR_NO_FILE) {
            $this->importForm('Elige el archivo de la plantilla rellena.');
            return;
        }
        if ($status !== UPLOAD_ERR_OK || $file['size'] > ProductImport::MAX_BYTES) {
            $this->importForm('No se pudo subir el archivo. Debe pesar menos de 2 MB.');
            return;
        }
        try {
            $rows = ProductImport::rows((string) file_get_contents($file['tmp_name']), (string) $file['name']);
        } catch (ApiException $e) {
            $this->importForm($e->getMessage());
            return;
        }
        // Nombres que ya existen: subir dos veces el mismo archivo no duplica artículos.
        $names = [];
        foreach (Inventory::products((int) $this->user['business_id']) as $p) {
            $names[mb_strtolower($p['name'])] = $p['code'];
        }
        $created = [];
        $failed = [];
        foreach ($rows as $row) {
            $key = mb_strtolower($row['name']);
            if ($row['name'] !== '' && isset($names[$key])) {
                $failed[] = $row + ['message' => "Ya existe un artículo con este nombre (código {$names[$key]})."];
                continue;
            }
            $result = $this->push('product_upsert', ['id' => self::uuid()] + ProductImport::change($row));
            if ($result['status'] !== 'ok') {
                $failed[] = $row + ['message' => $result['message']];
                continue;
            }
            $created[] = $result['product'];
            $names[$key] = $result['product']['code'];
        }
        $this->importForm(null, ['created' => $created, 'failed' => $failed, 'file' => (string) $file['name']]);
    }

    // --------------------------------------------------------------- compras

    private function canSeePurchases(): bool
    {
        return $this->can('compras') || $this->can('anular_compras');
    }

    private function purchases(): void
    {
        if (!$this->canSeePurchases()) {
            $this->forbidden();
        }
        $q = trim((string) ($_GET['q'] ?? ''));
        $rows = Database::all('SELECT * FROM purchases WHERE business_id = ? ORDER BY date DESC, created_at DESC',
            [$this->user['business_id']]);
        if ($q !== '') {
            $rows = array_values(array_filter($rows, fn($r) => self::matches($q, "{$r['number']} {$r['supplier']} {$r['document']}")));
        }
        $this->page('purchases', 'Compras', ['purchases' => Inventory::purchasesOut($rows), 'q' => $q]);
    }

    private function purchaseForm(?string $error = null, ?array $values = null): void
    {
        $products = array_map(fn($p) => ['id' => $p['id'], 'code' => $p['code'], 'name' => $p['name'], 'unit' => $p['unit'],
            'cost' => $p['last_cost'], 'stock' => $p['stock']], Inventory::products((int) $this->user['business_id'], true));
        $this->page('purchase_form', 'Nueva compra', [
            'error' => $error,
            'values' => $values ?? ['date' => date('Y-m-d'), 'supplier' => '', 'document' => '', 'notes' => '',
                'items_list' => [['product_id' => '', 'description' => '', 'quantity' => 1, 'unit_cost' => '']]],
            'products' => $products,
        ]);
    }

    private function savePurchase(): void
    {
        $items = [];
        foreach ((array) ($_POST['items'] ?? []) as $it) {
            $productId = (string) ($it['product_id'] ?? '');
            if ($productId === '' && trim((string) ($it['description'] ?? '')) === '' && trim((string) ($it['unit_cost'] ?? '')) === '') {
                continue;  // fila vacía
            }
            $items[] = ['product_id' => $productId, 'description' => (string) ($it['description'] ?? ''),
                'quantity' => self::decimal($it['quantity'] ?? ''), 'unit_cost' => self::decimal($it['unit_cost'] ?? '')];
        }
        $values = $_POST + ['items_list' => $items ?: [['product_id' => '', 'description' => '', 'quantity' => 1, 'unit_cost' => '']]];
        if (array_filter($items, fn($i) => $i['product_id'] === '')) {
            $this->purchaseForm('Elige cada artículo de la lista del inventario. Si es nuevo, créalo primero en Inventario.', $values);
            return;
        }
        $result = $this->push('purchase_add', [
            'id' => self::uuid(),
            'date' => (string) ($_POST['date'] ?? ''),
            'supplier' => (string) ($_POST['supplier'] ?? ''),
            'document' => (string) ($_POST['document'] ?? ''),
            'notes' => (string) ($_POST['notes'] ?? ''),
            'items' => array_map(fn($i) => ['product_id' => $i['product_id'], 'quantity' => $i['quantity'], 'unit_cost' => $i['unit_cost']], $items),
        ]);
        if ($result['status'] !== 'ok') {
            $this->purchaseForm($result['message'], $values);
            return;
        }
        $this->flash('ok', "Compra {$result['purchase']['number']} registrada. El stock y el costo de sus artículos ya están actualizados.");
        $this->redirect('/compras/' . $result['purchase']['id']);
    }

    private function purchase(string $id): void
    {
        if (!$this->canSeePurchases()) {
            $this->forbidden();
        }
        $row = Database::one('SELECT * FROM purchases WHERE id = ? AND business_id = ?', [$id, $this->user['business_id']]);
        if ($row === null) {
            http_response_code(404);
            $this->page('error', 'Compra no encontrada', ['message' => 'La compra no existe.']);
            return;
        }
        $names = array_column(Database::all('SELECT id, code, name, unit FROM products WHERE business_id = ?',
            [$this->user['business_id']]), null, 'id');
        $people = fn($uid) => $uid ? (Database::one('SELECT name FROM users WHERE id = ?', [$uid])['name'] ?? null) : null;
        $this->page('purchase', 'Compra ' . $row['number'], [
            'purchase' => Inventory::purchaseOut($row),
            'names' => $names,
            'creator' => $people($row['created_by']),
            'voider' => $people($row['voided_by']),
            'canVoidPurchase' => $this->can('anular_compras'),
        ]);
    }

    private function voidPurchase(string $id): void
    {
        $result = $this->push('purchase_void', ['id' => $id, 'reason' => (string) ($_POST['reason'] ?? '')]);
        $this->flash($result['status'] === 'ok' ? 'ok' : 'error', $result['status'] === 'ok'
            ? 'Compra anulada: su cantidad salió del stock y el costo volvió al de la compra anterior.'
            : $result['message']);
        $this->redirect("/compras/$id");
    }

    /** Búsqueda simple: todas las palabras, sin mayúsculas ni tildes, en cualquier orden. */
    private static function matches(string $q, string $text): bool
    {
        $norm = fn(string $s) => strtr(mb_strtolower($s), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
        $text = $norm($text);
        foreach (preg_split('/\s+/u', $norm($q), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            if (!str_contains($text, $word)) {
                return false;
            }
        }
        return true;
    }

    // ---------------------------------------------------------------- equipo

    private function team(): void
    {
        $this->page('team', 'Equipo', ['users' => UserService::list((int) $this->user['business_id'])]);
    }

    private function userForm(?int $id, ?string $error = null, ?array $values = null): void
    {
        $member = null;
        if ($id !== null) {
            try {
                $member = UserService::find((int) $this->user['business_id'], $id);
            } catch (ApiException) {
                http_response_code(404);
                $this->page('error', 'Usuario no encontrado', ['message' => 'Ese usuario no existe en este negocio.']);
                return;
            }
        }
        $isSelf = $member && (int) $member['id'] === (int) $this->account['id'];
        $businessId = (int) $this->user['business_id'];
        $manageAdmins = $this->user['role'] === 'admin' || $this->account['is_superadmin'];
        $this->page('user_form', $member ? 'Editar usuario' : 'Nuevo usuario', [
            'member' => $member,
            'error' => $error,
            'values' => $values ?? ($member ?? ['name' => '', 'username' => '', 'active' => 1,
                'role_id' => RoleService::resolve($businessId, 'member')]),
            'roles' => RoleService::list($businessId),
            // Solo un administrador asigna el rol Administrador; nadie cambia el suyo.
            'manageAdmins' => $manageAdmins,
            'roleLocked' => ($isSelf && !$this->account['is_superadmin'])
                || ($member && $member['role'] === 'admin' && !$manageAdmins),
            'isSelf' => $isSelf,
            // Cuentas compartidas con otros negocios: nombre y contraseña solo
            // los cambia el superadministrador (o la propia persona).
            'accountLocked' => $member && !$isSelf && !$this->account['is_superadmin']
                && ((int) $member['business_count'] > 1 || $member['is_superadmin']),
        ]);
    }

    private function createUser(): void
    {
        try {
            $user = UserService::create(
                (int) $this->user['business_id'],
                (string) ($_POST['name'] ?? ''),
                (string) ($_POST['username'] ?? ''),
                (string) ($_POST['password'] ?? ''),
                (string) ($_POST['role_id'] ?? ''),
                $this->user,
            );
            $this->flash('ok', "Usuario {$user['username']} creado. Ya puede iniciar sesión en la app"
                . ($user['web_access'] ? ' y en la web.' : '.'));
            $this->redirect('/equipo');
        } catch (ApiException $e) {
            $this->userForm(null, $e->getMessage(), $_POST);
        }
    }

    private function updateUser(int $id): void
    {
        $isSelf = $id === (int) $this->account['id'];
        $changes = [
            // No te puedes desactivar a ti mismo desde aquí.
            'active' => $isSelf ? true : isset($_POST['active']),
            'password' => (string) ($_POST['password'] ?? ''),
        ];
        // Sin rol en el formulario (bloqueado): se conserva el que tiene.
        if (($_POST['role_id'] ?? '') !== '') {
            $changes['role_id'] = (string) $_POST['role_id'];
        }
        if (isset($_POST['name'])) {
            $changes['name'] = (string) $_POST['name'];
        }
        try {
            $user = UserService::update((int) $this->user['business_id'], $this->user, $id, $changes);
            if ($isSelf) {
                $_SESSION['ver'] = (int) $user['token_version'];
            }
            $this->flash('ok', $changes['password'] !== ''
                ? "Datos guardados. La nueva contraseña de {$user['username']} ya está activa y sus sesiones se cerraron."
                : 'Datos del usuario guardados.');
            $this->redirect('/equipo');
        } catch (ApiException $e) {
            $this->userForm($id, $e->getMessage(), ['id' => $id] + $_POST + ['username' => '', 'active' => 0, 'role_id' => null]);
        }
    }

    private function removeUser(int $id): void
    {
        try {
            $user = UserService::find((int) $this->user['business_id'], $id);
            UserService::removeFromBusiness((int) $this->user['business_id'], $this->user, $id);
        } catch (ApiException $e) {
            $this->flash('error', $e->getMessage());
            $this->redirect($e->status === 404 ? '/equipo' : "/equipo/$id");
        }
        $this->flash('ok', "{$user['name']} ya no pertenece a este negocio. Sus facturas y pagos se conservan.");
        $this->redirect('/equipo');
    }

    // ----------------------------------------------------------------- roles

    private function roles(): void
    {
        $this->page('roles', 'Roles', ['roles' => RoleService::list((int) $this->user['business_id'])]);
    }

    private function roleForm(?int $id, ?string $error = null, ?array $values = null): void
    {
        $role = null;
        if ($id !== null) {
            try {
                $role = RoleService::find((int) $this->user['business_id'], $id);
            } catch (ApiException) {
                http_response_code(404);
                $this->page('error', 'Rol no encontrado', ['message' => 'Ese rol no existe en este negocio.']);
                return;
            }
        }
        $this->page('role_form', $role ? $role['name'] : 'Nuevo rol', [
            'role' => $role,
            'error' => $error,
            'values' => $values ?? ($role ?? ['name' => '', 'permissions' => Permissions::SELLER]),
            'catalog' => Permissions::catalog(),
        ]);
    }

    private function saveRole(?int $id): void
    {
        $name = (string) ($_POST['name'] ?? '');
        $permissions = is_array($_POST['permissions'] ?? null) ? array_values($_POST['permissions']) : [];
        try {
            $role = $id === null
                ? RoleService::create((int) $this->user['business_id'], $name, $permissions)
                : RoleService::update((int) $this->user['business_id'], $id, $name, $permissions);
        } catch (ApiException $e) {
            $this->roleForm($id, $e->getMessage(), ['name' => $name, 'permissions' => $permissions]);
            return;
        }
        $this->flash('ok', $id === null
            ? "Rol «{$role['name']}» creado. Ya puedes asignarlo en Equipo."
            : "Rol «{$role['name']}» guardado. Quienes lo tienen reciben los cambios al sincronizar o recargar.");
        $this->redirect('/roles');
    }

    private function deleteRole(int $id): void
    {
        try {
            $role = RoleService::find((int) $this->user['business_id'], $id);
            RoleService::delete((int) $this->user['business_id'], $id);
        } catch (ApiException $e) {
            $this->flash('error', $e->getMessage());
            $this->redirect($e->status === 404 ? '/roles' : "/roles/$id");
        }
        $this->flash('ok', "Rol «{$role['name']}» eliminado.");
        $this->redirect('/roles');
    }

    // ---------------------------------------------------------------- emisor

    private function issuerForm(?string $error = null): void
    {
        $this->page('issuer', 'Datos del emisor', ['issuerRow' => $this->issuer, 'error' => $error]);
    }

    private function saveIssuer(): void
    {
        $data = [];
        foreach (['name', 'tax_id', 'address', 'city', 'phone', 'email', 'bank_account', 'invoice_prefix', 'currency'] as $f) {
            $data[$f] = trim((string) ($_POST[$f] ?? ''));
        }
        $data['default_tax_rate'] = self::decimal($_POST['default_tax_rate'] ?? '0');
        if (isset($_POST['sale_factor'])) {
            $data['sale_factor'] = self::decimal($_POST['sale_factor']);
        }
        $next = trim((string) ($_POST['next_invoice_number'] ?? ''));
        if ($next !== '' && (int) $next !== (int) $this->issuer['next_invoice_number']) {
            $data['next_invoice_number'] = $next;
        }
        if (isset($_POST['remove_logo'])) {
            $data['logo'] = null;
        } elseif (($_FILES['logo']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $data['logo'] = base64_encode((string) file_get_contents($_FILES['logo']['tmp_name']));
        } elseif (($_FILES['logo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $this->issuerForm('No se pudo subir el logo (máximo 1 MB, PNG o JPG).');
            return;
        }
        $result = $this->push('issuer_update', $data);
        if ($result['status'] !== 'ok') {
            $this->issuerForm($result['message']);
            return;
        }
        if ($this->isBlocked()) {
            $this->flash('ok', 'Datos del negocio guardados. Podrás usar los módulos en cuanto se apruebe tu pago.');
            $this->redirect('/suscripcion');
        }
        $this->flash('ok', 'Datos del emisor guardados. La app los recibirá al sincronizar.');
        $this->redirect('/emisor');
    }

    // -------------------------------------------------------------- negocios

    private function businessList(): void
    {
        $this->page('businesses', 'Negocios', ['list' => BusinessService::list()]);
    }

    private function businessForm(?string $error = null, array $values = []): void
    {
        $this->page('business_form', 'Nuevo negocio', ['error' => $error, 'values' => $values + ['include_me' => '1']]);
    }

    private function createBusiness(): void
    {
        $admin = null;
        if (trim((string) ($_POST['admin_username'] ?? '')) !== '') {
            $admin = ['name' => $_POST['admin_name'] ?? '', 'username' => $_POST['admin_username'] ?? '',
                'password' => $_POST['admin_password'] ?? ''];
        }
        try {
            $b = BusinessService::create((string) ($_POST['name'] ?? ''), $this->account, isset($_POST['include_me']), $admin);
        } catch (ApiException $e) {
            $this->businessForm($e->getMessage(), $_POST);
            return;
        }
        $_SESSION['bid'] = (int) $b['id'];
        $this->flash('ok', "Negocio «{$b['name']}» creado. Ahora estás trabajando en él: completa los datos del emisor.");
        $this->redirect('/emisor');
    }

    private function businessEdit(int $id, ?string $error = null): void
    {
        try {
            $b = BusinessService::find($id);
        } catch (ApiException) {
            http_response_code(404);
            $this->page('error', 'Negocio no encontrado', ['message' => 'Ese negocio no existe.']);
            return;
        }
        $this->page('business_edit', $b['name'], [
            'b' => $b, 'members' => UserService::list($id), 'roles' => RoleService::list($id), 'error' => $error,
        ]);
    }

    private function updateBusiness(int $id): void
    {
        try {
            BusinessService::update($id, ['name' => (string) ($_POST['name'] ?? ''), 'active' => isset($_POST['active'])]);
        } catch (ApiException $e) {
            $this->businessEdit($id, $e->getMessage());
            return;
        }
        $this->flash('ok', isset($_POST['active']) ? 'Negocio guardado.' : 'Negocio guardado y desactivado: nadie de su equipo puede entrar.');
        $this->redirect("/negocios/$id");
    }

    private function addMember(int $id): void
    {
        try {
            $user = BusinessService::addMemberByUsername($id, (string) ($_POST['username'] ?? ''), (string) ($_POST['role_id'] ?? 'member'));
        } catch (ApiException $e) {
            $this->businessEdit($id, $e->getMessage());
            return;
        }
        $this->flash('ok', "{$user['name']} ahora pertenece a este negocio. Lo verá al cambiar de negocio en la app.");
        $this->redirect("/negocios/$id");
    }

    /** Copia en Excel de las facturas y pagos del negocio, para entregar al cliente. */
    private function downloadBusiness(int $id): void
    {
        try {
            [$fileName, $content] = BusinessExport::build($id);
        } catch (ApiException) {
            http_response_code(404);
            $this->page('error', 'Negocio no encontrado', ['message' => 'Ese negocio no existe.']);
            return;
        }
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $fileName . '"');
        header('Content-Length: ' . strlen($content));
        header('Cache-Control: private, no-store');
        echo $content;
    }

    private function deleteBusiness(int $id): void
    {
        try {
            $name = BusinessService::find($id)['name'];
            $done = BusinessService::delete($id, (string) ($_POST['confirm_name'] ?? ''));
        } catch (ApiException $e) {
            if ($e->status === 404) {
                $this->flash('error', $e->getMessage());
                $this->redirect('/negocios');
            }
            $this->businessEdit($id, $e->getMessage());
            return;
        }
        $this->flash('ok', "Se eliminó {$name}: {$done['invoices']} facturas, {$done['payments']} pagos y {$done['accounts']} cuentas que solo trabajaban allí.");
        $this->redirect('/negocios');
    }

    private function removeMember(int $id, int $userId): void
    {
        try {
            $user = UserService::find($id, $userId);
            UserService::removeFromBusiness($id, $this->account, $userId);
            $this->flash('ok', "{$user['name']} ya no pertenece a este negocio. Sus facturas y pagos se conservan.");
        } catch (ApiException $e) {
            $this->flash('error', $e->getMessage());
        }
        $this->redirect("/negocios/$id");
    }

    // ---------------------------------------------------------------- cuenta

    private function account(?string $error = null): void
    {
        $this->page('account', 'Mi cuenta', ['error' => $error]);
    }

    private function changePassword(): void
    {
        if ((string) ($_POST['new'] ?? '') !== (string) ($_POST['repeat'] ?? '')) {
            $this->account('Las contraseñas nuevas no coinciden.');
            return;
        }
        try {
            $account = UserService::changeOwnPassword((int) $this->account['id'], (string) ($_POST['current'] ?? ''), (string) ($_POST['new'] ?? ''));
        } catch (ApiException $e) {
            $this->account($e->getMessage());
            return;
        }
        $_SESSION['ver'] = (int) $account['token_version'];
        $this->flash('ok', 'Contraseña cambiada. Se cerró tu sesión en la app y en otros navegadores.');
        $this->redirect('/cuenta');
    }

    // ----------------------------------------------------------------- comunes

    /** Aplica un cambio con las mismas reglas que la sincronización de la app. */
    private function push(string $type, array $data): array
    {
        return (new SyncService($this->user))->push([['type' => $type, 'data' => $data]])[0];
    }

    /** Número escrito a mano: acepta "1.234,5", "1234,5", "1234.5" y "18.500" (puntos de miles). */
    private static function decimal(mixed $value): string
    {
        $s = trim((string) $value);
        if (str_contains($s, ',') || preg_match('/^-?\d{1,3}(\.\d{3})+$/', $s)) {
            $s = str_replace(',', '.', str_replace('.', '', $s));
        }
        return $s;
    }

    private static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr(ord($b[6]) & 0x0f | 0x40);
        $b[8] = chr(ord($b[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    /**
     * Un solo campo de búsqueda (igual que en la app):
     * - cliente o identificación: todas las palabras, en cualquier orden; la
     *   intercalación utf8mb4_unicode_ci ya ignora mayúsculas y tildes;
     * - número: el texto aparece en el número, o la cifra coincide aunque falten
     *   ceros o guion ("7", "f7", "F-7" y "0007" encuentran F-0007).
     *
     * @return array{0: string, 1: list<string|int>}
     */
    private static function searchCondition(string $q): array
    {
        $like = fn(string $s) => '%' . addcslashes($s, '%_\\') . '%';
        $words = preg_split('/\s+/u', trim($q), -1, PREG_SPLIT_NO_EMPTY);
        $byClient = implode(' AND ', array_fill(0, count($words), '(client_name LIKE ? OR client_tax_id LIKE ?)'));
        $params = [];
        foreach ($words as $w) {
            array_push($params, $like($w), $like($w));
        }
        $or = ["($byClient)", 'number LIKE ?'];
        $params[] = $like(trim($q));
        if (preg_match('/^([a-z]*)[\s-]*(\d{1,9})$/i', trim($q), $m)) {
            $or[] = "(CAST(REGEXP_SUBSTR(number, '[0-9]+$') AS UNSIGNED) = ? AND number LIKE ?)";
            array_push($params, (int) $m[2], addcslashes($m[1], '%_\\') . '%');
        }
        return ['(' . implode(' OR ', $or) . ')', $params];
    }

    /** Facturas activas con su total, pagado, saldo y estado calculados. */
    private function loadInvoices(string $q = ''): array
    {
        $sql = 'SELECT * FROM invoices WHERE business_id = ? AND deleted_at IS NULL';
        $params = [$this->user['business_id']];
        if ($q !== '') {
            [$where, $searchParams] = self::searchCondition($q);
            $sql .= " AND $where";
            array_push($params, ...$searchParams);
        }
        $rows = Database::all($sql . ' ORDER BY issue_date DESC, number DESC', $params);
        $paid = [];
        foreach (Database::all(
            'SELECT invoice_id, COALESCE(SUM(ROUND(amount * 100)), 0) AS c, COUNT(*) AS n FROM payments
             WHERE business_id = ? AND deleted_at IS NULL AND voided_at IS NULL GROUP BY invoice_id',
            [$this->user['business_id']],
        ) as $p) {
            $paid[$p['invoice_id']] = $p;
        }
        return array_map(fn($r) => self::summarize($r, null, $paid[$r['id']] ?? null), $rows);
    }

    public static function summarize(array $row, ?array $payments, ?array $paidRow = null): array
    {
        $totalCents = SyncService::totalCents($row);
        if ($payments !== null) {
            $active = array_filter($payments, fn($p) => ($p['voided_at'] ?? null) === null);
            $paidCents = array_sum(array_map(fn($p) => (int) round($p['amount'] * 100), $active));
            $count = count($active);
        } else {
            $paidCents = (int) ($paidRow['c'] ?? 0);
            $count = (int) ($paidRow['n'] ?? 0);
        }
        $isPaid = (bool) $row['paid'];
        $voided = ($row['voided_at'] ?? null) !== null;
        $overdue = !$isPaid && !$voided && $row['due_date'] !== null && $row['due_date'] < date('Y-m-d');
        return $row + [
            'voided' => $voided,
            'total' => $totalCents / 100,
            'paid_amount' => $paidCents / 100,
            'balance' => max(0, $totalCents - $paidCents) / 100,
            'payment_count' => $count,
            'overdue' => $overdue,
            'status' => $voided ? 'voided'
                : ($isPaid ? 'paid' : ($overdue ? 'overdue' : ($count > 0 ? 'partial' : 'pending'))),
        ];
    }

    private function page(string $template, string $title, array $vars = []): void
    {
        $flash = $_SESSION['flash'] ?? null;
        unset($_SESSION['flash']);
        $lastReceipt = $_SESSION['last_receipt'] ?? null;
        unset($_SESSION['last_receipt']);
        echo View::render($template, $vars + [
            'title' => $title,
            'account' => $this->account,
            'user' => $this->user,
            'business' => $this->business,
            'businesses' => $this->businesses,
            // Permisos del rol actual, para mostrar u ocultar secciones y botones.
            'can' => fn(string $permission) => $this->can($permission),
            'isSuper' => (bool) ($this->account['is_superadmin'] ?? false),
            'blocked' => $this->isBlocked(),
            // Estado para el aviso "por vencer / en gracia" y el menú de pago.
            'subscription' => $this->subscription,
            'currency' => $this->issuer['currency'] ?? '$',
            'csrf' => $_SESSION['csrf'],
            'flash' => $flash,
            'lastReceipt' => $lastReceipt,
            // Sección marcada en la navegación.
            'section' => match ($template) {
                'invoices', 'invoice', 'invoice_form' => 'facturas',
                'clients' => 'clientes',
                'reports', 'report' => 'informes',
                'team', 'user_form' => 'equipo',
                'roles', 'role_form' => 'roles',
                'inventory', 'product_form', 'product_import' => 'inventario',
                'purchases', 'purchase_form', 'purchase' => 'compras',
                'issuer' => 'emisor',
                'account' => 'cuenta',
                'businesses', 'business_form', 'business_edit' => 'negocios',
                'subscription' => 'suscripcion',
                default => 'resumen',
            },
        ]);
    }

    private function flash(string $type, string $text): void
    {
        $_SESSION['flash'] = ['type' => $type, 'text' => $text];
    }

    private function redirect(string $path): never
    {
        header('Location: ' . View::url($path));
        exit;
    }
}
