<?php

declare(strict_types=1);

namespace App\Domain\Receipts;

/** Lee el valor pagado en un comprobante (imagen o PDF) y lo compara con el esperado. */
interface ReceiptReader
{
    /**
     * @return array{status: 'match'|'mismatch'|'unreadable'|'error', amount: ?float, detail: string}
     */
    public function read(string $path, string $mime, float $expected): array;
}
