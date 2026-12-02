<?php

declare(strict_types=1);

namespace Emisor;

use Emisor\Boleta\BoletaFactory;
use Emisor\Cobro\Agrupador;
use Emisor\Correo\Notificador;
use Emisor\Fuente\ArchivoLocal;
use Emisor\Fuente\Dropbox;
use Emisor\Fuente\FuenteMatriz;
use Emisor\Http\ClienteCurl;
use Emisor\Matriz\LectorMatriz;
use Emisor\Pdf\GeneradorPdf;
use Emisor\Proceso\ProcesoEmision;
use Emisor\Registro\HojaControlCsv;
use Emisor\Registro\HojaControlGoogle;
use Emisor\Registro\RegistroSqlite;
use Emisor\Sunat\ServicioSunat;
use Emisor\TipoCambio\TipoCambio;
use Emisor\TipoCambio\TipoCambioBcrp;
use Emisor\TipoCambio\TipoCambioFijo;
use Emisor\Validacion\Validador;

/** Arma las piezas del emisor a partir de la configuración. */
final class Aplicacion
{
    public static function proceso(Config $config, ?string $rutaMatriz = null): ProcesoEmision
    {
        $http = new ClienteCurl();
        $datos = $config->directorioDatos();

        $hojas = [new HojaControlCsv($datos)];
        if ($config->opcional('GOOGLE_SHEET_ID') !== null) {
            $hojas[] = new HojaControlGoogle($http, $config->texto('GOOGLE_SHEET_ID'), $config->texto('GOOGLE_CREDENCIALES_RUTA'));
        }

        return new ProcesoEmision(
            config: $config,
            fuente: self::fuente($config, $rutaMatriz, $http, $datos),
            lector: new LectorMatriz(),
            agrupador: new Agrupador($config->agrupacion(), $config->criterioMonto()),
            validador: new Validador(
                $config->texto('EMISOR_RUC'),
                $config->numero('BOLETA_TOLERANCIA_USD', 1.00),
                $config->opcional('BOLETA_MAX_DIAS_ATRAS') === null ? null : $config->entero('BOLETA_MAX_DIAS_ATRAS', 2),
                $config->texto('BOLETA_COPROPIETARIOS', 'primero') === 'primero',
                $config->booleano('BOLETA_EXIGIR_CANCELADO', true),
            ),
            tipoCambio: self::tipoCambio($config, $http),
            fabrica: new BoletaFactory($config),
            sunat: new ServicioSunat($config),
            registro: self::registro($config),
            pdf: new GeneradorPdf($config->opcional('PDF_LOGO_RUTA'), $config->opcional('PDF_PIE')),
            notificador: new Notificador(
                $config->opcional('CORREO_DSN'),
                $config->texto('CORREO_REMITENTE'),
                $config->texto('CORREO_NOMBRE_REMITENTE', $config->texto('EMISOR_RAZON_SOCIAL')),
                $config->opcional('CORREO_CONTABILIDAD'),
                $config->opcional('CORREO_PRUEBA'),
                $config->esProduccion(),
                $datos,
            ),
            hojasControl: $hojas,
            directorioDatos: $datos,
        );
    }

    public static function registro(Config $config): RegistroSqlite
    {
        return new RegistroSqlite(
            $config->directorioDatos() . '/registro-' . $config->entorno() . '.sqlite',
            $config->entero('BOLETA_CORRELATIVO_INICIAL', 0)
        );
    }

    private static function fuente(Config $config, ?string $rutaMatriz, ClienteCurl $http, string $datos): FuenteMatriz
    {
        $ruta = $rutaMatriz ?? $config->opcional('MATRIZ_RUTA_LOCAL');
        if ($ruta !== null) {
            return new ArchivoLocal($ruta);
        }

        $temporal = $datos . '/matriz';
        if (!is_dir($temporal)) {
            mkdir($temporal, 0700, true);
        }

        return new Dropbox(
            $http,
            $config->texto('DROPBOX_APP_KEY'),
            $config->texto('DROPBOX_APP_SECRET'),
            $config->texto('DROPBOX_REFRESH_TOKEN'),
            $config->texto('DROPBOX_RUTA_MATRIZ'),
            $temporal
        );
    }

    private static function tipoCambio(Config $config, ClienteCurl $http): TipoCambio
    {
        $fijo = $config->opcional('TC_FIJO');
        if ($fijo !== null) {
            return new TipoCambioFijo((float) $fijo);
        }

        return new TipoCambioBcrp($http, $config->reglaTipoCambio());
    }
}
