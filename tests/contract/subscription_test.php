<?php

declare(strict_types=1);

/**
 * Suscripciones, contra una base de datos VACÍA y con el lector de pruebas
 * (no llama a Claude: el valor del comprobante es el texto "VALOR:<número>").
 *
 *   RECEIPT_READER=fake SUBSCRIPTIONS_ENFORCE=true php artisan serve --port=8080
 *   php tests/contract/subscription_test.php http://127.0.0.1:8080
 *
 * Cubre: precios y QR, ofertas para clientes nuevos/actuales, bloqueo de la
 * app sin suscripción, pago con comprobante obligatorio y valor verificado,
 * procesar (activa al nuevo y pide configurar el negocio) o rechazar,
 * renovación que suma desde el vencimiento, gracia y vencimiento.
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8080', '/');
$failures = 0;
date_default_timezone_set('America/Bogota');

function call(string $method, string $path, ?array $body = null, ?string $token = null, ?array $files = null): array
{
    global $base;
    $ch = curl_init($base . $path);
    $headers = $files === null ? ['Content-Type: application/json'] : [];
    if ($token) {
        $headers[] = "Authorization: Bearer $token";
    }
    $fields = $files === null ? ($body === null ? null : json_encode($body)) : ($body ?? []) + $files;
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => $fields,
        CURLOPT_HEADER => true,
    ]);
    $raw = (string) curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $head = substr($raw, 0, $headerSize);
    $content = substr($raw, $headerSize);
    return [$status, json_decode($content, true) ?? ['raw' => $content], $head, $content];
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

/** Imagen PNG válida (1×1) con el texto del valor al final, como "comprobante". */
function receipt(?float $amount, string $ext = 'png'): CURLFile
{
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    $content = $ext === 'pdf' ? "%PDF-1.4\n%comprobante\n" : $png;
    if ($amount !== null) {
        $content .= 'VALOR:' . $amount;
    }
    $path = tempnam(sys_get_temp_dir(), 'rcp') . ".$ext";
    file_put_contents($path, $content);
    return new CURLFile($path, $ext === 'pdf' ? 'application/pdf' : 'image/png', "comprobante.$ext");
}

$today = new DateTimeImmutable('today');
$day = fn(string $modify) => $today->modify($modify)->format('Y-m-d');

echo "Configuración de la plataforma\n";
[$s, $setup] = call('POST', '/auth/setup', ['business_name' => 'Vendora', 'name' => 'Rubén', 'username' => 'ruben', 'password' => 'secreto1']);
check('alta del superadministrador', $s === 200, $setup);
$root = $setup['access_token'] ?? '';
[$s, $me] = call('GET', '/auth/me', null, $root);
check('el negocio del superadministrador queda exento', ($me['subscription']['status'] ?? '') === 'exenta', $me);

[$s, $r] = call('PATCH', '/platform/subscription-settings', ['monthly_price' => 50000, 'annual_price' => 500000,
    'grace_days' => 3, 'warn_days' => 7, 'payment_key' => '@vendora', 'payment_holder' => 'Vendora SAS'], $root);
check('precios mensual y anual, gracia y llave', $s === 200 && $r['settings']['monthly_price'] === 50000.0
    && $r['settings']['payment_key'] === '@vendora', $r);
[$s, $r] = call('PATCH', '/platform/subscription-settings', ['monthly_price' => -1, 'annual_price' => 1], $root);
check('un precio negativo se rechaza (422)', $s === 422, $r);
[$s, $r] = call('POST', '/platform/subscription-settings/qr', [], $root, ['qr' => receipt(null, 'pdf')]);
check('se sube el PDF del QR', $s === 200 && $r['settings']['has_qr'] === true, $r);

echo "Cliente nuevo\n";
[$s, $r] = call('POST', '/businesses', ['name' => 'Tienda Nueva', 'include_me' => false,
    'admin' => ['name' => 'Ana', 'username' => 'ana', 'password' => 'secreto2']], $root);
check('el superadministrador crea el negocio con su administradora', $s === 200, $r);
$businessId = $r['business']['id'] ?? 0;
[, $login] = call('POST', '/auth/login', ['username' => 'ana', 'password' => 'secreto2']);
$ana = $login['access_token'] ?? '';
check('la administradora puede iniciar sesión', $ana !== '', $login);
check('el login avisa a la app que la cuenta está bloqueada (solo módulo de pago)',
    ($login['subscription']['blocked'] ?? null) === true && $login['subscription']['status'] === 'nueva', $login);

