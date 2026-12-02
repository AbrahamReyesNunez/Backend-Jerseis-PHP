<?php
declare(strict_types=1);

namespace Ranking;

/** Cuántos votos da cada usuario y, a la vez, la puntuación más alta (VotoService.MAX_VOTOS). */
const MAX_VOTOS = 1;

/** Convierte el {id} de la URL en número. Si no lo es (o no cabe): 400 PARAMETRO_INVALIDO, como el Java. */
function idDeLaUrl(string $valor): int
{
    // filter_var no admite ceros a la izquierda y Long.parseLong sí
    $id = filter_var(preg_replace('/^([+-]?)0+(?=\d)/', '$1', $valor), FILTER_VALIDATE_INT);
    if ($id === false) {
        error(400, 'PARAMETRO_INVALIDO', "El valor de 'id' no es válido");
    }
    return $id;
}

/** DATETIME de la BD (siempre en UTC) → "2026-12-10T11:00:00Z". */
function fechaIso(?string $fecha): ?string
{
    return $fecha === null
        ? null
        : (new \DateTimeImmutable($fecha, new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
}

/** Lo que va después del commit en el Java (p. ej. el correo): si falla, se apunta y se sigue. */
function sinFallar(string $accion, callable $tarea): void
{
    try {
        $tarea();
    } catch (\Throwable $e) {
        error_log("No se pudo $accion: " . $e->getMessage());
    }
}

/** 204 sin cuerpo (las rutas que en el Java son void con @ResponseStatus(NO_CONTENT)). */
function sinContenido(): void
{
    // Con el núcleo, su sinContenido(): si no, el núcleo respondería 200 al acabar la ruta
    if (function_exists('sinContenido')) {
        \sinContenido();
        return;
    }
    http_response_code(204);
}
