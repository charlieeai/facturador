<?php

declare(strict_types=1);

namespace Emisor\Proceso;

use DateTimeImmutable;
use Emisor\Boleta\BoletaFactory;
use Emisor\Cobro\Agrupador;
use Emisor\Cobro\Deposito;
use Emisor\Config;
use Emisor\Correo\Notificador;
use Emisor\Fuente\FuenteMatriz;
use Emisor\Matriz\LectorMatriz;
use Emisor\Pdf\GeneradorPdf;
use Emisor\Registro\BoletaRegistrada;
use Emisor\Registro\HojaControl;
use Emisor\Registro\RegistroSqlite;
use Emisor\Registro\TablaControl;
use Emisor\Sunat\EnviadorSunat;
use Emisor\Sunat\ResultadoSunat;
use Emisor\TipoCambio\TipoCambio;
use Emisor\Validacion\Validador;
use Greenter\Report\XmlUtils;
use RuntimeException;

/**
 * Una corrida completa:
 * 1. Reintenta las boletas que quedaron firmadas sin respuesta de SUNAT.
 * 2. Lee la matriz, agrupa los depósitos y descarta los ya emitidos.
 * 3. Valida; lo que falla queda en "observados".
 * 4. Numera, firma, guarda el XML y lo envía a SUNAT; guarda la constancia (CDR).
 * 5. A cada boleta aceptada: genera el PDF y lo envía al cliente.
 * 6. Publica el registro para Contabilidad y le envía el resumen.
 *
 * Se puede correr las veces que se quiera: lo ya emitido no se vuelve a emitir.
 */
final class ProcesoEmision
{
    public function __construct(
        private Config $config,
        private FuenteMatriz $fuente,
        private LectorMatriz $lector,
        private Agrupador $agrupador,
        private Validador $validador,
        private TipoCambio $tipoCambio,
        private BoletaFactory $fabrica,
        private EnviadorSunat $sunat,
        private RegistroSqlite $registro,
        private GeneradorPdf $pdf,
        private Notificador $notificador,
        /** @var list<HojaControl> */
        private array $hojasControl,
        private string $directorioDatos,
    ) {
    }

    public function ejecutar(DateTimeImmutable $desde, DateTimeImmutable $hasta, bool $simular): ResumenCorrida
    {
        $ahora = new DateTimeImmutable('now', Config::zona());
        $hoy = $ahora->setTime(0, 0);
        $resumen = new ResumenCorrida($ahora, $desde, $hasta, $simular, $this->config->entorno());

        $candado = $this->bloquear();
        try {
            if (!$simular) {
                $this->reintentarPendientes($resumen);
            }

            $filas = $this->lector->leer($this->fuente->obtener());
            $resumen->advertencias = array_merge($resumen->advertencias, $this->lector->advertencias());

            foreach ($this->agrupador->agrupar($filas, $desde, $hasta) as $deposito) {
                $this->procesarDeposito($deposito, $hoy, $simular, $resumen);
            }

            if (!$simular) {
                $this->enviarCorreosPendientes($resumen);
            }
            $this->publicar($resumen);
        } finally {
            flock($candado, LOCK_UN);
            fclose($candado);
        }

        return $resumen;
    }