// Portal web: con la cuenta inactiva los módulos llevan a la página de pago.
$jar = tempnam(sys_get_temp_dir(), 'jar');
$web = function (string $method, string $path, array $form = []) use ($base, $jar): array {
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
        CURLOPT_POSTFIELDS => $method === 'POST' ? http_build_query($form) : null,
    ]);
    $raw = (string) curl_exec($ch);
    $size = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    preg_match('/^Location:\s*(\S+)/mi', substr($raw, 0, $size), $m);
    return [curl_getinfo($ch, CURLINFO_HTTP_CODE), substr($raw, $size), $m[1] ?? ''];
};
[, $html] = $web('GET', '/admin/login?clasico=1');
preg_match('/name="_csrf" value="([^"]+)"/', $html, $m);
$web('POST', '/admin/login', ['_csrf' => $m[1] ?? '', 'username' => 'ana', 'password' => 'secreto2']);
[$s, , $loc] = $web('GET', '/admin/facturas');
check('portal: con la cuenta inactiva los módulos llevan a la suscripción', $s === 302 && str_ends_with($loc, '/admin/suscripcion'), [$s, $loc]);
[$s, $html] = $web('GET', '/admin/suscripcion');
check('portal: la página de suscripción ofrece pagar y oculta los módulos',
    $s === 200 && str_contains($html, 'Enviar pago') && str_contains($html, 'suscripcion/qr') && !str_contains($html, '/admin/inventario'), $s);
[$s, $r] = call('POST', '/sync', ['cursor' => 0, 'changes' => []], $ana);
check('sin activar, la app no sincroniza (402)', $s === 402 && str_contains($r['error'] ?? '', 'aún no está activa'), $r);
[$s, $r] = call('GET', '/reports/cartera', null, $ana);
check('ni ve informes (402)', $s === 402, $r);
[$s, $mine] = call('GET', '/subscription', null, $ana);
check('ve su suscripción: nueva, bloqueada', $s === 200 && $mine['subscription']['status'] === 'nueva'
    && $mine['subscription']['blocked'] === true && $mine['subscription']['is_new'] === true, $mine);
check('ve el valor mensual y anual sin descuento', $mine['quotes']['monthly']['amount_due'] === 50000.0
    && $mine['quotes']['annual']['amount_due'] === 500000.0, $mine['quotes'] ?? $mine);
check('y la llave para pagar', ($mine['payment']['key'] ?? '') === '@vendora' && $mine['payment']['has_qr'] === true, $mine);
[$s, , $head] = call('GET', '/subscription/qr', null, $ana);
check('descarga el QR', $s === 200 && stripos($head, 'application/pdf') !== false, $head);
[$s] = call('GET', '/platform/subscriptions', null, $ana);
check('no ve las suscripciones de la plataforma (403)', $s === 403);

echo "Ofertas por temporada\n";
[$s, $r] = call('POST', '/platform/offers', ['name' => 'Bienvenida', 'description' => 'Empieza pagando menos', 'discount_type' => 'percent', 'discount_value' => 20,
    'applies_to' => 'new', 'plan' => 'monthly', 'starts_on' => $day('-1 day'), 'ends_on' => $day('+30 days')], $root);
check('oferta del 20 % para clientes nuevos en el plan mensual', $s === 201 && $r['offer']['current'] === true, $r);
$welcome = $r['offer']['id'] ?? 0;
[$s, $r] = call('POST', '/platform/offers', ['name' => 'Fidelidad', 'discount_type' => 'fixed', 'discount_value' => 10000,
    'applies_to' => 'existing', 'plan' => 'both', 'starts_on' => $day('-1 day'), 'ends_on' => $day('+30 days')], $root);
check('oferta fija de $10.000 para clientes actuales', $s === 201, $r);
[$s, $r] = call('POST', '/platform/offers', ['name' => 'Mala', 'discount_type' => 'percent', 'discount_value' => 150,
    'starts_on' => $day('today'), 'ends_on' => $day('today')], $root);
check('un porcentaje mayor a 100 se rechaza (422)', $s === 422, $r);
[$s, $r] = call('POST', '/platform/offers', ['name' => 'Al revés', 'discount_type' => 'fixed', 'discount_value' => 1,
    'starts_on' => $day('+2 days'), 'ends_on' => $day('today')], $root);
check('una oferta que termina antes de empezar se rechaza', $s === 422, $r);
[$s, $r] = call('POST', '/platform/offers', ['name' => 'Futura', 'discount_type' => 'percent', 'discount_value' => 90,
    'applies_to' => 'all', 'plan' => 'both', 'starts_on' => $day('+10 days'), 'ends_on' => $day('+20 days')], $root);
