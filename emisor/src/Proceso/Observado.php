<?php

declare(strict_types=1);

namespace Emisor\Proceso;

use Emisor\Cobro\Deposito;

/** Un depósito que no se emitió, con los motivos para que cobranzas lo corrija. */
final class Observado
{
    /** @param list<string> $motivos */
    public function __construct(
        public readonly Deposito $deposito,
        public readonly array $motivos,
    ) {
    }
}
