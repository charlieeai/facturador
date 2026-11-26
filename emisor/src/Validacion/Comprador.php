<?php

declare(strict_types=1);

namespace Emisor\Validacion;

/** Datos del comprador ya validados, listos para la boleta. */
final class Comprador
{
    public function __construct(
        public readonly string $dni,
        public readonly string $nombre,
        public readonly string $email,
    ) {
    }
}
