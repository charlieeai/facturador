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
    ) {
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
