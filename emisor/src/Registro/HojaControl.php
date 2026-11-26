<?php

declare(strict_types=1);

namespace Emisor\Registro;

use Emisor\Proceso\Observado;

/** Copia del registro para que Contabilidad lo revise (Google Sheet o CSV). */
interface HojaControl
{
    /**
     * @param list<BoletaRegistrada> $boletas todas las boletas del registro
     * @param list<Observado> $observados los observados de esta corrida
     */
    public function publicar(array $boletas, array $observados): void;
}
