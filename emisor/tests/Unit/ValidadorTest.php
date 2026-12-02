<?php

declare(strict_types=1);

namespace Emisor\Tests\Unit;

use DateTimeImmutable;
use Emisor\Cobro\Deposito;
use Emisor\Matriz\FilaMatriz;
use Emisor\Validacion\Validador;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ValidadorTest extends TestCase
{
    private const RUC_FONDO = '20603626347';

    public static function fila(array $c = []): FilaMatriz
    {
        return new FilaMatriz(
            numeroFila: $c['numeroFila'] ?? 10,
            area: 'Cobranza',
            lote: array_key_exists('lote', $c) ? $c['lote'] : 'D-16',
            comprador: array_key_exists('comprador', $c) ? $c['comprador'] : 'CLIENTE DE PRUEBA',
            documento: array_key_exists('documento', $c) ? $c['documento'] : '12345678',
            documentoEraNumero: $c['documentoEraNumero'] ?? false,
            email: array_key_exists('email', $c) ? $c['email'] : 'cliente@example.com',
            concepto: array_key_exists('concepto', $c) ? $c['concepto'] : 'CUOTAS',
            cuota: array_key_exists('cuota', $c) ? $c['cuota'] : 5,
            importe: array_key_exists('importe', $c) ? $c['importe'] : 807.14,
            fechaDeposito: $c['fecha'] ?? new DateTimeImmutable('2026-11-05'),
            deposito: $c['deposito'] ?? 807.14,
            boletaAnterior: $c['boleta'] ?? null,
            status: array_key_exists('status', $c) ? $c['status'] : 'CANCELADO',
        );
    }

    private function validar(array $filas, ?int $maxDias = null, string $hoy = '2026-11-05'): array
    {
        $validador = new Validador(self::RUC_FONDO, 1.00, $maxDias);
        $deposito = new Deposito($filas);

        return $validador->validar($deposito, $deposito->fecha(), new DateTimeImmutable($hoy))->motivos;
    }

    public function testFilaCorrectaEsValida(): void
    {
        $validador = new Validador(self::RUC_FONDO);
        $resultado = $validador->validar(new Deposito([self::fila()]), new DateTimeImmutable('2026-11-05'), new DateTimeImmutable('2026-11-05'));

        self::assertTrue($resultado->esValido());
        self::assertSame('12345678', $resultado->comprador?->dni);
    }

    public function testRecuperaElCeroInicialDelDniGuardadoComoNumero(): void
    {
        $validador = new Validador(self::RUC_FONDO);
        $resultado = $validador->validar(
            new Deposito([self::fila(['documento' => '1234567', 'documentoEraNumero' => true])]),
            new DateTimeImmutable('2026-11-05'),
            new DateTimeImmutable('2026-11-05')
        );

        self::assertSame('01234567', $resultado->comprador?->dni);
    }

    #[DataProvider('documentosObservados')]
    public function testDocumentosQueBloqueanLaEmision(?string $documento, string $motivo): void
    {
        $motivos = $this->validar([self::fila(['documento' => $documento])]);

        self::assertCount(1, $motivos);
        self::assertStringContainsString($motivo, $motivos[0]);
    }

    /** @return iterable<array{?string, string}> */
    public static function documentosObservados(): iterable
    {
        yield 'sin dni' => [null, 'Falta el DNI'];
        yield 'ruc de empresa' => ['20123456789', 'correspondería factura'];
        yield 'ruc del emisor' => [self::RUC_FONDO, 'RUC del propio emisor'];
        yield 'dni corto escrito como texto' => ['1234567', 'no tiene 8 dígitos'];
    }

    public function testCopropietariosVaAlPrimero(): void
    {
        $validador = new Validador(self::RUC_FONDO);
        $hoy = new DateTimeImmutable('2026-11-05');

        $resultado = $validador->validar(new Deposito([self::fila([
            'documento' => '12345678 / 87654321',
            'comprador' => 'JUAN PEREZ RIOS Y MARIA LOPEZ DIAZ',
            'email' => 'juan@example.com; maria@example.com',
        ])]), $hoy, $hoy);
        self::assertTrue($resultado->esValido(), implode(' | ', $resultado->motivos));
        self::assertSame('12345678', $resultado->comprador?->dni);
        self::assertSame('JUAN PEREZ RIOS', $resultado->comprador?->nombre);
        self::assertSame('juan@example.com', $resultado->comprador?->email);

        $pegados = $validador->validar(new Deposito([self::fila([
            'documento' => '1234567887654321',
            'comprador' => 'JUAN PEREZ / MARIA LOPEZ',
        ])]), $hoy, $hoy);
        self::assertSame('12345678', $pegados->comprador?->dni);
        self::assertSame('JUAN PEREZ', $pegados->comprador?->nombre);
    }

    public function testCopropietariosSinSeparadorDeNombresSeObserva(): void
    {
        $motivos = $this->validar([self::fila(['documento' => '12345678 87654321', 'comprador' => 'JUAN PEREZ MARIA LOPEZ'])]);

        self::assertStringContainsString('no se pudo separar el nombre', $motivos[0]);
    }

    public function testCopropietariosEnModoObservar(): void
    {
        $validador = new Validador(self::RUC_FONDO, 1.00, null, false);
        $hoy = new DateTimeImmutable('2026-11-05');
        $resultado = $validador->validar(new Deposito([self::fila(['documento' => '12345678 / 87654321'])]), $hoy, $hoy);

        self::assertStringContainsString('copropietarios', $resultado->motivos[0]);
    }

    public function testCorreoInvalidoYConceptoDesconocido(): void
    {
        $motivos = $this->validar([self::fila(['email' => 'cliente@@example', 'concepto' => 'MORA'])]);

        self::assertContains('El correo "cliente@@example" no es válido', $motivos);
        self::assertContains('Fila 10: CONCEPTO "MORA" no es CUOTAS ni INICIAL', $motivos);
    }

    public function testCuotaSinNumero(): void
    {
        self::assertSame(['Fila 10: falta el número de CUOTA'], $this->validar([self::fila(['cuota' => null])]));
    }

    public function testSinExigirCanceladoElPagoParcialSeObservaYLosCentavosNo(): void
    {
        $validador = new Validador(self::RUC_FONDO, 1.00, null, true, false);
        $hoy = new DateTimeImmutable('2026-11-05');

        self::assertTrue($validador->validar(new Deposito([self::fila(['deposito' => 807.50])]), $hoy, $hoy)->esValido());

        $motivos = $validador->validar(new Deposito([self::fila(['deposito' => 400.00])]), $hoy, $hoy)->motivos;
        self::assertStringContainsString('Pago parcial o en exceso', $motivos[0]);
    }

    public function testCuotaCanceladaSeEmiteAunqueElDepositoDifiera(): void
    {
        self::assertSame([], $this->validar([self::fila(['deposito' => 945.25, 'importe' => 995.25, 'status' => 'CANCELADO'])]));
        self::assertSame([], $this->validar([self::fila(['status' => 'CANCELADO 26'])]));
    }

    public function testCuotaPendienteOAnuladaEspera(): void
    {
        $validador = new Validador(self::RUC_FONDO);
        $hoy = new DateTimeImmutable('2026-11-05');

        $pendiente = $validador->validar(new Deposito([self::fila(['deposito' => 400.00, 'status' => 'PENDIENTE'])]), $hoy, $hoy);
        self::assertTrue($pendiente->enEspera);
        self::assertStringContainsString('STATUS PENDIENTE', $pendiente->motivos[0]);

        self::assertTrue($validador->validar(new Deposito([self::fila(['status' => 'ANULADA'])]), $hoy, $hoy)->enEspera);
    }

    public function testStatusVacioSeObserva(): void
    {
        self::assertStringContainsString('no es CANCELADO ni PENDIENTE', $this->validar([self::fila(['status' => null])])[0]);
    }

    public function testFilasDelMismoDepositoConDistintoComprador(): void
    {
        $motivos = $this->validar([
            self::fila(['numeroFila' => 10]),
            self::fila(['numeroFila' => 11, 'cuota' => 6, 'documento' => '87654321']),
        ]);

        self::assertContains('Las filas del mismo depósito tienen distinto DNI', $motivos);
    }

    public function testYaTieneBoletaEnLaMatriz(): void
    {
        self::assertSame(
            ['Fila 10: ya tiene la boleta EB01-293 en la matriz'],
            $this->validar([self::fila(['boleta' => 'EB01-293'])])
        );
    }

    public function testPlazoMaximo(): void
    {
        self::assertSame([], $this->validar([self::fila()], 2, '2026-11-07'));

        $motivos = $this->validar([self::fila()], 2, '2026-11-15');
        self::assertStringContainsString('Fuera de plazo: la boleta tendría fecha de hace 10 días', $motivos[0]);
    }

    public function testDepositoConFechaFutura(): void
    {
        self::assertSame(['La fecha de depósito es posterior a hoy'], $this->validar([self::fila()], null, '2026-11-01'));
    }
}
