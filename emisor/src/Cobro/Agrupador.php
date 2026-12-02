<?php

declare(strict_types=1);

namespace Emisor\Cobro;

use DateTimeImmutable;
use Emisor\Config;
use Emisor\Matriz\FilaMatriz;

/**
 * Convierte las filas de la matriz en pagos a facturar.
 *
 * Por depósito: la matriz parte un depósito que cubre varias cuotas en varias
 * filas con la misma fecha. Mientras no exista el número de operación del banco,
 * se toma "mismo lote + misma fecha de depósito" como un solo depósito.
 * Por fila: una boleta por cada fila, como se hacía en SUNAT SOL.
 */
final class Agrupador
{
    public function __construct(
        private string $modo = Config::AGRUPAR_POR_DEPOSITO,
        private string $criterioMonto = Deposito::MONTO_DEPOSITO,
    ) {
    }

    /**
     * @param list<FilaMatriz> $filas
     * @return list<Deposito>
     */
    public function agrupar(array $filas, DateTimeImmutable $desde, DateTimeImmutable $hasta): array
    {
        $grupos = [];
        foreach ($filas as $fila) {
            if (!$fila->esCobranzaConDeposito()) {
                continue;
            }
            $fecha = $fila->fechaDeposito;
            if ($fecha < $desde || $fecha > $hasta) {
                continue;
            }

            $clave = $this->modo === Config::AGRUPAR_POR_FILA
                ? 'fila-' . $fila->numeroFila
                : mb_strtoupper(preg_replace('/\s+/', '', (string) $fila->lote) ?? '') . '|' . $fecha->format('Y-m-d');
            $grupos[$clave][] = $fila;
        }

        $porCuota = $this->modo === Config::AGRUPAR_POR_FILA;
        $depositos = array_map(
            fn (array $filas): Deposito => new Deposito($filas, $this->criterioMonto, $porCuota),
            array_values($grupos)
        );
        usort($depositos, static fn (Deposito $a, Deposito $b): int => [$a->fecha(), $a->primera()->numeroFila] <=> [$b->fecha(), $b->primera()->numeroFila]);

        return $depositos;
    }
}
