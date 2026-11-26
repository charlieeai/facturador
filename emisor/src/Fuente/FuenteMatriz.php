<?php

declare(strict_types=1);

namespace Emisor\Fuente;

interface FuenteMatriz
{
    /** Devuelve la ruta de un archivo local con la matriz lista para leer. */
    public function obtener(): string;
}
