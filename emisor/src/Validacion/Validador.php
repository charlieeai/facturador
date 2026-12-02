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
        /** Copropietarios (dos DNI): true = boleta a nombre del primero; false = observar. */
        private bool $copropietariosAlPrimero = true,
        /** true: solo se emite si STATUS dice CANCELADO (la cuota está pagada completa). */
        private bool $exigirCancelado = true,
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

        if ($this->exigirCancelado) {
            foreach ($deposito->filas as $fila) {
                $etiqueta = sprintf('Fila %d (%s)', $fila->numeroFila, $fila->descripcionCuota());
                switch ($fila->estado()) {
                    case FilaMatriz::PENDIENTE:
                        return ResultadoValidacion::enEspera("$etiqueta: STATUS PENDIENTE, la cuota aún no está cancelada");
                    case FilaMatriz::ANULADA:
                        return ResultadoValidacion::enEspera("$etiqueta: STATUS ANULADA");
                    case FilaMatriz::SIN_STATUS:
                        $motivos[] = sprintf('%s: STATUS "%s" no es CANCELADO ni PENDIENTE', $etiqueta, $fila->status ?? '');
                        break;
                }
            }
        }

        foreach (['documento' => 'DNI', 'email' => 'Email', 'comprador' => 'Comprador'] as $campo => $nombre) {
            $distintos = array_unique(array_map(
                static fn (FilaMatriz $f): string => mb_strtoupper((string) $f->{$campo}),
                $deposito->filas
            ));
            if (count($distintos) > 1) {
                $motivos[] = "Las filas del mismo depósito tienen distinto $nombre";
            }
        }

        [$dni, $motivoDocumento, $copropietarios] = $this->documento($primera);
        if ($motivoDocumento !== null) {
            $motivos[] = $motivoDocumento;
        }

        $nombre = $primera->comprador;
        if ($nombre === null) {
            $motivos[] = 'Falta el nombre del comprador';
        } elseif ($copropietarios) {
            $nombre = self::primerNombre($nombre);
            if ($nombre === null) {
                $motivos[] = 'Tiene dos DNI pero no se pudo separar el nombre del primer comprador (usar "/" o " Y " entre nombres)';
            }
        }

        $email = self::primerCorreo($primera->email);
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

        // Si se confía en STATUS, la cuota CANCELADA se emite aunque el depósito difiera del importe
        // (redondeos o excedente que la matriz pasa a la cuota siguiente).
        $importe = $deposito->importeCronograma();
        if (!$this->exigirCancelado && $importe !== null && abs($deposito->montoDepositado() - $importe) > $this->toleranciaDiferencia) {
            $motivos[] = sprintf(
                'Pago parcial o en exceso: depositó USD %.2f y las cuotas suman USD %.2f',
                $deposito->montoDepositado(),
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

        return ResultadoValidacion::valido(new Comprador((string) $dni, (string) $nombre, (string) $email));
    }

    /**
     * @return array{0: ?string, 1: ?string, 2: bool} [dni normalizado, motivo de observación, es copropiedad]
     */
    private function documento(FilaMatriz $fila): array
    {
        $original = $fila->documento;
        if ($original === null) {
            return [null, 'Falta el DNI del comprador', false];
        }

        $digitos = preg_replace('/\D/', '', $original) ?? '';
        $numeros = preg_match_all('/\d{7,}/', $original, $m) ? $m[0] : [];

        if (count($numeros) > 1 || strlen($digitos) === 16) {
            if (!$this->copropietariosAlPrimero) {
                return [null, 'Tiene dos documentos (copropietarios): falta definir a nombre de quién va la boleta', true];
            }
            // Copropietarios: la boleta va a nombre del primero.
            $primero = count($numeros) > 1 ? $numeros[0] : substr($digitos, 0, 8);
            if (strlen($primero) === 7) {
                $primero = '0' . $primero;
            }

            return strlen($primero) === 8
                ? [$primero, null, true]
                : [null, "El primer DNI de \"$original\" no tiene 8 dígitos", true];
        }
        if (strlen($digitos) === 11) {
            if ($digitos === $this->rucEmisor) {
                return [null, 'El documento del comprador es el RUC del propio emisor', false];
            }

            return [null, "El comprador tiene RUC $digitos: correspondería factura, no boleta", false];
        }
        // Excel guarda el DNI como número y se pierde el cero inicial (01234567 -> 1234567).
        if (strlen($digitos) === 7 && $fila->documentoEraNumero) {
            $digitos = '0' . $digitos;
        }
        if (strlen($digitos) !== 8) {
            return [null, "El DNI \"$original\" no tiene 8 dígitos", false];
        }

        return [$digitos, null, false];
    }

    /** "JUAN PEREZ / MARIA LOPEZ" o "JUAN PEREZ Y MARIA LOPEZ" -> "JUAN PEREZ"; null si no hay separador. */
    public static function primerNombre(string $nombres): ?string
    {
        $partes = preg_split('/\s*[\/;]\s*|\s+[Yy]\s+/u', trim($nombres)) ?: [];
        $partes = array_values(array_filter(array_map('trim', $partes), static fn (string $p): bool => $p !== ''));

        return count($partes) >= 2 ? $partes[0] : null;
    }

    /** Si la celda tiene varios correos, se usa el primero. */
    public static function primerCorreo(?string $correos): ?string
    {
        if ($correos === null || trim($correos) === '') {
            return null;
        }
        $partes = preg_split('/[\s;,\/]+/', mb_strtolower(trim($correos))) ?: [];
        $partes = array_values(array_filter($partes, static fn (string $p): bool => $p !== '' && $p !== 'y'));

        return $partes[0] ?? null;
    }
}
