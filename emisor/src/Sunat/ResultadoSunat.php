<?php

declare(strict_types=1);

namespace Emisor\Sunat;

/**
 * Respuesta de SUNAT a un envío, clasificada según los códigos de retorno:
 * 0 aceptado; 4000 o más, aceptado con observaciones; 2000 a 3999, rechazado;
 * 100 a 1999 o fallas de conexión, no procesado (se puede reintentar).
 */
final class ResultadoSunat
{
    public const ACEPTADO = 'aceptado';
    public const ACEPTADO_CON_OBSERVACIONES = 'aceptado_con_observaciones';
    public const RECHAZADO = 'rechazado';
    public const NO_PROCESADO = 'no_procesado';

    /** @param list<string> $notas */
    public function __construct(
        public readonly string $estado,
        public readonly string $codigo,
        public readonly string $descripcion,
        public readonly array $notas = [],
        public readonly ?string $cdrZip = null,
    ) {
    }

    public function fueAceptado(): bool
    {
        return in_array($this->estado, [self::ACEPTADO, self::ACEPTADO_CON_OBSERVACIONES], true);
    }

    public static function clasificar(string $codigo): string
    {
        if (!ctype_digit($codigo)) {
            return self::NO_PROCESADO;
        }
        $numero = (int) $codigo;

        return match (true) {
            $numero === 0 => self::ACEPTADO,
            $numero >= 4000 => self::ACEPTADO_CON_OBSERVACIONES,
            $numero >= 2000 => self::RECHAZADO,
            default => self::NO_PROCESADO,
        };
    }
}
