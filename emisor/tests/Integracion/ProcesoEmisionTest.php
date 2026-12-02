<?php

declare(strict_types=1);

namespace Emisor\Tests\Integracion;

use DateTimeImmutable;
use Emisor\Aplicacion;
use Emisor\Boleta\BoletaFactory;
use Emisor\Cobro\Agrupador;
use Emisor\Config;
use Emisor\Correo\Notificador;
use Emisor\Fuente\ArchivoLocal;
use Emisor\Matriz\LectorMatriz;
use Emisor\Pdf\GeneradorPdf;
use Emisor\Proceso\ProcesoEmision;
use Emisor\Registro\BoletaRegistrada;
use Emisor\Registro\HojaControlCsv;
use Emisor\Sunat\EnviadorSunat;
use Emisor\Sunat\ResultadoSunat;
use Emisor\Sunat\ServicioSunat;
use Emisor\Tests\Fixtures\ConfigPrueba;
use Emisor\Tests\Fixtures\MatrizFalsa;
use Emisor\TipoCambio\TipoCambioFijo;
use Emisor\Validacion\Validador;
use Greenter\Model\Sale\Invoice;
use PHPUnit\Framework\TestCase;

/** Corrida completa con SUNAT simulado: firma real, envío falso. */
final class ProcesoEmisionTest extends TestCase
{
    private string $datos;
    private string $matriz;
    private Config $config;
    /** @var list<string> códigos que devolverá SUNAT en cada envío */
    private array $respuestas = [];
    private int $envios = 0;

    protected function setUp(): void
    {
        $this->datos = ConfigPrueba::directorioTemporal();
        $this->matriz = $this->datos . '/matriz.xlsx';
        $this->config = ConfigPrueba::crear($this->datos);
    }

    private function proceso(?Agrupador $agrupador = null): ProcesoEmision
    {
        $real = new ServicioSunat($this->config);
        $sunat = new class ($real, $this) implements EnviadorSunat {
            public function __construct(private ServicioSunat $real, private ProcesoEmisionTest $prueba)
            {
            }

            public function firmar(Invoice $boleta): string
            {
                return $this->real->firmar($boleta);
            }

            public function enviar(string $xmlFirmado): ResultadoSunat
            {
                $codigo = $this->prueba->siguienteRespuesta();

                return new ResultadoSunat(ResultadoSunat::clasificar($codigo), $codigo, "respuesta $codigo", [], $codigo === '0' ? 'CDR' : null);
            }
        };

        return new ProcesoEmision(
            config: $this->config,
            fuente: new ArchivoLocal($this->matriz),
            lector: new LectorMatriz(),
            agrupador: $agrupador ?? new Agrupador(Config::AGRUPAR_POR_DEPOSITO),
            validador: new Validador('20603626347'),
            tipoCambio: new TipoCambioFijo(3.385),
            fabrica: new BoletaFactory($this->config),
            sunat: $sunat,
            registro: Aplicacion::registro($this->config),
            pdf: new GeneradorPdf(),
            notificador: new Notificador(null, 'boletas@example.com', 'Fondo', 'contabilidad@example.com', null, false, $this->datos),
            hojasControl: [new HojaControlCsv($this->datos)],
            directorioDatos: $this->datos,
        );
    }

    public function siguienteRespuesta(): string
    {
        ++$this->envios;

        return array_shift($this->respuestas) ?? '0';
    }

    private function correr(bool $simular = false): \Emisor\Proceso\ResumenCorrida
    {
        return $this->proceso()->ejecutar(new DateTimeImmutable('2026-11-01'), new DateTimeImmutable('2026-11-30'), $simular);
    }

    public function testEmiteNumeraEnviaCorreoYNoRepite(): void
    {
        MatrizFalsa::crear($this->matriz, [
            MatrizFalsa::fila(['CUOTA' => 5]),
            MatrizFalsa::fila(['CUOTA' => 6]),
            MatrizFalsa::fila(['LOTE' => 'A-3', 'CONCEPTO' => 'INICIAL', 'CUOTA' => 0, 'IMPORTE' => 750, 'DEPOSITO' => 750]),
            MatrizFalsa::fila(['LOTE' => 'B-1', 'DNI' => '20123456789']),
            MatrizFalsa::fila(['LOTE' => 'C-9', 'FECHA DE DEP' => new DateTimeImmutable('2026-10-20')]),
        ]);

        $simulacion = $this->correr(true);
        self::assertCount(2, $simulacion->porEmitir);
        self::assertSame(0, $this->envios, 'La simulación no debe enviar nada a SUNAT');

        $resumen = $this->correr();
        self::assertSame([], $resumen->errores);
        self::assertCount(2, $resumen->emitidas);
        self::assertSame(['B001-1', 'B001-2'], array_map(static fn (BoletaRegistrada $b): string => $b->numero(), $resumen->emitidas));
        // Mismo día de depósito: el orden lo da la fila de la matriz (D-16 está antes que A-3).
        self::assertSame(1614.28, $resumen->emitidas[0]->monto);
        self::assertSame(750.0, $resumen->emitidas[1]->monto);
        self::assertNotNull($resumen->emitidas[1]->correoEnviadoEn);
        self::assertCount(1, $resumen->observados);
        self::assertStringContainsString('correspondería factura', $resumen->observados[0]->motivos[0]);

        self::assertFileExists($this->datos . '/comprobantes/xml/20603626347-03-B001-1.xml');
        self::assertFileExists($this->datos . '/comprobantes/cdr/R-20603626347-03-B001-1.zip');
        self::assertStringStartsWith('%PDF', (string) file_get_contents($this->datos . '/comprobantes/pdf/20603626347-03-B001-1.pdf'));
        self::assertFileExists($this->datos . '/correos/boleta-B001-2.eml');
        self::assertFileExists($this->datos . '/boletas.csv');
        $eml = (string) file_get_contents($this->datos . '/correos/resumen-' . $resumen->inicio->format('Ymd-His') . '.eml');
        self::assertStringContainsString('2 emitidas, 1 observadas, 0 con error', str_replace("\r\n ", ' ', $eml));
        self::assertStringContainsString('To: contabilidad@example.com', $eml);

        $segunda = $this->correr();
        self::assertSame([], $segunda->emitidas);
        self::assertSame(2, $segunda->yaEmitidas);
        self::assertSame(2, $this->envios);
    }