check('una oferta futura se guarda sin estar vigente', $s === 201 && $r['offer']['current'] === false, $r);
[$s, $r] = call('POST', '/platform/offers', ['name' => 'Larga', 'description' => str_repeat('a', 301), 'discount_value' => 5,
    'starts_on' => $day('today'), 'ends_on' => $day('today')], $root);
check('una descripción de más de 300 caracteres se rechaza', $s === 422, $r);
[$s, $r] = call('GET', '/subscription/offers');
$o = $r['offers'][0] ?? [];
check('sin iniciar sesión se ve solo la oferta vigente para clientes nuevos, explicada', $s === 200 && count($r['offers']) === 1
    && $o['name'] === 'Bienvenida' && $o['description'] === 'Empieza pagando menos'
    && str_starts_with($o['summary'], '20 % de descuento en tu primer pago, plan mensual.')
    && count($o['plans']) === 1 && $o['plans'][0]['base_amount'] === 50000.0 && $o['plans'][0]['amount_due'] === 40000.0, $r);
[, $html] = $web('GET', '/admin/suscripcion');
check('portal: la oferta se explica al elegir el plan', str_contains($html, 'Empieza pagando menos'));
[, $mine] = call('GET', '/subscription', null, $ana);
check('el cliente nuevo ve 40.000 en el mensual (oferta de bienvenida)', $mine['quotes']['monthly']['amount_due'] === 40000.0
    && $mine['quotes']['monthly']['discount_amount'] === 10000.0
    && ($mine['quotes']['monthly']['offer']['name'] ?? '') === 'Bienvenida', $mine['quotes']['monthly'] ?? $mine);
check('el anual no tiene descuento (la oferta es solo mensual y la de fidelidad no es para nuevos)',
    $mine['quotes']['annual']['amount_due'] === 500000.0, $mine['quotes']['annual'] ?? $mine);
[, $raw] = call('GET', '/subscription', null, $ana);
[, , , $body] = call('GET', '/subscription', null, $ana);
check('los valores van como decimales (40000.0)', str_contains($body, '"amount_due":40000.0'), substr($body, 0, 300));

echo "Pago con comprobante\n";
[$s, $r] = call('POST', '/subscription/payments', ['plan' => 'monthly'], $ana, []);
check('sin comprobante no se registra (422)', $s === 422 && str_contains($r['error'] ?? '', 'comprobante'), $r);
[$s, $r] = call('POST', '/subscription/payments', ['plan' => 'monthly'], $ana, ['proof' => receipt(50000)]);
check('un comprobante por otro valor se rechaza diciendo ambos valores', $s === 422
    && str_contains($r['error'] ?? '', '$ 50.000') && str_contains($r['error'], '$ 40.000'), $r);
[$s, $r] = call('POST', '/subscription/payments', ['plan' => 'semanal'], $ana, ['proof' => receipt(40000)]);
check('un plan que no existe se rechaza', $s === 422, $r);
[$s, $r] = call('POST', '/users', ['name' => 'Beto', 'username' => 'beto', 'password' => 'secreto3', 'role' => 'member'], $ana);
check('la administradora crea un vendedor', $s === 200, $r);
[, $l] = call('POST', '/auth/login', ['username' => 'beto', 'password' => 'secreto3']);
[$s, $r] = call('GET', '/subscription', null, $l['access_token'] ?? '');
check('el vendedor también ve cómo pagar (llave, QR y valores)', $s === 200 && ($r['can_pay'] ?? false) === true
    && $r['payment']['key'] === '@vendora' && isset($r['quotes']['monthly']), $r);
[$s, $r] = call('POST', '/subscription/payments', ['plan' => 'monthly'], $l['access_token'] ?? '', ['proof' => receipt(null)]);
check('si no se puede verificar el valor, el pago queda adjunto para que lo apruebe la plataforma',
    $s === 201 && $r['payment']['status'] === 'pending' && $r['payment']['read_status'] !== 'match'
    && str_contains($r['message'] ?? '', 'Valida con el administrador del aplicativo'), $r);
[$s, $r] = call('POST', '/platform/payments/' . ($r['payment']['id'] ?? 0) . '/reject', ['note' => 'Prueba'], $root);
check('la plataforma rechaza ese pago de prueba', $s === 200, $r);
[$s, $r] = call('POST', '/subscription/payments', ['plan' => 'monthly'], $ana, ['proof' => receipt(40000)]);
check('con el valor correcto queda en revisión y verificado', $s === 201 && $r['payment']['status'] === 'pending'
    && $r['payment']['read_status'] === 'match' && $r['payment']['read_amount'] === 40000.0
    && $r['payment']['is_new_client'] === true, $r);
