# Contexto: emisión automática de boletas de venta – Villa de Paracas (piloto)

Archivo de traspaso desde una conversación en Claude (chat) a Claude Code.
Ponlo en la raíz del repositorio como `CLAUDE.md` (o `docs/CONTEXTO.md`) para que Claude Code lo lea al iniciar.
No contiene claves ni datos personales de clientes: esos van en variables de entorno o en el gestor de secretos.

## Objetivo

Dejar de emitir a mano en SUNAT SOL las boletas de venta de lotes de Villa de Paracas.
El sistema lee los depósitos registrados en la matriz de cobranzas, emite la boleta electrónica directamente a SUNAT,
envía el PDF al cliente por correo y deja un registro para que Contabilidad lo revise una vez por semana.
No necesita ser inmediato. La meta de fondo es liberar tiempo del contador.

## Decisiones tomadas

- Opción elegida: sistema propio (SEE – Del Contribuyente), no Nubefact ni agente en navegador.
- Motor: Greenter (PHP, licencia MIT). Se descartó SIS-Facturador porque tiene el tipo de operación fijo (no permite anticipo) y no genera PDF.
- Piloto: un solo RUC, Villa de Paracas Fondo de Inversión (RUC 20603626347). Es el proyecto que más boletas emite.
  Confirmado el 27/11/2026: SOL de ese RUC accesible, domicilio fiscal habido. Brisas de Camacho va después (otro RUC, otra configuración del mismo emisor).
- Origen de datos: archivo MATRIZ VP en Dropbox (lo actualiza una persona de cobranzas/contabilidad). Solo lectura.
- Ya no hay correo de Ana Belén como disparador; ya no se usa Apps Script.
- 02/12/2026: boleta POR CUOTA (`BOLETA_AGRUPACION=fila`), solo cuando STATUS empieza con "CANCELADO"
  (`BOLETA_EXIGIR_CANCELADO=1`). PENDIENTE y ANULADA quedan en espera (no es error); STATUS vacío se observa.
  Clave de no duplicar: lote + DNI + cuota (corregir la fecha no duplica; si cambia el DNI se observa como posible duplicado).
  POR CONFIRMAR: monto de la boleta = DEPOSITO de la fila (por defecto) o IMPORTE de la cuota (`BOLETA_MONTO`).
  En la matriz, MONTO PAGADO = DEPOSITO casi siempre; en 184 cuotas CANCELADO el depósito difiere del importe (42 por más de USD 5).
- Registro de control: Google Sheet (Contabilidad lo revisa semanalmente). No escribir el número de boleta de vuelta en la matriz durante el piloto.
- La casilla de envío debe ser del dominio del fondo (no personal).
- Ya existe la clave SOL principal.
- 30/11/2026: se pensó empezar por Brisas; el 02/12/2026 se compró el certificado de Villa de Paracas (Girasol, factura
  FL01-00006673 del 30/11/2026, S/ 236, 12 meses: vence ~noviembre 2027) y se sigue con Villa de Paracas como piloto.
- 30/11/2026: fecha de emisión = día en que se emite (`BOLETA_FECHA_EMISION=corrida`); copropietarios: boleta y correo
  al primero (`BOLETA_COPROPIETARIOS=primero`); depósitos en soles llevan boleta en soles; fecha de corte con la
  contabilidad externa dejando de emitir en SOL ese día (fecha por definir).

## Arquitectura (To-Be)

1. Corrida a pedido o programada. La matriz depende de la conciliación manual del contador con el BCP (Telecrédito),
   así que no hay hora fija; como la corrida no repite lo ya emitido, se puede programar a diario sin riesgo.
2. Lee la matriz desde Dropbox (API, token de solo lectura), hoja `Ingresos`, filas con `Area = "Cobranza"`.
3. Toma los depósitos con `FECHA DE DEP` >= fecha de corte que no estén ya en el registro.
4. Valida documento, correo, importe y concepto. Lo que falla va a "observados" y no se emite.
5. Arma y firma la boleta B001-N con Greenter y la envía a SUNAT de forma individual (no por resumen diario).
   Si SUNAT no responde, se reintenta con el mismo número en la siguiente corrida.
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
- Tipo de operación: 0101 (venta interna). El XML de EB01-486 (SOL) lleva 0104 (venta interna - anticipos), pero SUNAT beta
  rechaza 0104 en boletas de sistema propio (error 3206: en el catálogo 51, 0104 no está habilitado para boleta). Probado el 27/11/2026.
