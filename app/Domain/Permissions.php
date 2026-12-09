<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Catálogo de permisos que se pueden marcar en un rol.
 *
 * Los roles son de cada negocio (ver RoleService). El rol "Administrador" de
 * cada negocio tiene siempre todos, incluidos los que se añadan en el futuro.
 * Cada informe es un permiso propio: "informe:<clave>".
 */
final class Permissions
{
    public const GROUPS = [
        'Ventas' => [
            'facturas' => 'Crear y editar facturas',
            'pagos' => 'Registrar pagos y abonos',
            'anular' => 'Anular facturas y pagos',
            'eliminar_pagos' => 'Eliminar pagos',
        ],
        'Inventario' => [
            'inventario' => 'Ver inventario',
            'articulos' => 'Crear y editar artículos',
            'compras' => 'Registrar compras',
            'anular_compras' => 'Anular compras',
        ],
        'Configuración' => [
            'emisor' => 'Datos del emisor y factor global',
            'equipo' => 'Gestionar equipo',
            'roles' => 'Gestionar roles',
        ],
        'Acceso' => [
            'web' => 'Usar el portal web',
        ],
    ];

    /** Permisos del rol "Vendedor" que se crea con cada negocio. */
    public const SELLER = ['facturas', 'pagos', 'inventario'];

    /**
     * Permisos del rol "Vendedor" cuando el negocio lo crea el propio cliente
     * ("Crear cuenta" en la app o la web): además configura los datos y el
     * logo de su negocio y usa el portal web.
     */
    public const SELF_REGISTERED = [...self::SELLER, 'emisor', 'web'];

    public const REPORT_PREFIX = 'informe:';

    /** Grupos con sus permisos, incluidos los informes: [grupo => [clave => etiqueta]]. */
    public static function catalog(): array
    {
        $reports = [];
        foreach (ReportService::CATALOG as $key => [$title]) {
            $reports[self::REPORT_PREFIX . $key] = $title;
        }
        return self::GROUPS + ['Informes' => $reports];
    }

    /** Todas las claves, en el orden del catálogo. */
    public static function all(): array
    {
        return array_merge(...array_map('array_keys', array_values(self::catalog())));
    }

    public static function label(string $key): string
    {
        foreach (self::catalog() as $items) {
            if (isset($items[$key])) {
                return $items[$key];
            }
        }
        return $key;
    }

    /** Lista recibida → texto para guardar, en orden. Rechaza claves desconocidas. */
    public static function encode(mixed $keys): string
    {
        if (!is_array($keys)) {
            throw new ApiException(422, 'La lista de permisos no es válida.');
        }
        $all = self::all();
        foreach ($keys as $k) {
            if (!is_string($k) || !in_array($k, $all, true)) {
                throw new ApiException(422, 'Hay permisos que no existen en la lista.');
            }
        }
        return implode(',', array_values(array_intersect($all, $keys)));
    }

    /** Texto guardado → lista de permisos vigentes (ignora los que ya no existen). */
    public static function decode(?string $stored): array
    {
        return array_values(array_intersect(self::all(), explode(',', (string) $stored)));
    }

    /** Claves de informe dentro de una lista de permisos. */
    public static function reportKeys(array $permissions): array
    {
        $keys = [];
        foreach ($permissions as $p) {
            if (str_starts_with($p, self::REPORT_PREFIX)) {
                $keys[] = substr($p, strlen(self::REPORT_PREFIX));
            }
        }
        return $keys;
    }
}
