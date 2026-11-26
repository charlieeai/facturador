<?php

declare(strict_types=1);

namespace Emisor\Sunat;

use Greenter\Model\Sale\Invoice;

interface EnviadorSunat
{
    public function firmar(Invoice $boleta): string;

    public function enviar(string $xmlFirmado): ResultadoSunat;
}
