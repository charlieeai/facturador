<?php

declare(strict_types=1);

namespace Emisor\Registro;

use DateTimeImmutable;
use Emisor\Cobro\Deposito;
use Emisor\Config;
use Emisor\TipoCambio\CotizacionDolar;
use Emisor\Validacion\Comprador;
use PDO;
use RuntimeException;

/**
 * Registro propio del emisor. Es la fuente de verdad para:
 * - no emitir dos veces el mismo depósito (clave única por depósito);
 * - la numeración B001-N, que nunca se repite ni se reutiliza.
 *
 * El Google Sheet de Contabilidad es una copia de este registro, no al revés.
 */
final class RegistroSqlite
{
    private PDO $db;

    public function __construct(string $archivo, private int $correlativoInicial = 0)
    {
        $this->db = new PDO('sqlite:' . $archivo, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('PRAGMA journal_mode = WAL');
        $this->db->exec('PRAGMA busy_timeout = 10000');
        $this->crearTablas();
    }

    public function buscar(string $clave): ?BoletaRegistrada
    {
        $consulta = $this->db->prepare('SELECT * FROM boletas WHERE clave = ?');
        $consulta->execute([$clave]);
        $fila = $consulta->fetch(PDO::FETCH_ASSOC);

        return $fila ? BoletaRegistrada::desdeFila($fila) : null;
    }

    /**
     * Toma el siguiente número de la serie y deja la boleta registrada en estado
     * "firmada" en una sola transacción, para que dos corridas simultáneas no
     * usen el mismo número.
     */
    public function reservar(
        Deposito $deposito,
        Comprador $comprador,
        string $serie,
        string $moneda,
        DateTimeImmutable $fechaEmision,
        ?CotizacionDolar $cotizacion,
    ): BoletaRegistrada {
        $this->db->beginTransaction();
        try {
            $this->db->prepare('INSERT OR IGNORE INTO series (serie, ultimo) VALUES (?, ?)')
                ->execute([$serie, $this->correlativoInicial]);
            $this->db->prepare('UPDATE series SET ultimo = ultimo + 1 WHERE serie = ?')->execute([$serie]);
            $consulta = $this->db->prepare('SELECT ultimo FROM series WHERE serie = ?');
            $consulta->execute([$serie]);
            $correlativo = (int) $consulta->fetchColumn();

            $this->db->prepare(
                'INSERT INTO boletas (clave, serie, correlativo, fecha_emision, fecha_deposito, lote, cuotas,
                    filas_matriz, dni, cliente, email, moneda, monto, tipo_cambio, fecha_tipo_cambio, estado, creado_en)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $deposito->clave(),
                $serie,
                $correlativo,
                $fechaEmision->format('Y-m-d'),
                $deposito->fecha()->format('Y-m-d'),
                $deposito->lote(),
                implode(', ', $deposito->cuotas()),
                implode(', ', $deposito->numerosDeFila()),
                $comprador->dni,
                $comprador->nombre,
                $comprador->email,
                $moneda,
                $deposito->monto(),
                $cotizacion?->venta,
                $cotizacion?->fechaPublicacion->format('Y-m-d'),
                BoletaRegistrada::FIRMADA,
                (new DateTimeImmutable('now', Config::zona()))->format('Y-m-d H:i:s'),
            ]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        return $this->buscar($deposito->clave()) ?? throw new RuntimeException('No se registró la boleta');
    }

    public function guardar(BoletaRegistrada $boleta): void
    {
        $this->db->prepare(
            'UPDATE boletas SET estado = ?, codigo_sunat = ?, mensaje_sunat = ?, ruta_xml = ?, ruta_cdr = ?,
                ruta_pdf = ?, correo_enviado_en = ?, hash = ? WHERE id = ?'
        )->execute([
            $boleta->estado,
            $boleta->codigoSunat,
            $boleta->mensajeSunat,
            $boleta->rutaXml,
            $boleta->rutaCdr,
            $boleta->rutaPdf,
            $boleta->correoEnviadoEn,
            $boleta->hash,
            $boleta->id,
        ]);
    }

    /**
     * Boletas ya registradas para el mismo lote y las mismas cuotas (con otra clave,
     * por ejemplo porque se corrigió el DNI): sirve para no emitir dos veces una cuota.
     *
     * @return list<BoletaRegistrada>
     */
    public function porLoteYCuotas(string $loteNormalizado, string $cuotas): array
    {
        $consulta = $this->db->prepare(
            "SELECT * FROM boletas WHERE UPPER(REPLACE(lote, ' ', '')) = ? AND cuotas = ? ORDER BY serie, correlativo"
        );
        $consulta->execute([$loteNormalizado, $cuotas]);

        return array_map([BoletaRegistrada::class, 'desdeFila'], $consulta->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return list<BoletaRegistrada> */
    public function porEstado(string $estado): array
    {
        $consulta = $this->db->prepare('SELECT * FROM boletas WHERE estado = ? ORDER BY serie, correlativo');
        $consulta->execute([$estado]);

        return array_map([BoletaRegistrada::class, 'desdeFila'], $consulta->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return list<BoletaRegistrada> */
    public function todas(): array
    {
        $consulta = $this->db->query('SELECT * FROM boletas ORDER BY serie, correlativo');

        return array_map([BoletaRegistrada::class, 'desdeFila'], $consulta ? $consulta->fetchAll(PDO::FETCH_ASSOC) : []);
    }

    private function crearTablas(): void
    {
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS series (
                serie TEXT PRIMARY KEY,
                ultimo INTEGER NOT NULL
            )'
        );
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS boletas (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                clave TEXT NOT NULL UNIQUE,
                serie TEXT NOT NULL,
                correlativo INTEGER NOT NULL,
                fecha_emision TEXT NOT NULL,
                fecha_deposito TEXT NOT NULL,
                lote TEXT NOT NULL,
                cuotas TEXT NOT NULL,
                filas_matriz TEXT NOT NULL,
                dni TEXT NOT NULL,
                cliente TEXT NOT NULL,
                email TEXT NOT NULL,
                moneda TEXT NOT NULL,
                monto REAL NOT NULL,
                tipo_cambio REAL,
                fecha_tipo_cambio TEXT,
                estado TEXT NOT NULL,
                codigo_sunat TEXT,
                mensaje_sunat TEXT,
                ruta_xml TEXT,
                ruta_cdr TEXT,
                ruta_pdf TEXT,
                correo_enviado_en TEXT,
                hash TEXT,
                creado_en TEXT NOT NULL,
                UNIQUE (serie, correlativo)
            )'
        );
    }
}
