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

    private function bcrp(string $regla): TipoCambioBcrp
    {
        $http = new class (self::RESPUESTA) implements ClienteHttp {
            public array $urls = [];

            public function __construct(private string $cuerpo)
            {
            }

            public function solicitar(string $metodo, string $url, array $cabeceras = [], ?string $cuerpo = null): array
            {
                $this->urls[] = $url;

                return ['estado' => 200, 'cuerpo' => $this->cuerpo];
            }
        };

        return new TipoCambioBcrp($http, $regla);
    }

    public function testInterpretaFechasYSaltaFeriados(): void
    {
        self::assertSame(
            ['2026-10-30' => 3.401, '2026-11-02' => 3.395, '2026-11-03' => 3.388],
            TipoCambioBcrp::interpretar(self::RESPUESTA)
        );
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
