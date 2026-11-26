<?php

declare(strict_types=1);

namespace Emisor\Http;

use RuntimeException;

final class ClienteCurl implements ClienteHttp
{
    public function __construct(private int $timeoutSegundos = 60)
    {
    }

    public function solicitar(string $metodo, string $url, array $cabeceras = [], ?string $cuerpo = null): array
    {
        $curl = curl_init($url);
        $lineas = [];
        foreach ($cabeceras as $nombre => $valor) {
            $lineas[] = "$nombre: $valor";
        }
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $metodo,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $lineas,
            CURLOPT_TIMEOUT => $this->timeoutSegundos,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        if ($cuerpo !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $cuerpo);
        }

        $respuesta = curl_exec($curl);
        if ($respuesta === false) {
            $error = curl_error($curl);
            curl_close($curl);
            throw new RuntimeException("No se pudo conectar con $url: $error");
        }
        $estado = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);

        return ['estado' => $estado, 'cuerpo' => (string) $respuesta];
    }
}
