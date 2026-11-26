<?php

declare(strict_types=1);

namespace Emisor\Tests\Unit;

use DateTimeImmutable;
use Emisor\Config;
use Emisor\Http\ClienteHttp;
use Emisor\TipoCambio\TipoCambioBcrp;
use PHPUnit\Framework\TestCase;

final class TipoCambioBcrpTest extends TestCase
{
    private const RESPUESTA = '{"config":{"title":"Tipo de cambio"},"periods":['
        . '{"name":"30.Oct.26","values":["3.401"]},'
        . '{"name":"31.Oct.26","values":["n.d."]},'
        . '{"name":"01.Nov.26","values":["n.d."]},'
        . '{"name":"02.Nov.26","values":["3.395"]},'
        . '{"name":"03.Nov.26","values":["3.388"]}]}';

    /** @param list<string> $cuerpos respuestas sucesivas; la última se repite */
    private function http(array $cuerpos): ClienteHttp
    {
        return new class ($cuerpos) implements ClienteHttp {
            public array $urls = [];

            public function __construct(private array $cuerpos)
            {
            }

            public function solicitar(string $metodo, string $url, array $cabeceras = [], ?string $cuerpo = null): array
            {
                $this->urls[] = $url;

                return ['estado' => 200, 'cuerpo' => count($this->cuerpos) > 1 ? array_shift($this->cuerpos) : $this->cuerpos[0]];
            }
        };
    }

    private function bcrp(string $regla, ?ClienteHttp $http = null): TipoCambioBcrp
    {
        return new TipoCambioBcrp($http ?? $this->http([self::RESPUESTA]), $regla, 3, 0);
    }

    public function testUnaSolaConsultaPorCorrida(): void
    {
        $http = $this->http([self::RESPUESTA]);
        $bcrp = $this->bcrp(Config::TC_DIA_ANTERIOR, $http);
        $bcrp->venta(new DateTimeImmutable('2026-11-02'));
        $bcrp->venta(new DateTimeImmutable('2026-11-03'));

        self::assertCount(1, $http->urls);
        self::assertStringEndsWith((new DateTimeImmutable('today'))->format('Y-m-d'), $http->urls[0]);
    }

    public function testReintentaSiLlegaLaPaginaAntiBots(): void
    {
        $http = $this->http(['<!DOCTYPE html><html><body><script src="/_Incapsula_Resource"></script></body></html>', self::RESPUESTA]);

        self::assertSame(3.395, $this->bcrp(Config::TC_DIA_ANTERIOR, $http)->venta(new DateTimeImmutable('2026-11-03'))->venta);
        self::assertCount(2, $http->urls);
    }

    public function testFallaTrasAgotarLosIntentos(): void
    {
        $this->expectExceptionMessage('No se pudo obtener el tipo de cambio del BCRP');
        $this->bcrp(Config::TC_DIA_ANTERIOR, $this->http(['<html></html>']))->venta(new DateTimeImmutable('2026-11-03'));
    }

    public function testInterpretaFechasYSaltaFeriados(): void
    {
        self::assertSame(
            ['2026-10-30' => 3.401, '2026-11-02' => 3.395, '2026-11-03' => 3.388],
            TipoCambioBcrp::interpretar(self::RESPUESTA)
        );
    }

    public function testIgnoraElAvisoHtmlQueElBcrpAgregaDespuesDelJson(): void
    {
        $respuesta = self::RESPUESTA . "<br />\n<font size='1'><table class='xdebug-error'><tr><th>( ! ) Notice: Undefined offset: 1</th></tr></table></font>\n";

        self::assertCount(3, TipoCambioBcrp::interpretar($respuesta));
    }

    public function testDiaAnteriorUsaElUltimoPublicadoAntesDelPago(): void
    {
        $cotizacion = $this->bcrp(Config::TC_DIA_ANTERIOR)->venta(new DateTimeImmutable('2026-11-03'));
        self::assertSame(3.395, $cotizacion->venta);

        // Pago del lunes 2: el día anterior es feriado, se usa el viernes 30.
        $cotizacion = $this->bcrp(Config::TC_DIA_ANTERIOR)->venta(new DateTimeImmutable('2026-11-02'));
        self::assertSame(3.401, $cotizacion->venta);
        self::assertSame('2026-10-30', $cotizacion->fechaPublicacion->format('Y-m-d'));
    }

    public function testMismoDia(): void
    {
        self::assertSame(3.388, $this->bcrp(Config::TC_MISMO_DIA)->venta(new DateTimeImmutable('2026-11-03'))->venta);
    }
}