$paymentId = $r['payment']['id'] ?? 0;
[$s, $r] = call('POST', '/subscription/payments', ['plan' => 'monthly'], $ana, ['proof' => receipt(40000)]);
check('no se envía otro pago mientras hay uno en revisión (409)', $s === 409, $r);
[$s, , $head] = call('GET', "/subscription/payments/$paymentId/proof", null, $ana);
check('la administradora ve su comprobante', $s === 200 && stripos($head, 'image/png') !== false, $head);

echo "Revisión del superadministrador\n";
[$s, $ov] = call('GET', '/platform/subscriptions', null, $root);
$row = current(array_filter($ov['businesses'] ?? [], fn($b) => $b['id'] === $businessId)) ?: [];
check('ve el negocio nuevo, inactivo, con un pago pendiente', $s === 200 && ($row['status'] ?? '') === 'nueva'
    && $row['pending_payments'] === 1 && $ov['summary']['pending_payments'] === 1 && $ov['summary']['inactive'] >= 1, $ov);
[$s, $r] = call('GET', '/platform/payments?status=pending', null, $root);
check('la lista de pagos pendientes', $s === 200 && count($r['payments']) === 1
    && $r['payments'][0]['business_name'] === 'Tienda Nueva' && $r['payments'][0]['offer_name'] === 'Bienvenida', $r);
[$s, , $head] = call('GET', "/platform/payments/$paymentId/proof", null, $root);
check('abre el comprobante', $s === 200 && stripos($head, 'image/png') !== false, $head);
[$s, $r] = call('POST', "/platform/payments/$paymentId/process", [], $root);
check('procesa el pago', $s === 200 && $r['payment']['status'] === 'approved', $r);
[$s, $synced] = call('POST', '/sync', ['cursor' => 0, 'changes' => []], $ana);
check('ya activa, la sincronización trae la suscripción desbloqueada', $s === 200 && ($synced['subscription']['blocked'] ?? null) === false, $synced);
[$s, , $loc] = $web('GET', '/admin/facturas');
check('portal: ya activa, los módulos vuelven a abrir', $s === 200, [$s, $loc]);
$monthEnd = $today->modify('+1 month')->modify('-1 day')->format('Y-m-d');
check('la cuenta queda activa por un mes', ($r['subscription']['status'] ?? '') === 'activa'
    && $r['subscription']['ends_on'] === $monthEnd && $r['payment']['period_start'] === $today->format('Y-m-d'), $r);
check('y como es nuevo, debe configurar los datos del negocio', $r['subscription']['onboarding_pending'] === true, $r);
[$s, $r] = call('POST', "/platform/payments/$paymentId/process", [], $root);
check('un pago no se procesa dos veces (409)', $s === 409, $r);
[$s, $r] = call('POST', '/sync', ['cursor' => 0, 'changes' => []], $ana);
check('ya sincroniza', $s === 200, $r);
[$s, $r] = call('POST', '/sync', ['cursor' => 0, 'changes' => [['type' => 'issuer_update', 'data' => ['name' => 'Tienda Nueva SAS', 'tax_id' => '900.123.456-7']]]], $ana);
check('configura los datos del negocio', $s === 200 && ($r['results'][0]['status'] ?? '') === 'ok', $r);
[$s, $r] = call('POST', '/subscription/onboarding', [], $ana);
check('y la configuración inicial queda completa', $s === 200 && $r['subscription']['onboarding_pending'] === false, $r);

echo "Renovación\n";
[, $mine] = call('GET', '/subscription', null, $ana);
check('ya no es nuevo: ve la oferta de fidelidad (50.000 − 10.000)', $mine['subscription']['is_new'] === false
    && $mine['quotes']['monthly']['amount_due'] === 40000.0
    && ($mine['quotes']['monthly']['offer']['name'] ?? '') === 'Fidelidad', $mine['quotes'] ?? $mine);