    private function procesarDeposito(Deposito $deposito, DateTimeImmutable $hoy, bool $simular, ResumenCorrida $resumen): void
    {
        $anterior = $this->registro->buscar($deposito->clave());
        if ($anterior !== null) {
            if (abs($anterior->monto - $deposito->monto()) > 0.009) {
                $resumen->observados[] = new Observado($deposito, [sprintf(
                    'Ya se emitió la boleta %s por USD %.2f y ahora la matriz dice USD %.2f: revisar si corresponde nota de crédito',
                    $anterior->numero(),
                    $anterior->monto,
                    $deposito->monto()
                )]);
            } else {
                ++$resumen->yaEmitidas;
            }

            return;
        }

        $fechaEmision = $this->config->reglaFechaEmision() === Config::FECHA_EMISION_CORRIDA ? $hoy : $deposito->fecha();
        $validacion = $this->validador->validar($deposito, $fechaEmision, $hoy);
        if ($validacion->enEspera) {
            $resumen->enEspera[] = new Observado($deposito, $validacion->motivos);

            return;
        }
        if (!$validacion->esValido() || $validacion->comprador === null) {
            $resumen->observados[] = new Observado($deposito, $validacion->motivos);

            return;
        }

        $mismaCuota = $deposito->esPorCuota()
            ? $this->registro->porLoteYCuotas($deposito->loteNormalizado(), implode(', ', $deposito->cuotas()))
            : [];
        if ($mismaCuota) {
            $resumen->observados[] = new Observado($deposito, [sprintf(
                'Posible duplicado: el lote %s ya tiene la boleta %s por %s con otro DNI; revisar si se corrigió el DNI o si es un nuevo comprador',
                $deposito->lote(),
                $mismaCuota[0]->numero(),
                implode(', ', $deposito->cuotas())
            )]);

            return;
        }

        try {
            $cotizacion = $this->tipoCambio->venta($deposito->fecha());
        } catch (\Throwable $e) {
            $resumen->errores[] = sprintf('Lote %s, depósito del %s: sin tipo de cambio (%s)', $deposito->lote(), $deposito->fecha()->format('d/m/Y'), $e->getMessage());

            return;
        }

        if ($simular) {
            $resumen->porEmitir[] = $deposito;

            return;
        }

        $serie = $this->config->texto('BOLETA_SERIE', 'B001');
        $boleta = $this->registro->reservar(
            $deposito,
            $validacion->comprador,
            $serie,
            $this->config->texto('BOLETA_MONEDA', 'USD'),
            $fechaEmision,
            $cotizacion
        );

        try {
            $documento = $this->fabrica->crear($deposito, $validacion->comprador, $serie, $boleta->correlativo, $fechaEmision);
            $xml = $this->sunat->firmar($documento);
            $boleta->rutaXml = $this->guardarArchivo('xml', $documento->getName() . '.xml', $xml);
            $boleta->hash = (new XmlUtils())->getHashSign($xml);
            $this->registro->guardar($boleta);
        } catch (\Throwable $e) {
            // El número queda reservado y sin XML: se revisa a mano antes de reusar la serie.
            $boleta->mensajeSunat = 'Error al generar el XML: ' . $e->getMessage();
            $this->registro->guardar($boleta);
            $resumen->errores[] = sprintf('%s: %s', $boleta->numero(), $boleta->mensajeSunat);

            return;
        }

        $this->enviarASunat($boleta, $xml, $resumen);
    }

    private function reintentarPendientes(ResumenCorrida $resumen): void
    {
        foreach ($this->registro->porEstado(BoletaRegistrada::FIRMADA) as $boleta) {
            if ($boleta->rutaXml === null || !is_file($boleta->rutaXml)) {
                $resumen->errores[] = sprintf('%s está pendiente pero no tiene XML guardado: revisar a mano', $boleta->numero());
                continue;
            }
            $this->enviarASunat($boleta, (string) file_get_contents($boleta->rutaXml), $resumen);
        }
    }

    private function enviarASunat(BoletaRegistrada $boleta, string $xml, ResumenCorrida $resumen): void
    {
        $respuesta = $this->sunat->enviar($xml);
        $boleta->codigoSunat = $respuesta->codigo;
        $boleta->mensajeSunat = trim($respuesta->descripcion . ($respuesta->notas ? ' | ' . implode(' | ', $respuesta->notas) : ''));

        if ($respuesta->cdrZip !== null) {
            $boleta->rutaCdr = $this->guardarArchivo('cdr', 'R-' . basename((string) $boleta->rutaXml, '.xml') . '.zip', $respuesta->cdrZip);
        }

        switch ($respuesta->estado) {
            case ResultadoSunat::ACEPTADO:
                $boleta->estado = BoletaRegistrada::ACEPTADA;
                break;
            case ResultadoSunat::ACEPTADO_CON_OBSERVACIONES:
                $boleta->estado = BoletaRegistrada::ACEPTADA_CON_OBSERVACIONES;
                break;
            case ResultadoSunat::RECHAZADO:
                $boleta->estado = BoletaRegistrada::RECHAZADA;
                $resumen->errores[] = sprintf('%s rechazada por SUNAT (%s): %s', $boleta->numero(), $respuesta->codigo, $respuesta->descripcion);
                break;
            default:
                $resumen->errores[] = sprintf(
                    '%s no fue procesada por SUNAT (%s: %s); se reintentará en la próxima corrida',
                    $boleta->numero(),
                    $respuesta->codigo,
                    $respuesta->descripcion
                );
        }
        $this->registro->guardar($boleta);

        if ($boleta->fueAceptada()) {
            $resumen->emitidas[] = $boleta;
        }
    }

