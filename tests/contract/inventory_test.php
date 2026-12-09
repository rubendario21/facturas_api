<?php

declare(strict_types=1);

/**
 * Inventario y compras de extremo a extremo, contra una base de datos VACÍA:
 * artículos, compras (stock y costo), precio de venta con factor, stock al
 * facturar, editar, eliminar y anular, ventas simultáneas, permisos, código
 * manual o automático y la plantilla de Excel para importar artículos.
 *
 *   php artisan serve --port=8080
 *   php tests/contract/inventory_test.php http://127.0.0.1:8080
 */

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

function sync(string $token, array $changes, int $cursor = 0): array
{
    return call('POST', '/sync', ['cursor' => $cursor, 'changes' => $changes], $token)[1];
}

/** Estado actual de un artículo según el servidor. */
function product(string $token, string $id): ?array
{
    foreach (sync($token, [])['products'] ?? [] as $p) {
        if ($p['id'] === $id) {
            return $p;
        }
    }
    return null;
}

$productOp = fn(string $id, array $data) => ['type' => 'product_upsert', 'data' => ['id' => $id] + $data];
$purchaseOp = fn(string $id, array $items, string $date = '2026-10-01') => ['type' => 'purchase_add', 'data' => [
    'id' => $id, 'date' => $date, 'supplier' => 'Proveedor S.A.', 'document' => 'FV-99', 'items' => $items]];
$invoiceOp = fn(string $id, array $items) => ['type' => 'invoice_upsert', 'data' => [
    'id' => $id, 'issue_date' => '2026-10-02', 'client_name' => 'Cliente', 'tax_rate' => 19, 'items' => $items]];
$line = fn(string $productId, float $qty, float $price = 1300) => [
    'product_id' => $productId, 'description' => 'Tornillo', 'quantity' => $qty, 'unit_price' => $price];

[, $admin] = call('POST', '/auth/setup', ['business_name' => 'Ferretería', 'name' => 'Rubén', 'username' => 'ruben', 'password' => 'secreto1']);
$token = $admin['access_token'];
sync($token, [['type' => 'issuer_update', 'data' => ['name' => 'Ferretería', 'tax_id' => '900']]]);
call('POST', '/users', ['name' => 'Vera', 'username' => 'vera', 'password' => 'secreto2', 'role' => 'member'], $token);
[, $login] = call('POST', '/auth/login', ['username' => 'vera', 'password' => 'secreto2']);
$seller = $login['access_token'];

echo "Artículos\n";
$tornillo = uuid();
$r = sync($token, [$productOp($tornillo, ['name' => 'Tornillo 1/4', 'code' => 'tor-14'])]);
$p = $r['results'][0]['product'] ?? [];
check('se crea con el código pedido (en mayúsculas), UND por defecto y sin factor propio',
    ($p['code'] ?? '') === 'TOR-14' && $p['unit'] === 'UND' && $p['factor'] === null && $p['stock'] == 0 && $p['last_cost'] == 0, $r);
$clavo = uuid();
$r = sync($token, [$productOp($clavo, ['name' => 'Clavo', 'code' => 'TOR-14', 'unit' => 'kg'])]);
$p = $r['results'][0]['product'] ?? [];
check('un código repetido se cambia por uno aleatorio libre', preg_match('/^P[A-Z2-9]{6}$/', $p['code'] ?? '') === 1 && $p['unit'] === 'KG', $p);
$r = sync($token, [$productOp(uuid(), ['name' => ''])]);
check('el nombre es obligatorio', ($r['results'][0]['status'] ?? '') === 'rejected', $r['results'] ?? $r);
$r = sync($token, [$productOp(uuid(), ['name' => 'X', 'factor' => 0])]);
check('un factor fuera de rango se rechaza', ($r['results'][0]['status'] ?? '') === 'rejected', $r['results'] ?? $r);
$r = sync($seller, [$productOp(uuid(), ['name' => 'Del vendedor'])]);
check('un vendedor no crea artículos', ($r['results'][0]['status'] ?? '') === 'rejected'
    && str_contains($r['results'][0]['message'], 'permiso'), $r['results'] ?? $r);
