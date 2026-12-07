<?php

declare(strict_types=1);

namespace App\Legacy\Portal;

use App\Domain\ApiException;
use App\Domain\Inventory;
use App\Domain\Xlsx;

/**
 * Plantilla de Excel para crear artículos en lote y lectura de la plantilla
 * rellena (.xlsx o .csv). Cada fila se crea luego con el mismo cambio que el
 * formulario (product_upsert), así que pasa las mismas validaciones y la app
 * recibe los artículos al sincronizar.
 */
final class ProductImport
{
    public const MAX_ROWS = 1000;
    public const MAX_BYTES = 2 * 1024 * 1024;

    private const COLUMNS = [['Código', 'text', 16], ['Nombre', 'text', 42], ['Unidad', 'text', 12], ['Factor propio', 'number', 15]];

    /** [nombre del archivo, contenido] de la plantilla vacía con sus instrucciones. */
    public static function template(float $globalFactor): array
    {
        $factor = rtrim(rtrim(number_format($globalFactor, 2, ',', ''), '0'), ',');
        $h = fn(string $t) => [['v' => $t, 't' => 'heading']];
        $help = [
            [['v' => 'Cómo rellenar la plantilla', 't' => 'title']],
            [],
            $h('Una fila por artículo en la hoja «Artículos», sin cambiar los títulos de la primera fila.'),
            [],
            $h('Código (opcional)'),
            ['De 3 a 20 letras sin tildes, cifras o guiones, por ejemplo TOR-14. Se guarda en mayúsculas.'],
            ['Vacío: se genera uno al azar. Si ya lo tiene otro artículo, esa fila no se importa.'],
            ["Si empieza por cero, escríbelo con un apóstrofo delante ('0012) para que Excel no lo quite."],
            $h('Nombre (obligatorio)'),
            ['Hasta 150 caracteres. Si ya hay un artículo con ese nombre, la fila no se importa (así no se duplican al subir dos veces).'],
            $h('Unidad (opcional)'),
            ['UND, KG, LB, M, L, CAJA, PAQ… Vacía: UND.'],
            $h('Factor propio (opcional)'),
            ["Entre 0,01 y 100. Vacío: se usa el factor global ($factor). Precio de venta = costo de la última compra × factor."],
            [],
            ['El stock y el costo empiezan en cero y se actualizan con cada compra.'],
            [],
            $h('Ejemplo'),
            [['v' => 'Código', 't' => 'heading'], ['v' => 'Nombre', 't' => 'heading'], ['v' => 'Unidad', 't' => 'heading'], ['v' => 'Factor propio', 't' => 'heading']],
            ['TOR-14', 'Tornillo 1/4 x 2"', 'UND', ''],
            ['', 'Cemento gris 50 kg', 'BULTO', ['v' => 1.15, 't' => 'number']],
            ['', 'Cable eléctrico N.º 12', 'M', ''],
        ];
        $content = Xlsx::build([
            ['name' => 'Artículos', 'columns' => self::COLUMNS, 'rows' => []],
            ['name' => 'Instrucciones', 'widths' => [16, 42, 12, 15], 'rows' => $help],
        ], '');
        return ['plantilla-articulos.xlsx', $content];
    }

    /**
     * Filas de datos de un archivo subido: [['row' => n.º de fila, 'code', 'name',
     * 'unit', 'factor'], ...] (las filas vacías se saltan). ApiException si el
     * archivo no se puede leer o no tiene la columna Nombre.
     */
    public static function rows(string $bytes, string $fileName): array
    {
        $isCsv = str_ends_with(strtolower($fileName), '.csv');
        $sheet = $isCsv ? self::readCsv($bytes) : Xlsx::read($bytes);
        if ($sheet === null) {
            throw new ApiException(422, 'No se pudo leer el archivo. Sube la plantilla en formato Excel (.xlsx) o CSV.');
        }
        $header = null;
        $map = [];
        $out = [];
        foreach ($sheet as $number => $cells) {
            if ($cells === []) {
                continue;
            }
            if ($header === null) {
                $header = $number;
                foreach ($cells as $col => $title) {
                    $key = self::columnKey($title);
                    if ($key !== null && !in_array($key, $map, true)) {
                        $map[$col] = $key;
                    }
                }
                if (!in_array('name', $map, true)) {
                    throw new ApiException(422, 'La primera fila debe tener los títulos de la plantilla (Código, Nombre, Unidad, Factor propio). Descarga la plantilla y copia tus datos en ella.');
                }
                continue;
            }
            $row = ['row' => $number, 'code' => '', 'name' => '', 'unit' => '', 'factor' => ''];
            foreach ($map as $col => $key) {
                $row[$key] = trim((string) ($cells[$col] ?? ''));
            }
            if ($row['code'] === '' && $row['name'] === '' && $row['unit'] === '' && $row['factor'] === '') {
                continue;
            }
            $out[] = $row;
            if (count($out) > self::MAX_ROWS) {
                throw new ApiException(422, 'El archivo tiene más de ' . self::MAX_ROWS . ' artículos. Divídelo en varios archivos.');
            }
        }
        if ($out === []) {
            throw new ApiException(422, 'El archivo no tiene artículos: escribe uno por fila debajo de los títulos.');
        }
        return $out;
    }

    /** Datos del cambio product_upsert de una fila (sin el id). */
    public static function change(array $row): array
    {
        $factor = str_replace([' ', ','], ['', '.'], $row['factor']);
        $code = strtoupper($row['code']);
        return [
            'name' => $row['name'],
            'unit' => strtoupper($row['unit']) ?: Inventory::DEFAULT_UNIT,
            'factor' => $factor === '' ? null : $factor,
            'code' => $code,
            'code_auto' => $code === '',
        ];
    }

    private static function columnKey(string $title): ?string
    {
        $t = strtolower(strtr(trim($title), ['Á' => 'a', 'É' => 'e', 'Í' => 'i', 'Ó' => 'o', 'Ú' => 'u',
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u']));
        return match (true) {
            str_starts_with($t, 'codigo'), $t === 'cod', $t === 'ref', str_starts_with($t, 'referencia') => 'code',
            str_starts_with($t, 'nombre'), str_starts_with($t, 'articulo'), str_starts_with($t, 'descripcion') => 'name',
            str_starts_with($t, 'unidad'), $t === 'und', $t === 'um' => 'unit',
            str_starts_with($t, 'factor') => 'factor',
            default => null,
        };
    }

    /** Filas de un CSV (separado por ; o por ,), en UTF-8 o en el de Excel para Windows. */
    private static function readCsv(string $bytes): ?array
    {
        $bytes = preg_replace('/^\xEF\xBB\xBF/', '', $bytes) ?? '';
        if (!mb_check_encoding($bytes, 'UTF-8')) {
            $bytes = mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
        }
        $firstLine = strtok($bytes, "\r\n") ?: '';
        $separator = substr_count($firstLine, ';') >= substr_count($firstLine, ',') ? ';' : ',';
        $handle = fopen('php://memory', 'r+');
        fwrite($handle, $bytes);
        rewind($handle);
        $rows = [];
        $n = 0;
        while (($line = fgetcsv($handle, null, $separator, '"', '')) !== false) {
            $n++;
            $rows[$n] = array_filter(array_map(fn($v) => (string) $v, $line), fn($v) => trim($v) !== '');
        }
        fclose($handle);
        return $rows;
    }
}
