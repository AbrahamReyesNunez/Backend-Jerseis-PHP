# Parte 9 · Fases del concurso y galería

Rutas: `GET /api/fase`, `GET /api/admin/configuracion`, `PUT /api/admin/configuracion` y `GET /api/jerseys` (galería). Además da `faseActual()` y `exigirFase()`, que usan las partes 7, 10, 12, 13, 14 y 15.

Java de referencia: `fase/FaseService`, `Fase`, `Configuracion`, `FaseController`, `FaseDtos`, `jersey/JerseyService` (listarParaVotar), `JerseyController` (listar), `admin/AdminController` (configuración), y sus tests (`FaseServiceTest` y `FlujoCompletoTest`).

## Archivos

| Archivo | Qué hace |
|---|---|
| `src/fase/fase.php` | Un solo `require` para todo el módulo (después del núcleo). Define `faseActual()`, `exigirFase()` y `calcularFase()` |
| `src/fase/calculo.php` | Cálculo de la fase y respuesta de `GET /api/fase` |
| `src/fase/configuracion.php` | Leer y validar las 6 fechas del `PUT`, guardarlas y reiniciar los avisos |
| `src/fase/galeria.php` | La galería y el barajado (copia exacta de `java.util.Random` y `Collections.shuffle`) |
| `src/fase/provisional.php` | `urlImagen()` provisional, hasta que la parte 8 esté en `main`. Lo demás ya lo da el núcleo |
| `api/rutas/fase.php` | Las 4 rutas |
| `pruebas/fase/casos.php` | Las pruebas (43 casos) |
| `pruebas/fase/servidor.php` | El backend de verdad (núcleo de la parte 1) con solo las rutas de la parte 9, para probarlas por HTTP. Solo funciona con `php -S` |

Del núcleo (parte 1, ya en `main`) uso: `ruta()`, `responder()`, `cuerpoJson()`, `exigirRol()`, `usuarioActualOpcional()`, `bd()`, `error()`, `jsonInvalido()`, `datosInvalidos()`, `ahora()`, `fechaIso()` y `fechaBd()`.

**La provisional no se carga al principio.** La carga `Fase\listarParaVotar()`, la única que usa `urlImagen()`, igual que hace la parte 12 con la suya. Así, cuando se carga, todos los módulos ya están cargados: la `urlImagen()` de la parte 8 siempre gana, y la provisional nunca puede provocar un *Cannot redeclare*. Al borrarla, se borra también su `require_once` en `src/fase/galeria.php`.

## Funciones para las demás partes

En las rutas no hace falta ningún `require`: el núcleo carga todos los archivos de `api/rutas/` (también el mío, que carga `src/fase/fase.php`) antes de atender la petición. Un script que no carga las rutas, como el cron de la parte 13, sí lo necesita:

```php
require_once RAIZ_BACKEND . '/src/fase/fase.php';   // después de src/nucleo/arranque.php

faseActual(): string                                       // 'SUBIDA', 'VOTACION'...
exigirFase(string $accion, string ...$permitidas): string  // 403 si no toca; si toca, devuelve la fase
calcularFase(array $configuracion, DateTimeImmutable $ahora): string   // para la parte 13
```

Las fases, en orden: `PREPARACION`, `SUBIDA`, `ESPERA`, `VOTACION`, `DECISION_JURADO`, `ESPERA_RESULTADOS`, `RESULTADOS`. Cada fecha es el primer instante de su fase (a las 12:00:00 ya es la nueva). Si falta alguna de las 6 fechas, la fase es `PREPARACION`. La hora es siempre la del servidor, en UTC.

`exigirFase()` responde `403 {"codigo": "FASE_INCORRECTA", "mensaje": "No se puede <accion> en la fase actual (<FASE>)", "campos": null}`. Para que el mensaje sea el del Java, cada parte tiene que pasar **este texto exacto** (las partes 7, 10, 12, 14 y 15 ya lo hacen así en sus ramas):

