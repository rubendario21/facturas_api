<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Inventario de un negocio: artículos, compras y movimientos de stock.
 *
 * - Una compra suma su cantidad al stock y fija el costo del artículo (el de la
 *   última compra vigente). Anularla lo deshace.
 * - Una factura resta la cantidad de sus conceptos con artículo; editarla
 *   aplica la diferencia y eliminarla o anularla la devuelve.
 * - Precio de venta = último costo × factor (el del artículo o el global del
 *   emisor, 1,30 por defecto).
 *
 * Todo se llama dentro de la transacción del cambio (ver SyncService), que ya
 * tiene bloqueado el negocio con su número de cambio: los cambios de un
 * negocio se aplican de uno en uno y el stock nunca se pisa.
 *
 * Las ventas hechas sin conexión se aceptan aunque no alcance el stock (la
 * factura ya se entregó): el stock queda en negativo hasta registrar una
 * compra. La app y el portal impiden vender sin stock cuando lo saben.
 */
final class Inventory
{
    public const DEFAULT_FACTOR = 1.30;
    public const DEFAULT_UNIT = 'UND';

    /** Letras y cifras que no se confunden (sin 0/O ni 1/I/L). */
    private const CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    /** Formato de un código de artículo (ya en mayúsculas). */
    public const CODE_PATTERN = '/^[A-Z0-9-]{3,20}$/';

    public static function price(float $lastCost, ?float $factor, float $globalFactor): float
    {
        return round($lastCost * ($factor ?? $globalFactor), 2);
    }

    public static function randomCode(): string
    {
        $code = 'P';
        for ($i = 0; $i < 6; $i++) {
            $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
        }
        return $code;
    }

    /** Código automático: el pedido si es válido y está libre; si no, uno aleatorio libre. */
    public static function freeCode(int $businessId, string $wanted): string
    {
        $taken = fn(string $c) => Database::one('SELECT 1 FROM products WHERE business_id = ? AND code = ?', [$businessId, $c]) !== null;
        $wanted = strtoupper(trim($wanted));
        if (preg_match(self::CODE_PATTERN, $wanted) && !$taken($wanted)) {
            return $wanted;
        }
        do {
            $code = self::randomCode();
        } while ($taken($code));
        return $code;
    }

    /**
     * Código escrito a mano: en mayúsculas, con formato válido y sin repetir en
     * el negocio (salvo el propio artículo al editarlo). Si no, ApiException
     * con el motivo: nunca se cambia en silencio por otro.
     */
    public static function manualCode(int $businessId, mixed $code, ?string $exceptId = null): string
    {
        $code = is_scalar($code) ? strtoupper(trim((string) $code)) : '';
        if ($code === '') {
            throw new ApiException(422, 'Escribe el código del artículo o marca «Código automático».');
        }
        if (!preg_match(self::CODE_PATTERN, $code)) {
            throw new ApiException(422, "El código «{$code}» no es válido: usa de 3 a 20 letras sin tildes, cifras o guiones (por ejemplo TOR-14).");
        }
        $other = Database::one('SELECT id, name FROM products WHERE business_id = ? AND code = ?', [$businessId, $code]);
        if ($other !== null && $other['id'] !== $exceptId) {
            throw new ApiException(422, "El código {$code} ya lo tiene el artículo «{$other['name']}». Escribe otro.");
        }
        return $code;
    }

