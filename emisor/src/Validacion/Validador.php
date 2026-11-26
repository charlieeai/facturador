<?php

declare(strict_types=1);

namespace Emisor\Validacion;

use DateTimeImmutable;
use Emisor\Cobro\Deposito;
use Emisor\Matriz\FilaMatriz;

/**
 * Decide si un pago se puede emitir como boleta. Lo que no pasa va a "observados"
 * con el motivo, para que cobranzas lo corrija en la matriz.
 */
final class Validador
{
    public function __construct(
        private string $rucEmisor,
        /** Diferencia aceptada entre lo depositado y el importe de las cuotas (centavos, redondeos). */
        private float $toleranciaDiferencia = 1.00,
        /** Si no es null, máximo de días entre el depósito y la emisión. */
        private ?int $maxDiasAtras = null,
    ) {
    }

    /**
     * @param DateTimeImmutable $fechaEmision fecha que llevará la boleta
     * @param DateTimeImmutable $hoy          fecha en que se envía a SUNAT
     */
    public function validar(Deposito $deposito, DateTimeImmutable $fechaEmision, DateTimeImmutable $hoy): ResultadoValidacion
    {
        $motivos = [];
        $primera = $deposito->primera();

        foreach (['documento' => 'DNI', 'email' => 'Email', 'comprador' => 'Comprador'] as $campo => $nombre) {
            $distintos = array_unique(array_map(
                static fn (FilaMatriz $f): string => mb_strtoupper((string) $f->{$campo}),
                $deposito->filas
            ));
            if (count($distintos) > 1) {
                $motivos[] = "Las filas del mismo depósito tienen distinto $nombre";
            }
        }

        [$dni, $motivoDocumento] = $this->documento($primera);
        if ($motivoDocumento !== null) {
            $motivos[] = $motivoDocumento;
        }

        if ($primera->comprador === null) {
            $motivos[] = 'Falta el nombre del comprador';
        }

        $email = $primera->email === null ? null : mb_strtolower(trim($primera->email));
        if ($email === null) {
            $motivos[] = 'Falta el correo del comprador';
        } elseif (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $motivos[] = "El correo \"$email\" no es válido";
        }

        if ($primera->lote === null) {
            $motivos[] = 'Falta el lote';
        }

        foreach ($deposito->filas as $fila) {
            if (!in_array($fila->concepto, ['CUOTAS', 'INICIAL'], true)) {
                $motivos[] = sprintf('Fila %d: CONCEPTO "%s" no es CUOTAS ni INICIAL', $fila->numeroFila, $fila->concepto ?? '');
            } elseif ($fila->concepto === 'CUOTAS' && $fila->cuota === null) {
                $motivos[] = sprintf('Fila %d: falta el número de CUOTA', $fila->numeroFila);
            }
            if ($fila->boletaAnterior !== null) {
                $motivos[] = sprintf('Fila %d: ya tiene la boleta %s en la matriz', $fila->numeroFila, $fila->boletaAnterior);
            }
        }

        if ($deposito->monto() <= 0) {
            $motivos[] = 'El monto depositado debe ser mayor que cero';
        }

        $importe = $deposito->importeCronograma();
        if ($importe !== null && abs($deposito->monto() - $importe) > $this->toleranciaDiferencia) {
            $motivos[] = sprintf(
                'Pago parcial o en exceso: depositó USD %.2f y las cuotas suman USD %.2f',
                $deposito->monto(),
                $importe
            );
        }

        $dias = (int) $fechaEmision->setTime(0, 0)->diff($hoy->setTime(0, 0))->format('%r%a');
        if ($dias < 0) {
            $motivos[] = 'La fecha de depósito es posterior a hoy';
        } elseif ($this->maxDiasAtras !== null && $dias > $this->maxDiasAtras) {
            $motivos[] = sprintf(
                'Fuera de plazo: la boleta tendría fecha de hace %d días y el máximo configurado es %d',
                $dias,
                $this->maxDiasAtras
            );
        }

        if ($motivos) {
            return ResultadoValidacion::observado(array_values(array_unique($motivos)));
        }

        return ResultadoValidacion::valido(new Comprador((string) $dni, (string) $primera->comprador, (string) $email));
    }

    /**
     * @return array{0: ?string, 1: ?string} [dni normalizado, motivo de observación]
     */
    private function documento(FilaMatriz $fila): array
    {
        $original = $fila->documento;
        if ($original === null) {
            return [null, 'Falta el DNI del comprador'];
        }

        $digitos = preg_replace('/\D/', '', $original) ?? '';
        $hayVariosNumeros = preg_match_all('/\d{7,}/', $original) > 1;

        if ($hayVariosNumeros || strlen($digitos) === 16) {
            return [null, 'Tiene dos documentos (copropietarios): falta definir a nombre de quién va la boleta'];
        }
        if (strlen($digitos) === 11) {
            if ($digitos === $this->rucEmisor) {
                return [null, 'El documento del comprador es el RUC del propio fondo'];
            }

            return [null, "El comprador tiene RUC $digitos: correspondería factura, no boleta"];
        }
        // Excel guarda el DNI como número y se pierde el cero inicial (01234567 -> 1234567).
        if (strlen($digitos) === 7 && $fila->documentoEraNumero) {
            $digitos = '0' . $digitos;
        }
        if (strlen($digitos) !== 8) {
            return [null, "El DNI \"$original\" no tiene 8 dígitos"];
        }

        return [$digitos, null];
    }
}
