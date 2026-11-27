<?php

declare(strict_types=1);

namespace Emisor\Boleta;

use DateTimeImmutable;
use Emisor\Cobro\Deposito;
use Emisor\Config;
use Emisor\Registro\BoletaRegistrada;
use Emisor\Validacion\Comprador;
use Greenter\Model\Client\Client;
use Greenter\Model\Company\Address;
use Greenter\Model\Company\Company;
use Greenter\Model\Sale\Invoice;
use Greenter\Model\Sale\Legend;
use Greenter\Model\Sale\SaleDetail;

/**
 * Arma la boleta de venta electrónica (tipo 03, UBL 2.1) de un depósito,
 * con las reglas de CLAUDE.md:
 * - Moneda USD, 1 ítem (unidad NIU), afectación IGV 30: inafecto, operación onerosa.
 * - Tipo de operación 0101 (venta interna). SOL usa 0104 (anticipos) en sus boletas, pero SUNAT
 *   rechaza 0104 en boletas enviadas desde un sistema propio (error 3206, probado en beta el 27/11/2026).
 * - Descripción configurable; por defecto la misma de SOL, con la leyenda ***Pago Anticipado***.
 */
final class BoletaFactory
{
    public const TIPO_DOC_BOLETA = '03';
    public const DOC_IDENTIDAD_DNI = '1';
    public const AFECTACION_INAFECTO_ONEROSO = '30';

    public function __construct(private Config $config)
    {
    }

    public function crear(
        Deposito $deposito,
        Comprador $comprador,
        string $serie,
        int $correlativo,
        DateTimeImmutable $fechaEmision,
    ): Invoice {
        return $this->crearDesdeDatos(
            $deposito->lote(),
            $deposito->cuotas(),
            $deposito->monto(),
            $comprador,
            $serie,
            $correlativo,
            $fechaEmision
        );
    }

    /**
     * Vuelve a armar una boleta ya registrada (para el PDF de una boleta que
     * se firmó en una corrida anterior). Usa los mismos datos que el XML.
     */
    public function desdeRegistro(BoletaRegistrada $boleta): Invoice
    {
        return $this->crearDesdeDatos(
            $boleta->lote,
            explode(', ', $boleta->cuotas),
            $boleta->monto,
            new Comprador($boleta->dni, $boleta->cliente, $boleta->email),
            $boleta->serie,
            $boleta->correlativo,
            new DateTimeImmutable($boleta->fechaEmision, Config::zona())
        );
    }

    /** @param list<string> $cuotas */
    private function crearDesdeDatos(
        string $lote,
        array $cuotas,
        float $monto,
        Comprador $comprador,
        string $serie,
        int $correlativo,
        DateTimeImmutable $fechaEmision,
    ): Invoice {
        $moneda = $this->config->texto('BOLETA_MONEDA', 'USD');

        $detalle = (new SaleDetail())
            ->setCodProducto($this->config->texto('BOLETA_CODIGO_PRODUCTO', 'LOTE'))
            ->setUnidad('NIU')
            ->setCantidad(1)
            ->setDescripcion($this->descripcion($lote, $cuotas))
            ->setMtoValorUnitario($monto)
            ->setMtoBaseIgv($monto)
            ->setPorcentajeIgv(0)
            ->setIgv(0)
            ->setTipAfeIgv(self::AFECTACION_INAFECTO_ONEROSO)
            ->setTotalImpuestos(0)
            ->setMtoValorVenta($monto)
            ->setMtoPrecioUnitario($monto);

        return (new Invoice())
            ->setUblVersion('2.1')
            ->setTipoOperacion($this->config->texto('BOLETA_TIPO_OPERACION', '0101'))
            ->setTipoDoc(self::TIPO_DOC_BOLETA)
            ->setSerie($serie)
            ->setCorrelativo((string) $correlativo)
            ->setFechaEmision($fechaEmision->setTime(12, 0))
            ->setTipoMoneda($moneda)
            ->setCompany($this->empresa())
            ->setClient(
                (new Client())
                    ->setTipoDoc(self::DOC_IDENTIDAD_DNI)
                    ->setNumDoc($comprador->dni)
                    ->setRznSocial(mb_strtoupper($comprador->nombre))
                    ->setEmail($comprador->email)
            )
            ->setMtoOperInafectas($monto)
            ->setMtoIGV(0)
            ->setTotalImpuestos(0)
            ->setValorVenta($monto)
            ->setSubTotal($monto)
            ->setMtoImpVenta($monto)
            ->setDetails([$detalle])
            ->setLegends([
                (new Legend())->setCode('1000')->setValue(MontoEnLetras::convertir($monto, $moneda)),
            ]);
    }

