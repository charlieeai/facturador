# Contexto: emisión automática de boletas de venta – Villa de Paracas (piloto)

Archivo de traspaso desde una conversación en Claude (chat) a Claude Code.
Ponlo en la raíz del repositorio como `CLAUDE.md` (o `docs/CONTEXTO.md`) para que Claude Code lo lea al iniciar.
No contiene claves ni datos personales de clientes: esos van en variables de entorno o en el gestor de secretos.

## Objetivo

Dejar de emitir a mano en SUNAT SOL las boletas de venta de lotes de Villa de Paracas.
El sistema lee los depósitos registrados en la matriz de cobranzas, emite la boleta electrónica directamente a SUNAT,
envía el PDF al cliente por correo y deja un registro para que Contabilidad lo revise una vez por semana.
No necesita ser inmediato: basta una corrida diaria.

## Decisiones tomadas

- Opción elegida: sistema propio (SEE – Del Contribuyente), no Nubefact ni agente en navegador.
- Motor: Greenter (PHP, licencia MIT). Se descartó SIS-Facturador porque tiene el tipo de operación fijo (no permite anticipo) y no genera PDF.
- Piloto: un solo RUC, Villa de Paracas Fondo de Inversión (RUC 20603626347). ValueX Propiedades (proyecto Brisas de Camacho) va después.
- Origen de datos: archivo MATRIZ VP en Dropbox (lo actualiza una persona de cobranzas/contabilidad). Solo lectura.
- Ya no hay correo de Ana Belén como disparador; ya no se usa Apps Script.
- Una boleta por fila de depósito (hoy se hace una por cuota). Debe poder configurarse para agrupar por depósito.
- Registro de control: Google Sheet (Contabilidad lo revisa semanalmente). No escribir el número de boleta de vuelta en la matriz durante el piloto.
- La casilla de envío debe ser del dominio del fondo (no personal).
- Ya existe la clave SOL principal.

## Arquitectura (To-Be)

1. Corrida diaria programada (por ejemplo 7 p. m.).
2. Lee la matriz desde Dropbox (API, token de solo lectura), hoja `Ingresos`, filas con `Area = "Cobranza"`.
3. Toma los depósitos con `FECHA DE DEP` >= fecha de corte que no estén ya en el registro.
4. Valida documento, correo, importe y concepto. Lo que falla va a "observados" y no se emite.
5. Arma y firma la boleta B001-N con Greenter, la envía a SUNAT y la incluye en el resumen diario; consulta el estado.
6. Genera el PDF, guarda PDF + XML + constancia (CDR), anota en el registro.
7. Envía el PDF al cliente desde la casilla del fondo.
8. Envía a Contabilidad un resumen del día: emitidas, enviadas, observadas.

## Mapeo de la matriz (hoja `Ingresos`, fila de encabezados = fila 3)

| Campo de la boleta | Columna (índice desde 0) |
|---|---|
| Lote | `LOTE` (2) |
| Cliente | `Comprador` (27) |
| Documento | `DNI` (28) – texto; a veces número sin ceros |
| Correo | `Email` (29) |
| Concepto | `CONCEPTO` (35): `CUOTAS` o `INICIAL` |
| Número de cuota | `CUOTA` (36) |
| Fecha de pago = fecha de emisión | `FECHA DE DEP` (40) |
| Importe (USD) | `DEPOSITO` (43) |
| Boleta ya emitida (incompleto) | `BOLETA N°` (46) |

Las separaciones están en la hoja `Separaciones` (cliente, lote, monto), sin DNI ni correo: pendiente definir.
El archivo tiene ~1 millón de filas con formato; leer en modo `read_only` y cortar tras 500 filas vacías seguidas.

## Reglas de la boleta

- Tipo de comprobante: boleta de venta electrónica (código 03), serie nueva B001 (EB01 queda solo para lo emitido en SOL).
- Moneda: USD. Tipo de cambio obligatorio: venta SBS del BCRP, serie PD04640PD
  (`https://estadisticas.bcrp.gob.pe/estadisticas/series/api/PD04640PD/json/{desde}/{hasta}`); feriados vienen "n.d.", usar el último publicado.
  POR CONFIRMAR con Contabilidad: TC del mismo día de pago o del día hábil anterior (el de SUNAT suele ser el cierre del día anterior).