| Parte | Llamada |
|---|---|
| 7 | `exigirFase('subir jerseys', 'SUBIDA')` |
| 9 | `exigirFase('ver los jerseys a votar', 'VOTACION', 'DECISION_JURADO', 'ESPERA_RESULTADOS', 'RESULTADOS')` |
| 10 | `exigirFase('eliminar jerseys', 'SUBIDA', 'ESPERA')` |
| 12 | `exigirFase('votar', 'VOTACION')`, y `faseActual()` en los votos pendientes y al borrar la cuenta |
| 14 | `exigirFase('anular votos', 'VOTACION')` |
| 15 | `exigirFase('elegir ganadores', 'DECISION_JURADO')` (ver candidatos y marcar), `exigirFase('cambiar los ganadores', 'DECISION_JURADO')` (quitar), `exigirFase('ver los resultados', 'RESULTADOS')` |

**Parte 13:** el Java lee la fila de `configuracion` bloqueada (`FOR UPDATE`) y calcula la fase con esa misma fila. En PHP, igual: `calcularFase($filaBloqueada, ahora())` (`ahora()` es la del núcleo). La fila tiene que traer las 6 columnas de fechas (`inicio_subida`, `fin_subida`, `inicio_votacion`, `fin_votacion`, `fin_jurado`, `publicacion_resultados`).

## Rutas

### `GET /api/fase` (pública) y `GET /api/admin/configuracion` (solo ADMIN)

Las dos responden lo mismo, `200`, con los campos en este orden y las fechas sin poner como `null`:

```json
{"fase": "SUBIDA", "ahora": "2026-12-06T11:05:00Z",
 "inicioSubida": "2026-12-06T11:00:00Z", "finSubida": "2026-12-10T11:00:00Z",
 "inicioVotacion": "2026-12-10T11:00:00Z", "finVotacion": "2026-12-13T11:00:00Z",
 "finJurado": "2026-12-14T11:00:00Z", "publicacionResultados": "2026-12-16T11:00:00Z"}
```

La de admin: sin token, `401 NO_AUTENTICADO`; con un usuario que no es admin, `403 SIN_PERMISO` (los da el núcleo antes de llegar a la ruta, y otra vez `exigirRol()`). Si falta la fila `id = 1` de `configuracion`, las dos dan `500 ERROR_INTERNO`, como el Java.

### `PUT /api/admin/configuracion` (solo ADMIN)

Cuerpo con las 6 fechas en UTC (las 12:00 de España en diciembre son las `11:00Z`):

```json
{"inicioSubida": "2026-12-06T11:00:00Z", "finSubida": "2026-12-10T11:00:00Z",
 "inicioVotacion": "2026-12-10T11:00:00Z", "finVotacion": "2026-12-13T11:00:00Z",
 "finJurado": "2026-12-14T11:00:00Z", "publicacionResultados": "2026-12-16T11:00:00Z"}
```

Pasos, en el orden del Java:

| # | Comprobación | Si falla |
|---|---|---|
| 1 | Token y rol | `401 NO_AUTENTICADO` / `403 SIN_PERMISO` |
| 2 | El cuerpo es un objeto JSON y cada fecha se puede leer | `400 JSON_INVALIDO` "El cuerpo de la petición no es un JSON válido" |
| 3 | Están las 6 fechas (ni `null` ni `""`) | `400 DATOS_INVALIDOS` "Revisa los datos enviados", con `campos`: `{"finJurado": "no debe ser nulo"}` (todas las que falten) |
| 4 | Orden: inicio subida < fin subida <= inicio votación < fin votación < fin jurado <= publicación | `400 FECHAS_INCORRECTAS` "Las fechas deben ir en orden: inicio subida < fin subida <= inicio votación < fin votación < fin jurado <= publicación de resultados". No se guarda nada |
| 5 | Se guardan las fechas y se reinician los avisos | — |

Responde `200` con lo mismo que `GET /api/fase`, ya con la fase nueva.

**Avisos (para la parte 13):** si una fecha queda en el futuro, su aviso vuelve a `NULL` para que se pueda mandar otra vez (por ejemplo, si el admin abrió la votación por error y luego la retrasó): `inicio_votacion` → `aviso_votacion_enviado_en`, `fin_votacion` → `aviso_fin_votacion_enviado_en`, `publicacion_resultados` → `aviso_resultados_enviado_en`.

**Fechas que se aceptan** (las mismas que Jackson en el Java): con `Z` o con desfase (`"2026-12-06T12:00:00+01:00"` se guarda como las 11:00 UTC); sin segundos (`"2026-12-06T11:00Z"`); con decimales (se cortan); y un número, o un número entre comillas, como segundos desde 1970. Sin zona (`"2026-12-06T11:00:00"`), sin hora o con un día que no existe: `400 JSON_INVALIDO`.

