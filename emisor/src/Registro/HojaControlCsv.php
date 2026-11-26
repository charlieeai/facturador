<?php

declare(strict_types=1);

namespace Emisor\Registro;

/** Respaldo local: deja boletas.csv y observados.csv en el directorio de datos. */
final class HojaControlCsv implements HojaControl
{
    public function __construct(private string $directorio)
    {
    }

    public function publicar(array $boletas, array $observados): void
    {
        $this->escribir($this->directorio . '/boletas.csv', TablaControl::boletas($boletas));
        $this->escribir($this->directorio . '/observados.csv', TablaControl::observados($observados));
    }

    /** @param list<list<string|float|null>> $filas */
    private function escribir(string $archivo, array $filas): void
    {
        $f = fopen($archivo, 'w');
        if ($f === false) {
            throw new \RuntimeException("No se pudo escribir $archivo");
        }
        fwrite($f, "\xEF\xBB\xBF"); // BOM para que Excel lea bien las tildes
        foreach ($filas as $fila) {
            fputcsv($f, $fila, ';', '"', '');
        }
        fclose($f);
    }
}
