# El Subsuelo — pedidos

Plataforma web para ingresar pedidos del libro, revisarlos en la librería, despacharlos y ver reportes.
Se aloja en GitHub Pages y guarda los datos en Supabase (proyecto `el-subsuelo`).

## Archivos
- `index.html`: la aplicación completa.
- `config.js`: dirección y clave pública del proyecto de Supabase.
- `supabase/esquema.sql`: tablas, reglas de seguridad y funciones (ya ejecutado en el proyecto).

## Accesos
1. La primera cuenta que se crea en la pantalla de ingreso queda como **Administrador**.
2. Las demás cuentas quedan pendientes y no ven ningún dato hasta que el administrador las activa en **Accesos**.

| Rol | Puede |
|---|---|
| Ventas | Ingresar pedidos, ver su estado, corregir los suyos mientras no se acepten, reportar alertas |
| Librería | Lo anterior, más aceptar, enviar, entregar retiros, corregir, cancelar y resolver alertas |
| Administrador | Todo, más Reportes, Accesos y el precio del libro |

## Reglas que impone la base de datos
- El código, el precio, el valor del envío a Quito ($3), el total, las fechas y el autor los asigna el servidor.
- Nadie puede borrar pedidos ni modificarlos por fuera de las acciones permitidas.
- Un pedido enviado o retirado ya no se corrige ni se cancela; solo admite alertas.


## Pedidos desde la web (cronicaelsubsuelo.com)

WooCommerce envía cada pedido nuevo (webhook "Pedido creado", firmado con el secreto `WC_WEBHOOK_SECRET`) a la Edge Function `pedido-web` de Supabase (`supabase/functions/pedido-web/index.ts`). La función valida la firma, aplica las reglas fijas (libro $25, envío $3 Quito / $7 resto, retiro $0) y guarda el pedido con origen **Web** y pago sin verificar. Librería lo acepta con "Verifiqué el pago".

- Webhook en WordPress: WooCommerce → Ajustes → Avanzado → Webhooks ("El Subsuelo - Pedido creado a plataforma").
- Secreto en Supabase: Edge Functions → Secrets → `WC_WEBHOOK_SECRET` (el mismo valor que el campo Secreto del webhook).
- Si un pedido web no aparece: revisar Edge Functions → pedido-web → Logs (401 = secreto distinto; 500 = error de datos).
- Checkout de la tienda: fragmento Code Snippets "Crónica - Campos plataforma" (copia en `wordpress/checkout-campos-plataforma.php`). Pide cédula, teléfono, referencia (solo envíos), calle secundaria (opcional), "¿Cómo quieres recibir el libro?" (retiro / envío) y comprobante por número o por archivo (al menos uno). El envío se cobra como cuota: Quito $3, resto $7, retiro $0, según la provincia elegida. El comprobante se guarda en el propio sitio (`wp-content/uploads/comprobantes-subsuelo/`) y la plataforma copia la imagen a su almacenamiento privado.
- El fragmento antiguo "Crónica - Opciones de envío y retiro" quedó desactivado (anulaba las tarifas y cobraba siempre Quito). Los otros fragmentos "Crónica" antiguos no actúan sobre el checkout por bloques.
- Estrellas de reseñas en la portada: el mismo fragmento dibuja la estrella con CSS porque la fuente eicons no trae el glifo.
