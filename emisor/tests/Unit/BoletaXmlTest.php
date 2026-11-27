<?php

declare(strict_types=1);

namespace Emisor\Tests\Unit;

use DateTimeImmutable;
use Emisor\Boleta\BoletaFactory;
use Emisor\Cobro\Deposito;
use Emisor\Sunat\ServicioSunat;
use Emisor\Tests\Fixtures\ConfigPrueba;
use Emisor\Validacion\Comprador;
use Greenter\Ubl\UblValidator;
use PHPUnit\Framework\TestCase;

final class BoletaXmlTest extends TestCase
{
    public function testGeneraBoletaFirmadaYValidaContraElXsd(): void
    {
        $config = ConfigPrueba::crear(ConfigPrueba::directorioTemporal());
        $deposito = new Deposito([
            ValidadorTest::fila(['numeroFila' => 4, 'cuota' => 5]),
            ValidadorTest::fila(['numeroFila' => 5, 'cuota' => 6]),
        ]);
        $boleta = (new BoletaFactory($config))->crear(
            $deposito,
            new Comprador('12345678', 'Cliente de Prueba', 'cliente@example.com'),
            'B001',
            7,
            new DateTimeImmutable('2026-11-05')
        );

        $xml = (new ServicioSunat($config))->firmar($boleta);

        $validador = new UblValidator();
        self::assertTrue($validador->isValid($xml), (string) $validador->getError());
        self::assertSame('20603626347-03-B001-7', $boleta->getName());

        $doc = new \DOMDocument();
        $doc->loadXML($xml);
        $xp = new \DOMXPath($doc);
        $xp->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        $xp->registerNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $xp->registerNamespace('ds', 'http://www.w3.org/2000/09/xmldsig#');

        self::assertSame('03', $xp->evaluate('string(//cbc:InvoiceTypeCode)'));
        self::assertSame('0101', $xp->evaluate('string(//cbc:InvoiceTypeCode/@listID)'));
        self::assertSame('2026-11-05', $xp->evaluate('string(//cbc:IssueDate)'));
        self::assertSame('USD', $xp->evaluate('string(//cbc:DocumentCurrencyCode)'));
        self::assertSame('1614.28', $xp->evaluate('string(//cac:LegalMonetaryTotal/cbc:PayableAmount)'));
        self::assertSame('12345678', $xp->evaluate('string(//cac:AccountingCustomerParty//cbc:ID)'));
        self::assertSame('30', $xp->evaluate('string(//cac:InvoiceLine//cbc:TaxExemptionReasonCode)'));
        self::assertSame('9998', $xp->evaluate('string(//cac:InvoiceLine//cac:TaxScheme/cbc:ID)'));
        self::assertSame(
            'DEPOSITO DE SEPARACION DEL LOTE D-16 DEL PROYECTO : VILLA DE PARACAS***Pago Anticipado***',
            $xp->evaluate('string(//cac:InvoiceLine/cac:Item/cbc:Description)')
        );
        self::assertSame(
            'SON MIL SEISCIENTOS CATORCE CON 28/100 DÓLARES AMERICANOS',
            $xp->evaluate('string(//cbc:Note[@languageLocaleID="1000"])')
        );
        self::assertNotSame('', $xp->evaluate('string(//ds:DigestValue)'));
    }
}