[$s, $r] = call('POST', '/subscription/payments', ['plan' => 'annual'], $ana, ['proof' => receipt(null)]);
check('un comprobante ilegible queda en revisión manual', $s === 201 && $r['payment']['read_status'] === 'unreadable', $r);
$unreadable = $r['payment']['id'] ?? 0;
[$s, $r] = call('POST', "/platform/payments/$unreadable/process", [], $root);
check('sin confirmar a mano no se procesa (422)', $s === 422, $r);
[$s, $r] = call('POST', "/platform/payments/$unreadable/reject", ['note' => ''], $root);
check('rechazar pide el motivo', $s === 422, $r);
[$s, $r] = call('POST', "/platform/payments/$unreadable/reject", ['note' => 'No se ve el valor'], $root);
check('se rechaza con motivo', $s === 200 && $r['payment']['status'] === 'rejected', $r);
[, $mine] = call('GET', '/subscription', null, $ana);
check('el cliente ve el rechazo y el motivo', ($mine['payments'][0]['status'] ?? '') === 'rejected'
    && $mine['payments'][0]['process_note'] === 'No se ve el valor', $mine['payments'] ?? $mine);
[$s, $r] = call('POST', '/subscription/payments', ['plan' => 'annual'], $ana, ['proof' => receipt(490000, 'pdf')]);
check('paga el anual con PDF (500.000 − 10.000)', $s === 201 && $r['payment']['read_status'] === 'match', $r);
$annual = $r['payment']['id'] ?? 0;
[$s, $r] = call('POST', "/platform/payments/$annual/process", [], $root);
$yearEnd = (new DateTimeImmutable($monthEnd))->modify('+1 day')->modify('+1 year')->modify('-1 day')->format('Y-m-d');
check('la renovación suma desde el vencimiento actual, no desde hoy', $s === 200
    && $r['subscription']['ends_on'] === $yearEnd && $r['subscription']['onboarding_pending'] === false, $r);

echo "Vencimiento y gracia\n";
[$s, $r] = call('PATCH', "/platform/subscriptions/$businessId", ['ends_on' => $day('+3 days')], $root);
check('a 3 días del vencimiento: por vencer', $s === 200 && $r['subscription']['status'] === 'por_vencer', $r);
[$s, $r] = call('PATCH', "/platform/subscriptions/$businessId", ['ends_on' => $day('-2 days')], $root);
check('vencida hace 2 días: en gracia', $r['subscription']['status'] === 'en_gracia' && !$r['subscription']['blocked'], $r);
[$s] = call('POST', '/sync', ['cursor' => 0, 'changes' => []], $ana);
check('en gracia todavía sincroniza', $s === 200);
[$s, $r] = call('PATCH', "/platform/subscriptions/$businessId", ['ends_on' => $day('-10 days')], $root);
check('vencida hace 10 días: vencida', $r['subscription']['status'] === 'vencida', $r);
[$s, $r] = call('POST', '/sync', ['cursor' => 0, 'changes' => []], $ana);
check('vencida no sincroniza (402) y dice que hay que renovar', $s === 402 && str_contains($r['error'] ?? '', 'venció'), $r);
call('PATCH', "/businesses/$businessId", ['active' => false], $root);
[$s, $r] = call('POST', '/subscription/payments', ['plan' => 'monthly'], $ana, ['proof' => receipt(40000)]);
check('con el negocio desactivado no puede entrar (401)', $s === 401, $r);
call('PATCH', "/businesses/$businessId", ['active' => true], $root);
[$s, $r] = call('POST', '/subscription/payments', ['plan' => 'monthly'], $ana, ['proof' => receipt(40000)]);
$renew = $r['payment']['id'] ?? 0;
call('PATCH', "/businesses/$businessId", ['active' => false], $root);
[$s, $r] = call('POST', "/platform/payments/$renew/process", [], $root);
check('al procesar, la suscripción vencida vuelve a empezar desde hoy', $s === 200
    && $r['subscription']['ends_on'] === $monthEnd && $r['subscription']['status'] === 'activa', $r);
[$s, $r] = call('GET', '/platform/subscriptions', null, $root);
$row = current(array_filter($r['businesses'] ?? [], fn($b) => $b['id'] === $businessId)) ?: [];
check('y el negocio desactivado se reactiva al procesar el pago', ($row['business_active'] ?? false) === true, $row);
echo "Descuento especial por negocio
";
[$s, $r] = call('PATCH', "/platform/subscriptions/$businessId", ['special_discount' => ['type' => 'percent', 'value' => 150]], $root);
check('un descuento especial de más del 100 % se rechaza', $s === 422, $r);
[$s, $r] = call('PATCH', "/platform/subscriptions/$businessId",
    ['special_discount' => ['type' => 'percent', 'value' => 10, 'note' => 'Negociado por volumen']], $root);
check('el superadministrador da un descuento especial al negocio', $s === 200
    && $r['subscription']['special_discount']['label'] === '10 %', $r);
