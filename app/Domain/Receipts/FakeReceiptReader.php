<?php

declare(strict_types=1);

namespace App\Domain\Receipts;

/**
 * Lector para pruebas, sin llamar a ningún servicio: el valor es el número que
 * aparezca en el contenido del archivo tras "VALOR:" (p. ej. "VALOR:50000").
 */
final class FakeReceiptReader implements ReceiptReader
{
    public function read(string $path, string $mime, float $expected): array
    {
        if (!preg_match('/VALOR:(\d+(?:\.\d+)?)/', (string) file_get_contents($path), $m)) {
            return ['status' => 'unreadable', 'amount' => null, 'detail' => 'No se encontró el valor (lector de pruebas).'];
        }
        $amount = (float) $m[1];
        return [
            'status' => ReceiptCompare::matches($amount, $expected) ? 'match' : 'mismatch',
            'amount' => $amount,
            'detail' => 'Lector de pruebas.',
        ];
    }
}
