<?php

declare(strict_types=1);

/**
 * Estado de cuenta del cliente en el portal, contra una base de datos VACÍA:
 * agrupa por identificación (con o sin puntos) o por nombre, solo cuenta lo
 * pendiente (sin pagadas ni anuladas), separa lo vencido, buscador y acceso
 * desde la factura.
 *
 *   php artisan serve --port=8080
 *   php tests/contract/statement_test.php http://127.0.0.1:8080
 */

// Misma zona horaria que el servidor: los días de atraso se cuentan desde hoy.
date_default_timezone_set('America/Bogota');
$base = rtrim($argv[1] ?? 'http://127.0.0.1:8080', '/');
$failures = 0;

function call(string $method, string $path, ?array $body = null, ?string $token = null): array
{
    global $base;
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => array_filter(['Content-Type: application/json', $token ? "Authorization: Bearer $token" : null]),
        CURLOPT_POSTFIELDS => $body === null ? null : json_encode($body),
    ]);
    $raw = curl_exec($ch);
    return [curl_getinfo($ch, CURLINFO_HTTP_CODE), json_decode((string) $raw, true) ?? ['raw' => $raw]];
}

function check(string $label, bool $ok, mixed $detail = null): void
{
    global $failures;
    echo ($ok ? '  OK   ' : '  FALLA ') . $label . "\n";
    if (!$ok) {
        $failures++;
        echo '        ' . substr(json_encode($detail, JSON_UNESCAPED_UNICODE), 0, 600) . "\n";
    }
}

function uuid(): string
{
    $b = random_bytes(16);
    $b[6] = chr(ord($b[6]) & 0x0f | 0x40);
    $b[8] = chr(ord($b[8]) & 0x3f | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

function sync(string $token, array $changes): array
{
    return call('POST', '/sync', ['cursor' => 0, 'changes' => $changes], $token)[1];
}

$day = fn(int $offset) => date('Y-m-d', strtotime("$offset days"));
$invoice = fn(string $id, string $client, string $tax, float $price, string $issue, ?string $due) => [
    'type' => 'invoice_upsert', 'data' => ['id' => $id, 'issue_date' => $issue, 'due_date' => $due,
        'client_name' => $client, 'client_tax_id' => $tax, 'client_address' => 'Calle 1 # 2-3',
        'tax_rate' => 0, 'items' => [['description' => 'Servicio', 'quantity' => 1, 'unit_price' => $price]]]];
$payment = fn(string $invoiceId, float $amount) => ['type' => 'payment_add', 'data' => [
    'id' => uuid(), 'invoice_id' => $invoiceId, 'amount' => $amount, 'date' => date('Y-m-d'), 'method' => 'Efectivo']];

[, $admin] = call('POST', '/auth/setup', ['business_name' => 'Ferretería', 'name' => 'Rubén', 'username' => 'ruben', 'password' => 'secreto1']);
$token = $admin['access_token'];
sync($token, [['type' => 'issuer_update', 'data' => ['name' => 'Ferretería', 'tax_id' => '900', 'bank_account' => 'Bancolombia 123']]]);
call('POST', '/users', ['name' => 'Vera', 'username' => 'vera', 'password' => 'secreto2', 'role' => 'member'], $token);

[$vencida, $porVencer, $pagada, $anulada, $otro, $alDia] = [uuid(), uuid(), uuid(), uuid(), uuid(), uuid()];
sync($token, [
    $invoice($vencida, 'Acme', 'NIT 900.123', 1000, $day(-40), $day(-10)),       // vencida hace 10 días
    $invoice($porVencer, 'ACME S.A.S.', 'nit900123', 2500, $day(-2), $day(28)), // mismo cliente
    $invoice($pagada, 'Acme', 'NIT-900123', 800, $day(-30), $day(-1)),
    $invoice($anulada, 'Acme', 'nit 900 123', 5000, $day(-20), $day(-5)),
    $invoice($otro, 'José Pérez', '', 300, $day(-5), null),
    $invoice($alDia, 'Beta Ltda', '', 100, $day(-60), $day(-30)),
]);
sync($token, [$payment($vencida, 400), $payment($pagada, 800), $payment($alDia, 100)]);
sync($token, [['type' => 'invoice_void', 'data' => ['id' => $anulada, 'reason' => 'Error']]]);
$numbers = array_column(sync($token, [])['invoices'], 'number', 'id');

echo "Portal web\n";
$browser = function () use ($base) {
    $jar = tempnam(sys_get_temp_dir(), 'st');
    $csrf = '';
    return function (string $method, string $path, array $form = []) use ($base, $jar, &$csrf): array {
        $ch = curl_init($base . $path);
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form + ['_csrf' => $csrf]));
        }
        $html = (string) curl_exec($ch);
        if (preg_match('/name="_csrf" value="([0-9a-f]+)"/', $html, $c)) {
            $csrf = $c[1];
        }
        return [curl_getinfo($ch, CURLINFO_HTTP_CODE), $html];
    };
};
$web = $browser();
$web('GET', '/admin/login?clasico=1');
$web('POST', '/admin/login', ['username' => 'ruben', 'password' => 'secreto1']);

