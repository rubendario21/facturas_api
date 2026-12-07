<?php

declare(strict_types=1);

namespace App\Domain\Receipts;

final class ReceiptCompare
{
    /** El valor leído coincide con el esperado (al centavo). */
    public static function matches(float $read, float $expected): bool
    {
        return (int) round($read * 100) === (int) round($expected * 100);
    }
}
