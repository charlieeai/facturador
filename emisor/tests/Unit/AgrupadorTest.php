<?php

declare(strict_types=1);

namespace Emisor\Tests\Unit;

use DateTimeImmutable;
use Emisor\Boleta\BoletaFactory;
use Emisor\Cobro\Agrupador;
use Emisor\Config;
use PHPUnit\Framework\TestCase;

final class AgrupadorTest extends TestCase
{
    private function filas(): array
    {
        return [
            ValidadorTest::fila(['numeroFila' => 4, 'cuota' => 5]),
            ValidadorTest::fila(['numeroFila' => 5, 'cuota' => 6]),
            ValidadorTest::fila(['numeroFila' => 6, 'lote' => 'A-3', 'cuota' => 1, 'fecha' => new DateTimeImmutable('2026-11-02')]),
            ValidadorTest::fila(['numeroFila' => 7, 'cuota' => 7, 'fecha' => new DateTimeImmutable('2026-10-30')]),
        ];
    }

    public function testPorDepositoJuntaMismoLoteYFecha(): void
    {
        $depositos = (new Agrupador(Config::AGRUPAR_POR_DEPOSITO))->agrupar(
            $this->filas(),
            new DateTimeImmutable('2026-11-01'),
            new DateTimeImmutable('2026-11-30')
        );

        self::assertCount(2, $depositos);
        self::assertSame('A-3', $depositos[0]->lote());
        self::assertSame([4, 5], $depositos[1]->numerosDeFila());
        self::assertSame(1614.28, $depositos[1]->monto());
        self::assertSame('D-16|2026-11-05|CUOTA 5+CUOTA 6', $depositos[1]->clave());
    }

    public function testPorFila(): void
    {
        $depositos = (new Agrupador(Config::AGRUPAR_POR_FILA))->agrupar(
            $this->filas(),
            new DateTimeImmutable('2026-11-01'),
            new DateTimeImmutable('2026-11-30')
        );

        self::assertCount(3, $depositos);
    }

    public function testTextoDeCuotas(): void
    {
        self::assertSame('CUOTA 5', BoletaFactory::textoCuotas(['CUOTA 5']));
        self::assertSame('CUOTAS 5 Y 6', BoletaFactory::textoCuotas(['CUOTA 6', 'CUOTA 5']));
        self::assertSame('CUOTA INICIAL', BoletaFactory::textoCuotas(['INICIAL']));
        self::assertSame(
            'CUOTA INICIAL Y CUOTAS 1, 2 Y 3',
            BoletaFactory::textoCuotas(['INICIAL', 'CUOTA 1', 'CUOTA 2', 'CUOTA 3'])
        );
    }
}
