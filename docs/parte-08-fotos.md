# Parte 8 · Fotos y moderación

`src/imagenes/imagenes.php` (lo carga `api/rutas/imagenes.php`, que no tiene rutas propias).

| Función | Qué hace |
|---|---|
| `procesarImagen($contenido)` | Comprueba que es un JPG o PNG de verdad (por sus primeros bytes), lo pone derecho (orientación EXIF), lo reduce a 1600 px de lado como mucho y lo vuelve a guardar como JPEG. Al recodificarlo se pierden los datos EXIF, también la ubicación GPS. Si no vale, lanza `FotoNoValida` con el código del Java. |
| `guardarImagen($nombre, $contenido)` | Lo guarda en `imagenes.directorio` (primero en un temporal, para que nadie vea una foto a medias). |
| `borrarImagen($nombre)` | Lo borra. No falla si ya no existía. |
| `urlImagen($nombre)` | `imagenes.url_base` + nombre (`/imagenes/…jpg`). |

Errores (los del Java): `FOTO_VACIA`, `FORMATO_NO_VALIDO`, `FOTO_ILEGIBLE`, `FOTO_DEMASIADO_PEQUENA` (menos de 200 px de lado) y `FOTO_DEMASIADO_GRANDE` (más de 50 millones de píxeles, o una foto que no cabe en el `memory_limit` de PHP).

Pruebas, sin base de datos: `php pruebas/imagenes/casos.php`.

## La carpeta `imagenes/`

Las fotos se ven, pero **nada se ejecuta**: con Apache, `imagenes/.htaccess` (solo sirve `nombre.jpg`, PHP apagado); con nginx, el bloque `/imagenes/` de `docs/nginx-ejemplo.conf`. Antes de abrir la subida hay que comprobar en el hosting que un `.php` dentro de `imagenes/` da 403 (parte 5).

## Moderación: el admin revisa las fotos a mano

En PHP no hay detección automática de caras ni de desnudos (OpenCV no existe en el hosting). Hasta que el líder decida si se usa un servicio externo, el admin revisa todas las fotos:

1. Varias veces al día durante la subida (6 a 10 de diciembre), en el panel de admin: lista de jerseys (`GET /api/admin/jerseys`), de los más nuevos a los más viejos.
2. Si una foto no vale (no es un jersey, sale una cara reconocible, contenido inapropiado, datos personales…), **Retirar** con un motivo claro (`POST /api/admin/jerseys/{id}/eliminar`). La foto se borra, deja de verse y al autor le llega un correo con el motivo; durante la subida puede presentar otro.
3. Solo se puede retirar en `SUBIDA` y `ESPERA`. Entre la subida y la votación no hay `ESPERA` (las dos fechas son el 10 de diciembre a las 12:00): la última revisión tiene que hacerse antes de esa hora. Si se quiere margen, el admin puede dejar unas horas entre `finSubida` e `inicioVotacion`.
4. Si una cuenta sube fotos inapropiadas a propósito, se desactiva (`PATCH /api/admin/usuarios/{id}/activo`).
