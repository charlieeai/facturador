<?php

declare(strict_types=1);

namespace Emisor\Pdf;

use Dompdf\Dompdf;
use Dompdf\Options;
use Greenter\Model\Sale\Invoice;
use Greenter\Report\HtmlReport;
use Greenter\Report\XmlUtils;

/**
 * Representación impresa de la boleta: la plantilla HTML de Greenter convertida
 * a PDF con Dompdf (PHP puro, sin instalar wkhtmltopdf en el servidor).
 */
final class GeneradorPdf
{
    /** PNG transparente de 1x1, cuando no se configura logo. */
    private const LOGO_VACIO_B64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAC0lEQVQImWNgAAIAAAUAAWJVMogAAAAASUVORK5CYII=';

    private HtmlReport $reporte;

    public function __construct(
        private ?string $rutaLogo = null,
        private ?string $pieDePagina = null,
    ) {
        $this->reporte = new HtmlReport('', ['cache' => false, 'strict_variables' => false]);
    }

    /**
     * @param array<string, string> $datosAdicionales filas extra en la boleta (p. ej. tipo de cambio)
     */
    public function generar(Invoice $boleta, string $xmlFirmado, array $datosAdicionales = []): string
    {
        $extras = [];
        foreach ($datosAdicionales as $nombre => $valor) {
            $extras[] = ['name' => $nombre, 'value' => $valor];
        }

        $logo = $this->rutaLogo !== null && is_file($this->rutaLogo)
            ? (string) file_get_contents($this->rutaLogo)
            : (string) base64_decode(self::LOGO_VACIO_B64);

        $html = (string) $this->reporte->render($boleta, [
            'system' => [
                'logo' => $logo,
                'hash' => (new XmlUtils())->getHashSign($xmlFirmado),
            ],
            'user' => array_filter([
                'extras' => $extras,
                'footer' => $this->pieDePagina,
            ]),
        ]);

        $opciones = new Options();
        $opciones->setIsRemoteEnabled(false);
        $opciones->setDefaultFont('DejaVu Sans');
        $pdf = new Dompdf($opciones);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4');
        $pdf->render();

        return (string) $pdf->output();
    }
}
