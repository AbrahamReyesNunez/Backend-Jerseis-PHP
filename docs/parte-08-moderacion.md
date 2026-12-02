# Parte 8 · Revisión manual de fotografías

## Alcance

El backend PHP no incorpora detección automática de caras ni de contenido inapropiado. La decisión de migración es que el administrador revise las fotografías manualmente; no se añade una API externa ni una dependencia nueva al backend.

## Cuándo revisar

La retirada de jerseys por administración está permitida durante las fases `SUBIDA` y `ESPERA`, igual que en el backend Java. La revisión debe hacerse antes de que empiece la votación, y repetirse durante `ESPERA` si hace falta.

## Procedimiento para el administrador

1. Acceder a la aplicación con una cuenta `ADMIN`.
2. Abrir la lista de jerseys desde la pantalla de administración (API: `GET /api/admin/jerseys`).
3. Revisar la fotografía delantera (`imagenUrl`) y, cuando exista, la trasera (`imagenTraseraUrl`). Comprobar que corresponden al jersey y que cumplen las bases del concurso.
4. Si hay que retirar un jersey, utilizar la acción de eliminar de la pantalla de administración (API: `POST /api/admin/jerseys/{id}/eliminar`) e indicar un motivo claro y respetuoso.
5. Confirmar que el jersey aparece como `ELIMINADO`, que sus URL de imagen dejan de mostrarse y que se ha enviado el aviso al autor.

La Parte 10 actualiza el estado del jersey, borra las dos imágenes almacenadas y notifica al autor. Si el almacenamiento devuelve un error al borrar, queda registrado en el log del servidor para que se pueda investigar.

## Seguridad y despliegue

- La carpeta `imagenes/` debe ser la carpeta pública configurada en `imagenes.directorio` y `imagenes.url_base`.
- En Apache se despliega junto a ella el archivo `imagenes/.htaccess` de este repositorio. Antes de abrir las subidas, comprobar que un `.jpg` se ve y que `.php`, `.phtml`, `.php5` y `.phar` responden `403`.
- En nginx, `.htaccess` no se aplica: el hosting debe configurar el bloqueo equivalente en el servidor (ver la configuración de nginx del despliegue).
- No subir fotografías de concursantes al repositorio Git. Hacer copia de seguridad de `imagenes/` por FTP junto con la copia diaria de la base de datos.
- La configuración de Cloudflare debe limitar la caché de `/imagenes/` a cinco minutos para que las fotos retiradas dejen de verse pronto.