- Descripción: `DEPOSITO DE SEPARACION DEL LOTE {lote} DEL PROYECTO : VILLA DE PARACAS***Pago Anticipado***` (igual que SOL, sin espacio antes de los asteriscos).
- Dirección del emisor como en SOL: urbanización dentro de la línea de dirección y el campo urbanización en "-"
  (si va "URB. LAS GARDENIAS ET. UNO" en ese campo, SUNAT observa con el código 4095). Ubigeo 150140, confirmado en el XML de SOL.
- Fecha de emisión: la fecha de pago. En SOL se aceptaban hasta 2 días hacia atrás; validar el plazo real para el sistema propio.

## Lo que se sabe del proceso actual (contador, 27/11/2026)

- Primero registra los movimientos del banco en un Excel de ingresos y egresos
  (`movimientos bancarios VP - Matriz.xlsx`, en Dropbox, carpeta Villa de Paracas/Contabilidad/movimientos)
  y después llena la matriz. Revisado el 27/11/2026 (hoja `ME BCP RECAU`, cuenta recaudadora en dólares, encabezados en la fila 2):
  - Una fila por depósito real. En 2026: 541 depósitos de venta, todos con `Referencia` = "DEPOSITO POR SEPARACION DE LOT...",
    cliente en `Proveedor` y lote en `Glosa` (p. ej. "MZ B LOTE 44 II ETAPA").
  - El lote se lee de la `Glosa` en 502 de 541 casos con un patrón simple (el resto: varios lotes o formatos como "Lote (F-12)").
    465 se enlazan a un lote de la matriz con un solo DNI y correo.
  - 441 de 541 coinciden con un depósito de la matriz por fecha (±3 días) y monto exacto; 86 más coinciden por nombre y fecha
    pero no por monto (la matriz los partió entre cuotas).
  - Las boletas de SOL usan el texto de `Referencia` como descripción.
  - Propuesta: usar este archivo como fuente (una boleta por depósito, por el monto recibido) y la matriz solo para DNI y correo por lote.
  - La copia revisada llega hasta el 03/11/2026, y la matriz hasta el 14/11/2026.
- Regla fija: si el cliente deposita de más, el excedente pasa a la siguiente cuota. Es automatizable.
- Facturas (compradores con RUC): pocas. Siguen a mano en SOL; el emisor las deja como observadas.
- Contabilidad emite en SOL y después el contador envía la boleta al cliente. Hay atraso de meses
  (el 26/11/2026 envió una boleta de julio).
- Boleta de ejemplo EB01-486 (SOL): cuota 6 del lote B-44, depositada el 03/11/2026 y emitida el 13/11/2026.
  - La fecha de emisión real es el día en que se emite, no la del depósito (contradice "fecha de emisión = fecha de pago").
  - La descripción dice `DEPOSITO DE SEPARACION DEL LOTE ...` aunque sea una cuota.
  - La boleta de SOL no muestra tipo de cambio.
  - Esa fila de la matriz no tiene `BOLETA N°`: lo emitido en SOL en noviembre no está marcado. La fecha de corte
    debe ser posterior al último depósito emitido en SOL (cruzar con el reporte de comprobantes emitidos de SOL).
- Datos del emisor según esa boleta: VILLA DE PARACAS FONDO DE INVERSION, CAL. LAS ALDABAS 559 INT. 501
  URB. LAS GARDENIAS ET. UNO, SANTIAGO DE SURCO - LIMA - LIMA (ubigeo 150140, por verificar en la ficha RUC).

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

## Certificado digital

