<?php

declare(strict_types=1);

namespace Emisor\Correo;

use Emisor\Proceso\ResumenCorrida;
use Emisor\Registro\BoletaRegistrada;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Envía la boleta al cliente y el resumen de la corrida a Contabilidad.
 *
 * Seguridad en beta: ningún correo llega a un cliente real. Si hay casilla de
 * prueba (CORREO_PRUEBA), todo se envía ahí; si no hay servidor de correo
 * configurado (CORREO_DSN vacío), los correos se guardan como .eml en disco.
 */
final class Notificador
{
    private ?Mailer $mailer;

    public function __construct(
        ?string $dsn,
        private string $remitente,
        private string $nombreRemitente,
        private ?string $correoContabilidad,
        private ?string $casillaPrueba,
        private bool $esProduccion,
        private string $directorioSalida,
    ) {
        $this->mailer = $dsn ? new Mailer(Transport::fromDsn($dsn)) : null;
    }

    public function enviarBoleta(BoletaRegistrada $boleta, string $pdf, string $xml): void
    {
        $correo = (new Email())
            ->from(new Address($this->remitente, $this->nombreRemitente))
            ->to($this->destinatario($boleta->email))
            ->subject(sprintf('Boleta de venta electrónica %s - Villa de Paracas', $boleta->numero()))
            ->text($this->textoCliente($boleta))
            ->attach($pdf, $boleta->numero() . '.pdf', 'application/pdf')
            ->attach($xml, $boleta->numero() . '.xml', 'application/xml');

        $this->despachar($correo, 'boleta-' . $boleta->numero());
    }

    public function enviarResumen(ResumenCorrida $resumen, string $csvObservados): void
    {
        if ($this->correoContabilidad === null) {
            return;
        }
        $correo = (new Email())
            ->from(new Address($this->remitente, $this->nombreRemitente))
            ->to($this->destinatario($this->correoContabilidad))
            ->subject(sprintf(
                'Emisión de boletas %s: %d emitidas, %d observadas, %d con error',
                $resumen->inicio->format('d/m/Y'),
                count($resumen->emitidas),
                count($resumen->observados),
                count($resumen->errores)
            ))
            ->text($resumen->comoTexto())
            ->attach($csvObservados, 'observados.csv', 'text/csv');

        $this->despachar($correo, 'resumen-' . $resumen->inicio->format('Ymd-His'));
    }

    private function destinatario(string $real): string
    {
        if ($this->esProduccion) {
            return $real;
        }

        return $this->casillaPrueba ?? $real;
    }

    private function despachar(Email $correo, string $nombre): void
    {
        $puedeEnviar = $this->mailer !== null && ($this->esProduccion || $this->casillaPrueba !== null);
        if ($puedeEnviar) {
            $this->mailer->send($correo);

            return;
        }

        $directorio = $this->directorioSalida . '/correos';
        if (!is_dir($directorio)) {
            mkdir($directorio, 0700, true);
        }
        file_put_contents("$directorio/$nombre.eml", $correo->toString());
    }

    private function textoCliente(BoletaRegistrada $boleta): string
    {
        return sprintf(
            "Estimado(a) %s:\n\n"
            . "Adjuntamos la boleta de venta electrónica %s por el pago de %s del lote %s, "
            . "recibido el %s, por %s %s.\n\n"
            . "Puede verificar este comprobante en el portal de SUNAT con el RUC del emisor, la serie y el número.\n\n"
            . "Atentamente,\n%s\n",
            $boleta->cliente,
            $boleta->numero(),
            mb_strtolower($boleta->cuotas),
            $boleta->lote,
            date('d/m/Y', (int) strtotime($boleta->fechaDeposito)),
            $boleta->moneda,
            number_format($boleta->monto, 2),
            $this->nombreRemitente
        );
    }
}
