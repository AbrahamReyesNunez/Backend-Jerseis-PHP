# Parte 2 · Base de datos

| Archivo | Qué es |
|---|---|
| `sql/esquema.sql` | Todas las tablas: las 6 del Java tal como quedan tras la V13, más `correos_pendientes` (parte 13) y `limites_peticiones` (parte 11). |
| `sql/datos-prueba.sql` | Datos para probar en XAMPP. **Nunca en el hosting.** |
| `sql/crear-admin.php` | Crea el primer ADMIN desde `config.php`, como `AdminInicial.java`. |
| `sql/cambios/NNN_*.sql` | Cambios posteriores. Solo los crea la parte 2: pedidle la columna que os falte. |
| `pruebas/bd/casos.php` | Las pruebas de las tablas, de `crear-admin.php` y de los datos de prueba. |

La conexión (`bd()`, `enTransaccion()`) y las fechas (`fechaBd()`, `fechaIso()`) son del núcleo (parte 1).

## En vuestro ordenador (XAMPP)

1. En phpMyAdmin, cread la base de datos `jerseys` con el cotejamiento `utf8mb4_bin`.
2. Importad `sql/esquema.sql` y después `sql/datos-prueba.sql`.

Usuarios de prueba: `admin@jerseys.local` / `admin12345`; el resto, `prueba1234`. Al principio de `datos-prueba.sql` está qué hay y para qué parte sirve: un empate en cabeza, un voto anulado, cuentas sospechosas, una cuenta borrada, una sin verificar, una desactivada... Al final hay bloques para pasar el concurso a `SUBIDA`, `DECISION_JURADO` o `RESULTADOS`.

Para volver a empezar: borrad la base de datos, cread otra y repetid el paso 2.

Pruebas (con MySQL encendido; usan su propia base de datos, no tocan la vuestra):

```powershell
php pruebas/bd/casos.php
```

## En el hosting (MySQL 8.4)

1. En phpMyAdmin, importad **solo** `sql/esquema.sql`, una vez, en la base de datos vacía.
2. El admin: en vuestro ordenador, copiad `config.php` a otro archivo fuera del repositorio y poned en su sección `admin` el email y la contraseña del admin real. Después:
   ```powershell
   $env:CONFIG_JERSEYS = 'C:\ruta\a\config-admin-real.php'
   php sql/crear-admin.php --sql
   Remove-Item Env:CONFIG_JERSEYS
   ```
   Pegad lo que escribe en la pestaña SQL de phpMyAdmin: solo inserta el admin si no hay ninguno. Lleva el hash de la contraseña: no lo peguéis en ningún otro sitio, y borrad ese archivo al acabar.
3. Después, cada `sql/cambios/NNN_*.sql` en orden, una sola vez.

## Diferencias con el PostgreSQL del Java

- **Cotejamiento `utf8mb4_bin`** en todas las tablas: compara byte a byte, como PostgreSQL. Con uno `_ci`, MySQL tomaría `jose@`, `josé@` y `JOSE@` por el mismo email. Además, el de MySQL 8 (`utf8mb4_0900_ai_ci`) no existe en el MariaDB de XAMPP.
- **`DATETIME` en UTC** en lugar de `TIMESTAMPTZ`.
- **BOOLEAN es `TINYINT(1)`**: sale como `0`/`1`.
- **Votos sin índices parciales.** En el Java (V9), «un voto válido por persona» y «no dos votos válidos al mismo jersey» son índices únicos con `WHERE anulado = FALSE`. MySQL no los tiene: las columnas calculadas `jersey_valido` y `puntos_validos` valen `NULL` en los votos anulados, y los índices únicos van sobre ellas.
- **Dos tablas nuevas**, porque PHP no guarda nada en memoria entre peticiones ni puede tener un script mandando correos media hora: `limites_peticiones` (la de la parte 11, tal cual) y `correos_pendientes` (la cola de la parte 13).

## Reglas para todas las partes

- **Fechas**: al guardar, `fechaBd($fecha)`; al devolver JSON, `fechaIso($fila['fecha'])`. En SQL escrito a mano, `UTC_TIMESTAMP()`, no `NOW()`.
- **Booleanos**: en el JSON van como `(bool) $fila['activo']`. Si no, el front recibe `1` en vez de `true`.
- **Votos**: `jersey_valido` y `puntos_validos` los calcula MySQL. No los pongáis nunca en un `INSERT` ni en un `UPDATE` (da error).
- **Doble clic al votar**: el índice único rechaza el segundo voto y el núcleo responde `409 CONFLICTO`, como el Java.
- **Un voto anulado no impide votar otra vez al mismo jersey en la BD**: esa regla es de `VotoService` (parte 12).
- **Un jersey por persona** (`MAX_JERSEYS_POR_USUARIO` del Java): tampoco está en la BD. Lo comprueba la parte 7 con la fila del usuario bloqueada.
- **Textos**: MySQL da error si un texto no cabe en su columna (no lo recorta). `user_agent` se recorta a 300 caracteres con `mb_substr`.

## `correos_pendientes` (parte 13)

Una fila por correo de los avisos a todos («empieza la votación», «se cierra» y «ganadores»):

- `tipo`: `VOTACION_ABIERTA`, `VOTACION_CERRADA` o `RESULTADOS`.
- `usuario_id`: a quién va.
- `para`, `asunto`, `texto`, `html`: el mensaje ya preparado, con las mismas claves que `mensajeCorreo()` de la parte 6.
- `creado_en`, `enviado_en` (NULL = pendiente), `intentos`, `ultimo_error`.
- `reservado_hasta`: para que dos ejecuciones del cron a la vez no manden el mismo correo.
