<?php

declare(strict_types=1);

namespace App\Domain;

use App\Domain\Receipts\ReceiptReader;
use DateTimeImmutable;

/**
 * Suscripciones de los negocios a la plataforma.
 *
 * - Precio mensual y anual, y ofertas por temporada que se aplican al próximo
 *   pago (a clientes nuevos, a los que ya existen o a todos).
 * - El negocio paga por llave y adjunta el comprobante (obligatorio); se lee el
 *   valor del comprobante y debe coincidir con el valor a pagar.
 * - El superadministrador procesa el pago: activa o renueva la suscripción. Si
 *   era un cliente nuevo, su administrador pasa a configurar los datos del negocio.
 *
 * Estados: exenta, activa, por_vencer, en_gracia (vencida pero aún con acceso),
 * vencida y nueva (nunca activada). "vencida" y "nueva" no pueden usar la app.
 */
final class SubscriptionService
{
    public const PLANS = ['monthly' => 'Mensual', 'annual' => 'Anual'];
    public const STATUS_LABELS = [
        'exenta' => 'Exenta', 'activa' => 'Activa', 'por_vencer' => 'Por vencer',
        'en_gracia' => 'Vencida (en gracia)', 'vencida' => 'Vencida', 'nueva' => 'Nueva (sin activar)',
    ];
    private const MAX_PROOF_BYTES = 8 * 1024 * 1024;
    public const PROOF_TYPES = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif',
        'application/pdf' => 'pdf',
    ];

    // ------------------------------------------------------------ configuración

    public static function settings(): array
    {
        $s = Database::one('SELECT * FROM subscription_settings WHERE id = 1')
            ?? ['monthly_price' => 0, 'annual_price' => 0, 'grace_days' => 3, 'warn_days' => 7,
                'payment_key' => '', 'payment_holder' => '', 'qr_path' => null, 'qr_mime' => null];
        return [
            'monthly_price' => (float) $s['monthly_price'],
            'annual_price' => (float) $s['annual_price'],
            'grace_days' => (int) $s['grace_days'],
            'warn_days' => (int) $s['warn_days'],
            'payment_key' => (string) $s['payment_key'],
            'payment_holder' => (string) $s['payment_holder'],
            'has_qr' => !empty($s['qr_path']) && is_file(self::path($s['qr_path'])),
            'qr_mime' => $s['qr_mime'],
        ];
    }

    /** {monthly_price, annual_price, grace_days, warn_days, payment_key, payment_holder} */
    public static function updateSettings(array $d): array
    {
        $monthly = self::money($d['monthly_price'] ?? null, 'el precio mensual');
        $annual = self::money($d['annual_price'] ?? null, 'el precio anual');
        $grace = self::intRange($d['grace_days'] ?? 3, 0, 60, 'Los días de gracia van de 0 a 60.');
        $warn = self::intRange($d['warn_days'] ?? 7, 1, 60, 'El aviso de vencimiento va de 1 a 60 días.');
        $key = trim((string) ($d['payment_key'] ?? ''));
        $holder = trim((string) ($d['payment_holder'] ?? ''));
        if (mb_strlen($key) > 120 || mb_strlen($holder) > 150) {
            throw new ApiException(422, 'La llave o el titular son demasiado largos.');
        }
        Database::exec('INSERT IGNORE INTO subscription_settings (id) VALUES (1)');
        Database::exec(
            'UPDATE subscription_settings SET monthly_price = ?, annual_price = ?, grace_days = ?, warn_days = ?,
             payment_key = ?, payment_holder = ? WHERE id = 1',
            [$monthly, $annual, $grace, $warn, $key, $holder],
        );
        return self::settings();
    }

    /** Guarda el PDF o la imagen con el QR del banco para pagar por llave. */
    public static function setQr(string $tmpPath, string $mime): array
    {
        if (!in_array($mime, ['application/pdf', 'image/png', 'image/jpeg', 'image/webp'], true)) {
            throw new ApiException(422, 'El QR debe ser un PDF o una imagen PNG, JPG o WEBP.');
        }
        if (filesize($tmpPath) > self::MAX_PROOF_BYTES) {
            throw new ApiException(422, 'El archivo del QR supera los 8 MB.');
        }
        $old = Database::one('SELECT qr_path FROM subscription_settings WHERE id = 1');
        $name = 'qr-' . bin2hex(random_bytes(8)) . '.' . (self::PROOF_TYPES[$mime] ?? 'bin');
        self::store($tmpPath, $name);
        Database::exec('INSERT IGNORE INTO subscription_settings (id) VALUES (1)');
        Database::exec('UPDATE subscription_settings SET qr_path = ?, qr_mime = ? WHERE id = 1', [$name, $mime]);
        if (!empty($old['qr_path'])) {
            @unlink(self::path($old['qr_path']));
        }
        return self::settings();
    }

    /** [ruta absoluta, mime] del QR, o null. */
    public static function qrFile(): ?array
    {
        $s = Database::one('SELECT qr_path, qr_mime FROM subscription_settings WHERE id = 1');
        if (empty($s['qr_path']) || !is_file(self::path($s['qr_path']))) {
            return null;
        }
        return [self::path($s['qr_path']), $s['qr_mime']];
    }

    // ------------------------------------------------------------------ ofertas

    public static function offers(): array
    {
        $today = self::today();
        return array_map(fn($o) => self::offerOut($o, $today),
            Database::all('SELECT * FROM subscription_offers ORDER BY starts_on DESC, id DESC'));
    }

    public static function saveOffer(?int $id, array $d): array
    {
        $name = trim((string) ($d['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 120) {
            throw new ApiException(422, 'Ponle un nombre a la oferta (máximo 120 caracteres).');
        }
        $description = Validate::text($d['description'] ?? '', 'La descripción', 300);
        $type = $d['discount_type'] ?? 'percent';
        if (!in_array($type, ['percent', 'fixed'], true)) {
            throw new ApiException(422, 'El descuento debe ser en porcentaje o un valor fijo.');
        }
        $value = self::money($d['discount_value'] ?? null, 'el descuento');
        if ($value <= 0 || ($type === 'percent' && $value > 100)) {
            throw new ApiException(422, $type === 'percent'
                ? 'El porcentaje de descuento va de 1 a 100.' : 'El descuento debe ser mayor que cero.');
        }
        $appliesTo = $d['applies_to'] ?? 'all';
        if (!in_array($appliesTo, ['all', 'new', 'existing'], true)) {
            throw new ApiException(422, 'Indica si la oferta es para clientes nuevos, actuales o todos.');
        }
        $plan = $d['plan'] ?? 'both';
        if (!in_array($plan, ['both', 'monthly', 'annual'], true)) {
            throw new ApiException(422, 'Indica a qué plan se aplica la oferta.');
        }
        $starts = self::date($d['starts_on'] ?? null, 'la fecha de inicio');
        $ends = self::date($d['ends_on'] ?? null, 'la fecha de fin');
        if ($ends < $starts) {
            throw new ApiException(422, 'La oferta no puede terminar antes de empezar.');
        }
        $active = array_key_exists('active', $d) ? ($d['active'] ? 1 : 0) : 1;
        $params = [$name, $description, $type, $value, $appliesTo, $plan, $starts, $ends, $active];
        if ($id === null) {
            Database::exec('INSERT INTO subscription_offers (name, description, discount_type, discount_value, applies_to, plan,
                starts_on, ends_on, active) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)', $params);
            $id = (int) Database::pdo()->lastInsertId();
        } else {
            self::findOffer($id);
            Database::exec('UPDATE subscription_offers SET name = ?, description = ?, discount_type = ?, discount_value = ?, applies_to = ?,
                plan = ?, starts_on = ?, ends_on = ?, active = ? WHERE id = ?', [...$params, $id]);
        }
        return self::offerOut(self::findOffer($id), self::today());
    }

    public static function deleteOffer(int $id): void
    {
        self::findOffer($id);
        Database::exec('DELETE FROM subscription_offers WHERE id = ?', [$id]);
    }

    // ----------------------------------------------------------- estado y precio

    /** Estado de la suscripción de un negocio. */
    public static function state(int $businessId, ?array $settings = null): array
    {
        $settings ??= self::settings();
        $row = Database::one('SELECT * FROM subscriptions WHERE business_id = ?', [$businessId]);
        $today = self::today();
        $endsOn = $row['ends_on'] ?? null;
        $daysLeft = $endsOn ? self::days($today, $endsOn) : null;
        if ($row && $row['exempt']) {
            $status = 'exenta';
        } elseif ($endsOn === null) {
            $status = 'nueva';
        } elseif ($daysLeft >= 0) {
            $status = $daysLeft <= $settings['warn_days'] ? 'por_vencer' : 'activa';
        } elseif (-$daysLeft <= $settings['grace_days']) {
            $status = 'en_gracia';
        } else {
            $status = 'vencida';
        }
        return [
            'status' => $status,
            'status_label' => self::STATUS_LABELS[$status],
            'blocked' => in_array($status, ['nueva', 'vencida'], true),
            'is_new' => $endsOn === null && !($row['exempt'] ?? false),
            'plan' => $row['plan'] ?? null,
            'ends_on' => $endsOn,
            'days_left' => $daysLeft,
            'exempt' => (bool) ($row['exempt'] ?? false),
            'activated_at' => $row['activated_at'] ?? null,
            'onboarding_pending' => (bool) ($row['onboarding_pending'] ?? false),
            'special_discount' => self::special($row, $today),
        ];
    }

    /** Descuento especial vigente del negocio (null si no tiene o ya venció). */
    private static function special(?array $row, string $today): ?array
    {
        if (!$row || $row['special_type'] === null || (float) $row['special_value'] <= 0) {
            return null;
        }
        if ($row['special_until'] !== null && $row['special_until'] < $today) {
            return null;
        }
        return [
            'type' => $row['special_type'],
            'value' => (float) $row['special_value'],
            'until' => $row['special_until'],
            'note' => $row['special_note'],
            'label' => $row['special_type'] === 'percent'
                ? rtrim(rtrim(number_format((float) $row['special_value'], 2, ',', '.'), '0'), ',') . ' %'
                : self::fmt((float) $row['special_value']),
        ];
    }

    /** Valor del próximo pago de un negocio en un plan, con la mejor oferta vigente. */
    public static function quote(int $businessId, string $plan, ?array $state = null, ?string $on = null): array
    {
        if (!isset(self::PLANS[$plan])) {
            throw new ApiException(422, 'Elige el plan: mensual o anual.');
        }
        $settings = self::settings();
        $state ??= self::state($businessId, $settings);
        $base = $plan === 'annual' ? $settings['annual_price'] : $settings['monthly_price'];
        $offer = null;
        $discount = 0.0;
        if ($base > 0) {
            $today = $on ?? self::today();
            foreach (Database::all(
                'SELECT * FROM subscription_offers WHERE active = 1 AND starts_on <= ? AND ends_on >= ?
                 AND plan IN (\'both\', ?) AND applies_to IN (\'all\', ?)',
                [$today, $today, $plan, $state['is_new'] ? 'new' : 'existing'],
            ) as $o) {
                $d = $o['discount_type'] === 'percent'
                    ? round($base * (float) $o['discount_value'] / 100, 2)
                    : min($base, (float) $o['discount_value']);
                if ($d > $discount) {
                    [$discount, $offer] = [$d, $o];
                }
            }
        }
        // Descuento especial del negocio: se suma al de la oferta y se aplica
        // sobre lo que queda después de ella.
        $special = $state['special_discount'] ?? null;
        if ($on !== null && ($special['until'] ?? $on) < $on) {
            $special = null; // para esa fecha ya habrá vencido
        }
        $specialAmount = 0.0;
        if ($special && $base > 0) {
            $rest = $base - $discount;
            $specialAmount = $special['type'] === 'percent'
                ? round($rest * min(100, $special['value']) / 100, 2)
                : min($rest, $special['value']);
        }
        return [
            'plan' => $plan,
            'plan_label' => self::PLANS[$plan],
            'base_amount' => $base,
            'offer_discount' => $discount,
            'special_amount' => $specialAmount,
            'discount_amount' => round($discount + $specialAmount, 2),
            'amount_due' => round($base - $discount - $specialAmount, 2),
            'offer' => $offer ? self::offerForClient($offer) : null,
            'special' => $special && $specialAmount > 0 ? $special : null,
        ];
    }

    /** La oferta como se le explica al cliente. */
    private static function offerForClient(array $o): array
    {
        $discount = $o['discount_type'] === 'percent'
            ? rtrim(rtrim(number_format((float) $o['discount_value'], 2, ',', '.'), '0'), ',') . ' %'
            : self::fmt((float) $o['discount_value']);
        $when = $o['applies_to'] === 'new' ? 'en tu primer pago' : 'en el pago de tu suscripción';
        $plan = ['both' => 'plan mensual o anual', 'monthly' => 'plan mensual', 'annual' => 'plan anual'][$o['plan']];
        return [
            'id' => (int) $o['id'],
            'name' => $o['name'],
            'description' => $o['description'] ?? '',
            'summary' => "$discount de descuento $when, $plan. Válida hasta el "
                . (new DateTimeImmutable($o['ends_on']))->format('d/m/Y') . '.',
            'ends_on' => $o['ends_on'],
        ];
    }

    /**
     * Ofertas vigentes para quien va a crear su cuenta (público), cada una con
     * los planes en los que se aplica y su precio.
     */
    public static function newClientOffers(): array
    {
        $offers = [];
        foreach (array_keys(self::PLANS) as $plan) {
            $quote = self::quote(0, $plan, ['is_new' => true]);
            if ($quote['offer'] === null) {
                continue;
            }
            $offers[$quote['offer']['id']] ??= $quote['offer'] + ['plans' => []];
            $offers[$quote['offer']['id']]['plans'][] = [
                'plan' => $plan,
                'plan_label' => $quote['plan_label'],
                'base_amount' => $quote['base_amount'],
                'amount_due' => $quote['amount_due'],
            ];
        }
        return array_values($offers);
    }

    /** Lo que ve el administrador del negocio en "Mi suscripción". */
    public static function forBusiness(int $businessId): array
    {
        $settings = self::settings();
        $state = self::state($businessId, $settings);
        return [
            'business' => self::businessName($businessId),
            'subscription' => $state,
            'quotes' => [
                'monthly' => self::quote($businessId, 'monthly', $state),
                'annual' => self::quote($businessId, 'annual', $state),
            ],
            'payment' => [
                'key' => $settings['payment_key'],
                'holder' => $settings['payment_holder'],
                'has_qr' => $settings['has_qr'],
                'qr_mime' => $settings['qr_mime'],
            ],
            'payments' => self::payments($businessId),
        ];
    }

    /**
     * Estado tal como aplica a este usuario: el superadministrador (o con el
     * bloqueo desactivado) nunca queda bloqueado. Lo usan la app y el portal
     * para dejar solo el módulo de pago cuando la cuenta está inactiva.
     */
    public static function forUser(array $ctx): array
    {
        $state = self::state((int) $ctx['business_id']);
        if (!config('vendora.subscriptions.enforce', true) || !empty($ctx['is_superadmin'])) {
            $state['blocked'] = false;
        }
        // Con la cuenta bloqueada, los datos del negocio se configuran solo si
        // ya envió un comprobante que está en revisión.
        $state['can_configure'] = !$state['blocked'] || Database::one(
            'SELECT id FROM subscription_payments WHERE business_id = ? AND status = \'pending\'', [(int) $ctx['business_id']]) !== null;
        return $state;
    }

    /**
     * Mensaje para quien acaba de enviar el pago, según la lectura del
     * comprobante. Si la IA no pudo verificar el valor, el pago queda
     * adjunto para que lo apruebe el administrador del aplicativo.
     */
    public static function paymentMessage(array $payment): string
    {
        return $payment['read_status'] === 'match'
            ? 'Pago enviado. El valor del comprobante coincide con el valor a pagar; '
                . 'se activará en cuanto el administrador del aplicativo lo apruebe.'
            : 'No pudimos verificar automáticamente el valor del comprobante, pero quedó adjunto. '
                . 'Valida con el administrador del aplicativo para que apruebe el pago.';
    }

    /** Si el negocio no puede usarse por la suscripción, lanza 402. */
    public static function assertUsable(array $ctx): void
    {
        if (!config('vendora.subscriptions.enforce', true) || !empty($ctx['is_superadmin'])) {
            return;
        }
        $state = self::state((int) $ctx['business_id']);
        if ($state['blocked']) {
            throw new ApiException(402, $state['status'] === 'nueva'
                ? 'La cuenta del negocio aún no está activa. El administrador debe pagar la suscripción desde el portal web.'
                : 'La suscripción del negocio venció. El administrador debe renovarla desde el portal web.');
        }
    }

    /** Si aún no puede configurar los datos del negocio, lanza 402. */
    public static function assertCanConfigure(array $ctx): void
    {
        if (!self::forUser($ctx)['can_configure']) {
            throw new ApiException(402, 'Primero paga la suscripción y adjunta el comprobante.');
        }
    }

    /** ¿Faltan los datos básicos del negocio (los que exige facturar)? */
    private static function needsConfiguration(int $businessId): bool
    {
        $issuer = Database::one('SELECT name, tax_id FROM issuer WHERE business_id = ?', [$businessId]);
        return $issuer === null || trim($issuer['name']) === '' || trim($issuer['tax_id']) === '';
    }

    // ------------------------------------------------------------------- pagos

    /**
     * El administrador del negocio registra su pago con el comprobante. Se lee
     * el valor del comprobante: si no coincide con el valor a pagar, se rechaza.
     */
    public static function submitPayment(array $ctx, string $plan, string $tmpPath, string $mime, ReceiptReader $reader): array
    {
        // Paga cualquier usuario del negocio; la plataforma aprueba el pago.
        if (!isset(self::PROOF_TYPES[$mime])) {
            throw new ApiException(422, 'Adjunta el comprobante como imagen (JPG, PNG, WEBP) o PDF.');
        }
        if (filesize($tmpPath) > self::MAX_PROOF_BYTES) {
            throw new ApiException(422, 'El comprobante supera los 8 MB.');
        }
        $businessId = (int) $ctx['business_id'];
        if (Database::one('SELECT id FROM subscription_payments WHERE business_id = ? AND status = \'pending\'', [$businessId])) {
            throw new ApiException(409, 'Ya tienes un pago en revisión. Te avisaremos cuando se procese.');
        }
        $state = self::state($businessId);
        if ($state['exempt']) {
            throw new ApiException(422, 'Este negocio está exento de pago.');
        }
        $quote = self::quote($businessId, $plan, $state);
        if ($quote['amount_due'] <= 0) {
            throw new ApiException(422, 'El precio de la suscripción aún no está configurado. Habla con soporte.');
        }

        $read = $reader->read($tmpPath, $mime, $quote['amount_due']);
        if ($read['status'] === 'mismatch') {
            throw new ApiException(422, 'El comprobante muestra ' . self::fmt((float) $read['amount'])
                . ', pero el valor a pagar es ' . self::fmt($quote['amount_due']) . '. Revisa el pago o el archivo.');
        }
        $name = 'pago-' . $businessId . '-' . bin2hex(random_bytes(8)) . '.' . self::PROOF_TYPES[$mime];
        self::store($tmpPath, $name);
        Database::exec(
            'INSERT INTO subscription_payments (business_id, plan, base_amount, discount_amount, amount_due, offer_id,
               offer_name, special_amount, is_new_client, proof_path, proof_mime, read_status, read_amount, read_detail, submitted_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$businessId, $plan, $quote['base_amount'], $quote['discount_amount'], $quote['amount_due'],
             $quote['offer']['id'] ?? null, $quote['offer']['name'] ?? null, $quote['special_amount'], $state['is_new'] ? 1 : 0,
             $name, $mime, $read['status'], $read['amount'], mb_substr($read['detail'], 0, 500), (int) $ctx['id']],
        );
        $paymentId = (int) Database::pdo()->lastInsertId();
        // Cliente nuevo: mientras se revisa el pago, configura su negocio.
        if ($state['is_new'] && self::needsConfiguration($businessId)) {
            Database::exec('INSERT INTO subscriptions (business_id, onboarding_pending) VALUES (?, 1)
                ON DUPLICATE KEY UPDATE onboarding_pending = 1', [$businessId]);
        }
        return self::paymentOut(self::findPayment($paymentId));
    }

    /**
     * El superadministrador procesa el pago: activa la cuenta (cliente nuevo) o
     * extiende la suscripción desde su vencimiento (o desde hoy si ya venció).
     * Si el valor leído no coincide, hay que confirmarlo a mano con una nota.
     */
    public static function process(int $paymentId, array $admin, bool $override = false, string $note = ''): array
    {
        return Database::transaction(function () use ($paymentId, $admin, $override, $note) {
            $p = Database::one('SELECT * FROM subscription_payments WHERE id = ? FOR UPDATE', [$paymentId]);
            if ($p === null) {
                throw new ApiException(404, 'Pago no encontrado.');
            }
            if ($p['status'] !== 'pending') {
                throw new ApiException(409, 'Este pago ya fue procesado.');
            }
            $note = trim($note);
            if ($p['read_status'] !== 'match' && (!$override || $note === '')) {
                throw new ApiException(422, 'No se pudo confirmar el valor del comprobante. Revísalo y, si es correcto, '
                    . 'confírmalo a mano escribiendo una nota.');
            }
            $businessId = (int) $p['business_id'];
            Database::exec('INSERT IGNORE INTO subscriptions (business_id) VALUES (?)', [$businessId]);
            $sub = Database::one('SELECT * FROM subscriptions WHERE business_id = ? FOR UPDATE', [$businessId]);
            $today = self::today();
            $isNew = $sub['ends_on'] === null;
            $start = (!$isNew && $sub['ends_on'] >= $today)
                ? (new DateTimeImmutable($sub['ends_on']))->modify('+1 day')
                : new DateTimeImmutable($today);
            $end = $start->modify($p['plan'] === 'annual' ? '+1 year' : '+1 month')->modify('-1 day');

            Database::exec(
                'UPDATE subscriptions SET plan = ?, ends_on = ?, activated_at = COALESCE(activated_at, NOW()),
                   onboarding_pending = IF(?, 1, onboarding_pending) WHERE business_id = ?',
                [$p['plan'], $end->format('Y-m-d'), $isNew && self::needsConfiguration($businessId) ? 1 : 0, $businessId],
            );
            // Pagar reactiva la cuenta del negocio si estaba desactivada.
            Database::exec('UPDATE businesses SET active = 1 WHERE id = ?', [$businessId]);
            Database::exec(
                'UPDATE subscription_payments SET status = \'approved\', processed_by = ?, processed_at = NOW(),
                   process_note = ?, period_start = ?, period_end = ? WHERE id = ?',
                [(int) $admin['id'], mb_substr($note, 0, 255), $start->format('Y-m-d'), $end->format('Y-m-d'), $paymentId],
            );
            return self::paymentOut(self::findPayment($paymentId));
        });
    }

    public static function reject(int $paymentId, array $admin, string $note): array
    {
        $p = self::findPayment($paymentId);
        if ($p['status'] !== 'pending') {
            throw new ApiException(409, 'Este pago ya fue procesado.');
        }
        $note = trim($note);
        if ($note === '') {
            throw new ApiException(422, 'Escribe el motivo del rechazo; el cliente lo verá.');
        }
        Database::exec('UPDATE subscription_payments SET status = \'rejected\', processed_by = ?, processed_at = NOW(),
            process_note = ? WHERE id = ?', [(int) $admin['id'], mb_substr($note, 0, 255), $paymentId]);
        return self::paymentOut(self::findPayment($paymentId));
    }

    /** Ajustes manuales del superadministrador: {exempt?, ends_on?, plan?}. */
    /**
     * Descuento especial negociado con un negocio: {type: percent|fixed,
     * value, until (opcional), note}. null lo quita. Se aplica en sus
     * próximos pagos, además de la oferta vigente.
     */
    private static function setSpecial(int $businessId, mixed $sd): void
    {
        if ($sd === null || $sd === false) {
            Database::exec('UPDATE subscriptions SET special_type = NULL, special_value = NULL, special_until = NULL,
                special_note = \'\' WHERE business_id = ?', [$businessId]);
            return;
        }
        if (!is_array($sd) || !in_array($sd['type'] ?? '', ['percent', 'fixed'], true)) {
            throw new ApiException(422, 'Elige el tipo de descuento especial: porcentaje o valor fijo.');
        }
        $value = is_numeric($sd['value'] ?? null) ? round((float) $sd['value'], 2) : 0.0;
        if ($value <= 0 || ($sd['type'] === 'percent' && $value > 100)) {
            throw new ApiException(422, $sd['type'] === 'percent'
                ? 'El porcentaje del descuento especial debe estar entre 0 y 100.'
                : 'El valor del descuento especial debe ser mayor que cero.');
        }
        $until = ($sd['until'] ?? '') === '' || ($sd['until'] ?? null) === null ? null : self::date($sd['until'], 'la fecha límite del descuento');
        $note = mb_substr(trim((string) ($sd['note'] ?? '')), 0, 255);
        Database::exec('UPDATE subscriptions SET special_type = ?, special_value = ?, special_until = ?, special_note = ?
            WHERE business_id = ?', [$sd['type'], $value, $until, $note, $businessId]);
    }

    public static function adjust(int $businessId, array $d): array
    {
        BusinessService::find($businessId);
        Database::exec('INSERT IGNORE INTO subscriptions (business_id) VALUES (?)', [$businessId]);
        if (array_key_exists('exempt', $d)) {
            Database::exec('UPDATE subscriptions SET exempt = ?, activated_at = COALESCE(activated_at, NOW())
                WHERE business_id = ?', [$d['exempt'] ? 1 : 0, $businessId]);
        }
        if (array_key_exists('ends_on', $d)) {
            $ends = $d['ends_on'] === null || $d['ends_on'] === '' ? null : self::date($d['ends_on'], 'la fecha de vencimiento');
            Database::exec('UPDATE subscriptions SET ends_on = ?, activated_at = IF(? IS NULL, activated_at,
                COALESCE(activated_at, NOW())) WHERE business_id = ?', [$ends, $ends, $businessId]);
        }
        if (array_key_exists('special_discount', $d)) {
            self::setSpecial($businessId, $d['special_discount']);
        }
        if (array_key_exists('plan', $d)) {
            if (!isset(self::PLANS[$d['plan']])) {
                throw new ApiException(422, 'Elige el plan: mensual o anual.');
            }
            Database::exec('UPDATE subscriptions SET plan = ? WHERE business_id = ?', [$d['plan'], $businessId]);
        }
        return self::state($businessId);
    }

    /** Al guardar los datos del negocio: si ya están los básicos, no se piden más. */
    public static function issuerSaved(int $businessId): void
    {
        if (!self::needsConfiguration($businessId)) {
            self::completeOnboarding($businessId);
        }
    }

    /** Quien configura el negocio terminó de poner sus datos. */
    public static function completeOnboarding(int $businessId): void
    {
        Database::exec('UPDATE subscriptions SET onboarding_pending = 0 WHERE business_id = ?', [$businessId]);
    }

    // --------------------------------------------------------- vista del admin

    /** Todos los negocios con su suscripción, y los totales por estado. */
    public static function overview(): array
    {
        $settings = self::settings();
        $rows = [];
        $counts = array_fill_keys(array_keys(self::STATUS_LABELS), 0);
        foreach (Database::all(
            'SELECT b.id, b.name, b.active,
               (SELECT COUNT(*) FROM subscription_payments p WHERE p.business_id = b.id AND p.status = \'pending\') AS pending,
               (SELECT MAX(p.processed_at) FROM subscription_payments p WHERE p.business_id = b.id AND p.status = \'approved\') AS last_paid
             FROM businesses b ORDER BY b.name',
        ) as $b) {
            $state = self::state((int) $b['id'], $settings);
            $counts[$state['status']]++;
            $rows[] = [
                'id' => (int) $b['id'],
                'name' => $b['name'],
                'business_active' => (bool) $b['active'],
                'pending_payments' => (int) $b['pending'],
                'last_paid_at' => $b['last_paid'],
            ] + $state;
        }
        $active = $counts['activa'] + $counts['por_vencer'] + $counts['exenta'];
        return [
            'summary' => [
                'active' => $active,
                'expiring' => $counts['por_vencer'],
                'inactive' => $counts['vencida'] + $counts['nueva'] + $counts['en_gracia'],
                'pending_payments' => array_sum(array_column($rows, 'pending_payments')),
                'by_status' => $counts,
            ],
            'businesses' => $rows,
        ];
    }

    /** Pagos (de un negocio, o todos los de un estado). */
    public static function payments(?int $businessId = null, ?string $status = null): array
    {
        $where = [];
        $params = [];
        if ($businessId !== null) {
            $where[] = 'p.business_id = ?';
            $params[] = $businessId;
        }
        if ($status !== null) {
            $where[] = 'p.status = ?';
            $params[] = $status;
        }
        return array_map([self::class, 'paymentOut'], Database::all(
            'SELECT p.*, b.name AS business_name, u.name AS submitted_by_name
             FROM subscription_payments p JOIN businesses b ON b.id = p.business_id
             LEFT JOIN users u ON u.id = p.submitted_by'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY p.submitted_at DESC, p.id DESC LIMIT 200',
            $params,
        ));
    }

    /**
     * Historial de pagos para la plataforma, por páginas y con totales.
     * Filtros opcionales: business_id, status, from y to (fecha de envío).
     */
    public static function paymentHistory(array $filters, int $page = 1, int $perPage = 50): array
    {
        $where = ['1 = 1'];
        $params = [];
        if (!empty($filters['business_id'])) {
            $where[] = 'p.business_id = ?';
            $params[] = (int) $filters['business_id'];
        }
        if (!empty($filters['status'])) {
            $where[] = 'p.status = ?';
            $params[] = $filters['status'];
        }
        if (!empty($filters['from'])) {
            $where[] = 'p.submitted_at >= ?';
            $params[] = self::date($filters['from'], 'La fecha inicial');
        }
        if (!empty($filters['to'])) {
            $where[] = 'p.submitted_at < ? + INTERVAL 1 DAY';
            $params[] = self::date($filters['to'], 'La fecha final');
        }
        $sql = ' FROM subscription_payments p JOIN businesses b ON b.id = p.business_id
             LEFT JOIN users u ON u.id = p.submitted_by WHERE ' . implode(' AND ', $where);
        $summary = ['approved' => 0, 'pending' => 0, 'rejected' => 0, 'approved_amount' => 0.0];
        foreach (Database::all("SELECT p.status, COUNT(*) AS n, SUM(p.amount_due) AS amount$sql GROUP BY p.status", $params) as $row) {
            $summary[$row['status']] = (int) $row['n'];
            if ($row['status'] === 'approved') {
                $summary['approved_amount'] = (float) $row['amount'];
            }
        }
        $page = max(1, min($page, 100000));
        return [
            'payments' => array_map([self::class, 'paymentOut'], Database::all(
                "SELECT p.*, b.name AS business_name, u.name AS submitted_by_name$sql
                 ORDER BY p.submitted_at DESC, p.id DESC LIMIT $perPage OFFSET " . ($page - 1) * $perPage, $params)),
            'summary' => $summary,
            'total' => $summary['approved'] + $summary['pending'] + $summary['rejected'],
            'page' => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * Informe de ingresos: lo recibido en los últimos 12 meses (según la fecha en
     * que se envió cada pago aprobado) y lo que debería entrar.
     *
     * Este mes = recibido + en revisión + renovaciones que vencen este mes y no
     * se han pagado. El próximo mes supone que todos renuevan su plan actual.
     */
    public static function income(): array
    {
        $today = self::today();
        $first = new DateTimeImmutable(substr($today, 0, 7) . '-01');
        $month = $first->format('Y-m');
        $nextFirst = $first->modify('+1 month');
        $nextMonth = $nextFirst->format('Y-m');

        $months = [];
        for ($i = 11; $i >= 0; $i--) {
            $key = $first->modify("-$i months")->format('Y-m');
            $months[$key] = ['month' => $key, 'received' => 0.0, 'count' => 0];
        }
        foreach (Database::all(
            'SELECT DATE_FORMAT(submitted_at, \'%Y-%m\') AS month, COUNT(*) AS n, SUM(amount_due) AS amount
             FROM subscription_payments WHERE status = \'approved\' AND submitted_at >= ? GROUP BY 1',
            [array_key_first($months) . '-01'],
        ) as $row) {
            if (isset($months[$row['month']])) {
                $months[$row['month']]['received'] = (float) $row['amount'];
                $months[$row['month']]['count'] = (int) $row['n'];
            }
        }

        $review = ['amount' => 0.0, 'count' => 0];
        $pending = []; // negocio => plan del pago en revisión
        foreach (Database::all('SELECT business_id, plan, amount_due, submitted_at FROM subscription_payments
             WHERE status = \'pending\'') as $p) {
            $pending[(int) $p['business_id']] = $p['plan'];
            if (substr($p['submitted_at'], 0, 7) === $month) {
                $review['amount'] += (float) $p['amount_due'];
                $review['count']++;
            }
        }

        $settings = self::settings();
        $due = [];
        $next = ['month' => $nextMonth, 'expected' => 0.0, 'count' => 0];
        foreach (Database::all('SELECT id, name FROM businesses WHERE active = 1 ORDER BY name') as $b) {
            $id = (int) $b['id'];
            $state = self::state($id, $settings);
            $paying = $pending[$id] ?? null;
            if ($state['exempt'] || ($state['ends_on'] === null && $paying === null)) {
                continue;
            }
            $plan = $paying ?? $state['plan'] ?? 'monthly';
            $endsIn = $state['ends_on'] === null ? null : substr($state['ends_on'], 0, 7);
            if ($paying === null && $endsIn === $month) {
                $quote = self::quote($id, $plan, $state, max($today, $state['ends_on']));
                $due[] = ['business_id' => $id, 'business_name' => $b['name'], 'plan_label' => $quote['plan_label'],
                    'due_on' => $state['ends_on'], 'amount' => $quote['amount_due'], 'status' => $state['status']];
            }
            // El próximo mes paga quien vence entonces, y otra vez quien tiene plan
            // mensual y paga este mes.
            $renews = $paying === null
                ? $endsIn === $nextMonth || ($endsIn === $month && $plan === 'monthly')
                : $plan === 'monthly' && ($endsIn === null || $endsIn <= $month);
            if ($renews) {
                $on = $endsIn === $nextMonth ? $state['ends_on'] : $nextFirst->format('Y-m-d');
                $next['expected'] += self::quote($id, $plan, ['is_new' => false] + $state, $on)['amount_due'];
                $next['count']++;
            }
        }
        usort($due, fn($a, $b) => $a['due_on'] <=> $b['due_on']);
        $collect = (float) array_sum(array_column($due, 'amount'));
        return [
            'current' => [
                'month' => $month,
                'expected' => round($months[$month]['received'] + $review['amount'] + $collect, 2),
                'received' => $months[$month]['received'],
                'received_count' => $months[$month]['count'],
                'in_review' => $review['amount'],
                'in_review_count' => $review['count'],
                'to_collect' => $collect,
                'due' => $due,
            ],
            'next' => $next,
            'months' => array_values($months),
        ];
    }

    public static function findPayment(int $id): array
    {
        $p = Database::one('SELECT p.*, b.name AS business_name, u.name AS submitted_by_name
            FROM subscription_payments p JOIN businesses b ON b.id = p.business_id
            LEFT JOIN users u ON u.id = p.submitted_by WHERE p.id = ?', [$id]);
        if ($p === null) {
            throw new ApiException(404, 'Pago no encontrado.');
        }
        return $p;
    }

    /** [ruta absoluta, mime] del comprobante de un pago. */
    public static function proofFile(array $payment): array
    {
        $path = self::path($payment['proof_path']);
        if (!is_file($path)) {
            throw new ApiException(404, 'No se encontró el archivo del comprobante.');
        }
        return [$path, $payment['proof_mime']];
    }

    // ---------------------------------------------------------------- ayudantes

    private static function paymentOut(array $p): array
    {
        return [
            'id' => (int) $p['id'],
            'business_id' => (int) $p['business_id'],
            'business_name' => $p['business_name'] ?? null,
            'plan' => $p['plan'],
            'plan_label' => self::PLANS[$p['plan']] ?? $p['plan'],
            'base_amount' => (float) $p['base_amount'],
            'discount_amount' => (float) $p['discount_amount'],
            'amount_due' => (float) $p['amount_due'],
            'offer_name' => $p['offer_name'],
            'special_amount' => (float) ($p['special_amount'] ?? 0),
            'is_new_client' => (bool) $p['is_new_client'],
            'proof_mime' => $p['proof_mime'],
            'read_status' => $p['read_status'],
            'read_amount' => $p['read_amount'] === null ? null : (float) $p['read_amount'],
            'read_detail' => $p['read_detail'],
            'status' => $p['status'],
            'submitted_by' => $p['submitted_by_name'] ?? null,
            'submitted_at' => $p['submitted_at'],
            'processed_at' => $p['processed_at'],
            'process_note' => $p['process_note'],
            'period_start' => $p['period_start'],
            'period_end' => $p['period_end'],
        ];
    }

    private static function offerOut(array $o, string $today): array
    {
        return [
            'id' => (int) $o['id'],
            'name' => $o['name'],
            'description' => $o['description'] ?? '',
            'discount_type' => $o['discount_type'],
            'discount_value' => (float) $o['discount_value'],
            'applies_to' => $o['applies_to'],
            'plan' => $o['plan'],
            'starts_on' => $o['starts_on'],
            'ends_on' => $o['ends_on'],
            'active' => (bool) $o['active'],
            'current' => (bool) $o['active'] && $o['starts_on'] <= $today && $o['ends_on'] >= $today,
        ];
    }

    private static function findOffer(int $id): array
    {
        $o = Database::one('SELECT * FROM subscription_offers WHERE id = ?', [$id]);
        if ($o === null) {
            throw new ApiException(404, 'Oferta no encontrada.');
        }
        return $o;
    }

    private static function businessName(int $id): array
    {
        $b = BusinessService::find($id);
        return ['id' => (int) $b['id'], 'name' => $b['name']];
    }

    private static function money(mixed $v, string $what): float
    {
        if (!is_numeric($v) || (float) $v < 0 || (float) $v > 999999999) {
            throw new ApiException(422, "Indica $what como un número válido.");
        }
        return round((float) $v, 2);
    }

    private static function intRange(mixed $v, int $min, int $max, string $message): int
    {
        if (!is_numeric($v) || (int) $v < $min || (int) $v > $max) {
            throw new ApiException(422, $message);
        }
        return (int) $v;
    }

    private static function date(mixed $v, string $what): string
    {
        $d = is_string($v) ? DateTimeImmutable::createFromFormat('!Y-m-d', $v) : false;
        if ($d === false || $d->format('Y-m-d') !== $v) {
            throw new ApiException(422, "Indica $what con el formato AAAA-MM-DD.");
        }
        return $v;
    }

    private static function today(): string
    {
        return date('Y-m-d');
    }

    private static function days(string $from, string $to): int
    {
        return (int) (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->format('%r%a');
    }

    public static function fmt(float $amount): string
    {
        return '$ ' . number_format($amount, $amount == floor($amount) ? 0 : 2, ',', '.');
    }

    private static function dir(): string
    {
        $dir = storage_path('app/private/subscriptions');
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        return $dir;
    }

    private static function path(string $name): string
    {
        return self::dir() . '/' . basename($name);
    }

    private static function store(string $tmpPath, string $name): void
    {
        if (!copy($tmpPath, self::path($name))) {
            throw new \RuntimeException('No se pudo guardar el archivo ' . $name);
        }
    }
}