$r = sync($token, [$productOp($clavo, ['name' => 'Clavo 2"', 'unit' => 'UND', 'factor' => '1.5'])]);
check('editar nombre, unidad y factor propio', ($r['results'][0]['product']['factor'] ?? null) == 1.5
    && $r['results'][0]['product']['name'] === 'Clavo 2"', $r['results'] ?? $r);

echo "Compras\n";
$compra1 = uuid();
$r = sync($token, [$purchaseOp($compra1, [['product_id' => $tornillo, 'quantity' => 20, 'unit_cost' => 1000],
    ['product_id' => $clavo, 'quantity' => 5, 'unit_cost' => 200]])]);
$c = $r['results'][0]['purchase'] ?? [];
check('la compra recibe el número CP-0001 y su total', ($c['number'] ?? '') === 'CP-0001' && $c['total'] == 21000, $r);
check('suma el stock y fija el costo', ($t = product($token, $tornillo))['stock'] == 20 && $t['last_cost'] == 1000, $t);
$r = sync($token, [$purchaseOp($compra1, [['product_id' => $tornillo, 'quantity' => 20, 'unit_cost' => 1000]])]);
check('reenviar la misma compra no la duplica', product($token, $tornillo)['stock'] == 20 && ($r['results'][0]['purchase']['number'] ?? '') === 'CP-0001', $r['results'] ?? $r);
$compra2 = uuid();
sync($token, [$purchaseOp($compra2, [['product_id' => $tornillo, 'quantity' => 10, 'unit_cost' => 1200]], '2026-10-03')]);
check('la última compra manda en el costo', ($t = product($token, $tornillo))['last_cost'] == 1200 && $t['stock'] == 30, $t);
$r = sync($token, [$purchaseOp(uuid(), [['product_id' => uuid(), 'quantity' => 1, 'unit_cost' => 1]])]);
check('una compra con un artículo que no existe se rechaza', ($r['results'][0]['status'] ?? '') === 'rejected', $r['results'] ?? $r);
$r = sync($seller, [$purchaseOp(uuid(), [['product_id' => $tornillo, 'quantity' => 1, 'unit_cost' => 1]])]);
check('un vendedor no registra compras', ($r['results'][0]['status'] ?? '') === 'rejected', $r['results'] ?? $r);
$r = sync($seller, []);
check('el vendedor recibe los artículos y las compras al sincronizar', count($r['products']) === 2 && count($r['purchases']) === 2, $r);

echo "Factor y precio de venta\n";
$r = sync($token, [['type' => 'issuer_update', 'data' => ['sale_factor' => 1.4]]]);
check('se edita el factor global', ($r['issuer']['sale_factor'] ?? null) == 1.4, $r['issuer'] ?? $r);
$r = sync($seller, [['type' => 'issuer_update', 'data' => ['sale_factor' => 3]]]);
check('un vendedor no cambia el factor global', ($r['results'][0]['status'] ?? '') === 'rejected', $r['results'] ?? $r);
$r = sync($token, [['type' => 'issuer_update', 'data' => ['sale_factor' => 0]]]);
check('el factor global no puede ser 0', ($r['results'][0]['status'] ?? '') === 'rejected', $r['results'] ?? $r);
sync($token, [['type' => 'issuer_update', 'data' => ['sale_factor' => 1.3]]]);

echo "Ventas y stock\n";
$f1 = uuid();
$r = sync($seller, [$invoiceOp($f1, [$line($tornillo, 3), ['description' => 'Mano de obra', 'quantity' => 1, 'unit_price' => 5000]])]);
check('una factura con un artículo y un concepto libre', ($r['results'][0]['status'] ?? '') === 'ok'
    && ($r['results'][0]['invoice']['items'][0]['product_id'] ?? '') === $tornillo
    && !isset($r['results'][0]['invoice']['items'][1]['product_id']), $r['results'] ?? $r);
