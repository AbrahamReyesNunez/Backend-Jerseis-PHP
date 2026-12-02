<?php
/**
 * PROVISIONAL (parte 9) · BORRAR ANTES DE FUSIONAR: urlImagen() de la parte 8, que todavía no está
 * en main. Todo lo demás (error(), bd(), config(), usuarioActualOpcional()...) ya lo da el núcleo.
 *
 * Se define SOLO si nadie la ha definido antes. Y este archivo no se carga al principio, sino dentro de
 * Fase\listarParaVotar(), la única que la usa (como hace la parte 12 con su provisional): cuando se
 * carga, todos los módulos ya están cargados, así que la buena siempre tiene prioridad y esta nunca
 * puede provocar un "Cannot redeclare" en la de la parte 8.
 *
 * Cuando la parte 8 esté en main, se borra este archivo y su require_once en src/fase/galeria.php.
 */

declare(strict_types=1);

if (!function_exists('urlImagen')) {
    /**
     * Parte 8 (JerseyService.url): la URL pública de una foto. Con el ajuste del núcleo
     * 'imagenes.url_base' (config.ejemplo.php), que acaba en "/" como AppProperties del Java.
     */
    function urlImagen(string $nombre): string
    {
        $base = (string) config('imagenes.url_base', '/imagenes/');
        return (str_ends_with($base, '/') ? $base : $base . '/') . $nombre;
    }
}
