<?php

declare(strict_types=1);

namespace Emisor\Cobro;

use DateTimeImmutable;
use Emisor\Matriz\FilaMatriz;

/**
 * Un pago a facturar: una o varias filas de la matriz que corresponden al mismo
 * depósito (mismo lote y misma fecha) o, si se agrupa por fila, una sola fila.
 */
final class Deposito
{
    public const MONTO_DEPOSITO = 'deposito';
    public const MONTO_IMPORTE = 'importe';

    /**
     * @param non-empty-list<FilaMatriz> $filas
     * @param string $criterioMonto deposito = lo depositado; importe = el importe de la cuota en el cronograma
     * @param bool $clavePorCuota true: la clave es lote + documento + cuota (boleta por cuota)
     */
    public function __construct(
        public readonly array $filas,
        private string $criterioMonto = self::MONTO_DEPOSITO,
        private bool $clavePorCuota = false,
    ) {
    }

    public function primera(): FilaMatriz
    {
        return $this->filas[0];
    }

    public function lote(): string
    {
        return (string) $this->primera()->lote;
    }

    public function fecha(): DateTimeImmutable
    {
        /** @var DateTimeImmutable */
        return $this->primera()->fechaDeposito;
    }

    /** Monto de la boleta según el criterio configurado. */
    public function monto(): float
    {
        if ($this->criterioMonto === self::MONTO_IMPORTE && $this->importeCronograma() !== null) {
            return (float) $this->importeCronograma();
        }

        return $this->montoDepositado();
    }

    public function montoDepositado(): float
    {
        return round(array_sum(array_map(static fn (FilaMatriz $f): float => (float) $f->deposito, $this->filas)), 2);
    }

    public function importeCronograma(): ?float
    {
        $total = 0.0;
        foreach ($this->filas as $fila) {
            if ($fila->importe === null) {
                return null;
            }
            $total += $fila->importe;
        }

        return round($total, 2);
    }

    /** @return list<string> p. ej. ["INICIAL", "CUOTA 1", "CUOTA 2"] */
    public function cuotas(): array
    {
        return array_map(static fn (FilaMatriz $f): string => $f->descripcionCuota(), $this->filas);
    }

    /** @return list<int> */
    public function numerosDeFila(): array
    {
        return array_map(static fn (FilaMatriz $f): int => $f->numeroFila, $this->filas);
    }

    public function esPorCuota(): bool
    {
        return $this->clavePorCuota;
    }

    public function loteNormalizado(): string
    {
        return mb_strtoupper(preg_replace('/\s+/', '', $this->lote()) ?? '');
    }

    /**
     * Identifica el pago aunque la matriz se reordene o se inserten filas:
     * lote + fecha + cuotas cubiertas. El monto no entra en la clave para que
     * una corrección posterior del monto se detecte en vez de emitirse de nuevo.
     */
    public function clave(): string
    {
        $cuotas = $this->cuotas();
        sort($cuotas);

        if ($this->clavePorCuota) {
            // Una cuota se boletea una sola vez: la fecha no entra, para que corregirla no duplique la boleta.
            return sprintf(
                '%s|%s|%s',
                $this->loteNormalizado(),
                preg_replace('/\D/', '', (string) $this->primera()->documento),
                implode('+', $cuotas)
            );
        }

        return sprintf(
            '%s|%s|%s',
            mb_strtoupper(preg_replace('/\s+/', '', $this->lote()) ?? ''),
            $this->fecha()->format('Y-m-d'),
            implode('+', $cuotas)
        );
    }
}
