<?php

declare(strict_types=1);

namespace Emisor\Proceso;

use DateTimeImmutable;
use Emisor\Cobro\Deposito;
use Emisor\Registro\BoletaRegistrada;

/** Lo que pasó en una corrida, para el log y el correo a Contabilidad. */
final class ResumenCorrida
{
    /** @var list<BoletaRegistrada> */
    public array $emitidas = [];
    /** @var list<Observado> */
    public array $observados = [];
    /** @var list<Observado> con depósito pero sin emitir todavía (cuota PENDIENTE o ANULADA) */
    public array $enEspera = [];
    /** @var list<string> */
    public array $errores = [];
    /** @var list<string> */
    public array $advertencias = [];
    /** @var list<Deposito> depósitos que se emitirían (solo en simulación) */
    public array $porEmitir = [];
    public int $yaEmitidas = 0;

    public function __construct(
        public readonly DateTimeImmutable $inicio,
        public readonly DateTimeImmutable $desde,
        public readonly DateTimeImmutable $hasta,
        public readonly bool $simulacion,
        public readonly string $entorno,
    ) {
    }

    public function comoTexto(): string
    {
        $lineas = [];
        $lineas[] = sprintf(
            '%sCorrida del %s (entorno %s). Depósitos del %s al %s.',
            $this->simulacion ? '[SIMULACIÓN, no se envió nada a SUNAT] ' : '',
            $this->inicio->format('d/m/Y H:i'),
            mb_strtoupper($this->entorno),
            $this->desde->format('d/m/Y'),
            $this->hasta->format('d/m/Y')
        );
        $lineas[] = '';
        if ($this->simulacion) {
            $lineas[] = sprintf('Se emitirían: %d', count($this->porEmitir));
            foreach ($this->porEmitir as $d) {
                $lineas[] = sprintf(
                    '  - %s  lote %s  %s  USD %s  (filas %s)',
                    $d->fecha()->format('d/m/Y'),
                    $d->lote(),
                    implode(', ', $d->cuotas()),
                    number_format($d->monto(), 2),
                    implode(', ', $d->numerosDeFila())
                );
            }
        } else {
            $lineas[] = sprintf('Emitidas: %d', count($this->emitidas));
            foreach ($this->emitidas as $b) {
                $lineas[] = sprintf(
                    '  - %s  %s  lote %s  %s %s  SUNAT: %s%s',
                    $b->numero(),
                    $b->fechaEmision,
                    $b->lote,
                    $b->moneda,
                    number_format($b->monto, 2),
                    $b->estado,
                    $b->correoEnviadoEn ? '  correo enviado' : ''
                );
            }
        }
        $lineas[] = sprintf('Ya emitidas en corridas anteriores (se omiten): %d', $this->yaEmitidas);
        $lineas[] = '';
        $lineas[] = sprintf('Observadas (no se emitieron, corregir en la matriz): %d', count($this->observados));
        foreach ($this->observados as $o) {
            $lineas[] = sprintf(
                '  - %s  lote %s  filas %s: %s',
                $o->deposito->fecha()->format('d/m/Y'),
                $o->deposito->lote(),
                implode(', ', $o->deposito->numerosDeFila()),
                implode('; ', $o->motivos)
            );
        }
        if ($this->enEspera) {
            $lineas[] = '';
            $lineas[] = sprintf('Con depósito pero sin emitir todavía (cuota no cancelada): %d', count($this->enEspera));
            foreach ($this->enEspera as $o) {
                $lineas[] = sprintf(
                    '  - %s  lote %s  USD %s: %s',
                    $o->deposito->fecha()->format('d/m/Y'),
                    $o->deposito->lote(),
                    number_format($o->deposito->montoDepositado(), 2),
                    implode('; ', $o->motivos)
                );
            }
        }
        if ($this->errores) {
            $lineas[] = '';
            $lineas[] = sprintf('Errores: %d', count($this->errores));
            foreach ($this->errores as $error) {
                $lineas[] = '  - ' . $error;
            }
        }
        if ($this->advertencias) {
            $lineas[] = '';
            $lineas[] = 'Advertencias:';
            foreach ($this->advertencias as $advertencia) {
                $lineas[] = '  - ' . $advertencia;
            }
        }

        return implode("\n", $lineas) . "\n";
    }
}