    /** Cantidades por artículo de unos conceptos de factura (los libres no cuentan). */
    public static function quantities(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            $id = $item['product_id'] ?? null;
            if ($id !== null && $id !== '') {
                $out[$id] = ($out[$id] ?? 0) + (float) $item['quantity'];
            }
        }
        return $out;
    }

    /**
     * Mueve el stock de pasar de $before a $after (cantidades por artículo):
     * lo que sale de la factura vuelve al stock y lo que entra se descuenta.
     */
    public static function applySale(int $businessId, int $rev, array $before, array $after): void
    {
        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $productId) {
            $delta = round(($before[$productId] ?? 0) - ($after[$productId] ?? 0), 3);
            if ($delta != 0) {
                self::addStock($businessId, $rev, (string) $productId, $delta);
            }
        }
    }

    public static function addStock(int $businessId, int $rev, string $productId, float $delta): void
    {
        Database::exec('UPDATE products SET stock = stock + ?, rev = ? WHERE id = ? AND business_id = ?',
            [$delta, $rev, $productId, $businessId]);
    }

    /** El costo del artículo pasa a ser el de su última compra vigente (o 0 sin compras). */
    public static function refreshCost(int $businessId, int $rev, string $productId): void
    {
        $last = Database::one(
            'SELECT pi.unit_cost FROM purchase_items pi JOIN purchases p ON p.id = pi.purchase_id
             WHERE pi.product_id = ? AND p.business_id = ? AND p.voided_at IS NULL
             ORDER BY p.date DESC, p.created_at DESC, pi.position DESC LIMIT 1',
            [$productId, $businessId],
        );
        Database::exec('UPDATE products SET last_cost = ?, rev = ? WHERE id = ? AND business_id = ?',
            [$last['unit_cost'] ?? 0, $rev, $productId, $businessId]);
    }

    /** Ids de artículos que no existen en el negocio (de una lista). */
    public static function missing(int $businessId, array $productIds): array
    {
        $productIds = array_values(array_unique($productIds));
        if ($productIds === []) {
            return [];
        }
        $found = array_column(Database::all(
            'SELECT id FROM products WHERE business_id = ? AND id IN (' . implode(',', array_fill(0, count($productIds), '?')) . ')',
            [$businessId, ...$productIds],
        ), 'id');
        return array_values(array_diff($productIds, $found));
    }

    public static function globalFactor(int $businessId): float
    {
        $row = Database::one('SELECT sale_factor FROM issuer WHERE business_id = ?', [$businessId]);
        return $row ? (float) $row['sale_factor'] : self::DEFAULT_FACTOR;
    }

    /** Artículos del negocio con su precio de venta calculado (para el portal). */
    public static function products(int $businessId, bool $onlyActive = false): array
    {
        $global = self::globalFactor($businessId);
        $rows = Database::all('SELECT * FROM products WHERE business_id = ?' . ($onlyActive ? ' AND active = 1' : '')
            . ' ORDER BY active DESC, name', [$businessId]);
        return array_map(fn($r) => self::productOut($r, $global), $rows);
    }

    public static function productOut(array $r, ?float $globalFactor = null): array
    {
        $factor = $r['factor'] === null ? null : (float) $r['factor'];
        $out = [
            'id' => $r['id'],
            'code' => $r['code'],
            'name' => $r['name'],
            'unit' => $r['unit'],
            'factor' => $factor,
            'last_cost' => (float) $r['last_cost'],
            'stock' => (float) $r['stock'],
            'active' => (bool) $r['active'],
            'rev' => (int) $r['rev'],
        ];
        if ($globalFactor !== null) {
            $out['price'] = self::price($out['last_cost'], $factor, $globalFactor);
            $out['effective_factor'] = $factor ?? $globalFactor;
        }
        return $out;
    }

    public static function purchaseOut(array $r, ?array $items = null): array
    {
        $items ??= Database::all('SELECT * FROM purchase_items WHERE purchase_id = ? ORDER BY position', [$r['id']]);
        $lines = array_map(fn($i) => [
            'product_id' => $i['product_id'],
            'quantity' => (float) $i['quantity'],
            'unit_cost' => (float) $i['unit_cost'],
        ], $items);
        return [
            'id' => $r['id'],
            'number' => $r['number'],
            'date' => $r['date'],
            'supplier' => $r['supplier'],
            'document' => $r['document'],
            'notes' => (string) $r['notes'],
            'items' => $lines,
            'total' => round(array_sum(array_map(fn($l) => $l['quantity'] * $l['unit_cost'], $lines)), 2),
            'voided' => $r['voided_at'] !== null,
            'voided_at' => $r['voided_at'],
            'void_reason' => $r['void_reason'],
            'created_by' => $r['created_by'] !== null ? (int) $r['created_by'] : null,
            'rev' => (int) $r['rev'],
        ];
    }

    /** Compras (con sus líneas) de una lista de filas, en una sola consulta de líneas. */
    public static function purchasesOut(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $ids = array_column($rows, 'id');
        $byPurchase = [];
        foreach (Database::all(
            'SELECT * FROM purchase_items WHERE purchase_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY position',
            $ids,
        ) as $i) {
            $byPurchase[$i['purchase_id']][] = $i;
        }
        return array_map(fn($r) => self::purchaseOut($r, $byPurchase[$r['id']] ?? []), $rows);
    }
}