check('descuenta el stock (30 → 27)', product($token, $tornillo)['stock'] == 27);
sync($seller, [$invoiceOp($f1, [$line($tornillo, 5)])]);
check('editarla aplica la diferencia (→ 25)', product($token, $tornillo)['stock'] == 25);
sync($seller, [$invoiceOp($f1, [$line($clavo, 2)])]);
check('cambiar de artículo devuelve uno y descuenta el otro', product($token, $tornillo)['stock'] == 30 && product($token, $clavo)['stock'] == 3);
sync($seller, [['type' => 'invoice_delete', 'data' => ['id' => $f1]]]);
check('eliminarla devuelve el stock', product($token, $clavo)['stock'] == 5);
$f2 = uuid();
sync($seller, [$invoiceOp($f2, [$line($tornillo, 4)])]);
sync($token, [['type' => 'invoice_void', 'data' => ['id' => $f2, 'reason' => 'Devolución']]]);
check('anularla devuelve el stock', product($token, $tornillo)['stock'] == 30);
sync($token, [['type' => 'invoice_void', 'data' => ['id' => $f2, 'reason' => 'Otra vez']]]);
check('anular dos veces no lo devuelve dos veces', product($token, $tornillo)['stock'] == 30);
$r = sync($seller, [$invoiceOp(uuid(), [$line(uuid(), 1)])]);
check('un artículo que no existe se rechaza', ($r['results'][0]['status'] ?? '') === 'rejected' && $r['results'][0]['invoice'] === null, $r['results'] ?? $r);
$r = sync($seller, [$invoiceOp(uuid(), [$line($tornillo, 35)])]);
check('una venta sin conexión mayor que el stock se acepta (la factura ya se entregó)', ($r['results'][0]['status'] ?? '') === 'ok', $r['results'] ?? $r);
check('y el stock queda en negativo (30 → -5)', product($token, $tornillo)['stock'] == -5);

echo "Anular compras\n";
$r = sync($seller, [['type' => 'purchase_void', 'data' => ['id' => $compra2, 'reason' => 'Error']]]);
check('un vendedor no anula compras', ($r['results'][0]['status'] ?? '') === 'rejected', $r['results'] ?? $r);
$r = sync($token, [['type' => 'purchase_void', 'data' => ['id' => $compra2, 'reason' => '']]]);
check('anular una compra exige motivo', ($r['results'][0]['status'] ?? '') === 'rejected', $r['results'] ?? $r);
$r = sync($token, [['type' => 'purchase_void', 'data' => ['id' => $compra2, 'reason' => 'Mercancía devuelta']]]);
check('se anula con su motivo', ($r['results'][0]['purchase']['voided'] ?? false) === true
    && $r['results'][0]['purchase']['void_reason'] === 'Mercancía devuelta', $r['results'] ?? $r);
check('su cantidad sale del stock y el costo vuelve al de la compra anterior',
    ($t = product($token, $tornillo))['stock'] == -15 && $t['last_cost'] == 1000, $t);
sync($token, [['type' => 'purchase_void', 'data' => ['id' => $compra2, 'reason' => 'Otra vez']]]);
check('anularla dos veces no resta dos veces', product($token, $tornillo)['stock'] == -15);