### `GET /api/jerseys` (galería, pública)

- Sin cabecera `Authorization`, o con ella. Un token malo (caducado, falso, de una cuenta bloqueada o de antes de cambiar la contraseña) no da 401: se trata como si no hubiera sesión, igual que el `FiltroJwt` del Java. Lo hace `usuarioActualOpcional()` del núcleo.
- Solo desde `VOTACION` hasta el final. Antes: `403 FASE_INCORRECTA` "No se puede ver los jerseys a votar en la fase actual (SUBIDA)", también sin sesión.
- Responde `200` con los jerseys `APROBADO`, anónimos (nunca el autor):

```json
[{"id": 7, "imagenUrl": "/imagenes/1f0c….jpg", "imagenTraseraUrl": null, "esPropio": false}]
```

- `esPropio` es `true` solo en los del usuario con sesión. Sin sesión, siempre `false`.
- **Orden:** cada usuario ve siempre el mismo orden, distinto al de los demás, para que ningún jersey salga beneficiado por aparecer siempre el primero. Sin sesión, al azar en cada petición. Es **el mismo orden que daba el Java**: `galeria.php` copia `java.util.Random` y `Collections.shuffle` (comprobado contra el Java con 5 semillas y listas de 0 a 10 jerseys).

## Diferencias con el Java

| Qué | Java | PHP | Por qué |
|---|---|---|---|
| Decimales de segundo | Guarda microsegundos; `ahora` sale con decimales | Todo al segundo; `ahora` sin decimales | La BD guarda `DATETIME`. El front lee las dos igual con `new Date()` |
| Empate en la fecha de subida, al barajar | Sin orden fijo | Se desempata por `id` | Para que el orden de cada usuario sea siempre el mismo |

## Casos a probar

Automáticos: `php pruebas/fase/casos.php`. Usan el núcleo de verdad con una configuración temporal (variable `CONFIG_JERSEYS`, como las pruebas del núcleo): no tocan vuestro `config.php`.
- **Parte A:** no necesita base de datos.
- **Parte B:** necesita MySQL o MariaDB (XAMPP). Crea y borra ella sola la base de datos `jerseys_pruebas_parte09`, con las tablas de `sql/esquema.sql` (parte 2). Mientras ese archivo no esté en `main`, usa unas mínimas con las mismas columnas.
- **Parte C:** con esa misma base de datos, arranca `pruebas/fase/servidor.php` (el backend de verdad) en el puerto 8009 y llama a las rutas por HTTP, con tokens de verdad. Necesita `vendor/` (`composer install`); si no está, se salta.

