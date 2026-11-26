<?php

declare(strict_types=1);

namespace Emisor\TipoCambio;

use DateTimeImmutable;

/** Para pruebas o cuando Contabilidad indica el tipo de cambio a mano. */
final class TipoCambioFijo implements TipoCambio
{
    public function __construct(private float $venta)
    {
    }

    public function venta(DateTimeImmutable $fechaPago): CotizacionDolar
    {
        return new CotizacionDolar($this->venta, $fechaPago, 'manual');
    }
}