echo "Ventas simultáneas\n";
sync($token, [$purchaseOp(uuid(), [['product_id' => $tornillo, 'quantity' => 115, 'unit_cost' => 1000]])]);
check('stock de partida 100', product($token, $tornillo)['stock'] == 100);
$multi = curl_multi_init();
$handles = [];
for ($i = 0; $i < 12; $i++) {
    $ch = curl_init($base . '/sync');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . ($i % 2 ? $token : $seller)],
        CURLOPT_POSTFIELDS => json_encode(['cursor' => 0, 'changes' => [$invoiceOp(uuid(), [$line($tornillo, 2)])]])]);
    curl_multi_add_handle($multi, $ch);
    $handles[] = $ch;
}
do {
    curl_multi_exec($multi, $running);
    curl_multi_select($multi);
} while ($running > 0);
$ok = 0;
foreach ($handles as $ch) {
    $ok += (json_decode((string) curl_multi_getcontent($ch), true)['results'][0]['status'] ?? '') === 'ok' ? 1 : 0;
}
check('12 facturas a la vez se guardan todas', $ok === 12, $ok);
check('y el stock baja exactamente 24 (100 → 76)', product($token, $tornillo)['stock'] == 76, product($token, $tornillo));

echo "Portal web\n";
/** Navegador con sus propias cookies (como en multi_business_test). */
$browser = function () use ($base) {
    $jar = tempnam(sys_get_temp_dir(), 'inv');
    $csrf = '';
    return function (string $method, string $path, array $form = []) use ($base, $jar, &$csrf): array {
        $ch = curl_init($base . $path);
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
            CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, array_filter($form, fn($v) => $v instanceof CURLFile)
                ? $form + ['_csrf' => $csrf] : http_build_query($form + ['_csrf' => $csrf]));
        }
        $raw = (string) curl_exec($ch);
        $size = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $html = substr($raw, $size);
        preg_match('/^Location:\s*(\S+)/mi', substr($raw, 0, $size), $m);
        if (preg_match('/name="_csrf" value="([0-9a-f]+)"/', $html, $c)) {
            $csrf = $c[1];
        }
        return [curl_getinfo($ch, CURLINFO_HTTP_CODE), $html, $m[1] ?? null];
    };
};
$web = $browser();
$web('GET', '/admin/login?clasico=1');
$web('POST', '/admin/login', ['username' => 'ruben', 'password' => 'secreto1']);
[$st, $html] = $web('GET', '/admin/inventario');
check('la sección Inventario lista los artículos con su precio de venta', $st === 200 && str_contains($html, 'Tornillo 1/4')
    && str_contains($html, '$ 1.300,00'), $st);
[, $html] = $web('GET', '/admin/inventario?q=TOR-14');
check('busca por código', str_contains($html, 'Tornillo 1/4') && !str_contains($html, 'Clavo'), '');
[, $form] = $web('GET', '/admin/inventario/nuevo');
preg_match('/name="code" value="(P[A-Z2-9]{6})"/', $form, $code);
check('el formulario trae un código aleatorio y «Código automático» marcado', isset($code[1])
    && preg_match('/name="code_auto" value="1" checked/', $form) === 1, substr($form, 0, 200));
[$st, , $loc] = $web('POST', '/admin/inventario/nuevo', ['code_auto' => '1', 'auto_code' => $code[1] ?? '', 'code' => $code[1] ?? '', 'name' => 'Brocha 2"', 'unit' => '', 'factor' => '']);
check('crea un artículo desde la web', $st === 302 && str_ends_with((string) $loc, '/admin/inventario'), [$st, $loc]);
[, $html] = $web('GET', '/admin/inventario?q=brocha');
check('nace con UND y sin stock', str_contains($html, ($code[1] ?? 'x') . ' · UND') && str_contains($html, 'Sin stock'), '');
$brocha = sync($token, [])['products'];
$brochaId = array_values(array_filter($brocha, fn($p) => $p['name'] === 'Brocha 2"'))[0]['id'] ?? '';
[, $html] = $web('GET', '/admin/facturas/nueva');
check('en la factura, el artículo sin stock aparece con disponible 0',
    preg_match('/"id":"' . $brochaId . '"[^}]*"available":0/', $html) === 1, '');
$web('GET', '/admin/compras/nueva');
[$st, $html] = $web('POST', '/admin/compras/nueva', ['date' => '2026-10-10', 'supplier' => 'Pinturas', 'items' => [
    ['product_id' => '', 'description' => 'Algo que no existe', 'quantity' => '1', 'unit_cost' => '10']]]);
