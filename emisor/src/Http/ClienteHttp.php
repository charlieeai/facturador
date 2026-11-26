<?php

declare(strict_types=1);

namespace Emisor\Http;

/** Cliente HTTP mínimo, para poder reemplazarlo en las pruebas. */
interface ClienteHttp
{
    /**
     * @param array<string, string> $cabeceras
     * @return array{estado: int, cuerpo: string}
     */
    public function solicitar(string $metodo, string $url, array $cabeceras = [], ?string $cuerpo = null): array;
}