- En SOL no hace falta: firma SUNAT. Con sistema propio, el fondo firma con su certificado (archivo .pfx/.p12, no token USB).
- Opción gratuita: Certificado Digital Tributario (CDT) de SUNAT, se pide con clave SOL. Requisito según SUNAT: estar afecto
  al impuesto a la renta de tercera categoría. La ficha RUC del fondo (27/11/2026, tipo de contribuyente 37 - fondos mutuos de inversión)
  solo tiene afectos IGV, retenciones de 4ta y 5ta categoría y EsSalud: no renta de tercera. Conclusión: probablemente no califica; hay que comprar.
- El fondo no tiene partida registral en la ficha RUC. Si el proveedor del certificado pide vigencia de poder de SUNARP,
  preguntar qué aceptan para un fondo de inversión (el administrador es la sociedad gestora).
- Ficha RUC: emisor electrónico desde 11/06/2020 (boletas) y 24/03/2023 (facturas).
- Compra para Villa de Paracas: Girasol, producto "Certificado digital para facturación electrónica" (no el NRUS, que es para RUC 10,
  ni el One Shot). Precios con IGV confirmados en su página el 30/11/2026: 1 año S/ 236, 2 años S/ 472, 3 años S/ 472
  ("3 años al precio de 2"). Comprado: 12 meses, S/ 236 (factura FL01-00006673, pedido PD20260009524), titular el apoderado.
  03/12/2026: Girasol observó la vigencia de poder ("subir la vigencia de poder de la empresa Villa de Paracas Fondo de Inversión").
  Se subió la vigencia de poder de Omaha Sociedad Gestora S.A.C. (figura el apoderado) y la ficha RUC del fondo; el pedido
  no se abre en su plataforma. En espera de soporte de Girasol (WhatsApp +51 996 878 271, soporte@girasolpe.com).
  Si no lo emiten para un fondo: pedir devolución; última opción, un PSE que firme por el fondo. Otras opciones vistas el 27/11/2026: Acepta S/ 236 por 1 año,
  Llama.pe S/ 295 por 1 año. Verificar que el proveedor esté en el registro ROPS de INDECOPI.
- Cada RUC necesita su propio certificado (va a nombre del RUC que firma). Un proyecto no puede emitir boletas de otro:
  SUNAT lo trata como no otorgar comprobante (Oficio 275-2002, art. 174 num. 1 del Código Tributario).
- Los otros proyectos inmobiliarios (Brisas de Camacho y demás) son S.A.C., no fondos: normalmente afectos a renta de tercera,
  así que probablemente califican para el CDT gratuito. Revisar "Tributos afectos" en la ficha RUC de cada uno e intentarlo en SOL antes de comprar.
  Solo Villa de Paracas (fondo) necesitaría comprar.
- Brisas de Camacho = VALUEX PROPIEDADES S.A.C., RUC 20610333738. Ficha RUC: S.A.C. (tipo 39), inscrita e inicio de actividades 19/12/2023,
  ACTIVO, HABIDO, afecta a renta de tercera desde 19/12/2023. Emisor electrónico: facturas desde 26/05/2025, boletas desde 26/01/2026.
  Cumple las condiciones del CDT; la de ingresos 2019 se cumple porque la empresa no existía ese año (ingresos 0).
  El 27/11/2026 SOL mostró el formulario "Solicitud de Certificado Digital Tributario" (CDT para agente automatizado).
- Términos del CDT (leídos el 27/11/2026; RS 038-2020/SUNAT): lo emite RENIEC con SUNAT como entidad de registro, gratis,
  vigencia 3 años desde la emisión, uso exclusivo para firmar comprobantes del propio titular en SEE - Del Contribuyente,
  SEE - Facturador o SEE - OSE (sirve para el emisor). Condiciones declaradas: datos del RUC correctos, empresa en operaciones,
  sin suspensión ni baja, domicilio habido, afecta a renta de tercera, no ser OSE ni PSE, ingresos netos 2019 ≤ S/ 1 260 000
  (o inicio de operaciones en 2020), sin otro CDT vigente y no más de dos CDT obtenidos. Se descarga desde el Buzón SOL.
  Si se usa para otra cosa, SUNAT puede pedir su cancelación.

## Personas

