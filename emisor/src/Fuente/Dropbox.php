<?php

declare(strict_types=1);

namespace Emisor\Fuente;

use Emisor\Http\ClienteHttp;
use RuntimeException;

/**
 * Descarga la matriz desde Dropbox con una app de solo lectura.
 * Usa un refresh token (no vence) para pedir un access token en cada corrida.
 */
final class Dropbox implements FuenteMatriz
{
    public function __construct(
        private ClienteHttp $http,
        private string $appKey,
        private string $appSecret,
        private string $refreshToken,
        private string $rutaEnDropbox,
        private string $directorioDestino,
    ) {
    }

    public function obtener(): string
    {
        $token = $this->http->solicitar('POST', 'https://api.dropboxapi.com/oauth2/token', [
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Authorization' => 'Basic ' . base64_encode($this->appKey . ':' . $this->appSecret),
        ], http_build_query(['grant_type' => 'refresh_token', 'refresh_token' => $this->refreshToken]));
        if ($token['estado'] !== 200) {
            throw new RuntimeException("Dropbox rechazó el refresh token (HTTP {$token['estado']})");
        }
        $accessToken = (string) (json_decode($token['cuerpo'], true)['access_token'] ?? '');

        $archivo = $this->http->solicitar('POST', 'https://content.dropboxapi.com/2/files/download', [
            'Authorization' => "Bearer $accessToken",
            'Dropbox-API-Arg' => (string) json_encode(['path' => $this->rutaEnDropbox]),
        ]);
        if ($archivo['estado'] !== 200) {
            throw new RuntimeException(sprintf(
                'No se pudo descargar %s de Dropbox (HTTP %d)',
                $this->rutaEnDropbox,
                $archivo['estado']
            ));
        }

        $destino = $this->directorioDestino . '/matriz-' . date('Ymd-His') . '.xlsx';
        file_put_contents($destino, $archivo['cuerpo']);
        chmod($destino, 0600);

        return $destino;
    }
}