    public function empresa(): Company
    {
        $c = $this->config;

        return (new Company())
            ->setRuc($c->texto('EMISOR_RUC'))
            ->setRazonSocial($c->texto('EMISOR_RAZON_SOCIAL'))
            ->setNombreComercial($c->texto('EMISOR_NOMBRE_COMERCIAL', $c->texto('EMISOR_RAZON_SOCIAL')))
            ->setEmail($c->opcional('EMISOR_EMAIL'))
            ->setTelephone($c->opcional('EMISOR_TELEFONO'))
            ->setAddress(
                (new Address())
                    ->setUbigueo($c->texto('EMISOR_UBIGEO'))
                    ->setDepartamento($c->texto('EMISOR_DEPARTAMENTO'))
                    ->setProvincia($c->texto('EMISOR_PROVINCIA'))
                    ->setDistrito($c->texto('EMISOR_DISTRITO'))
                    ->setUrbanizacion($c->texto('EMISOR_URBANIZACION', '-'))
                    ->setDireccion($c->texto('EMISOR_DIRECCION'))
                    ->setCodLocal($c->texto('EMISOR_CODIGO_LOCAL', '0000'))
            );
    }

    /** @param list<string> $cuotas */
    public function descripcion(string $lote, array $cuotas): string
    {
        $plantilla = $this->config->texto(
            'BOLETA_DESCRIPCION',
            'DEPOSITO DE SEPARACION DEL LOTE {lote} DEL PROYECTO : VILLA DE PARACAS'
        );
        $texto = strtr($plantilla, [
            '{cuotas}' => self::textoCuotas($cuotas),
            '{lote}' => mb_strtoupper($lote),
        ]);
        if ($this->config->booleano('BOLETA_LEYENDA_PAGO_ANTICIPADO', true)) {
            $texto .= '***Pago Anticipado***';
        }

        return $texto;
    }

    /**
     * ["INICIAL", "CUOTA 1", "CUOTA 2"] -> "CUOTA INICIAL Y CUOTAS 1 Y 2".
     *
     * @param list<string> $cuotas
     */
    public static function textoCuotas(array $cuotas): string
    {
        $inicial = in_array('INICIAL', $cuotas, true);
        $numeros = [];
        $sinNumero = false;
        foreach ($cuotas as $cuota) {
            if (preg_match('/^CUOTA (\d+)$/', $cuota, $m)) {
                $numeros[] = (int) $m[1];
            } elseif ($cuota !== 'INICIAL') {
                $sinNumero = true;
            }
        }
        sort($numeros);
        $numeros = array_values(array_unique($numeros));

        $partes = [];
        if ($inicial) {
            $partes[] = 'CUOTA INICIAL';
        }
        if ($numeros) {
            $partes[] = (count($numeros) === 1 ? 'CUOTA ' : 'CUOTAS ') . self::enumerar(array_map('strval', $numeros));
        }
        if ($sinNumero) {
            $partes[] = 'CUOTA';
        }

        return self::enumerar($partes);
    }

    /** @param list<string> $items */
    private static function enumerar(array $items): string
    {
        if (count($items) <= 1) {
            return $items[0] ?? '';
        }
        $ultimo = array_pop($items);

        return implode(', ', $items) . ' Y ' . $ultimo;
    }
}