check('una compra sin elegir artículo pide elegirlo', str_contains($html, 'Elige cada artículo'), '');
[$st, , $loc] = $web('POST', '/admin/compras/nueva', ['date' => '2026-10-10', 'supplier' => 'Pinturas', 'items' => [
    ['product_id' => $brochaId, 'description' => 'Brocha 2"', 'quantity' => '10', 'unit_cost' => '4.000']]]);
check('registra la compra desde la web ("4.000" son cuatro mil)', $st === 302 && ($b = product($token, $brochaId))['stock'] == 10
    && $b['last_cost'] == 4000, [$st, $loc, product($token, $brochaId)]);
$web('GET', '/admin/facturas/nueva');
$invoiceForm = fn(int $qty) => ['client_name' => 'Cliente web', 'issue_date' => '2026-10-11', 'tax_rate' => '19',
    'items' => [['product_id' => $brochaId, 'description' => 'Brocha 2"', 'quantity' => (string) $qty, 'unit_price' => '5.200']]];
[$st, $html] = $web('POST', '/admin/facturas/nueva', $invoiceForm(11));
check('la web no deja vender más de lo que hay', $st === 200 && str_contains($html, 'Stock insuficiente') && product($token, $brochaId)['stock'] == 10, $st);
[$st, , $loc] = $web('POST', '/admin/facturas/nueva', $invoiceForm(10));
check('vende todo el stock', $st === 302 && product($token, $brochaId)['stock'] == 0, [$st, $loc]);
preg_match('#/admin/facturas/([0-9a-f-]{36})#', (string) $loc, $inv);
$web('GET', '/admin/facturas/' . ($inv[1] ?? '') . '/editar');
[$st, , $loc] = $web('POST', '/admin/facturas/' . ($inv[1] ?? '') . '/editar', $invoiceForm(8));
check('al editar cuenta lo que ya tenía la factura (10 reservados → 8)', $st === 302 && product($token, $brochaId)['stock'] == 2, [$st, product($token, $brochaId)]);
$web('GET', '/admin/emisor');
$web('POST', '/admin/emisor', ['name' => 'Ferretería', 'tax_id' => '900', 'currency' => '$', 'invoice_prefix' => 'F-',
    'default_tax_rate' => '19', 'sale_factor' => '1,5']);
[, $html] = $web('GET', '/admin/inventario?q=brocha');
check('el factor global se edita en el emisor y cambia el precio (4.000 × 1,5)', str_contains($html, '$ 6.000,00'), '');

$seller = $browser();
$seller('GET', '/admin/login?clasico=1');
[, $r] = call('GET', '/roles', null, $token);
$sellerRole = array_values(array_filter($r['roles'], fn($x) => $x['name'] === 'Vendedor'))[0]['id'];
call('PATCH', "/roles/$sellerRole", ['name' => 'Vendedor', 'permissions' => ['facturas', 'pagos', 'web']], $token);
$seller('POST', '/admin/login', ['username' => 'vera', 'password' => 'secreto2']);
[$st, $html] = $seller('GET', '/admin/resumen');
check('sin "Ver inventario" no aparece la sección', $st === 200 && !str_contains($html, '/admin/inventario'), $st);
[$st] = $seller('GET', '/admin/inventario');
check('ni se puede abrir (403)', $st === 403);
[$st] = $seller('GET', '/admin/compras');
check('sin permiso de compras no ve las compras (403)', $st === 403);
[$st] = $seller('GET', '/admin/inventario/nuevo');
check('ni crea artículos (403)', $st === 403);

