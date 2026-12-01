<?php

declare(strict_types=1);

/**
 * Prueba de extremo a extremo de la API contra una base de datos VACÍA.
 *
 *   php -S 127.0.0.1:8080 -t public public/index.php
 *   php tests/api_test.php http://127.0.0.1:8080
 *
 * ¡No la ejecutes contra el servidor de producción!
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8080', '/');
$failures = 0;

function call(string $method, string $path, ?array $body = null, ?string $token = null): array
{
    global $base;
    $ch = curl_init($base . $path);
    $headers = ['Content-Type: application/json'];
    if ($token) {
        $headers[] = "Authorization: Bearer $token";
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => $body === null ? null : json_encode($body),
    ]);
    $raw = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    return [$status, json_decode((string) $raw, true) ?? ['raw' => $raw]];
}

function check(string $label, bool $ok, mixed $detail = null): void
{
    global $failures;
    echo ($ok ? "  OK   " : "  FALLA ") . $label . "\n";
    if (!$ok) {
        $failures++;
        echo '        ' . json_encode($detail, JSON_UNESCAPED_UNICODE) . "\n";
    }
}

function uuid(): string
{
    $b = random_bytes(16);
    $b[6] = chr(ord($b[6]) & 0x0f | 0x40);
    $b[8] = chr(ord($b[8]) & 0x3f | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

function sync(string $token, array $changes, int $cursor = 0): array
{
    return call('POST', '/sync', ['cursor' => $cursor, 'changes' => $changes], $token);
}

$invoice = fn(string $id, array $extra = []) => ['type' => 'invoice_upsert', 'data' => $extra + [
    'id' => $id, 'issue_date' => '2026-10-01', 'due_date' => '2026-10-31', 'client_name' => 'Cliente S.A.S.',
    'tax_rate' => 19, 'items' => [['description' => 'Servicio', 'quantity' => 1, 'unit_price' => 100]],
]];
$payment = fn(string $id, string $invoiceId, float $amount) => ['type' => 'payment_add', 'data' => [
    'id' => $id, 'invoice_id' => $invoiceId, 'amount' => $amount, 'date' => '2026-10-05', 'method' => 'Efectivo',
]];

echo "Servidor y alta inicial\n";
[$s, $r] = call('GET', '/status');
check('status indica que falta configurar', $s === 200 && $r['needs_setup'] === true, $r);
[$s, $admin] = call('POST', '/auth/setup', [
    'business_name' => 'Mi Empresa', 'name' => 'Rubén', 'username' => 'ruben', 'password' => 'secreto1',
]);
check('setup crea el administrador', $s === 200 && $admin['user']['role'] === 'admin', $admin);
$adminToken = $admin['access_token'];
[$s] = call('POST', '/auth/setup', ['business_name' => 'X', 'name' => 'X', 'username' => 'otro', 'password' => 'secreto1']);
check('un segundo setup se rechaza (409)', $s === 409);

echo "Login y equipo\n";
[$s] = call('POST', '/auth/login', ['username' => 'ruben', 'password' => 'mala']);
check('contraseña incorrecta: 401', $s === 401);
[$s, $r] = call('POST', '/auth/login', ['username' => 'ruben', 'password' => 'secreto1']);
check('login correcto', $s === 200 && isset($r['access_token']), $r);
[$s, $r] = call('POST', '/users', ['name' => 'Ana', 'username' => 'ana', 'password' => 'secreto2', 'role' => 'member'], $adminToken);
check('admin crea un miembro', $s === 200 && $r['user']['role'] === 'member', $r);
$anaId = $r['user']['id'] ?? 0;
[$s, $r] = call('POST', '/auth/login', ['username' => 'ana', 'password' => 'secreto2']);
$anaToken = $r['access_token'] ?? '';
[$s] = call('GET', '/users', null, $anaToken);
check('un miembro no puede ver usuarios (403)', $s === 403);
[$s] = call('GET', '/auth/me', null, 'token-falso');
check('token falso: 401', $s === 401);

echo "Emisor\n";
[$s, $r] = sync($adminToken, [['type' => 'issuer_update', 'data' => ['name' => 'Mi Empresa', 'tax_id' => '900.123.456-7']]]);
check('admin actualiza el emisor', $r['results'][0]['status'] === 'ok' && $r['issuer']['tax_id'] === '900.123.456-7', $r);
[$s, $r] = sync($anaToken, [['type' => 'issuer_update', 'data' => ['name' => 'Hackeo']]]);
check('miembro no puede cambiar el emisor', $r['results'][0]['status'] === 'rejected', $r);

echo "Facturas y numeración\n";
$inv1 = uuid();
[$s, $r] = sync($adminToken, [$invoice($inv1)]);
check('crear factura asigna F-0001', ($r['results'][0]['invoice']['number'] ?? '') === 'F-0001', $r);
$inv2 = uuid();
$inv3 = uuid();
[$s, $r] = sync($anaToken, [$invoice($inv2, ['legacy_number' => 'F-0007']), $invoice($inv3)]);
check('número migrado F-0007 se respeta', ($r['results'][0]['invoice']['number'] ?? '') === 'F-0007', $r);
check('la siguiente continúa en F-0008', ($r['results'][1]['invoice']['number'] ?? '') === 'F-0008', $r);
[$s, $r] = sync($anaToken, [$invoice($inv1, ['client_name' => 'Cliente Editado'])]);
check('editar factura sin pagos', ($r['results'][0]['invoice']['client_name'] ?? '') === 'Cliente Editado', $r);
[$s, $r] = sync($anaToken, [['type' => 'invoice_upsert', 'data' => ['id' => uuid(), 'issue_date' => 'mal']]]);
check('datos inválidos se rechazan con mensaje', $r['results'][0]['status'] === 'rejected', $r);

echo "Pagos y abonos (total 119,00)\n";
$p1 = uuid();
[$s, $r] = sync($anaToken, [$payment($p1, $inv1, 50)]);
check('abono de 50 con recibo RC-0001', ($r['results'][0]['payment']['receipt_number'] ?? '') === 'RC-0001', $r);
check('la factura sigue sin pagar', ($r['results'][0]['invoice']['paid'] ?? true) === false, $r);
[$s, $r] = sync($anaToken, [$payment($p1, $inv1, 50)]);
check('reenviar el mismo pago no lo duplica', ($r['results'][0]['payment']['receipt_number'] ?? '') === 'RC-0001', $r);
[$s, $r] = sync($anaToken, [$invoice($inv1, ['client_name' => 'Otro'])]);
check('no se edita una factura con abonos', $r['results'][0]['status'] === 'rejected', $r);
[$s, $r] = sync($anaToken, [$payment(uuid(), $inv1, 80)]);
check('pago mayor que el saldo (69) se rechaza', $r['results'][0]['status'] === 'rejected', $r);
$p3 = uuid();
[$s, $r] = sync($adminToken, [$payment($p3, $inv1, 69)]);
check('pago del saldo marca la factura como pagada', ($r['results'][0]['invoice']['paid'] ?? false) === true, $r);
check('con fecha de pago', ($r['results'][0]['invoice']['paid_date'] ?? '') === '2026-10-05', $r);
[$s, $r] = sync($anaToken, [['type' => 'payment_delete', 'data' => ['id' => $p3]]]);
check('miembro no puede eliminar pagos', $r['results'][0]['status'] === 'rejected', $r);
[$s, $r] = sync($adminToken, [['type' => 'payment_delete', 'data' => ['id' => $p3]]]);
check('admin elimina el pago y vuelve a pendiente',
    ($r['results'][0]['payment']['deleted'] ?? false) === true && ($r['results'][0]['invoice']['paid'] ?? true) === false, $r);

echo "Eliminar facturas\n";
[$s, $r] = sync($anaToken, [['type' => 'invoice_delete', 'data' => ['id' => $inv1]]]);
check('no se elimina una factura con pagos', $r['results'][0]['status'] === 'rejected', $r);
[$s, $r] = sync($anaToken, [['type' => 'invoice_delete', 'data' => ['id' => $inv3]]]);
check('se elimina una factura sin pagos', ($r['results'][0]['invoice']['deleted'] ?? false) === true, $r);

echo "Descarga de cambios (otro dispositivo)\n";
[$s, $full] = sync($anaToken, [], 0);
$active = array_filter($full['invoices'], fn($i) => !$i['deleted']);
check('desde cero recibe facturas, pagos y emisor',
    count($active) === 2 && count($full['payments']) === 2 && $full['issuer'] !== null, $full);
[$s, $r] = sync($anaToken, [], $full['cursor']);
check('sin cambios nuevos no recibe nada', $r['invoices'] === [] && $r['payments'] === [] && $r['issuer'] === null, $r);
sync($adminToken, [$invoice(uuid())]);
[$s, $r] = sync($anaToken, [], $full['cursor']);
check('solo recibe lo nuevo', count($r['invoices']) === 1 && $r['invoices'][0]['number'] === 'F-0009', $r);

echo "Anulaciones\n";
$invV = uuid();
$pv1 = uuid();
$pv2 = uuid();
[$s, $r] = sync($adminToken, [$invoice($invV), $payment($pv1, $invV, 50), $payment($pv2, $invV, 69)]);
check('factura de prueba pagada con dos pagos', ($r['results'][2]['invoice']['paid'] ?? false) === true, $r);
[$s, $r] = sync($anaToken, [['type' => 'payment_void', 'data' => ['id' => $pv2, 'reason' => 'Error']]]);
check('un miembro no puede anular pagos', $r['results'][0]['status'] === 'rejected', $r);
[$s, $r] = sync($adminToken, [['type' => 'payment_void', 'data' => ['id' => $pv2, 'reason' => '']]]);
check('anular exige un motivo', $r['results'][0]['status'] === 'rejected' && str_contains($r['results'][0]['message'], 'motivo'), $r);
[$s, $r] = sync($adminToken, [['type' => 'payment_void', 'data' => ['id' => $pv2, 'reason' => 'Transferencia devuelta']]]);
check('anular un pago ya cobrado lo deja anulado con su motivo',
    ($r['results'][0]['payment']['voided'] ?? false) === true
    && ($r['results'][0]['payment']['void_reason'] ?? '') === 'Transferencia devuelta', $r);
check('la factura vuelve a quedar pendiente', ($r['results'][0]['invoice']['paid'] ?? true) === false, $r);
[$s, $r] = sync($adminToken, [['type' => 'payment_void', 'data' => ['id' => $pv2, 'reason' => 'Otra vez']]]);
check('anular dos veces no cambia el motivo', ($r['results'][0]['payment']['void_reason'] ?? '') === 'Transferencia devuelta', $r);
[$s, $r] = sync($adminToken, [$payment(uuid(), $invV, 69)]);
check('el saldo del pago anulado se puede volver a cobrar', ($r['results'][0]['invoice']['paid'] ?? false) === true, $r);
[$s, $r] = sync($adminToken, [['type' => 'invoice_void', 'data' => ['id' => $invV, 'reason' => 'El cliente canceló el servicio']]]);
check('anular la factura', ($r['results'][0]['invoice']['voided'] ?? false) === true
    && ($r['results'][0]['invoice']['paid'] ?? true) === false, $r);
$voidedPayments = array_values(array_filter($r['payments'], fn($x) => $x['invoice_id'] === $invV));
$reasons = array_column($voidedPayments, 'void_reason', 'id');
check('anular la factura anula todos sus pagos', count($voidedPayments) === 3
    && !array_filter($voidedPayments, fn($x) => !$x['voided']), $voidedPayments);
check('los pagos reciben el motivo de la factura; el ya anulado conserva el suyo',
    $reasons[$pv2] === 'Transferencia devuelta'
    && str_contains($reasons[$pv1], 'El cliente canceló el servicio'), $reasons);
[$s, $r] = sync($adminToken, [$invoice($invV, ['client_name' => 'Cambio'])]);
check('una factura anulada no se edita', $r['results'][0]['status'] === 'rejected', $r);
[$s, $r] = sync($adminToken, [$payment(uuid(), $invV, 10)]);
check('una factura anulada no admite pagos', $r['results'][0]['status'] === 'rejected', $r);
[$s, $r] = sync($adminToken, [['type' => 'invoice_delete', 'data' => ['id' => $invV]]]);
check('una factura anulada no se elimina (queda en el historial)', $r['results'][0]['status'] === 'rejected', $r);

echo "Roles\n";
[$s, $r] = call('GET', '/roles', null, $adminToken);
$roleNames = array_column($r['roles'] ?? [], 'name', 'id');
check('el negocio nace con Administrador y Vendedor', $s === 200 && array_values($roleNames) === ['Administrador', 'Vendedor'], $r);
$adminRole = (int) array_search('Administrador', $roleNames, true);
$sellerRole = (int) array_search('Vendedor', $roleNames, true);
check('el catálogo de permisos incluye inventario e informes',
    in_array('Inventario', array_column($r['permissions'] ?? [], 'group'), true)
    && in_array('Informes', array_column($r['permissions'] ?? [], 'group'), true), $r['permissions'] ?? null);
[$s] = call('GET', '/roles', null, $anaToken);
check('un vendedor no ve los roles (403)', $s === 403);
[$s, $r] = call('PATCH', "/roles/$adminRole", ['name' => 'Jefe', 'permissions' => []], $adminToken);
check('el rol Administrador no se modifica', $s === 422, $r);
[$s, $r] = call('DELETE', "/roles/$adminRole", null, $adminToken);
check('ni se elimina', $s === 422, $r);
[$s, $r] = call('POST', '/roles', ['name' => 'Cajero', 'permissions' => ['pagos', 'anular', 'informe:cartera', 'inventado']], $adminToken);
check('un permiso que no existe se rechaza (422)', $s === 422, $r);
[$s, $r] = call('POST', '/roles', ['name' => 'Vendedor', 'permissions' => []], $adminToken);
check('no se repite el nombre en el negocio (409)', $s === 409, $r);
[$s, $r] = call('POST', '/roles', ['name' => 'Cajero', 'permissions' => ['informe:cartera', 'anular', 'pagos']], $adminToken);
check('se crea un rol con sus permisos en orden de catálogo',
    $s === 200 && $r['role']['permissions'] === ['pagos', 'anular', 'informe:cartera'], $r);
$cashierRole = $r['role']['id'] ?? 0;
[$s, $r] = call('PATCH', "/users/$anaId", ['role_id' => $adminRole], $anaToken);
check('un vendedor no gestiona el equipo (403)', $s === 403, $r);

echo "Permiso para anular (según el rol)\n";
$invP = uuid();
$payP = uuid();
sync($adminToken, [$invoice($invP), $payment($payP, $invP, 50)]);
[$s, $r] = call('GET', '/auth/me', null, $anaToken);
check('un vendedor empieza sin permiso para anular', ($r['user']['can_void'] ?? null) === false
    && ($r['user']['role_name'] ?? '') === 'Vendedor', $r);
[$s, $r] = call('PATCH', "/users/$anaId", ['role_id' => $cashierRole], $adminToken);
check('el administrador le asigna el rol Cajero', $s === 200 && $r['user']['role_name'] === 'Cajero'
    && $r['user']['can_void'] === true && $r['user']['reports'] === ['cartera'], $r);
[$s, $r] = sync($anaToken, [['type' => 'payment_void', 'data' => ['id' => $payP, 'reason' => 'Pago duplicado']]]);
check('con el permiso del rol anula un pago', $r['results'][0]['status'] === 'ok', $r);
check('la sincronización informa del rol y sus permisos', ($r['user']['can_void'] ?? null) === true
    && in_array('anular', $r['user']['permissions'] ?? [], true), $r['user'] ?? $r);
[$s, $r] = sync($anaToken, [$invoice(uuid())]);
check('el Cajero no tiene "Crear y editar facturas"', $r['results'][0]['status'] === 'rejected'
    && str_contains($r['results'][0]['message'], 'permiso') && $r['results'][0]['invoice'] === null, $r);
[$s, $r] = call('PATCH', "/roles/$cashierRole", ['name' => 'Cajero', 'permissions' => ['pagos']], $adminToken);
[$s, $r] = sync($anaToken, [['type' => 'invoice_void', 'data' => ['id' => $invP, 'reason' => 'Ya no puede']]]);
check('al quitarle el permiso al rol, deja de poder anular', $r['results'][0]['status'] === 'rejected'
    && str_contains($r['results'][0]['message'], 'permiso') && ($r['user']['can_void'] ?? null) === false, $r);
[$s, $r] = call('DELETE', "/roles/$cashierRole", null, $adminToken);
check('un rol con personas no se elimina', $s === 422 && str_contains($r['error'], 'asígnale otro'), $r);
[$s, $r] = call('PATCH', "/users/$anaId", ['role' => 'admin'], $adminToken);
check('el rol Administrador tiene todos los permisos', ($r['user']['can_void'] ?? null) === true
    && in_array('roles', $r['user']['permissions'] ?? [], true), $r);
[$s, $r] = call('PATCH', "/users/$anaId", ['role_id' => $sellerRole], $anaToken);
check('nadie cambia su propio rol', $s === 422 && str_contains($r['error'], 'propio rol'), $r);
[$s, $r] = call('PATCH', "/users/$anaId", ['role_id' => $sellerRole], $adminToken);
check('al volver a Vendedor no conserva los permisos', ($r['user']['can_void'] ?? null) === false, $r);
[$s, $r] = call('DELETE', "/roles/$cashierRole", null, $adminToken);
check('un rol sin personas se elimina', $s === 200, $r);

echo "Quitar del negocio\n";
[, $r] = call('POST', '/users', ['name' => 'Temporal', 'username' => 'temporal', 'password' => 'secreto3', 'role' => 'member'], $adminToken);
$tempId = $r['user']['id'] ?? 0;
[, $r] = call('POST', '/auth/login', ['username' => 'temporal', 'password' => 'secreto3']);
$tempToken = $r['access_token'] ?? '';
$invT = uuid();
[, $r] = sync($tempToken, [$invoice($invT, ['client_name' => 'Cliente de Temporal'])]);
check('registra una factura antes de irse', $r['results'][0]['status'] === 'ok', $r);
[$s, $r] = call('DELETE', "/users/$tempId", null, $anaToken);
check('un miembro no puede quitar a nadie (403)', $s === 403, $r);
[$s, $r] = call('DELETE', '/users/999999', null, $adminToken);
check('quitar a quien no está en el negocio: 404', $s === 404, $r);
[$s, $r] = call('DELETE', "/users/{$admin['user']['id']}", null, $adminToken);
check('no se puede quitar al último administrador', $s === 422 && str_contains($r['error'], 'administrador'), $r);
[$s, $r] = call('DELETE', "/users/$tempId", null, $adminToken);
check('el administrador lo quita', $s === 200 && $r['removed'] === true, $r);
[$s] = call('GET', '/auth/me', null, $tempToken);
check('su sesión deja de valer al momento', $s === 401);
[$s] = call('POST', '/auth/login', ['username' => 'temporal', 'password' => 'secreto3']);
check('y no puede volver a entrar sin negocio (403)', $s === 403);
[, $r] = call('GET', '/users', null, $adminToken);
check('ya no aparece en el equipo', !in_array('temporal', array_column($r['users'], 'username'), true), $r);
[, $r] = sync($adminToken, []);
$kept = array_values(array_filter($r['invoices'], fn($i) => $i['id'] === $invT));
check('su factura se conserva', ($kept[0]['client_name'] ?? '') === 'Cliente de Temporal', $kept);
[$s, $r] = call('POST', "/businesses/{$admin['business']['id']}/members", ['username' => 'temporal', 'role' => 'member'], $adminToken);
[$s, $r] = call('POST', '/auth/login', ['username' => 'temporal', 'password' => 'secreto3']);
check('si vuelve, entra con el rol nuevo, no con el anterior', $s === 200 && $r['user']['role_name'] === 'Vendedor'
    && $r['user']['can_void'] === false && $r['user']['reports'] === [], $r);

echo "Sesiones\n";
[$s, $r] = call('POST', '/auth/refresh', ['refresh_token' => $admin['refresh_token']]);
check('renovar sesión', $s === 200 && isset($r['access_token']), $r);
[$s] = call('PATCH', "/users/$anaId", ['active' => false], $adminToken);
[$s] = call('GET', '/auth/me', null, $anaToken);
check('usuario desactivado pierde la sesión', $s === 401);
[$s, $r] = call('PATCH', "/users/{$admin['user']['id']}", ['role' => 'member'], $adminToken);
check('no se puede quitar el último administrador', $s === 422, $r);
for ($i = 0; $i < 5; $i++) {
    call('POST', '/auth/login', ['username' => 'ruben', 'password' => 'mala']);
}
[$s] = call('POST', '/auth/login', ['username' => 'ruben', 'password' => 'secreto1']);
check('tras 5 intentos fallidos se bloquea (429)', $s === 429);

echo $failures === 0 ? "\nTODO CORRECTO\n" : "\n$failures PRUEBA(S) FALLIDA(S)\n";
exit($failures === 0 ? 0 : 1);
