<?php

declare(strict_types=1);

namespace Emisor\TipoCambio;

use DateTimeImmutable;
use Emisor\Config;
use Emisor\Http\ClienteHttp;
use RuntimeException;

/**
 * Tipo de cambio venta de la Superintendencia de Banca, Seguros y AFP (SBS),
 * publicado por el Banco Central de Reserva del Perú (BCRP), serie PD04640PD.
 *
 * Regla "dia_anterior": el último valor publicado ANTES de la fecha de pago
 * (así lo usa SUNAT: el cierre del día hábil anterior).
 * Regla "mismo_dia": el último valor publicado hasta la fecha de pago inclusive.
 * Los feriados vienen como "n.d." y se saltan.
 *
 * POR CONFIRMAR: el formato de la respuesta se escribió según la documentación
 * conocida del API del BCRP; no se pudo probar contra el servicio real desde
 * este entorno.
 */
final class TipoCambioBcrp implements TipoCambio
{
    public const SERIE = 'PD04640PD';
    private const URL = 'https://estadisticas.bcrp.gob.pe/estadisticas/series/api/%s/json/%s/%s';
    private const MESES = [
        'ENE' => 1, 'FEB' => 2, 'MAR' => 3, 'ABR' => 4, 'MAY' => 5, 'JUN' => 6,
        'JUL' => 7, 'AGO' => 8, 'SET' => 9, 'SEP' => 9, 'OCT' => 10, 'NOV' => 11, 'DIC' => 12,
    ];

    /** @var array<string, array<string, float>> valores por fecha (Y-m-d), en caché por rango consultado */
    private array $cache = [];

    public function __construct(
        private ClienteHttp $http,
        private string $regla = Config::TC_DIA_ANTERIOR,
    ) {
    }

    public function venta(DateTimeImmutable $fechaPago): CotizacionDolar
    {
        $limite = $this->regla === Config::TC_DIA_ANTERIOR ? $fechaPago->modify('-1 day') : $fechaPago;
        // 15 días hacia atrás alcanzan para saltar feriados largos (Semana Santa, Fiestas Patrias).
        $valores = $this->valores($limite->modify('-15 days'), $limite);

        $candidatas = array_filter(
            $valores,
            static fn (string $fecha): bool => $fecha <= $limite->format('Y-m-d'),
            ARRAY_FILTER_USE_KEY
        );
        if (!$candidatas) {
            throw new RuntimeException(sprintf(
                'El BCRP no tiene tipo de cambio publicado hasta el %s',
                $limite->format('d/m/Y')
            ));
        }
        ksort($candidatas);
        $fecha = (string) array_key_last($candidatas);

        return new CotizacionDolar(
            $candidatas[$fecha],
            new DateTimeImmutable($fecha, Config::zona()),
            'BCRP ' . self::SERIE
        );
    }

    /** @return array<string, float> */
    private function valores(DateTimeImmutable $desde, DateTimeImmutable $hasta): array
    {
        $clave = $desde->format('Y-m-d') . '/' . $hasta->format('Y-m-d');
        if (isset($this->cache[$clave])) {
            return $this->cache[$clave];
        }

        $url = sprintf(self::URL, self::SERIE, $desde->format('Y-m-d'), $hasta->format('Y-m-d'));
        $respuesta = $this->http->solicitar('GET', $url);
        if ($respuesta['estado'] !== 200) {
            throw new RuntimeException("El BCRP respondió {$respuesta['estado']} al pedir el tipo de cambio");
        }

        return $this->cache[$clave] = self::interpretar($respuesta['cuerpo']);
    }

    /**
     * @return array<string, float> fecha (Y-m-d) => venta
     */
    public static function interpretar(string $json): array
    {
        $datos = json_decode($json, true);
        if (!is_array($datos) || !isset($datos['periods']) || !is_array($datos['periods'])) {
            throw new RuntimeException('Respuesta del BCRP con formato inesperado');
        }

        $valores = [];
        foreach ($datos['periods'] as $periodo) {
            $nombre = (string) ($periodo['name'] ?? '');
            $valor = trim((string) ($periodo['values'][0] ?? ''));
            if (!is_numeric($valor)) {
                continue; // "n.d." en feriados y fines de semana
            }
            if (!preg_match('/^(\d{1,2})\.(\w{3})\.(\d{2})$/u', $nombre, $m)) {
                continue;
            }
            $mes = self::MESES[mb_strtoupper($m[2])] ?? null;
            if ($mes === null) {
                continue;
            }
            $fecha = sprintf('20%s-%02d-%02d', $m[3], $mes, (int) $m[1]);
            $valores[$fecha] = (float) $valor;
        }

        return $valores;
    }
}
