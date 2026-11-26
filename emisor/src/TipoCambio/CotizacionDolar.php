<?php

declare(strict_types=1);

namespace Emisor\TipoCambio;

use DateTimeImmutable;

final class CotizacionDolar
{
    public function __construct(
        public readonly float $venta,
        /** Fecha de publicación del valor usado (puede ser anterior al pago por feriados). */
        public readonly DateTimeImmutable $fechaPublicacion,
        public readonly string $fuente,
    ) {
    }
}
