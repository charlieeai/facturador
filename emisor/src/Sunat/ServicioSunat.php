<?php

declare(strict_types=1);

namespace Emisor\Sunat;

use Emisor\Config;
use Greenter\Model\Response\BillResult;
use Greenter\Model\Sale\Invoice;
use Greenter\See;
use Greenter\Ws\Services\SunatEndpoints;
use RuntimeException;

/**
 * Firma y envía comprobantes a SUNAT (SEE - Del Contribuyente) usando Greenter.
 * En beta usa el usuario MODDATOS; en producción, el usuario secundario SOL.
 */
final class ServicioSunat implements EnviadorSunat
{
    private See $see;

    public function __construct(Config $config)
    {
        $this->see = new See();
        $this->see->setCertificate(self::leerCertificado(
            $config->texto('CERTIFICADO_RUTA'),
            $config->opcional('CERTIFICADO_CLAVE')
        ));
        $this->see->setService($config->esProduccion() ? SunatEndpoints::FE_PRODUCCION : SunatEndpoints::FE_BETA);
        $this->see->setClaveSOL(
            $config->texto('EMISOR_RUC'),
            $config->texto('SOL_USUARIO', $config->esProduccion() ? null : 'MODDATOS'),
            $config->texto('SOL_CLAVE', $config->esProduccion() ? null : 'moddatos')
        );
        $this->see->setCachePath(null);
    }

    public function firmar(Invoice $boleta): string
    {
        $xml = $this->see->getXmlSigned($boleta);
        if ($xml === null || $xml === '') {
            throw new RuntimeException('Greenter no generó el XML firmado de ' . $boleta->getName());
        }

        return $xml;
    }

    public function enviar(string $xmlFirmado): ResultadoSunat
    {
        try {
            $resultado = $this->see->sendXmlFile($xmlFirmado);
        } catch (\Throwable $e) {
            return new ResultadoSunat(ResultadoSunat::NO_PROCESADO, 'EXCEPCION', $e->getMessage());
        }

        if (!$resultado instanceof BillResult) {
            return new ResultadoSunat(ResultadoSunat::NO_PROCESADO, 'SIN_RESPUESTA', 'SUNAT no devolvió respuesta');
        }

        if (!$resultado->isSuccess()) {
            $error = $resultado->getError();
            $codigo = (string) ($error?->getCode() ?? 'ERROR');

            return new ResultadoSunat(ResultadoSunat::clasificar($codigo), $codigo, (string) $error?->getMessage());
        }

        $cdr = $resultado->getCdrResponse();
        $codigo = (string) ($cdr?->getCode() ?? '');

        return new ResultadoSunat(
            ResultadoSunat::clasificar($codigo),
            $codigo,
            (string) $cdr?->getDescription(),
            array_values(array_map('strval', $cdr?->getNotes() ?? [])),
            $resultado->getCdrZip()
        );
    }

    /**
     * Greenter firma con un PEM que contiene la clave privada y el certificado.
     * Si se entrega un .pfx/.p12, se convierte en memoria (no se escribe a disco).
     */
    public static function leerCertificado(string $ruta, ?string $clave): string
    {
        $contenido = @file_get_contents($ruta);
        if ($contenido === false) {
            throw new RuntimeException("No se pudo leer el certificado digital en $ruta");
        }
        if (str_contains($contenido, '-----BEGIN')) {
            return $contenido;
        }

        $partes = [];
        if (!openssl_pkcs12_read($contenido, $partes, (string) $clave)) {
            throw new RuntimeException('No se pudo abrir el certificado .pfx: revisa CERTIFICADO_CLAVE');
        }
        $pem = $partes['pkey'] . $partes['cert'];
        foreach ($partes['extracerts'] ?? [] as $extra) {
            $pem .= $extra;
        }

        return $pem;
    }
}