    public function testSiSunatNoRespondeSeReintentaConElMismoNumero(): void
    {
        MatrizFalsa::crear($this->matriz, [MatrizFalsa::fila()]);
        $this->respuestas = ['0109'];

        $primera = $this->correr();
        self::assertStringContainsString('B001-1 no fue procesada por SUNAT (0109', $primera->errores[0]);
        self::assertSame(BoletaRegistrada::FIRMADA, Aplicacion::registro($this->config)->todas()[0]->estado);

        $segunda = $this->correr();
        self::assertSame([], $segunda->errores);
        self::assertSame('B001-1', $segunda->emitidas[0]->numero());
        self::assertCount(1, Aplicacion::registro($this->config)->todas());
    }

    public function testPorCuotaSoloEmiteLasCanceladasYNoDuplicaSiCambiaLaFecha(): void
    {
        $this->config = ConfigPrueba::crear($this->datos, ['BOLETA_AGRUPACION' => 'fila']);
        MatrizFalsa::crear($this->matriz, [
            MatrizFalsa::fila(['CUOTA' => 5]),
            MatrizFalsa::fila(['CUOTA' => 6, 'DEPOSITO' => 400.0, 'STATUS' => 'PENDIENTE']),
            MatrizFalsa::fila(['CUOTA' => 7, 'STATUS' => null]),
        ]);

        $resumen = $this->correrPorCuota();
        self::assertSame(['B001-1'], array_map(static fn (BoletaRegistrada $b): string => $b->numero(), $resumen->emitidas));
        self::assertSame('CUOTA 5', $resumen->emitidas[0]->cuotas);
        self::assertCount(1, $resumen->enEspera);
        self::assertCount(1, $resumen->observados);

        // Cobranza corrige la fecha de la cuota 5 y completa la 6: la 5 no se repite, la 6 sale.
        MatrizFalsa::crear($this->matriz, [
            MatrizFalsa::fila(['CUOTA' => 5, 'FECHA DE DEP' => new DateTimeImmutable('2026-11-06')]),
            MatrizFalsa::fila(['CUOTA' => 6]),
        ]);
        $segunda = $this->correrPorCuota();
        self::assertSame(['B001-2'], array_map(static fn (BoletaRegistrada $b): string => $b->numero(), $segunda->emitidas));
        self::assertSame(1, $segunda->yaEmitidas);

        // Se corrige el DNI de la cuota 5: no se emite de nuevo, se observa como posible duplicado.
        MatrizFalsa::crear($this->matriz, [MatrizFalsa::fila(['CUOTA' => 5, 'DNI' => '87654321'])]);
        $tercera = $this->correrPorCuota();
        self::assertSame([], $tercera->emitidas);
        self::assertStringContainsString('Posible duplicado', $tercera->observados[0]->motivos[0]);
    }

    private function correrPorCuota(): \Emisor\Proceso\ResumenCorrida
    {
        $proceso = $this->proceso(new Agrupador(Config::AGRUPAR_POR_FILA));

        return $proceso->ejecutar(new DateTimeImmutable('2026-11-01'), new DateTimeImmutable('2026-11-30'), false);
    }

    public function testRechazoQuedaRegistradoYNoSeReenvia(): void
    {
        MatrizFalsa::crear($this->matriz, [MatrizFalsa::fila()]);
        $this->respuestas = ['2017'];

        $resumen = $this->correr();
        self::assertStringContainsString('B001-1 rechazada por SUNAT (2017)', $resumen->errores[0]);

        $this->correr();
        self::assertSame(1, $this->envios);
        self::assertSame(BoletaRegistrada::RECHAZADA, Aplicacion::registro($this->config)->todas()[0]->estado);
    }

    public function testMontoCambiadoDespuesDeEmitirSeObserva(): void
    {
        MatrizFalsa::crear($this->matriz, [MatrizFalsa::fila()]);
        $this->correr();

        MatrizFalsa::crear($this->matriz, [MatrizFalsa::fila(['DEPOSITO' => 808.14])]);
        $resumen = $this->correr();

        self::assertStringContainsString('Ya se emitió la boleta B001-1 por USD 807.14', $resumen->observados[0]->motivos[0]);
    }
}
