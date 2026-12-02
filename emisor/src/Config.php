<?php

declare(strict_types=1);

namespace Emisor;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Configuración del emisor, leída de variables de entorno (archivo .env en local,
 * gestor de secretos en producción). Ver .env.example para la lista completa.
 */
final class Config
{
    public const AGRUPAR_POR_DEPOSITO = 'deposito';
    public const AGRUPAR_POR_FILA = 'fila';

    public const FECHA_EMISION_DEPOSITO = 'deposito';
    public const FECHA_EMISION_CORRIDA = 'corrida';

    public const TC_MISMO_DIA = 'mismo_dia';
    public const TC_DIA_ANTERIOR = 'dia_anterior';

    /** @param array<string, string> $valores */
    private function __construct(private array $valores)
    {
    }

    /** @param array<string, string>|null $valores si es null, usa getenv()/$_ENV */
    public static function desdeEntorno(?array $valores = null): self
    {
        if ($valores === null) {
            $valores = array_merge(getenv(), $_ENV);
        }

        $config = new self(array_map('strval', $valores));
        $config->validar();

        return $config;
    }

    public function texto(string $clave, ?string $porDefecto = null): string
    {
        $valor = $this->valores[$clave] ?? '';
        if ($valor === '') {
            if ($porDefecto === null) {
                throw new InvalidArgumentException("Falta la variable de configuración $clave");
            }

            return $porDefecto;
        }

        return trim($valor);
    }

    public function opcional(string $clave): ?string
    {
        $valor = trim($this->valores[$clave] ?? '');

        return $valor === '' ? null : $valor;
    }

    public function numero(string $clave, float $porDefecto): float
    {
        $valor = $this->opcional($clave);

        return $valor === null ? $porDefecto : (float) $valor;
    }

    public function entero(string $clave, int $porDefecto): int
    {
        $valor = $this->opcional($clave);

        return $valor === null ? $porDefecto : (int) $valor;
    }

    public function booleano(string $clave, bool $porDefecto): bool
    {
        $valor = $this->opcional($clave);
        if ($valor === null) {
            return $porDefecto;
        }

        return in_array(strtolower($valor), ['1', 'true', 'si', 'sí', 'yes'], true);
    }

    public function fecha(string $clave): ?DateTimeImmutable
    {
        $valor = $this->opcional($clave);

        return $valor === null ? null : new DateTimeImmutable($valor, self::zona());
    }

    public static function zona(): DateTimeZone
    {
        return new DateTimeZone('America/Lima');
    }

    public function esProduccion(): bool
    {
        return $this->entorno() === 'produccion';
    }

    public function entorno(): string
    {
        return $this->texto('EMISOR_ENTORNO', 'beta');
    }

    public function agrupacion(): string
    {
        return $this->texto('BOLETA_AGRUPACION', self::AGRUPAR_POR_FILA);
    }

    public function criterioMonto(): string
    {
        return $this->texto('BOLETA_MONTO', 'deposito');
    }

    public function reglaFechaEmision(): string
    {
        return $this->texto('BOLETA_FECHA_EMISION', self::FECHA_EMISION_CORRIDA);
    }

    public function reglaTipoCambio(): string
    {
        return $this->texto('TC_REGLA', self::TC_DIA_ANTERIOR);
    }

    public function directorioDatos(): string
    {
        $dir = $this->texto('EMISOR_DIRECTORIO_DATOS', dirname(__DIR__) . '/var');
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new InvalidArgumentException("No se pudo crear el directorio de datos $dir");
        }

        return rtrim($dir, '/');
    }

    private function validar(): void
    {
        $opciones = [
            'EMISOR_ENTORNO' => [$this->entorno(), ['beta', 'produccion']],
            'BOLETA_AGRUPACION' => [$this->agrupacion(), [self::AGRUPAR_POR_DEPOSITO, self::AGRUPAR_POR_FILA]],
            'BOLETA_FECHA_EMISION' => [$this->reglaFechaEmision(), [self::FECHA_EMISION_DEPOSITO, self::FECHA_EMISION_CORRIDA]],
            'TC_REGLA' => [$this->reglaTipoCambio(), [self::TC_MISMO_DIA, self::TC_DIA_ANTERIOR]],
            'BOLETA_MONTO' => [$this->criterioMonto(), ['deposito', 'importe']],
        ];
        foreach ($opciones as $clave => [$valor, $permitidos]) {
            if (!in_array($valor, $permitidos, true)) {
                throw new InvalidArgumentException(sprintf(
                    '%s="%s" no es válido. Valores permitidos: %s',
                    $clave,
                    $valor,
                    implode(', ', $permitidos)
                ));
            }
        }
    }
}
