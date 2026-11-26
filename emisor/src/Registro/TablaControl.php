<?php

declare(strict_types=1);

namespace Emisor\Registro;

use Emisor\Proceso\Observado;

/** Arma las filas (encabezado + datos) que se publican en la hoja de control. */
final class TablaControl
{
    /**
     * @param list<BoletaRegistrada> $boletas
     * @return list<list<string|float|null>>
     */
    public static function boletas(array $boletas): array
    {
        $filas = [[
            'Boleta', 'Fecha de emisión', 'Fecha de depósito', 'Lote', 'Cuotas', 'Filas en la matriz',
            'DNI', 'Cliente', 'Correo', 'Moneda', 'Monto', 'Tipo de cambio', 'Fecha del tipo de cambio',
            'Monto en soles', 'Estado SUNAT', 'Código SUNAT', 'Mensaje SUNAT', 'Correo enviado', 'Registrada',
        ]];
        foreach ($boletas as $b) {
            $filas[] = [
                $b->numero(), $b->fechaEmision, $b->fechaDeposito, $b->lote, $b->cuotas, $b->filasMatriz,
                $b->dni, $b->cliente, $b->email, $b->moneda, $b->monto, $b->tipoCambio, $b->fechaTipoCambio,
                $b->montoSoles(), $b->estado, $b->codigoSunat, $b->mensajeSunat, $b->correoEnviadoEn, $b->creadoEn,
            ];
        }

        return $filas;
    }

    /**
     * @param list<Observado> $observados
     * @return list<list<string|float|null>>
     */
    public static function observados(array $observados): array
    {
        $filas = [['Fecha de depósito', 'Lote', 'Cuotas', 'Filas en la matriz', 'Comprador', 'Monto', 'Motivos']];
        foreach ($observados as $o) {
            $d = $o->deposito;
            $filas[] = [
                $d->fecha()->format('Y-m-d'),
                $d->lote(),
                implode(', ', $d->cuotas()),
                implode(', ', $d->numerosDeFila()),
                $d->primera()->comprador,
                $d->monto(),
                implode(' | ', $o->motivos),
            ];
        }

        return $filas;
    }
}