[$st, $html] = $web('GET', '/admin/clientes');
check('Estados de cuenta lista los clientes y está en el menú', $st === 200 && str_contains($html, 'ACME S.A.S.')
    && str_contains($html, 'José Pérez') && str_contains($html, 'Beta Ltda') && str_contains($html, 'href="/admin/clientes"'), $st);
check('el NIT con o sin puntos es el mismo cliente (sin fila «Acme» aparte)', !preg_match('/>Acme</', $html), '');
check('primero el que más debe: 600 + 2.500', strpos($html, 'ACME S.A.S.') < strpos($html, 'José Pérez')
    && str_contains($html, '$ 3.100,00') && str_contains($html, '$ 600,00'), '');
check('quien no debe sale «Al día»', str_contains($html, 'Al día'), '');
[, $html] = $web('GET', '/admin/clientes?q=900.123');
check('busca por identificación con puntos', str_contains($html, 'ACME S.A.S.') && !str_contains($html, 'José Pérez'), '');
[, $html] = $web('GET', '/admin/clientes?q=jose');
check('busca por nombre sin tilde', str_contains($html, 'José Pérez') && !str_contains($html, 'ACME'), '');

[$st, $html] = $web('GET', '/admin/clientes/estado?c=' . rawurlencode('t:nit900123'));
check('el estado de cuenta se abre para imprimir', $st === 200 && str_contains($html, 'ESTADO DE CUENTA')
    && str_contains($html, 'Imprimir o guardar como PDF'), $st);
check('con los datos del cliente de su factura más reciente', str_contains($html, 'ACME S.A.S.') && str_contains($html, 'Calle 1 # 2-3'), '');
check('solo las pendientes: ni la pagada ni la anulada', str_contains($html, $numbers[$vencida]) && str_contains($html, $numbers[$porVencer])
    && !str_contains($html, $numbers[$pagada]) && !str_contains($html, $numbers[$anulada]), $numbers);
check('la más antigua primero', strpos($html, $numbers[$vencida]) < strpos($html, $numbers[$porVencer]), '');
check('días de atraso y abonado', preg_match('/class="r num late">10</', $html) === 1 && str_contains($html, '$ 400,00'), '');
check('total adeudado, vencido y por vencer', str_contains($html, '$ 3.100,00') && str_contains($html, '$ 600,00')
    && str_contains($html, '$ 2.500,00'), '');
check('con la forma de pago del emisor', str_contains($html, 'Bancolombia 123'), '');

[, $html] = $web('GET', '/admin/clientes/estado?c=' . rawurlencode('n:beta ltda'));
check('quien está al día recibe «Sin saldo pendiente»', str_contains($html, 'Sin saldo pendiente'), '');
[$st] = $web('GET', '/admin/clientes/estado?c=' . rawurlencode('n:nadie'));
check('un cliente sin facturas da 404', $st === 404, $st);

[, $html] = $web('GET', "/admin/facturas/$vencida");
check('la factura enlaza al estado de cuenta de su cliente', str_contains($html, '/admin/clientes/estado?c=t%3Anit900123'), '');

$seller = $browser();
$seller('GET', '/admin/login?clasico=1');
// Un vendedor con acceso web (sin permisos de informes ni inventario).
[, $r] = call('GET', '/roles', null, $token);
$sellerRole = array_values(array_filter($r['roles'], fn($x) => $x['name'] === 'Vendedor'))[0]['id'];
call('PATCH', "/roles/$sellerRole", ['name' => 'Vendedor', 'permissions' => ['facturas', 'pagos', 'web']], $token);
$seller('POST', '/admin/login', ['username' => 'vera', 'password' => 'secreto2']);
[$st, $html] = $seller('GET', '/admin/clientes/estado?c=' . rawurlencode('t:nit900123'));
check('un vendedor también puede sacar el estado de cuenta', $st === 200 && str_contains($html, '$ 3.100,00'), $st);

echo $failures === 0 ? "\nTODO CORRECTO\n" : "\n$failures PRUEBA(S) FALLIDA(S)\n";
exit($failures === 0 ? 0 : 1);
