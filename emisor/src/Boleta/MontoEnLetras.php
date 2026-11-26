<?php

declare(strict_types=1);

namespace Emisor\Boleta;

use InvalidArgumentException;

/**
 * Leyenda 1000 de SUNAT: el importe total en letras.
 * Ej.: 1614.28 USD -> "SON MIL SEISCIENTOS CATORCE CON 28/100 DÓLARES AMERICANOS".
 */
final class MontoEnLetras
{
    private const UNIDADES = [
        '', 'UNO', 'DOS', 'TRES', 'CUATRO', 'CINCO', 'SEIS', 'SIETE', 'OCHO', 'NUEVE', 'DIEZ',
        'ONCE', 'DOCE', 'TRECE', 'CATORCE', 'QUINCE', 'DIECISÉIS', 'DIECISIETE', 'DIECIOCHO', 'DIECINUEVE', 'VEINTE',
        'VEINTIUNO', 'VEINTIDÓS', 'VEINTITRÉS', 'VEINTICUATRO', 'VEINTICINCO', 'VEINTISÉIS', 'VEINTISIETE', 'VEINTIOCHO', 'VEINTINUEVE',
    ];
    private const DECENAS = ['', '', '', 'TREINTA', 'CUARENTA', 'CINCUENTA', 'SESENTA', 'SETENTA', 'OCHENTA', 'NOVENTA'];
    private const CENTENAS = [
        '', 'CIENTO', 'DOSCIENTOS', 'TRESCIENTOS', 'CUATROCIENTOS', 'QUINIENTOS',
        'SEISCIENTOS', 'SETECIENTOS', 'OCHOCIENTOS', 'NOVECIENTOS',
    ];
    private const MONEDAS = [
        'USD' => 'DÓLARES AMERICANOS',
        'PEN' => 'SOLES',
    ];

    public static function convertir(float $monto, string $moneda = 'USD'): string
    {
        if ($monto < 0 || $monto >= 1_000_000_000) {
            throw new InvalidArgumentException("Monto fuera de rango: $monto");
        }
        $centavosTotales = (int) round($monto * 100);
        $entero = intdiv($centavosTotales, 100);
        $centavos = $centavosTotales % 100;

        return sprintf(
            'SON %s CON %02d/100 %s',
            $entero === 0 ? 'CERO' : self::numero($entero),
            $centavos,
            self::MONEDAS[$moneda] ?? $moneda
        );
    }

    private static function numero(int $n): string
    {
        $millones = intdiv($n, 1_000_000);
        $miles = intdiv($n % 1_000_000, 1000);
        $resto = $n % 1000;
        $partes = [];

        if ($millones > 0) {
            $partes[] = $millones === 1 ? 'UN MILLÓN' : self::apocopar(self::centenas($millones)) . ' MILLONES';
        }
        if ($miles > 0) {
            $partes[] = $miles === 1 ? 'MIL' : self::apocopar(self::centenas($miles)) . ' MIL';
        }
        if ($resto > 0) {
            $partes[] = self::centenas($resto);
        }

        return implode(' ', $partes);
    }

    private static function centenas(int $n): string
    {
        if ($n === 100) {
            return 'CIEN';
        }
        $c = intdiv($n, 100);
        $d = $n % 100;
        $texto = self::CENTENAS[$c];
        if ($d > 0) {
            $texto .= ($texto === '' ? '' : ' ') . self::decenas($d);
        }

        return $texto;
    }

    private static function decenas(int $n): string
    {
        if ($n < 30) {
            return self::UNIDADES[$n];
        }
        $d = intdiv($n, 10);
        $u = $n % 10;

        return self::DECENAS[$d] . ($u > 0 ? ' Y ' . self::UNIDADES[$u] : '');
    }

    /** "VEINTIUNO MIL" -> "VEINTIÚN MIL", "UNO MIL" no aplica (se maneja aparte). */
    private static function apocopar(string $texto): string
    {
        if (str_ends_with($texto, 'VEINTIUNO')) {
            return substr($texto, 0, -strlen('VEINTIUNO')) . 'VEINTIÚN';
        }
        if (str_ends_with($texto, 'UNO')) {
            return substr($texto, 0, -3) . 'UN';
        }

        return $texto;
    }
}
