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

    /** @var array<string, float> valores por fecha (Y-m-d) ya descargados */
    private array $valores = [];
    private ?string $cubiertoDesde = null;
    private ?string $cubiertoHasta = null;

    public function __construct(
        private ClienteHttp $http,
        private string $regla = Config::TC_DIA_ANTERIOR,
        private int $intentos = 3,
        private int $esperaSegundos = 3,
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

    /**
     * El sitio del BCRP tiene protección anti-bots: si recibe varias consultas
     * seguidas responde con una página de verificación en vez de datos. Por eso
     * se hace una sola consulta por corrida, desde la primera fecha pedida hasta
     * hoy (los depósitos se procesan de la fecha más antigua a la más reciente),
     * y se reintenta si llega la página de verificación.
     *
     * @return array<string, float>
     */
    private function valores(DateTimeImmutable $desde, DateTimeImmutable $hasta): array
    {
        $d = $desde->format('Y-m-d');
        $h = $hasta->format('Y-m-d');
        if ($this->cubiertoDesde !== null && $d >= $this->cubiertoDesde && $h <= $this->cubiertoHasta) {
            return $this->valores;
        }

        $hoy = new DateTimeImmutable('today', Config::zona());
        $nuevoDesde = min($d, $this->cubiertoDesde ?? $d);
        $nuevoHasta = max($h, $hoy->format('Y-m-d'));
        $url = sprintf(self::URL, self::SERIE, $nuevoDesde, $nuevoHasta);

        $ultimoError = '';
        for ($intento = 1; $intento <= $this->intentos; ++$intento) {
            try {
                $respuesta = $this->http->solicitar('GET', $url);
                if ($respuesta['estado'] !== 200) {
                    throw new RuntimeException("el BCRP respondió HTTP {$respuesta['estado']}");
                }
                $this->valores = self::interpretar($respuesta['cuerpo']) + $this->valores;
                $this->cubiertoDesde = $nuevoDesde;
                $this->cubiertoHasta = $nuevoHasta;

                return $this->valores;
            } catch (RuntimeException $e) {
                $ultimoError = $e->getMessage();
                if ($intento < $this->intentos) {
                    sleep($this->esperaSegundos * $intento);
                }
            }
        }

        throw new RuntimeException("No se pudo obtener el tipo de cambio del BCRP: $ultimoError");
    }

    /**
     * @return array<string, float> fecha (Y-m-d) => venta
     */
    public static function interpretar(string $json): array
    {
        // A veces el servidor del BCRP agrega después del JSON un aviso de PHP en HTML
        // ("Notice: Undefined offset"); se toma solo el objeto JSON del inicio.
        $datos = json_decode(self::objetoInicial($json), true);
        if (!is_array($datos) || !isset($datos['periods']) || !is_array($datos['periods'])) {
            throw new RuntimeException('respuesta del BCRP con formato inesperado (posible verificación anti-bots)');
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

    /** Devuelve el primer objeto JSON completo del texto, ignorando lo que venga después. */
    private static function objetoInicial(string $texto): string
    {
        $inicio = strpos($texto, '{');
        if ($inicio === false) {
            return $texto;
        }
        $profundidad = 0;
        $enCadena = false;
        $largo = strlen($texto);
        for ($i = $inicio; $i < $largo; ++$i) {
            $c = $texto[$i];
            if ($enCadena) {
                if ($c === '\\') {
                    ++$i;
                } elseif ($c === '"') {
                    $enCadena = false;
                }
                continue;
            }
            if ($c === '"') {
                $enCadena = true;
            } elseif ($c === '{') {
                ++$profundidad;
            } elseif ($c === '}' && --$profundidad === 0) {
                return substr($texto, $inicio, $i - $inicio + 1);
            }
        }

        return $texto;
    }
}
