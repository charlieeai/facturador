<?php

declare(strict_types=1);

namespace Emisor\Matriz;

use DateTimeImmutable;

/**
 * Una fila de la hoja "Ingresos" de la matriz, ya normalizada.
 * Los valores vienen tal como los escribió cobranzas; la validación decide si sirven.
 */
final class FilaMatriz
{
    public function __construct(
        /** Número de fila en Excel (1 = primera fila), para que Contabilidad la ubique. */
        public readonly int $numeroFila,
        public readonly ?string $area,
        public readonly ?string $lote,
        public readonly ?string $comprador,
        /** Documento tal como está en la celda. */
        public readonly ?string $documento,
        /** true si la celda del documento era un número (pudo perder ceros a la izquierda). */
        public readonly bool $documentoEraNumero,
        public readonly ?string $email,
        /** CUOTAS, INICIAL o el texto original si no se reconoce. */
        public readonly ?string $concepto,
        public readonly ?int $cuota,
        /** Importe de la cuota según el cronograma. */
        public readonly ?float $importe,
        public readonly ?DateTimeImmutable $fechaDeposito,
        /** Monto depositado anotado en esta fila. */
        public readonly ?float $deposito,
        public readonly ?string $boletaAnterior,
        /** Columna STATUS: CANCELADO (también "CANCELADO 26"), PENDIENTE, ANULADA o vacío. */
        public readonly ?string $status = null,
    ) {
    }

    public const CANCELADA = 'cancelada';
    public const PENDIENTE = 'pendiente';
    public const ANULADA = 'anulada';
    public const SIN_STATUS = 'sin_status';

    public function estado(): string
    {
        $status = mb_strtoupper(trim((string) $this->status));

        return match (true) {
            str_starts_with($status, 'CANCELADO') => self::CANCELADA,
            str_starts_with($status, 'PENDIENTE') => self::PENDIENTE,
            str_starts_with($status, 'ANULAD') => self::ANULADA,
            default => self::SIN_STATUS,
        };
    }

    public function esCobranzaConDeposito(): bool
    {
        return $this->area !== null
            && strcasecmp($this->area, 'Cobranza') === 0
            && $this->fechaDeposito !== null
            && $this->deposito !== null
            && $this->deposito > 0;
    }

    public function descripcionCuota(): string
    {
        if ($this->concepto === 'INICIAL') {
            return 'INICIAL';
        }

        return $this->cuota === null ? 'CUOTA S/N' : 'CUOTA ' . $this->cuota;
    }
}
