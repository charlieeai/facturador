<?php

declare(strict_types=1);

namespace Emisor\Validacion;

final class ResultadoValidacion
{
    /** @param list<string> $motivos */
    private function __construct(
        public readonly ?Comprador $comprador,
        public readonly array $motivos,
    ) {
    }

    public static function valido(Comprador $comprador): self
    {
        return new self($comprador, []);
    }

    /** @param list<string> $motivos */
    public static function observado(array $motivos): self
    {
        return new self(null, $motivos);
    }

    public function esValido(): bool
    {
        return $this->comprador !== null;
    }
}
