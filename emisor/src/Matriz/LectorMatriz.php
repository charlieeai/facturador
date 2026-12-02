<?php

declare(strict_types=1);

namespace Emisor\Matriz;

use DateTimeImmutable;
use DateTimeInterface;
use Emisor\Config;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;
use RuntimeException;

/**
 * Lee la hoja "Ingresos" de la MATRIZ VP en modo streaming (el archivo tiene
 * cerca de un millón de filas con formato) y devuelve las filas con datos.
 *
 * Las columnas se ubican por el texto del encabezado (fila 3), así un cambio
 * de orden en el Excel no rompe la lectura.
 */
final class LectorMatriz
{
    public const HOJA = 'Ingresos';
    public const FILA_ENCABEZADOS = 3;

    /** Encabezado en la matriz => campo interno. */
    private const COLUMNAS = [
        'AREA' => 'area',
        'LOTE' => 'lote',
        'COMPRADOR' => 'comprador',
        'DNI' => 'documento',
        'EMAIL' => 'email',
        'CONCEPTO' => 'concepto',
        'CUOTA' => 'cuota',
        'IMPORTE' => 'importe',
        'FECHA DE DEP' => 'fechaDeposito',
        'DEPOSITO' => 'deposito',
        'BOLETA N°' => 'boleta',
        'STATUS' => 'status',
    ];

    /** @var list<string> */
    private array $advertencias = [];

    public function __construct(private int $maxFilasVaciasSeguidas = 500)
    {
    }

    /**
     * @return list<FilaMatriz>
     */
    public function leer(string $archivo): array
    {
        if (!is_file($archivo)) {
            throw new RuntimeException("No existe el archivo de la matriz: $archivo");
        }

        $this->advertencias = [];
        $opciones = new Options();
        $opciones->SHOULD_FORMAT_DATES = false;
        $opciones->SHOULD_PRESERVE_EMPTY_ROWS = true;

        $lector = new Reader($opciones);
        $lector->open($archivo);

        try {
            foreach ($lector->getSheetIterator() as $hoja) {
                if (trim($hoja->getName()) === self::HOJA) {
                    return $this->leerHoja($hoja->getRowIterator());
                }
            }
        } finally {
            $lector->close();
        }

        throw new RuntimeException(sprintf('La matriz no tiene la hoja "%s"', self::HOJA));
    }

    /** @return list<string> */
    public function advertencias(): array
    {
        return $this->advertencias;
    }

    /**
     * @param iterable<int, \OpenSpout\Common\Entity\Row> $filas
     * @return list<FilaMatriz>
     */
    private function leerHoja(iterable $filas): array
    {
        $indices = null;
        $resultado = [];
        $vacias = 0;
        $numero = 0;

        foreach ($filas as $fila) {
            ++$numero;
            // En celdas con fórmula se usa el resultado que muestra Excel, no el texto "=...".
            $valores = array_map(
                static fn (Cell $celda): mixed => $celda instanceof FormulaCell ? $celda->getComputedValue() : $celda->getValue(),
                $fila->getCells()
            );

            if ($numero < self::FILA_ENCABEZADOS) {
                continue;
            }
            if ($numero === self::FILA_ENCABEZADOS) {
                $indices = $this->ubicarColumnas($valores);
                continue;
            }

            if ($this->estaVacia($valores)) {
                if (++$vacias >= $this->maxFilasVaciasSeguidas) {
                    break;
                }
                continue;
            }
            $vacias = 0;

            $resultado[] = $this->crearFila($numero, $valores, $indices);
        }

        if ($indices === null) {
            throw new RuntimeException('La hoja Ingresos no tiene la fila de encabezados');
        }

        return $resultado;
    }

    /**
     * @param array<int, mixed> $valores
     * @return array<string, int>
     */
    private function ubicarColumnas(array $valores): array
    {
        $indices = [];
        foreach ($valores as $indice => $valor) {
            $encabezado = $this->normalizarEncabezado($valor);
            if (isset(self::COLUMNAS[$encabezado]) && !isset($indices[self::COLUMNAS[$encabezado]])) {
                $indices[self::COLUMNAS[$encabezado]] = $indice;
            }
        }

        $faltan = array_diff(array_values(self::COLUMNAS), array_keys($indices));
        if ($faltan) {
            throw new RuntimeException('Faltan columnas en la hoja Ingresos: ' . implode(', ', $faltan));
        }

        return $indices;
    }

