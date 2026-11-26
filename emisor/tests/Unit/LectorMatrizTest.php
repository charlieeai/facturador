<?php

declare(strict_types=1);

namespace Emisor\Tests\Unit;

use DateTimeImmutable;
use Emisor\Matriz\LectorMatriz;
use Emisor\Tests\Fixtures\ConfigPrueba;
use Emisor\Tests\Fixtures\MatrizFalsa;
use PHPUnit\Framework\TestCase;

final class LectorMatrizTest extends TestCase
{
    public function testLeeLaHojaIngresosPorEncabezados(): void
    {
        $archivo = ConfigPrueba::directorioTemporal() . '/matriz.xlsx';
        MatrizFalsa::crear($archivo, [
            MatrizFalsa::fila(['CONCEPTO' => 'INCIAL ', 'CUOTA' => 0, 'DNI' => 1234567]),
            MatrizFalsa::fila(['Area' => 'LP', 'FECHA DE DEP' => null, 'DEPOSITO' => null]),
            MatrizFalsa::fila(['FECHA DE DEP' => '07/11/2026', 'DEPOSITO' => '1,614.28', 'LOTE' => ' A - 3 ']),
            MatrizFalsa::fila(['FECHA DE DEP' => 'pendiente']),
        ]);

        $lector = new LectorMatriz();
        $filas = $lector->leer($archivo);

        self::assertCount(4, $filas);
        self::assertSame(4, $filas[0]->numeroFila);
        self::assertSame('INICIAL', $filas[0]->concepto);
        self::assertSame('1234567', $filas[0]->documento);
        self::assertTrue($filas[0]->documentoEraNumero);
        self::assertEquals(new DateTimeImmutable('2026-11-05'), $filas[0]->fechaDeposito);
        self::assertTrue($filas[0]->esCobranzaConDeposito());

        self::assertFalse($filas[1]->esCobranzaConDeposito());

        self::assertSame('A - 3', $filas[2]->lote);
        self::assertSame(1614.28, $filas[2]->deposito);
        self::assertEquals(new DateTimeImmutable('2026-11-07'), $filas[2]->fechaDeposito);

        self::assertNull($filas[3]->fechaDeposito);
        self::assertSame(['Fila 7: la FECHA DE DEP "pendiente" no es una fecha válida'], $lector->advertencias());
    }

    public function testCortaTrasFilasVaciasSeguidas(): void
    {
        $archivo = ConfigPrueba::directorioTemporal() . '/matriz.xlsx';
        MatrizFalsa::crear($archivo, [MatrizFalsa::fila()], 5);

        self::assertCount(1, (new LectorMatriz(3))->leer($archivo));
    }

    public function testFallaSiFaltaUnaColumna(): void
    {
        $archivo = ConfigPrueba::directorioTemporal() . '/vacia.xlsx';
        $escritor = new \OpenSpout\Writer\XLSX\Writer();
        $escritor->openToFile($archivo);
        $escritor->getCurrentSheet()->setName('Ingresos');
        foreach ([['a'], ['b'], ['Area', 'LOTE']] as $valores) {
            $escritor->addRow(\OpenSpout\Common\Entity\Row::fromValues($valores));
        }
        $escritor->close();

        $this->expectExceptionMessage('Faltan columnas en la hoja Ingresos');
        (new LectorMatriz())->leer($archivo);
    }
}
