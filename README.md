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
