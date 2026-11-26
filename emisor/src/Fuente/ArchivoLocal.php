<?php

declare(strict_types=1);

namespace Emisor\Fuente;

final class ArchivoLocal implements FuenteMatriz
{
    public function __construct(private string $ruta)
    {
    }

    public function obtener(): string
    {
        return $this->ruta;
    }
}