echo "Código manual o automático\n";
require_once dirname(__DIR__, 2) . '/app/Domain/Xlsx.php';
$r = sync($token, [$productOp($a = uuid(), ['name' => 'Broca 6 mm', 'code' => ' brk-06 ', 'code_auto' => false])]);
check('con código manual se guarda el escrito, en mayúsculas', ($r['results'][0]['product']['code'] ?? '') === 'BRK-06', $r['results'] ?? $r);
$r = sync($token, [$productOp(uuid(), ['name' => 'Otro', 'code' => 'tor-14', 'code_auto' => false])]);
check('un código manual repetido se rechaza diciendo qué artículo lo tiene', ($r['results'][0]['status'] ?? '') === 'rejected'
    && str_contains($r['results'][0]['message'], 'TOR-14') && str_contains($r['results'][0]['message'], 'Tornillo 1/4')
    && $r['results'][0]['product'] === null, $r['results'] ?? $r);
foreach (['AB', 'CÓDIGO', 'TOR 14', str_repeat('A', 21), ''] as $bad) {
    $r = sync($token, [$productOp(uuid(), ['name' => 'Malo', 'code' => $bad, 'code_auto' => false])]);
    check("el código manual «{$bad}» se rechaza", ($r['results'][0]['status'] ?? '') === 'rejected', $r['results'] ?? $r);
}
$r = sync($token, [$productOp($b = uuid(), ['name' => 'Automático', 'code' => 'TOR-14', 'code_auto' => true])]);
check('con código automático un repetido se cambia por uno aleatorio', preg_match('/^P[A-Z2-9]{6}$/', $r['results'][0]['product']['code'] ?? '') === 1, $r['results'] ?? $r);
$r = sync($token, [$productOp($clavo, ['name' => 'Clavo 2"', 'code' => 'clv-2', 'unit' => 'UND', 'factor' => '1.5'])]);
$p = $r['results'][0]['product'] ?? [];
check('al editar se puede cambiar el código; stock y costo no cambian', ($p['code'] ?? '') === 'CLV-2' && $p['stock'] == 5 && $p['last_cost'] == 200, $p);
$r = sync($token, [$productOp($clavo, ['name' => 'Clavo cambiado', 'code' => 'BRK-06'])]);
check('al editar, un código de otro artículo se rechaza y devuelve el artículo sin cambios', ($r['results'][0]['status'] ?? '') === 'rejected'
    && str_contains($r['results'][0]['message'], 'Broca 6 mm') && ($r['results'][0]['product']['code'] ?? '') === 'CLV-2'
    && $r['results'][0]['product']['name'] === 'Clavo 2"', $r['results'] ?? $r);
$r = sync($token, [$productOp($clavo, ['name' => 'Clavo 2"', 'unit' => 'UND', 'factor' => '1.5'])]);
check('editar sin enviar el código (versiones anteriores de la app) lo conserva', ($r['results'][0]['product']['code'] ?? '') === 'CLV-2', $r['results'] ?? $r);
$r = sync($token, [$productOp($clavo, ['name' => 'Clavo 2"', 'code' => 'CLV-2', 'unit' => 'UND', 'factor' => '1.5'])]);
check('editar con su mismo código no es un repetido', ($r['results'][0]['status'] ?? '') === 'ok', $r['results'] ?? $r);

$web('GET', '/admin/inventario/nuevo');
[$st, , $loc] = $web('POST', '/admin/inventario/nuevo', ['code' => 'web-01', 'name' => 'Lija 120', 'unit' => '', 'factor' => '']);
check('en la web, sin «Código automático» se guarda el código escrito', $st === 302
    && str_contains($web('GET', '/admin/inventario?q=WEB-01')[1], 'Lija 120'), [$st, $loc]);
[$st, $html] = $web('POST', '/admin/inventario/nuevo', ['code' => 'WEB-01', 'name' => 'Lija 150', 'unit' => '', 'factor' => '']);
check('en la web, un código repetido muestra el error y conserva lo escrito', $st === 200 && str_contains($html, 'ya lo tiene el artículo «Lija 120»')
    && str_contains($html, 'value="WEB-01"') && str_contains($html, 'value="Lija 150"') && !preg_match('/name="code_auto" value="1" checked/', $html), $st);
