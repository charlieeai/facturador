<?php

declare(strict_types=1);

namespace Emisor\Registro;

use Emisor\Http\ClienteHttp;
use RuntimeException;

/**
 * Publica el registro en un Google Sheet con una cuenta de servicio.
 * El Sheet debe tener dos pestañas: "Boletas" y "Observados", y estar compartido
 * (como editor) con el correo de la cuenta de servicio.
 * Cada corrida reescribe ambas pestañas a partir del registro propio.
 */
final class HojaControlGoogle implements HojaControl
{
    private const ALCANCE = 'https://www.googleapis.com/auth/spreadsheets';
    private const URL_TOKEN = 'https://oauth2.googleapis.com/token';
    private const URL_SHEETS = 'https://sheets.googleapis.com/v4/spreadsheets/';

    /** @var array{client_email: string, private_key: string} */
    private array $credenciales;

    public function __construct(
        private ClienteHttp $http,
        private string $idHoja,
        string $archivoCredenciales,
    ) {
        $json = @file_get_contents($archivoCredenciales);
        $datos = $json === false ? null : json_decode($json, true);
        if (!is_array($datos) || empty($datos['client_email']) || empty($datos['private_key'])) {
            throw new RuntimeException("Credenciales de Google inválidas en $archivoCredenciales");
        }
        $this->credenciales = ['client_email' => $datos['client_email'], 'private_key' => $datos['private_key']];
    }

    public function publicar(array $boletas, array $observados): void
    {
        $token = $this->token();
        $this->reescribir($token, 'Boletas', TablaControl::boletas($boletas));
        $this->reescribir($token, 'Observados', TablaControl::observados($observados));
    }

    /** @param list<list<string|float|null>> $filas */
    private function reescribir(string $token, string $pestana, array $filas): void
    {
        $cabeceras = ['Authorization' => "Bearer $token", 'Content-Type' => 'application/json'];
        $rango = rawurlencode($pestana);

        $this->verificar($this->http->solicitar(
            'POST',
            self::URL_SHEETS . $this->idHoja . "/values/$rango:clear",
            $cabeceras,
            '{}'
        ), "limpiar la pestaña $pestana");

        $this->verificar($this->http->solicitar(
            'PUT',
            self::URL_SHEETS . $this->idHoja . "/values/$rango!A1?valueInputOption=RAW",
            $cabeceras,
            (string) json_encode(['values' => $filas], JSON_UNESCAPED_UNICODE)
        ), "escribir la pestaña $pestana");
    }

    private function token(): string
    {
        $ahora = time();
        $b64 = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $cabecera = $b64((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $reclamos = $b64((string) json_encode([
            'iss' => $this->credenciales['client_email'],
            'scope' => self::ALCANCE,
            'aud' => self::URL_TOKEN,
            'iat' => $ahora,
            'exp' => $ahora + 3600,
        ]));
        $firma = '';
        if (!openssl_sign("$cabecera.$reclamos", $firma, $this->credenciales['private_key'], OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('No se pudo firmar el token de Google');
        }

        $respuesta = $this->http->solicitar('POST', self::URL_TOKEN, ['Content-Type' => 'application/x-www-form-urlencoded'], http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => "$cabecera.$reclamos." . $b64($firma),
        ]));
        $this->verificar($respuesta, 'obtener el token de Google');
        $datos = json_decode($respuesta['cuerpo'], true);

        return (string) ($datos['access_token'] ?? throw new RuntimeException('Google no devolvió access_token'));
    }

    /** @param array{estado: int, cuerpo: string} $respuesta */
    private function verificar(array $respuesta, string $accion): void
    {
        if ($respuesta['estado'] < 200 || $respuesta['estado'] >= 300) {
            throw new RuntimeException(sprintf(
                'Google Sheets falló al %s (HTTP %d): %s',
                $accion,
                $respuesta['estado'],
                mb_substr($respuesta['cuerpo'], 0, 300)
            ));
        }
    }
}
