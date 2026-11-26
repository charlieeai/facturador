<?php

declare(strict_types=1);

namespace Emisor\Tests\Fixtures;

use Emisor\Config;

final class ConfigPrueba
{
    public static function crear(string $directorioDatos, array $cambios = []): Config
    {
        return Config::desdeEntorno(array_merge([
            'EMISOR_ENTORNO' => 'beta',
            'EMISOR_DIRECTORIO_DATOS' => $directorioDatos,
            'EMISOR_RUC' => '20603626347',
            'EMISOR_RAZON_SOCIAL' => 'FONDO DE PRUEBA',
            'EMISOR_DIRECCION' => 'AV. DE PRUEBA 123',
            'EMISOR_UBIGEO' => '150101',
            'EMISOR_DEPARTAMENTO' => 'LIMA',
            'EMISOR_PROVINCIA' => 'LIMA',
            'EMISOR_DISTRITO' => 'LIMA',
            'CERTIFICADO_RUTA' => dirname(__DIR__, 3) . '/packages/lite/tests/Resources/SFSCert.pem',
            'CORREO_REMITENTE' => 'boletas@example.com',
            'CORREO_CONTABILIDAD' => 'contabilidad@example.com',
            'TC_FIJO' => '3.385',
            'FECHA_CORTE' => '2026-11-01',
        ], $cambios));
    }

    public static function directorioTemporal(): string
    {
        $dir = sys_get_temp_dir() . '/emisor-prueba-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700, true);

        return $dir;
    }
}