    private function enviarCorreosPendientes(ResumenCorrida $resumen): void
    {
        foreach ([BoletaRegistrada::ACEPTADA, BoletaRegistrada::ACEPTADA_CON_OBSERVACIONES] as $estado) {
            foreach ($this->registro->porEstado($estado) as $boleta) {
                if ($boleta->correoEnviadoEn !== null) {
                    continue;
                }
                try {
                    $xml = (string) file_get_contents((string) $boleta->rutaXml);
                    $pdf = $this->generarPdf($boleta, $xml);
                    $this->notificador->enviarBoleta($boleta, $pdf, $xml);
                    $boleta->correoEnviadoEn = (new DateTimeImmutable('now', Config::zona()))->format('Y-m-d H:i:s');
                    $this->registro->guardar($boleta);
                    $this->actualizarEnResumen($resumen, $boleta);
                } catch (\Throwable $e) {
                    $resumen->errores[] = sprintf('%s: no se pudo enviar el correo (%s)', $boleta->numero(), $e->getMessage());
                }
            }
        }
    }

    private function generarPdf(BoletaRegistrada $boleta, string $xml): string
    {
        $documento = $this->fabrica->desdeRegistro($boleta);
        $adicionales = [];
        if ($boleta->tipoCambio !== null) {
            $adicionales['Tipo de cambio'] = sprintf(
                'S/ %.3f (venta SBS publicada el %s). Equivalente: S/ %s',
                $boleta->tipoCambio,
                date('d/m/Y', (int) strtotime((string) $boleta->fechaTipoCambio)),
                number_format((float) $boleta->montoSoles(), 2)
            );
        }
        $adicionales['Fecha de depósito'] = date('d/m/Y', (int) strtotime($boleta->fechaDeposito));

        $pdf = $this->pdf->generar($documento, $xml, $adicionales);
        $boleta->rutaPdf = $this->guardarArchivo('pdf', $documento->getName() . '.pdf', $pdf);

        return $pdf;
    }

    private function actualizarEnResumen(ResumenCorrida $resumen, BoletaRegistrada $boleta): void
    {
        foreach ($resumen->emitidas as $i => $emitida) {
            if ($emitida->id === $boleta->id) {
                $resumen->emitidas[$i] = $boleta;
            }
        }
    }

    private function publicar(ResumenCorrida $resumen): void
    {
        $directorio = $this->directorioDatos . '/corridas';
        if (!is_dir($directorio)) {
            mkdir($directorio, 0700, true);
        }
        $nombre = $resumen->inicio->format('Ymd-His') . ($resumen->simulacion ? '-simulacion' : '');
        file_put_contents("$directorio/$nombre.txt", $resumen->comoTexto());

        if ($resumen->simulacion) {
            return;
        }

        foreach ($this->hojasControl as $hoja) {
            try {
                $hoja->publicar($this->registro->todas(), $resumen->observados);
            } catch (\Throwable $e) {
                $resumen->errores[] = 'No se pudo actualizar la hoja de control: ' . $e->getMessage();
            }
        }

        $csv = fopen('php://temp', 'w+');
        foreach (TablaControl::observados($resumen->observados) as $fila) {
            fputcsv($csv, $fila, ';', '"', '');
        }
        rewind($csv);
        $this->notificador->enviarResumen($resumen, "\xEF\xBB\xBF" . stream_get_contents($csv));
    }

    private function guardarArchivo(string $tipo, string $nombre, string $contenido): string
    {
        $directorio = $this->directorioDatos . '/comprobantes/' . $tipo;
        if (!is_dir($directorio)) {
            mkdir($directorio, 0700, true);
        }
        $ruta = "$directorio/$nombre";
        file_put_contents($ruta, $contenido);

        return $ruta;
    }

    /** @return resource */
    private function bloquear()
    {
        $candado = fopen($this->directorioDatos . '/emisor.lock', 'c');
        if ($candado === false || !flock($candado, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Ya hay otra corrida en curso');
        }

        return $candado;
    }
}
