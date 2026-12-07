<?php

declare(strict_types=1);

namespace App\Domain;

use Illuminate\Support\Facades\DB;
use PDO;

/**
 * Consultas SQL directas sobre la conexión de Laravel (la misma base y el
 * mismo .env). Los servicios de Vendora trabajan con filas como arrays.
 */
final class Database
{
    /** Conexión ya preparada (se repite si Laravel abre otra). */
    private static ?int $prepared = null;

    public static function pdo(): PDO
    {
        $pdo = DB::connection()->getPdo();
        if (self::$prepared !== spl_object_id($pdo)) {
            // Filas como arrays asociativos, con números como números. Laravel
            // indica su propio modo en cada consulta, así que no le afecta.
            $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
            $pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, false);
            // Qué día es "hoy" (vencimientos, informes): la misma hora en PHP y en la base.
            $pdo->exec("SET time_zone = '" . date('P') . "'");
            self::$prepared = spl_object_id($pdo);
        }
        return $pdo;
    }

    /** Ejecuta $fn dentro de una transacción; deshace todo si lanza una excepción. */
    public static function transaction(callable $fn): mixed
    {
        $pdo = self::pdo();
        $pdo->beginTransaction();
        try {
            $result = $fn($pdo);
            $pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    public static function one(string $sql, array $params = []): ?array
    {
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    public static function all(string $sql, array $params = []): array
    {
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public static function exec(string $sql, array $params = []): int
    {
        $stmt = self::pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    /**
     * Siguiente número de cambio del negocio. Bloquea la fila del negocio
     * hasta el commit, de modo que los cambios se confirman en orden.
     */
    public static function nextRev(int $businessId): int
    {
        self::exec('UPDATE businesses SET last_rev = LAST_INSERT_ID(last_rev + 1) WHERE id = ?', [$businessId]);
        return (int) self::pdo()->query('SELECT LAST_INSERT_ID()')->fetchColumn();
    }
}