[, $mine] = call('GET', '/subscription', null, $ana);
$q = $mine['quotes']['monthly'] ?? [];
$rest = ($q['base_amount'] ?? 0) - ($q['offer_discount'] ?? 0);
check('se suma al de la oferta: 10 % sobre lo que queda tras la oferta', ($q['special_amount'] ?? 0) == round($rest * 0.1, 2)
    && $q['amount_due'] == round($rest - $rest * 0.1, 2) && $q['discount_amount'] == $q['offer_discount'] + $q['special_amount'], $q);
[$s, $r] = call('PATCH', "/platform/subscriptions/$businessId",
    ['special_discount' => ['type' => 'fixed', 'value' => 5000, 'until' => date('Y-m-d', strtotime('-1 day'))]], $root);
[, $mine] = call('GET', '/subscription', null, $ana);
check('un descuento especial con fecha vencida ya no se aplica', ($mine['quotes']['monthly']['special_amount'] ?? -1) == 0, $mine['quotes'] ?? $mine);
[$s, $r] = call('PATCH', "/platform/subscriptions/$businessId", ['special_discount' => null], $root);
check('y se puede quitar', $s === 200 && $r['subscription']['special_discount'] === null, $r);
[$s, $r] = call('PATCH', "/platform/subscriptions/$businessId", ['exempt' => true], $root);
check('el superadministrador puede dejar un negocio exento', $r['subscription']['status'] === 'exenta', $r);
[$s, $r] = call('DELETE', "/platform/offers/$welcome", null, $root);
check('y eliminar una oferta', $s === 200, $r);

echo "Historial de pagos\n";
[$s, $all] = call('GET', '/platform/payments', null, $root);
check('trae todos los pagos con sus totales', $s === 200 && $all['total'] === count($all['payments'])
    && $all['summary']['approved'] > 0 && $all['summary']['rejected'] > 0, $all['summary'] ?? $all);
$approved = array_filter($all['payments'], fn($p) => $p['status'] === 'approved');
check('el total aprobado suma solo los pagos aprobados',
    abs($all['summary']['approved_amount'] - array_sum(array_column($approved, 'amount_due'))) < 0.01, $all['summary']);
[, $r] = call('GET', "/platform/payments?business_id=$businessId&status=approved", null, $root);
check('filtra por negocio y estado', $r['total'] > 0
    && array_unique(array_column($r['payments'], 'business_id')) === [$businessId]
    && array_unique(array_column($r['payments'], 'status')) === ['approved'], $r);
[, $r] = call('GET', '/platform/payments?business_id=999999', null, $root);
check('un negocio sin pagos sale vacío', $r['total'] === 0 && $r['payments'] === [], $r);
[, $r] = call('GET', '/platform/payments?from=' . $day('today') . '&to=' . $day('today'), null, $root);
check('las fechas incluyen el día completo', $r['total'] === $all['total'], $r['total'] ?? $r);
[, $r] = call('GET', '/platform/payments?to=' . $day('-1 day'), null, $root);
check('y dejan fuera los pagos posteriores', $r['total'] === 0, $r['total'] ?? $r);
[$s, $r] = call('GET', '/platform/payments?from=ayer', null, $root);
check('una fecha no válida se rechaza (422)', $s === 422, $r);
[, $r] = call('GET', '/platform/payments?page=2', null, $root);
check('la página siguiente conserva los totales', $r['payments'] === [] && $r['total'] === $all['total'], $r);
[$s, $r] = call('GET', '/platform/payments', null, $ana);
check('un cliente no ve el historial de la plataforma (403)', $s === 403, $r);

echo "Informe de ingresos\n";
$setSub = fn(array $d) => call('PATCH', "/platform/subscriptions/$businessId", $d, $root);
$income = fn() => call('GET', '/platform/income', null, $root)[1];
$dueIds = fn(array $r) => array_column($r['current']['due'], 'business_id');
$before = $income();
check('lo recibido este mes son los pagos aprobados', count($before['months']) === 12
    && $before['current']['received'] == $all['summary']['approved_amount']
    && end($before['months'])['received'] == $before['current']['received'], $before);
check('un negocio exento no se espera que pague', !in_array($businessId, $dueIds($before), true), $before['current']);
$setSub(['exempt' => false, 'plan' => 'monthly', 'ends_on' => date('Y-m-t')]);
[, $mine] = call('GET', '/subscription', null, $ana);
$price = $mine['quotes']['monthly']['amount_due'];
$r = $income();
check('el que vence este mes suma su precio con descuento', in_array($businessId, $dueIds($r), true)
    && abs($r['current']['to_collect'] - $before['current']['to_collect'] - $price) < 0.01
    && abs($r['current']['expected'] - $r['current']['received'] - $r['current']['in_review'] - $r['current']['to_collect']) < 0.01, $r['current']);
