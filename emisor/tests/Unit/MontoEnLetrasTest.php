<?php

declare(strict_types=1);

namespace Emisor\Tests\Unit;

use Emisor\Boleta\MontoEnLetras;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MontoEnLetrasTest extends TestCase
{
    #[DataProvider('casos')]
    public function testConvierte(float $monto, string $esperado): void
    {
        self::assertSame($esperado, MontoEnLetras::convertir($monto));
    }

    /** @return iterable<array{float, string}> */
    public static function casos(): iterable
    {
        yield [0.5, 'SON CERO CON 50/100 DÓLARES AMERICANOS'];
        yield [1, 'SON UNO CON 00/100 DÓLARES AMERICANOS'];
        yield [21, 'SON VEINTIUNO CON 00/100 DÓLARES AMERICANOS'];
        yield [100, 'SON CIEN CON 00/100 DÓLARES AMERICANOS'];
        yield [101.01, 'SON CIENTO UNO CON 01/100 DÓLARES AMERICANOS'];
        yield [807.14, 'SON OCHOCIENTOS SIETE CON 14/100 DÓLARES AMERICANOS'];
        yield [1000, 'SON MIL CON 00/100 DÓLARES AMERICANOS'];
        yield [1614.28, 'SON MIL SEISCIENTOS CATORCE CON 28/100 DÓLARES AMERICANOS'];
        yield [21000, 'SON VEINTIÚN MIL CON 00/100 DÓLARES AMERICANOS'];
        yield [31531.25, 'SON TREINTA Y UN MIL QUINIENTOS TREINTA Y UNO CON 25/100 DÓLARES AMERICANOS'];
        yield [100000, 'SON CIEN MIL CON 00/100 DÓLARES AMERICANOS'];
        yield [1000000, 'SON UN MILLÓN CON 00/100 DÓLARES AMERICANOS'];
        yield [2500000.99, 'SON DOS MILLONES QUINIENTOS MIL CON 99/100 DÓLARES AMERICANOS'];
    }

    public function testRedondeaCentavos(): void
    {
        self::assertSame('SON DIEZ CON 00/100 SOLES', MontoEnLetras::convertir(9.999, 'PEN'));
    }
}