- Ricardo: jefe de contabilidad (su correo es el registrado en SOL de ValueX).
- Grover: contador que mantiene la matriz y el Excel de movimientos; trabaja con Ricardo.
- Contabilidad externa: emite hoy las boletas en SOL. El correo y celular de contacto del SOL de Villa de Paracas
  (sin validar al 02/12/2026) son de la contadora externa, no de la empresa: recomendado cambiarlos a contactos de la empresa.

## Requisitos para habilitar el repositorio

- PHP 8.1+ con Composer; extensiones `soap`, `openssl`, `zlib`, `dom`, `mbstring`, `curl`.
- `wkhtmltopdf` para el PDF (paquetes `report` y `htmltopdf` de Greenter).
- Beta de SUNAT: credenciales y certificado de prueba públicos (MODDATOS). Producción: certificado comprado + usuario secundario SOL + alta como emisor SEE – Del Contribuyente.
- Dropbox: app con token de solo lectura al archivo de la matriz.
- Google: cuenta de servicio con acceso al Sheet de registro.
- Correo: casilla del dominio del fondo con acceso por SMTP o API.
- Hosting con tarea programada (Cloud Run Jobs o Railway cron) y gestor de secretos.

## Estado de la implementación (02/12/2026)

- Simulación por cuota con la matriz real (depósitos 1/11 al 2/12/2026, 40 filas): 31 se emitirían, 5 observadas
  (2 STATUS vacío, 1 sin número de cuota, 1 sin DNI, 1 correo inválido), 4 en espera (PENDIENTE). Lo emitido en SOL
  en noviembre no está marcado en la matriz: la fecha de corte real debe ser posterior.
- 52 pruebas automáticas.

### Estado anterior (27/11/2026)

Código en `emisor/` (ver `emisor/README.md`). Rama `claude/busy-hopper-va7q2n`.
- Hecho: lector de la matriz, agrupación por depósito, validaciones, tipo de cambio del BCRP, boleta con Greenter,
  envío a SUNAT, registro SQLite (numeración y no duplicar), PDF, correos (en beta nunca a clientes), hoja de control CSV y Google Sheet.
- Verificación TLS de SUNAT activada en `packages/ws`.
- Probado: 47 pruebas automáticas; SUNAT beta aceptó dos boletas de prueba con código 0; tipo de cambio real del BCRP.
- Simulación con la matriz real (depósitos 1 al 25/11/2026): 21 se emitirían, 11 observados.
- Sin probar por falta de credenciales: Dropbox, Google Sheets, correo real.
- No construido: envío por resumen diario, facturas, notas de crédito, lectura del Excel de movimientos.
- El sitio del BCRP bloquea consultas seguidas (anti-bots): se hace una consulta por corrida con reintentos.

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

1. Resuelto: copropietarios → boleta y correo al primero.
2. Separaciones: ¿de dónde salen DNI y correo? (¿la hoja "Datos Sperant" los tiene?)
3. Compradores con RUC: pocos; por ahora a mano en SOL.
4. Fecha de corte del piloto (posterior al último depósito emitido en SOL).
5. Resuelto: 0101 con la leyenda `***Pago Anticipado***` en la descripción (0104 lo rechaza SUNAT en boletas de sistema propio).
6. ¿Para qué se usa el tipo de cambio? La boleta de SOL no lo muestra.
7. Plazo de conservación de XML y constancias.
8. Casilla de envío.
9. Resuelto: fecha de emisión = día en que se emite.
10. Descripción: un solo texto como en SOL o distinguir separación, cuota inicial y cuota N.
11. Pago parcial o en exceso: ¿boleta por lo depositado? (recomendado)
12. ¿El emisor debe leer el Excel de movimientos bancarios en vez de la matriz? En VP ese Excel tiene el nombre del cliente
    en todos los depósitos, el DNI solo en 33 de 541 (2026) y ningún correo: DNI y correo deben salir de otra lista.
13. CDT gratuito: probablemente no (sin renta de tercera en la ficha RUC). Confirmar al intentarlo en SOL o con la contabilidad externa.
14. Contabilidad externa: coordinar que dejen de emitir boletas en SOL desde la fecha de corte.