| # | Caso | Esperado | Resultado |
|---|---|---|---|
| A1 | Calendario real (FaseServiceTest): 6 dic 11:59 / 12:00, 10 dic 11:59 / 12:00, 13 dic 11:59 / 12:00, 14 dic 12:00, 16 dic 11:59 / 12:00 | PREPARACION / SUBIDA, SUBIDA / VOTACION (sin ESPERA), VOTACION / DECISION_JURADO, ESPERA_RESULTADOS, ESPERA_RESULTADOS / RESULTADOS | Pendiente |
| A2 | 12:00 de España del 6 y del 16 dic | `11:00Z` | Pendiente |
| A3 | Sin ninguna fecha, o sin una | PREPARACION | Pendiente |
| A4 | Un minuto antes y después de cada una de las 6 fechas (con ESPERA) | La fase de antes y la de después | Pendiente |
| A5 | Fin jurado = publicación | De DECISION_JURADO a RESULTADOS sin ESPERA_RESULTADOS | Pendiente |
| A6 | Fechas con `Z` | Igual, en UTC | Pendiente |
| A7 | Con desfase (`+01:00`, `-05:30`, `+01`, cambio de día) | Pasadas a UTC | Pendiente |
| A8 | Sin segundos, con decimales, en minúsculas, con espacios | Se leen | Pendiente |
| A9 | Número o número entre comillas | Segundos desde 1970 | Pendiente |
| A10 | Falta `finJurado`, va a `null` o a `""` | `400 DATOS_INVALIDOS`, `campos.finJurado` | Pendiente |
| A11 | Cuerpo `{}` | `400 DATOS_INVALIDOS` con las 6 | Pendiente |
| A12 | `"mañana"`, sin hora, sin zona, con espacio en vez de `T`, 30 de febrero, 24:00, minuto 60, desfase +19:00, `true`, lista, objeto, número enorme | `400 JSON_INVALIDO` | Pendiente |
| A13 | Una ilegible y otra que falta | `400 JSON_INVALIDO` (como Jackson) | Pendiente |
| A14 | Calendario real | Orden correcto | Pendiente |
| A15 | Fin jurado antes que fin votación (FlujoCompletoTest) | `400 FECHAS_INCORRECTAS` con el mensaje exacto | Pendiente |
| A16 | Bordes del orden (7 combinaciones) | `<` y `<=` como el Java | Pendiente |
| A17 | Barajar con las semillas 1, 2, 7, 42 y 123456789 | El mismo orden que el Java | Pendiente |
| A18 | `new Random(42).nextInt(10)` y `nextInt(16)` | 0 y 11, como el Java | Pendiente |
| A19 | Barajar 50 al azar | No pierde ni repite | Pendiente |
| B1 | `estado()` sin fechas | PREPARACION, 6 `null`, campos en orden, `ahora` en ISO | Pendiente |
| B2 | Cambiar las fechas para cada una de las 7 fases | Responde la fase nueva; quedan guardadas | Pendiente |
| B3 | `exigirFase()` en SUBIDA | Devuelve `SUBIDA`; votar da `403 FASE_INCORRECTA` "No se puede votar en la fase actual (SUBIDA)" | Pendiente |
| B4 | Fechas desordenadas | `400` y la BD igual que antes | Pendiente |
| B5 | Avisos marcados y las 3 fechas al futuro | Los 3 avisos a `NULL` | Pendiente |
| B6 | Avisos marcados y todo en el pasado | Se mantienen | Pendiente |
| B7 | Avisos marcados y pasar a VOTACION | Se mantiene el de la votación; los otros 2 a `NULL` | Pendiente |
| B8 | Galería en PREPARACION, SUBIDA y ESPERA, con y sin sesión | `403 FASE_INCORRECTA` | Pendiente |
| B9 | Galería en VOTACION con sesión (Ana con 2 fotos, Beto con uno retirado y otro nuevo, Carla con 1) | 3 jerseys, el retirado no sale, uno propio, una trasera, URLs bien | Pendiente |
| B10 | Sin sesión | Los 3, ninguno propio | Pendiente |
| B11 | Admin | Los 3, ninguno propio | Pendiente |
| B12 | Orden de Ana y del admin, y Ana dos veces | El del Java, y siempre el mismo | Pendiente |
| B13 | DECISION_JURADO, ESPERA_RESULTADOS y RESULTADOS | Se sigue viendo | Pendiente |
| B14 | Sin jerseys aprobados | `[]` | Pendiente |
| B15 | Sin la fila de `configuracion` | Fallo interno (500) | Pendiente |
| C1 | `GET /api/fase` sin token, con uno que no es un JWT y con uno caducado | `200`, la fase y los campos en orden | Pendiente |
| C2 | `GET /api/admin/configuracion` sin token, con uno que no es un JWT, caducado, de una cuenta desactivada, de Ana y del admin | `401 NO_AUTENTICADO` (×4), `403 SIN_PERMISO`, `200` igual que `GET /api/fase` | Pendiente |
| C3 | `PUT` sin token o de Ana, con cuerpo roto o bueno | `401` / `403` sin mirar el cuerpo; la BD no cambia | Pendiente |
| C4 | `PUT` del admin: `{roto`, `[]`, `{}`, una fecha `"mañana"`, fechas desordenadas | `400 JSON_INVALIDO` (×2), `DATOS_INVALIDOS` con las 6, `JSON_INVALIDO`, `FECHAS_INCORRECTAS`; la BD no cambia | Pendiente |
| C5 | `PUT` del admin correcto, con milisegundos como `toISOString()` | `200`, fase nueva, fechas sin milisegundos; `GET /api/fase` da lo mismo | Pendiente |
| C6 | `GET /api/jerseys` en SUBIDA, sin token, de Ana y con token malo | `403 FASE_INCORRECTA` | Pendiente |
| C7 | `GET /api/jerseys` en VOTACION, de Ana y sin token | El orden del Java, el suyo como propio; sin sesión, ninguno | Pendiente |
| C8 | `GET /api/jerseys` en VOTACION con un token que no es un JWT, caducado de Ana, de un usuario que no existe, de una cuenta desactivada o de antes de cambiar la contraseña | `200` como sin sesión (no `401`), ninguno propio | Pendiente |
| C9 | `GET /api/jerseys/mios` y `POST /api/jerseys` sin token | Siguen dando `401` (solo la galería es pública) | Pendiente |