[$st, $html] = $web('POST', '/admin/inventario/nuevo', ['code' => 'ñ1', 'name' => 'Lija 150', 'unit' => '', 'factor' => '']);
check('en la web, un código con formato no válido se rechaza', $st === 200 && str_contains($html, 'no es válido'), $st);
[$st] = $web('POST', '/admin/inventario/nuevo', ['code_auto' => '1', 'auto_code' => 'WEB-01', 'code' => 'WEB-01', 'name' => 'Lija 150', 'unit' => '', 'factor' => '']);
check('en la web, con «Código automático» un código ocupado se cambia por otro', $st === 302
    && preg_match('/Lija 150.*?(P[A-Z2-9]{6})/s', $web('GET', '/admin/inventario?q=lija+150')[1]) === 1, $st);
$lija = array_values(array_filter(sync($token, [])['products'], fn($p) => $p['code'] === 'WEB-01'))[0]['id'] ?? '';
[, $html] = $web('GET', "/admin/inventario/$lija");
check('al editar en la web el código es un campo editable', preg_match('/<input name="code" value="WEB-01"/', $html) === 1, '');
[$st] = $web('POST', "/admin/inventario/$lija", ['code' => 'web-02', 'name' => 'Lija 120', 'unit' => 'UND', 'factor' => '', 'active' => '1']);
check('y se cambia desde la web', $st === 302 && product($token, $lija)['code'] === 'WEB-02', $st);
[$st, $html] = $web('POST', "/admin/inventario/$lija", ['code' => 'BRK-06', 'name' => 'Lija 120', 'unit' => 'UND', 'factor' => '', 'active' => '1']);
check('pero no a uno de otro artículo', $st === 200 && str_contains($html, 'ya lo tiene') && product($token, $lija)['code'] === 'WEB-02', $st);

echo "Plantilla e importación de artículos\n";
[$st, $bytes] = $web('GET', '/admin/inventario/plantilla');
$sheet = App\Domain\Xlsx::read($bytes);
check('se descarga la plantilla de Excel con las columnas', $st === 200 && str_starts_with($bytes, 'PK')
    && array_values($sheet[1] ?? []) === ['Código', 'Nombre', 'Unidad', 'Factor propio'] && count($sheet) === 1, [$st, $sheet]);
[, $html] = $web('GET', '/admin/inventario');
check('el inventario tiene los botones de plantilla e importar', str_contains($html, '/admin/inventario/plantilla')
    && str_contains($html, '/admin/inventario/importar'), '');

$upload = function (string $content, string $name) use ($web): array {
    $file = tempnam(sys_get_temp_dir(), 'imp');
    file_put_contents($file, $content);
    $web('GET', '/admin/inventario/importar');
    return $web('POST', '/admin/inventario/importar', ['file' => new CURLFile($file, 'application/octet-stream', $name)]);
};
$before = count(sync($token, [])['products']);
$xlsx = App\Domain\Xlsx::build([['name' => 'Artículos', 'columns' => [['Código', 'text', 10], ['Nombre', 'text', 10], ['Unidad', 'text', 10], ['Factor propio', 'number', 10]], 'rows' => [
    ['imp-01', 'Martillo', 'und', 1.45],          // fila 2: bien, con código y factor
    ['', 'Pintura blanca', 'GAL', ''],            // fila 3: bien, código aleatorio
    ['', '', '', ''],                             // fila 4: vacía, se salta
    ['IMP-02', '', 'UND', ''],                    // fila 5: sin nombre
    ['X', 'Código corto', '', ''],                // fila 6: código no válido
    ['TOR-14', 'Repite código', '', ''],          // fila 7: código de otro artículo
    ['', 'Factor malo', '', '0'],                 // fila 8: factor fuera de rango
    ['', 'tornillo 1/4', '', ''],                 // fila 9: ya existe ese nombre
    ['IMP-01', 'Martillo grande', '', ''],        // fila 10: repite un código del mismo archivo
    [['v' => 1001, 't' => 'number'], 'Destornillador', '', '1,2'], // fila 11: código numérico, factor con coma
]]], '$');
[$st, $html] = $upload($xlsx, 'mis-articulos.xlsx');
$products = array_column(sync($token, [])['products'], null, 'code');
check('importa las filas válidas (3 artículos)', $st === 200 && str_contains($html, 'Se crearon 3 artículos')
    && count($products) === $before + 3, [$st, count($products) - $before]);
