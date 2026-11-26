<?php

declare(strict_types=1);

namespace Emisor\TipoCambio;

use DateTimeImmutable;

interface TipoCambio
{
    /** Tipo de cambio venta (soles por dólar) que corresponde a un pago de esa fecha. */
    public function venta(DateTimeImmutable $fechaPago): CotizacionDolar;
}