    private function normalizarEncabezado(mixed $valor): string
    {
        $texto = mb_strtoupper(trim((string) $valor));
        $texto = strtr($texto, ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U']);

        return (string) preg_replace('/\s+/', ' ', $texto);
    }

    /** @param array<int, mixed> $valores */
    private function estaVacia(array $valores): bool
    {
        foreach ($valores as $valor) {
            if ($valor !== null && $valor !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<int, mixed> $valores
     * @param array<string, int> $indices
     */
    private function crearFila(int $numero, array $valores, array $indices): FilaMatriz
    {
        $valor = static fn (string $campo): mixed => $valores[$indices[$campo]] ?? null;
        $documento = $valor('documento');

        return new FilaMatriz(
            numeroFila: $numero,
            area: $this->texto($valor('area')),
            lote: $this->texto($valor('lote')),
            comprador: $this->texto($valor('comprador')),
            documento: is_float($documento) ? (string) (int) $documento : $this->texto($documento),
            documentoEraNumero: is_int($documento) || is_float($documento),
            email: $this->texto($valor('email')),
            concepto: $this->concepto($valor('concepto')),
            cuota: $this->entero($valor('cuota')),
            importe: $this->numero($valor('importe')),
            fechaDeposito: $this->fecha($valor('fechaDeposito'), $numero),
            deposito: $this->numero($valor('deposito')),
            boletaAnterior: $this->texto($valor('boleta')),
            status: $this->texto($valor('status')),
        );
    }

    private function texto(mixed $valor): ?string
    {
        if ($valor === null) {
            return null;
        }
        if ($valor instanceof DateTimeInterface) {
            return $valor->format('Y-m-d');
        }
        $texto = trim((string) preg_replace('/\s+/u', ' ', (string) $valor));

        return $texto === '' ? null : $texto;
    }

    private function concepto(mixed $valor): ?string
    {
        $texto = $this->texto($valor);
        if ($texto === null) {
            return null;
        }

        return match (mb_strtoupper($texto)) {
            'CUOTAS', 'CUOTA' => 'CUOTAS',
            'INICIAL', 'INCIAL' => 'INICIAL',
            default => mb_strtoupper($texto),
        };
    }

    private function entero(mixed $valor): ?int
    {
        if (is_int($valor)) {
            return $valor;
        }
        if (is_float($valor) && floor($valor) === $valor) {
            return (int) $valor;
        }
        if (is_string($valor) && preg_match('/^\s*(\d+)\s*$/', $valor, $m)) {
            return (int) $m[1];
        }

        return null;
    }

    private function numero(mixed $valor): ?float
    {
        if (is_int($valor) || is_float($valor)) {
            return round((float) $valor, 2);
        }
        if (is_string($valor)) {
            $limpio = str_replace([',', '$', 'US', ' '], '', $valor);
            if (is_numeric($limpio)) {
                return round((float) $limpio, 2);
            }
        }

        return null;
    }

    private function fecha(mixed $valor, int $numero): ?DateTimeImmutable
    {
        if ($valor instanceof DateTimeInterface) {
            return new DateTimeImmutable($valor->format('Y-m-d'), Config::zona());
        }
        if ($valor === null || $valor === '') {
            return null;
        }
        if (is_string($valor)) {
            foreach (['!d/m/Y', '!d-m-Y', '!Y-m-d', '!d/m/y'] as $formato) {
                $fecha = DateTimeImmutable::createFromFormat($formato, trim($valor), Config::zona());
                if ($fecha !== false) {
                    return $fecha;
                }
            }
        }

        $this->advertencias[] = sprintf('Fila %d: la FECHA DE DEP "%s" no es una fecha válida', $numero, (string) $valor);

        return null;
    }
}
