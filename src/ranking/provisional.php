<?php
declare(strict_types=1);

/*
 * PROVISIONAL (parte 14): funciones de otras partes que todavía no están en main.
 * Cada una se define SOLO si nadie la ha definido antes, así que la buena tiene prioridad
 * en cuanto se cargue antes que este archivo. Cuando lleguen, se borra este archivo
 * (y su require en api/rutas/ranking.php). Si la otra parte elige otro nombre, se cambia la llamada.
 */

if (!function_exists('enviarVotoAnulado')) {
    /** Parte 6 (CorreoService.enviarVotoAnulado). Provisional: no envía nada, solo lo apunta. */
    function enviarVotoAnulado(string $email, string $nombre, int $puntos, string $motivo): void
    {
        error_log("[provisional] correo de voto anulado a $email ($puntos punto/s): $motivo");
    }
}

if (!function_exists('urlImagen')) {
    /** Parte 8 (JerseyService.url): URL pública de una foto a partir de su nombre de archivo. */
    function urlImagen(string $nombre): string
    {
        return '/imagenes/' . $nombre;
    }
}
