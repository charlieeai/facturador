<?php

declare(strict_types=1);

namespace Emisor\Tests\Fixtures;

use DateTimeImmutable;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Crea un .xlsx con la misma estructura de la hoja Ingresos de la MATRIZ VP
 * (encabezados en la fila 3, mismas posiciones de columna) y datos inventados.
 */
final class MatrizFalsa
{
    /** Posiciones reales en la matriz (índice desde 0). */
    public const COLUMNAS = [
        0 => 'Area', 2 => 'LOTE', 27 => 'Comprador', 28 => 'DNI', 29 => 'Email', 35 => 'CONCEPTO',
        36 => 'CUOTA', 39 => 'IMPORTE', 40 => 'FECHA DE DEP', 43 => 'DEPOSITO', 45 => 'STATUS', 46 => 'BOLETA N°',
    ];

    /**
     * @param list<array<string, mixed>> $filas claves = encabezados de COLUMNAS
     */
    public static function crear(string $ruta, array $filas, int $filasVaciasAlFinal = 3): void
    {
        $escritor = new Writer();
        $escritor->openToFile($ruta);
        $escritor->getCurrentSheet()->setName('Ventas mensuales LP');
        $escritor->addRow(Row::fromValues(['otra hoja']));

        $escritor->addNewSheetAndMakeItCurrent()->setName('Ingresos');
        $escritor->addRow(Row::fromValues([null, null, null, 'totales']));
        $escritor->addRow(Row::fromValues(['CUADRO DE AREAS Y PRECIOS DE VENTA DE VILLA PARACAS']));

        $encabezados = array_fill(0, 59, null);
        foreach (self::COLUMNAS as $indice => $nombre) {
            $encabezados[$indice] = $nombre;
        }
        $encabezados[10] = 'Area (m2)';
        $escritor->addRow(Row::fromValues($encabezados));

        $estiloFecha = (new Style())->setFormat('dd/mm/yyyy');
        foreach ($filas as $datos) {
            $celdas = [];
            for ($i = 0; $i < 59; ++$i) {
                $nombre = self::COLUMNAS[$i] ?? null;
                $valor = $nombre === null ? null : ($datos[$nombre] ?? null);
                $celdas[] = $valor instanceof DateTimeImmutable
                    ? Cell::fromValue($valor, $estiloFecha)
                    : Cell::fromValue($valor);
            }
            $escritor->addRow(new Row($celdas));
        }
        for ($i = 0; $i < $filasVaciasAlFinal; ++$i) {
            $escritor->addRow(Row::fromValues([]));
        }
        $escritor->close();
    }

    /** @return array<string, mixed> */
    public static function fila(array $cambios = []): array
    {
        return array_merge([
            'Area' => 'Cobranza',
            'LOTE' => 'D-16',
            'Comprador' => 'CLIENTE DE PRUEBA',
            'DNI' => '12345678',
            'Email' => 'cliente@example.com',
            'CONCEPTO' => 'CUOTAS',
            'CUOTA' => 5,
            'IMPORTE' => 807.14,
            'FECHA DE DEP' => new DateTimeImmutable('2026-11-05'),
            'DEPOSITO' => 807.14,
            'STATUS' => 'CANCELADO',
        ], $cambios);
    }
}
