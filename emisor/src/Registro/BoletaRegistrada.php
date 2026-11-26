<?php

declare(strict_types=1);

namespace Emisor\Registro;

/** Una boleta en el registro propio del emisor (fila de la tabla boletas). */
final class BoletaRegistrada
{
    public const FIRMADA = 'firmada';
    public const ACEPTADA = 'aceptada';
    public const ACEPTADA_CON_OBSERVACIONES = 'aceptada_con_observaciones';
    public const RECHAZADA = 'rechazada';

    public function __construct(
        public readonly int $id,
        public readonly string $clave,
        public readonly string $serie,
        public readonly int $correlativo,
        public readonly string $fechaEmision,
        public readonly string $fechaDeposito,
        public readonly string $lote,
        public readonly string $cuotas,
        public readonly string $filasMatriz,
        public readonly string $dni,
        public readonly string $cliente,
        public readonly string $email,
        public readonly string $moneda,
        public readonly float $monto,
        public readonly ?float $tipoCambio,
        public readonly ?string $fechaTipoCambio,
        public string $estado,
        public ?string $codigoSunat,
        public ?string $mensajeSunat,
        public ?string $rutaXml,
        public ?string $rutaCdr,
        public ?string $rutaPdf,
        public ?string $correoEnviadoEn,
        public ?string $hash,
        public readonly string $creadoEn,
    ) {
    }

    public function numero(): string
    {
        return sprintf('%s-%d', $this->serie, $this->correlativo);
    }

    public function fueAceptada(): bool
    {
        return in_array($this->estado, [self::ACEPTADA, self::ACEPTADA_CON_OBSERVACIONES], true);
    }

    public function montoSoles(): ?float
    {
        return $this->tipoCambio === null ? null : round($this->monto * $this->tipoCambio, 2);
    }

    /** @param array<string, mixed> $f */
    public static function desdeFila(array $f): self
    {
        return new self(
            id: (int) $f['id'],
            clave: (string) $f['clave'],
            serie: (string) $f['serie'],
            correlativo: (int) $f['correlativo'],
            fechaEmision: (string) $f['fecha_emision'],
            fechaDeposito: (string) $f['fecha_deposito'],
            lote: (string) $f['lote'],
            cuotas: (string) $f['cuotas'],
            filasMatriz: (string) $f['filas_matriz'],
            dni: (string) $f['dni'],
            cliente: (string) $f['cliente'],
            email: (string) $f['email'],
            moneda: (string) $f['moneda'],
            monto: (float) $f['monto'],
            tipoCambio: $f['tipo_cambio'] === null ? null : (float) $f['tipo_cambio'],
            fechaTipoCambio: $f['fecha_tipo_cambio'] === null ? null : (string) $f['fecha_tipo_cambio'],
            estado: (string) $f['estado'],
            codigoSunat: $f['codigo_sunat'] === null ? null : (string) $f['codigo_sunat'],
            mensajeSunat: $f['mensaje_sunat'] === null ? null : (string) $f['mensaje_sunat'],
            rutaXml: $f['ruta_xml'] === null ? null : (string) $f['ruta_xml'],
            rutaCdr: $f['ruta_cdr'] === null ? null : (string) $f['ruta_cdr'],
            rutaPdf: $f['ruta_pdf'] === null ? null : (string) $f['ruta_pdf'],
            correoEnviadoEn: $f['correo_enviado_en'] === null ? null : (string) $f['correo_enviado_en'],
            hash: $f['hash'] === null ? null : (string) $f['hash'],
            creadoEn: (string) $f['creado_en'],
        );
    }
}