check('y con plan mensual vuelve a pagar el próximo mes', $r['next']['count'] === $before['next']['count'] + 1, $r['next']);
$setSub(['plan' => 'annual', 'ends_on' => date('Y-m-t')]);
$r = $income();
check('con plan anual solo paga este mes', in_array($businessId, $dueIds($r), true)
    && $r['next']['count'] === $before['next']['count'], $r);
$setSub(['plan' => 'annual', 'ends_on' => (new DateTimeImmutable('first day of next month'))->format('Y-m-d')]);
$r = $income();
check('el que vence el próximo mes solo cuenta en el próximo', !in_array($businessId, $dueIds($r), true)
    && $r['next']['count'] === $before['next']['count'] + 1, $r);
$setSub(['plan' => 'monthly', 'ends_on' => date('Y-m-t')]);
[$s, $sent] = call('POST', '/subscription/payments', ['plan' => 'monthly'], $ana, ['proof' => receipt($price)]);
$r = $income();
check('al enviar el pago pasa a "en revisión" sin contarse dos veces', $s === 201 && !in_array($businessId, $dueIds($r), true)
    && $r['current']['in_review'] == $before['current']['in_review'] + $price
    && $r['next']['count'] === $before['next']['count'] + 1, [$sent, $r]);
call('POST', '/platform/payments/' . ($sent['payment']['id'] ?? 0) . '/reject', ['note' => 'Prueba'], $root);
$setSub(['exempt' => true]);
[$s] = call('GET', '/platform/income', null, $ana);
check('un cliente no ve los ingresos (403)', $s === 403, $s);

echo "Crear cuenta desde la app\n";
$new = ['business_name' => 'Café Luna', 'name' => 'Luna', 'username' => 'luna', 'password' => 'secreto3'];
[$s, $r] = call('POST', '/auth/register', ['password' => '123'] + $new);
check('una contraseña corta se rechaza (422)', $s === 422, $r);
[$s, $r] = call('POST', '/auth/register', ['username' => 'ana'] + $new);
check('un usuario que ya existe se rechaza (409)', $s === 409, $r);
[, $r] = call('GET', '/platform/subscriptions', null, $root);
check('y no deja un negocio a medias', !in_array('Café Luna', array_column($r['businesses'], 'name'), true), $r);
[$s, $reg] = call('POST', '/auth/register', $new);
$luna = $reg['access_token'] ?? '';
$lunaBusiness = $reg['business']['id'] ?? 0;
check('crea la cuenta y entra', $s === 201 && $luna !== '' && $reg['business']['name'] === 'Café Luna', $reg);
check('con el rol Vendedor, que puede configurar el negocio pero no administrar', $reg['user']['role_name'] === 'Vendedor'
    && $reg['user']['role'] === 'member' && $reg['user']['is_superadmin'] === false
    && $reg['user']['permissions'] === ['facturas', 'pagos', 'inventario', 'emisor', 'web'], $reg);
check('queda bloqueada hasta pagar', $reg['subscription']['blocked'] === true && $reg['subscription']['status'] === 'nueva', $reg);
[$s, $r] = call('PATCH', '/issuer', ['name' => 'X', 'tax_id' => '1'], $luna);
check('antes de enviar el comprobante no configura el negocio (402)', $s === 402, $r);
[, $mine] = call('GET', '/subscription', null, $luna);
[$s, $paid] = call('POST', '/subscription/payments', ['plan' => 'monthly'], $luna,
    ['proof' => receipt($mine['quotes']['monthly']['amount_due'])]);
check('al enviar el comprobante se le pide configurar el negocio', $s === 201
    && $paid['subscription']['onboarding_pending'] === true && $paid['subscription']['blocked'] === true, $paid);
[$s, $r] = call('GET', '/issuer', null, $luna);
check('ve los datos con el nombre que registró', $s === 200 && $r['issuer']['name'] === 'Café Luna', $r);
$logo = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
[$s, $r] = call('PATCH', '/issuer', ['logo' => base64_encode('no es imagen')], $luna);
check('un logo que no es imagen se rechaza (422)', $s === 422, $r);
[$s, $r] = call('PATCH', '/issuer', ['name' => 'Café Luna SAS', 'tax_id' => '900.1', 'logo' => $logo], $luna);
check('guarda los datos y el logo con el pago en revisión', $s === 200 && $r['issuer']['logo'] === $logo
    && $r['subscription']['onboarding_pending'] === false, $r);