- Ítem: 1 unidad (NIU), tipo bien, afectación IGV 30 (inafecto – operación onerosa), IGV 0.
- Operación de anticipo (en SOL se marcaba "pago anticipado"). POR CONFIRMAR con el contador el código de tipo de operación.
- Descripción: `DEPOSITO DE SEPARACION DEL LOTE {letra}-{nro} DEL PROYECTO : VILLA DE PARACAS` (en SOL se añadía `***Pago Anticipado***`).
- Fecha de emisión: la fecha de pago. En SOL se aceptaban hasta 2 días hacia atrás; validar el plazo real para el sistema propio.

## Calidad de datos (2025–2026, 1,758 filas con depósito)

Ver `Observaciones_MATRIZ_VP_2025_2026.xlsx`. Bloquean la emisión:
- 72 filas con RUC de empresa como documento (correspondería factura, no boleta).
- 71 filas con dos DNI (copropietarios): falta definir a nombre de quién.
- 26 filas sin DNI.
- 16 filas con el RUC del propio fondo como documento del comprador.
Además: correos vacíos o mal escritos, cuotas sin número, conceptos vacíos, números de boleta repetidos en lotes distintos.
`BOLETA N°` solo está lleno en 368 de 1,758 filas: no sirve para saber qué ya se emitió. Usar fecha de corte + registro propio.
En la hoja 4 de la matriz hay boletas duplicadas históricas (lote D-16).

## Seguridad (obligatorio)

- Greenter desactiva por defecto la verificación TLS del certificado de SUNAT (`SoapClient` con `verify_peer => false`). Activarla.
- Nunca subir al repositorio: certificado `.pfx`/`.pem`, usuario secundario SOL y su clave, token de Dropbox, credenciales de Google o del correo.
- Usar usuario secundario SOL con permiso solo de emisión electrónica, no la clave principal.
- No exponer una API pública: es un proceso programado, no un servicio web.

## Requisitos para habilitar el repositorio

- PHP 8.1+ con Composer; extensiones `soap`, `openssl`, `zlib`, `dom`, `mbstring`, `curl`.
- `wkhtmltopdf` para el PDF (paquetes `report` y `htmltopdf` de Greenter).
- Beta de SUNAT: credenciales y certificado de prueba públicos (MODDATOS). Producción: certificado comprado + usuario secundario SOL + alta como emisor SEE – Del Contribuyente.
- Dropbox: app con token de solo lectura al archivo de la matriz.
- Google: cuenta de servicio con acceso al Sheet de registro.
- Correo: casilla del dominio del fondo con acceso por SMTP o API.
- Hosting con tarea programada (Cloud Run Jobs o Railway cron) y gestor de secretos.

## Roadmap hasta el viernes 27/11/2026 (piloto en beta, sin producción)

Miércoles 25 (tarde)
- Pedir cotización y compra del certificado digital para el RUC de Villa de Paracas.
- Con la clave SOL principal: crear el usuario secundario con permiso de emisión electrónica.
- Entorno local: PHP + Composer + extensiones, `composer install`, correr un ejemplo de boleta contra beta.
- Enviar a cobranzas las observaciones bloqueantes de la matriz.

Jueves 26
- Lector de la matriz: normaliza filas, aplica fecha de corte, valida y genera la lista de pendientes y observados.
- Boleta con las reglas de arriba en beta: envío, resumen diario, consulta de estado, PDF.
- Activar verificación TLS.

Viernes 27
- Registro en Google Sheet, correo al cliente (a una casilla de prueba), resumen diario a Contabilidad.
- Corrida completa en beta con los depósitos de noviembre de la matriz real.
- Demo al gerente.

Después del viernes: alta SEE – Del Contribuyente y registro del certificado, despliegue programado, primera boleta real, un mes en paralelo con el proceso manual.

## Preguntas abiertas

1. Copropietarios: ¿a nombre de quién va la boleta y a qué correo se envía?
2. Separaciones: ¿de dónde salen DNI y correo?
3. Compradores con RUC: ¿factura en lugar de boleta?
4. Fecha de corte del piloto.
5. Código de operación de anticipo y si se mantiene la leyenda `***Pago Anticipado***`.
6. Regla de tipo de cambio (mismo día o día hábil anterior).
7. Plazo de conservación de XML y constancias.
8. Casilla de envío.
