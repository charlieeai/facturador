# Emisor de boletas – Villa de Paracas

Programa que lee la matriz de cobranzas (MATRIZ VP), emite las boletas de venta
electrónicas a SUNAT con Greenter, envía el PDF a cada cliente y deja un registro
para que Contabilidad lo revise. El contexto y las decisiones están en
[`../CLAUDE.md`](../CLAUDE.md).

## Cómo funciona una corrida

1. Reintenta las boletas que quedaron firmadas sin respuesta de SUNAT, con el mismo número.
2. Lee la hoja `Ingresos`: filas con `Area = Cobranza`, con fecha y monto de depósito,
   entre `--desde` (por defecto `FECHA_CORTE`) y `--hasta` (por defecto, hoy).
3. Junta en un solo depósito las filas del mismo lote con la misma fecha
   (`BOLETA_AGRUPACION=deposito`), o emite una boleta por cuota (`fila`, el valor por defecto desde el 02/12/2026).
   Con `BOLETA_EXIGIR_CANCELADO=1` solo se emite la cuota con STATUS CANCELADO; las PENDIENTE esperan.
4. Descarta los depósitos que ya están en el registro. Si alguno cambió de monto
   después de emitido, lo reporta (puede corresponder una nota de crédito).
5. Valida cada depósito. Lo que no pasa queda en "observados" con el motivo:
   sin DNI, RUC (correspondería factura), dos DNI (copropietarios), correo inválido,
   concepto distinto de CUOTAS o INICIAL, cuota sin número, pago parcial o en
   exceso, fila que ya tiene número de boleta en la matriz, fuera de plazo.
6. Numera (B001-N), firma, guarda el XML, lo envía a SUNAT y guarda la constancia (CDR).
7. A cada boleta aceptada le genera el PDF y lo envía por correo al cliente.
8. Actualiza `boletas.csv`, `observados.csv` y, si está configurado, el Google Sheet;
   envía el resumen de la corrida a Contabilidad.

Se puede correr las veces que se quiera: un depósito ya emitido no se vuelve a emitir.
Por eso se puede programar una corrida diaria aunque la matriz se actualice cada
varios días: cada corrida solo toma lo nuevo.

## Uso

```bash
composer install
cp .env.example .env   # completar los datos
bin/emisor emitir --simular                        # muestra qué se emitiría, sin enviar nada
bin/emisor emitir --matriz=/ruta/MATRIZ_VP.xlsx    # emite usando un archivo local
bin/emisor emitir                                  # emite descargando la matriz de Dropbox
bin/emisor registro                                # lista las boletas emitidas
```

En `EMISOR_DIRECTORIO_DATOS` (por defecto `var/`) quedan:

| Ruta | Contenido |
|---|---|
| `registro-beta.sqlite`, `registro-produccion.sqlite` | Registro propio: numeración y estado de cada boleta |
| `comprobantes/xml`, `cdr`, `pdf` | XML firmado, constancia de SUNAT y PDF de cada boleta |
| `boletas.csv`, `observados.csv` | Copia del registro y observados de la última corrida |
| `corridas/` | Resumen de cada corrida |
| `correos/` | Correos guardados como `.eml` cuando no hay servidor de correo o casilla de prueba |

**Este directorio no puede ser temporal en producción**: si se pierde el registro,
se pierde la numeración y la protección contra boletas duplicadas.

## Seguridad en beta

- En beta ningún correo llega a un cliente real: va a `CORREO_PRUEBA` o se guarda en disco.
- Beta y producción usan registros distintos, así que la numeración de prueba no afecta la real.
- La verificación del certificado TLS de SUNAT está activada (antes Greenter la desactivaba).
- `.env`, certificados (`.pem`, `.pfx`) y archivos Excel están en `.gitignore`.

## Pruebas

```bash
vendor/bin/phpunit
```

Incluyen una corrida completa con una matriz inventada y SUNAT simulado (la firma
es real, con el certificado de prueba de Greenter) y la validación del XML contra
el esquema UBL 2.1.

## Pendiente de confirmar (se cambia en `.env`, sin tocar código)

| Variable | Valor actual | Quién confirma |
|---|---|---|
| `BOLETA_TIPO_OPERACION` | `0101` (venta interna) | SOL usa 0104 (anticipos), pero SUNAT beta rechaza 0104 en boletas de sistema propio (error 3206) |
| `BOLETA_LEYENDA_PAGO_ANTICIPADO` | `1` (se añade `***Pago Anticipado***`) | Como en SOL |
| `BOLETA_DESCRIPCION` | `DEPOSITO DE SEPARACION DEL LOTE {lote} DEL PROYECTO : VILLA DE PARACAS` | Como en SOL; el contador puede pedir distinguir cuotas |
| `TC_REGLA` | `dia_anterior` | Contador |
| `BOLETA_FECHA_EMISION` | `corrida` (día en que se emite) | Decidido el 30/11/2026 |
| `BOLETA_COPROPIETARIOS` | `primero` (boleta y correo al primero) | Decidido el 30/11/2026 |
| `BOLETA_MAX_DIAS_ATRAS` | sin límite | Norma de SUNAT (revisar RS 000048-2026/SUNAT) |
| `BOLETA_AGRUPACION` | `fila` (una boleta por cuota) | Decidido el 02/12/2026 |
| `BOLETA_MONTO` | `deposito` (lo depositado en la fila) | POR CONFIRMAR: o el importe de la cuota |
| `BOLETA_EXIGIR_CANCELADO` | `1` (solo STATUS CANCELADO) | Decidido el 02/12/2026 |
| `FECHA_CORTE` | `2026-11-01` | Gerencia o Contabilidad |
| `EMISOR_*` | razón social, dirección y ubigeo por completar | Ficha RUC |

## Qué se probó contra los servicios reales (26/11/2026)

- **SUNAT beta**: dos boletas de prueba (datos inventados, una de dos cuotas y una
  de cuota inicial) firmadas por el emisor fueron **aceptadas con código 0**, sin
  observaciones, con la verificación TLS activada.
- **BCRP**: el tipo de cambio se obtiene bien (p. ej., un pago del lunes 23/11 toma
  el valor publicado el viernes 20/11). El sitio del BCRP tiene protección anti-bots:
  con varias consultas seguidas responde una página de verificación, y a veces agrega
  un aviso de PHP en HTML después del JSON. Por eso se hace una sola consulta por
  corrida, con reintentos; si aun así falla, esos depósitos quedan como error y se
  emiten en la siguiente corrida.

## Lo que no está hecho o no se pudo probar

- **Envío por resumen diario**: no está construido. Cada boleta se envía de forma
  individual y SUNAT responde con su constancia.
- **Dropbox, Google Sheets y el envío real de correos** no se probaron: faltan las
  credenciales.
- **Proxy**: el cliente SOAP de PHP no usa la variable `HTTPS_PROXY`. Si el servidor
  donde corra el emisor sale a internet por un proxy, habrá que configurarlo aparte.
- **Despliegue**: falta elegir dónde corre (con disco persistente para el registro)
  y cómo se programa.