A mano, cuando estén en `main` el esquema (parte 2) y las partes 4 (login), 7 y 8:

| # | Caso | Esperado | Resultado |
|---|---|---|---|
| D1 | C1 a C9 con Postman o `curl` contra el backend entero (`php -S localhost:8080 api/index.php`), con la BD de `sql/esquema.sql`, un token del login y sin `provisional.php` | Lo mismo que en la parte C | Pendiente |
| D2 | Con `sql/datos-prueba.sql` (parte 2; el concurso queda en VOTACION): `GET /api/jerseys` sin sesión, como el admin (id 1) y como Ana (id 2) | 7 jerseys (no sale el 6, retirado). Admin: `[4, 1, 7, 2, 3, 8, 5]`. Ana: `[3, 2, 4, 5, 8, 1, 7]`, con el 1 y el 2 como propios. Sin sesión: los 7 al azar, ninguno propio. (Orden sacado ejecutando el Java) | Pendiente |
| D3 | Con `sql/datos-prueba.sql`: `PUT /api/admin/configuracion` con las fechas de sus bloques de SUBIDA, DECISION_JURADO y RESULTADOS | `200` con esa fase; sus fechas cumplen el orden | Pendiente |
| D4 | En el hosting: `GET /api/fase` un minuto antes y después de cada cambio, con fechas de prueba | La fase correcta | Pendiente |
| D5 | Ensayo con el front del 5 dic (oleada A, `docs/DESPLIEGUE.md` de la parte 5): pantalla según la fase, calendario del admin y galería | Igual que con el Java. Al acabar, las fechas reales del concurso | Pendiente |

## Pendiente de otras partes

- **Parte 1:** hecho, ya está en `main` y lo uso. La galería usa su `usuarioActualOpcional()`.
- **Parte 2:** hecha en la rama `PolancoParte2`, falta fusionarla. Su `sql/esquema.sql` coincide con lo que uso:
  - `configuracion`: una sola fila `id = 1` y estas columnas `DATETIME` en UTC, todas `NULL` al principio: `inicio_subida`, `fin_subida`, `inicio_votacion`, `fin_votacion`, `fin_jurado`, `publicacion_resultados`, `aviso_votacion_enviado_en`, `aviso_fin_votacion_enviado_en` y `aviso_resultados_enviado_en`.
  - `jerseys`: `id`, `usuario_id`, `imagen_nombre`, `imagen_trasera_nombre`, `estado` y `fecha_subida`.

  En cuanto el esquema esté en `main`, mis pruebas lo usan solas.
- **Parte 7:** acordado. `GET /api/jerseys` está en `api/rutas/fase.php`; `POST /api/jerseys` y `GET /api/jerseys/mios` son suyas (así lo pone también `api/rutas/jerseys.php` de la rama `carlos-parte-07`).
- **Parte 8:** `urlImagen(string $nombre): string`. La provisional usa el ajuste `imagenes.url_base` de `config.ejemplo.php` (por defecto `/imagenes/`), y da lo mismo que las provisionales de las partes 7, 10, 12 y 14.
- **Parte 12:** su `src/votos/provisional.php` también define `faseActual()` y `exigirFase()` si no existen. No choca con las mías: la carga dentro de cada ruta, cuando `src/fase/fase.php` ya está cargado, así que se usan las mías.
- **Parte 13:** el cron de los avisos tiene que cargar `src/fase/fase.php` (ver arriba) y usar `calcularFase()` con la fila bloqueada.
- **Parte 15:** usa mi `exigirFase()` cuando existe (su `jdExigirFase()`), con los textos de la tabla de arriba.
- **Parte 5:** `GET /api/fase` es lo que se mira después de cada subida al hosting, y mis 4 rutas van en el ensayo con el front del 5 de diciembre (caso D5).