check('con su código, unidad y factor', ($products['IMP-01']['name'] ?? '') === 'Martillo' && $products['IMP-01']['unit'] === 'UND'
    && $products['IMP-01']['factor'] == 1.45 && ($products['1001']['factor'] ?? null) == 1.2, $products['IMP-01'] ?? $products);
$paint = array_values(array_filter($products, fn($p) => $p['name'] === 'Pintura blanca'))[0] ?? [];
check('sin código recibe uno aleatorio y sin factor usa el global', preg_match('/^P[A-Z2-9]{6}$/', $paint['code'] ?? '') === 1
    && $paint['unit'] === 'GAL' && $paint['factor'] === null, $paint);
preg_match_all('/Fila (\d+)/', $html, $m);
check('lista las filas que fallaron (5, 6, 7, 8, 9 y 10)', $m[1] === ['5', '6', '7', '8', '9', '10'], $m[1]);
check('con el motivo de cada una', str_contains($html, 'nombre del artículo es obligatorio') && str_contains($html, 'no es válido')
    && str_contains($html, 'ya lo tiene el artículo «Tornillo 1/4»') && str_contains($html, 'Ya existe un artículo con este nombre')
    && str_contains($html, 'ya lo tiene el artículo «Martillo»'), $html);
$sellerToken = call('POST', '/auth/login', ['username' => 'vera', 'password' => 'secreto2'])[1]['access_token'] ?? '';
check('el vendedor recibe los importados al sincronizar', count(sync($sellerToken, [])['products']) === $before + 3, '');
[$st, $html] = $upload($xlsx, 'mis-articulos.xlsx');
check('subir el mismo archivo otra vez no duplica nada', str_contains($html, 'No se creó ningún artículo')
    && count(sync($token, [])['products']) === $before + 3, $st);
$csv = mb_convert_encoding("Código;Nombre;Unidad;Factor propio\r\n;Tubería PVC ½\";M;1,1\r\nCSV-1;Cañería;;\r\n", 'Windows-1252', 'UTF-8');
[$st, $html] = $upload($csv, 'desde-excel.csv');
$products = array_column(sync($token, [])['products'], null, 'code');
check('también importa un CSV de Excel (con ; y tildes de Windows)', str_contains($html, 'Se crearon 2 artículos')
    && ($products['CSV-1']['name'] ?? '') === 'Cañería', $products['CSV-1'] ?? '');
[$st, $html] = $upload('esto no es un excel', 'malo.xlsx');
check('un archivo que no es Excel muestra un error', $st === 200 && str_contains($html, 'No se pudo leer el archivo'), $st);
[$st, $html] = $upload(App\Domain\Xlsx::build([['name' => 'X', 'columns' => [['Precio', 'text', 10]], 'rows' => [['1']]]], '$'), 'otro.xlsx');
check('sin la columna Nombre pide usar la plantilla', str_contains($html, 'La primera fila debe tener los títulos'), $st);
[$st] = $seller('GET', '/admin/inventario/plantilla');
check('sin permiso de artículos no descarga la plantilla (403)', $st === 403);
[$st] = $seller('GET', '/admin/inventario/importar');
check('ni importa (403)', $st === 403);

echo $failures === 0 ? "\nTODO CORRECTO\n" : "\n$failures PRUEBA(S) FALLIDA(S)\n";
exit($failures === 0 ? 0 : 1);
