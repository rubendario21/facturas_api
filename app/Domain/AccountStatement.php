<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Estado de cuenta de un cliente: lo que debe hoy, factura por factura.
 *
 * No hay tabla de clientes: se agrupan las facturas por identificación fiscal
 * si la tienen ("NIT 900.123" y "nit900123" son el mismo) y si no por nombre,
 * igual que en los informes y en la app.
 */
final class AccountStatement
{
    /** Clave estable del cliente, la misma que calcula la app. */
    public static function clientKey(string $name, ?string $taxId): string
    {
        $tax = preg_replace('/[^a-z0-9]/', '', mb_strtolower((string) $taxId));
        return $tax !== '' ? "t:$tax" : 'n:' . mb_strtolower(trim($name));
    }

    /**
     * Clientes con facturas (sin anuladas), con lo que deben. Primero los que
     * más deben y luego por nombre. $q filtra por nombre o identificación.
     *
     * @return list<array{key: string, name: string, tax_id: string, open_count: int, balance: int, overdue: int}>
     */
    public static function clients(int $businessId, string $q = ''): array
    {
        $clients = [];
        foreach (self::invoices($businessId) as $i) {
            $key = self::clientKey($i['client_name'], $i['client_tax_id']);
            // Las facturas vienen de la más reciente a la más antigua: se
            // muestran el nombre y la identificación más recientes.
            $c = &$clients[$key];
            $c ??= ['key' => $key, 'name' => trim($i['client_name']), 'tax_id' => trim((string) $i['client_tax_id']),
                'open_count' => 0, 'balance' => 0, 'overdue' => 0, 'search' => ''];
            $c['search'] .= ' ' . $i['client_name'] . ' ' . $i['client_tax_id'];
            if ($i['open']) {
                $c['open_count']++;
                $c['balance'] += $i['balance'];
                if ($i['days_late'] > 0) {
                    $c['overdue'] += $i['balance'];
                }
            }
            unset($c);
        }
        if ($q !== '') {
            $words = preg_split('/\s+/u', self::norm($q), -1, PREG_SPLIT_NO_EMPTY);
            $clients = array_filter($clients, function (array $c) use ($words) {
                $text = self::norm($c['search']);
                $compact = preg_replace('/[^a-z0-9]/', '', $text);
                foreach ($words as $w) {
                    // La identificación se busca también sin puntos ni guiones.
                    $wc = preg_replace('/[^a-z0-9]/', '', $w);
                    if (!str_contains($text, $w) && ($wc === '' || !str_contains($compact, $wc))) {
                        return false;
                    }
                }
                return true;
            });
        }
        $clients = array_map(function (array $c) {
            unset($c['search']);
            return $c;
        }, array_values($clients));
        usort($clients, fn($a, $b) => [$b['balance'], self::norm($a['name'])] <=> [$a['balance'], self::norm($b['name'])]);
        return $clients;
    }

    /**
     * Estado de cuenta del cliente con esa clave, o null si no tiene facturas.
     * Importes en centavos. Facturas abiertas de la más antigua a la más nueva.
     */
    public static function forClient(int $businessId, string $key): ?array
    {
        $all = array_values(array_filter(
            self::invoices($businessId),
            fn($i) => self::clientKey($i['client_name'], $i['client_tax_id']) === $key,
        ));
        if ($all === []) {
            return null;
        }
        $latest = $all[0];
        $open = array_values(array_filter($all, fn($i) => $i['open']));
        usort($open, fn($a, $b) => [$a['issue_date'], $a['number']] <=> [$b['issue_date'], $b['number']]);
        $balance = array_sum(array_column($open, 'balance'));
        $overdue = array_sum(array_map(fn($i) => $i['days_late'] > 0 ? $i['balance'] : 0, $open));
        return [
            'key' => $key,
            'client' => [
                'name' => trim($latest['client_name']),
                'tax_id' => (string) $latest['client_tax_id'],
                'address' => (string) $latest['client_address'],
                'email' => (string) $latest['client_email'],
            ],
            'date' => date('Y-m-d'),
            'invoices' => array_map(fn($i) => [
                'id' => $i['id'],
                'number' => $i['number'],
                'issue_date' => $i['issue_date'],
                'due_date' => $i['due_date'],
                'days_late' => $i['days_late'],
                'total' => $i['total'],
                'paid' => $i['paid_cents'],
                'balance' => $i['balance'],
            ], $open),
            'balance' => $balance,
            'overdue' => $overdue,
            'current' => $balance - $overdue,
        ];
    }

    /** Facturas no anuladas con total, abonado y saldo en centavos; más recientes primero. */
    private static function invoices(int $businessId): array
    {
        $paid = array_column(Database::all(
            'SELECT invoice_id, COALESCE(SUM(ROUND(amount * 100)), 0) AS c FROM payments
             WHERE business_id = ? AND deleted_at IS NULL AND voided_at IS NULL GROUP BY invoice_id',
            [$businessId],
        ), 'c', 'invoice_id');
        $rows = Database::all(
            'SELECT * FROM invoices WHERE business_id = ? AND deleted_at IS NULL AND voided_at IS NULL
             ORDER BY issue_date DESC, number DESC',
            [$businessId],
        );
        $today = new \DateTimeImmutable(date('Y-m-d'));
        return array_map(function (array $r) use ($paid, $today) {
            $total = SyncService::totalCents($r);
            $cents = (int) ($paid[$r['id']] ?? 0);
            $balance = max(0, $total - $cents);
            $late = $r['due_date'] === null ? 0
                : max(0, (int) (new \DateTimeImmutable($r['due_date']))->diff($today)->format('%r%a'));
            return $r + [
                'total' => $total,
                'paid_cents' => $cents,
                'balance' => $balance,
                'open' => !$r['paid'] && $balance > 0,
                'days_late' => $late,
            ];
        }, $rows);
    }

    private static function norm(string $s): string
    {
        return strtr(mb_strtolower($s), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
    }
}