[$s] = call('POST', '/sync', ['cursor' => 0, 'changes' => []], $luna);
check('lo demás sigue bloqueado hasta aprobar el pago (402)', $s === 402, $s);
[$s, $r] = call('POST', "/platform/payments/{$paid['payment']['id']}/process", [], $root);
check('al aprobar queda activa y no se le pide configurar otra vez', $s === 200
    && $r['subscription']['status'] === 'activa' && $r['subscription']['onboarding_pending'] === false, $r);
[$s, $r] = call('POST', '/sync', ['cursor' => 0, 'changes' => []], $luna);
check('y la app recibe los datos y el logo', $s === 200 && $r['issuer']['name'] === 'Café Luna SAS' && $r['issuer']['logo'] === $logo, $r);
echo "Crear cuenta desde el portal\n";
$jar2 = tempnam(sys_get_temp_dir(), 'jar');
$web2 = function (string $method, string $path, array $form = [], bool $multipart = false) use ($base, $jar2): array {
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
        CURLOPT_COOKIEJAR => $jar2, CURLOPT_COOKIEFILE => $jar2,
        CURLOPT_POSTFIELDS => $method === 'POST' ? ($multipart ? $form : http_build_query($form)) : null,
    ]);
    $raw = (string) curl_exec($ch);
    $size = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    preg_match('/^Location:\s*(\S+)/mi', substr($raw, 0, $size), $m);
    return [curl_getinfo($ch, CURLINFO_HTTP_CODE), substr($raw, $size), $m[1] ?? ''];
};
[, $html] = $web2('GET', '/admin/login?clasico=1');
check('portal: la entrada ofrece crear cuenta', str_contains($html, '/admin/crear-cuenta'));
[, $html] = $web2('GET', '/admin/crear-cuenta');
preg_match('/name="_csrf" value="([^"]+)"/', $html, $m);
$form = ['_csrf' => $m[1] ?? '', 'business_name' => 'Taller Sol', 'name' => 'Sol', 'username' => 'sol', 'password' => 'secreto4', 'password2' => 'otra'];
[$s, $html] = $web2('POST', '/admin/crear-cuenta', $form);
check('portal: contraseñas distintas, vuelve al formulario con lo escrito', $s === 200
    && str_contains($html, 'no coinciden') && str_contains($html, 'Taller Sol'), $s);
[$s, , $loc] = $web2('POST', '/admin/crear-cuenta', ['password2' => 'secreto4'] + $form);
check('portal: crea la cuenta y pasa a pagar', $s === 302 && str_ends_with($loc, '/admin/suscripcion'), [$s, $loc]);
[$s, , $loc] = $web2('GET', '/admin/emisor');
check('portal: sin comprobante no configura el negocio', $s === 302 && str_ends_with($loc, '/admin/suscripcion'), [$s, $loc]);
[$s, , $loc] = $web2('POST', '/admin/suscripcion/pagar', ['_csrf' => $form['_csrf'], 'plan' => 'monthly',
    'proof' => receipt($mine['quotes']['monthly']['amount_due'])], true);
check('portal: al enviar el comprobante pasa a los datos del negocio', $s === 302 && str_ends_with($loc, '/admin/emisor'), [$s, $loc]);
[$s, $html] = $web2('GET', '/admin/emisor');
check('portal: y los abre con el pago en revisión', $s === 200 && str_contains($html, 'Configura tu negocio'), $s);
[$s, , $loc] = $web2('POST', '/admin/emisor', ['_csrf' => $form['_csrf'], 'name' => 'Taller Sol', 'tax_id' => '901',
    'currency' => '$', 'default_tax_rate' => '19', 'sale_factor' => '1,3']);
check('portal: guarda los datos y vuelve a la suscripción', $s === 302 && str_ends_with($loc, '/admin/suscripcion'), [$s, $loc]);
[$s, , $loc] = $web2('GET', '/admin/facturas');
check('portal: los módulos siguen bloqueados hasta aprobar', $s === 302 && str_ends_with($loc, '/admin/suscripcion'), [$s, $loc]);
unlink($jar2);

for ($i = 0; $i < 25; $i++) {
    [$s] = call('POST', '/auth/register', ['username' => "masivo$i"] + $new);
    if ($s === 429) {
        break;
    }
}
check('limita las altas masivas desde una misma conexión (429)', $s === 429, $s);

echo $failures === 0 ? "\nTODO CORRECTO\n" : "\n$failures PRUEBA(S) FALLIDA(S)\n";
exit($failures === 0 ? 0 : 1);
