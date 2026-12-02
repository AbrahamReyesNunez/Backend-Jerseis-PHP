<?php
declare(strict_types=1);

/*
 * Todo lo que este módulo usa de OTRAS partes pasa por aquí, para que cuando lleguen
 * las funciones buenas solo haya que tocar este archivo. La lista de funciones y sus
 * nombres está en api/rutas/jurado.php (los mismos que usa la parte 10).
 *
 * Mientras las de las partes 8, 9 y 14 no existan, se usan las versiones provisionales
 * de abajo (traducidas del mismo Java), para poder probar ya en XAMPP. En cuanto exista
 * la función de verdad, se usa esa sin tocar nada.
 */

// ---------------------------------------------------------------- Núcleo (parte 1)

/** Corta la petición con el error del Java: {"codigo", "mensaje", "campos"}. */
function jdError(int $estado, string $codigo, string $mensaje, ?array $campos = null): never
{
    if ($campos === null) {
        error($estado, $codigo, $mensaje);
    } else {
        error($estado, $codigo, $mensaje, $campos);
    }
    exit; // por si error() no corta la ejecución
}

/** Exige sesión de ADMIN (401 NO_AUTENTICADO / 403 SIN_PERMISO) y devuelve su id. */
function jdExigirAdmin(): int
{
    $yo = exigirRol('ADMIN');
    if (!is_array($yo)) {
        $yo = usuarioActual(); // por si exigirRol() acaba sin devolver el usuario
    }
    return (int) $yo['id'];
}

function jdBd(): PDO
{
    return bd();
}

/** Respuesta JSON con los null incluidos, igual que el Java. Con 204 no hay cuerpo. */
function jdResponder(int $estado, mixed $datos): void
{
    // Con el núcleo, su sinContenido(): si no, el núcleo respondería 200 al acabar la ruta
    if ($estado === 204 && function_exists('sinContenido')) {
        sinContenido();
        return;
    }
    if ($estado !== 204 && function_exists('responder')) {
        responder($estado, $datos);
        return;
    }
    http_response_code($estado);
    if ($estado === 204) {
        return;
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

/** Hora actual en UTC, en el formato de DATETIME. */
function jdAhoraUtc(): string
{
    return gmdate('Y-m-d H:i:s');
}

// ---------------------------------------------------------------- Fotos (parte 8)

/** URL pública de una foto, o null si no hay (la trasera es opcional). JerseyService.url/urlTrasera */
function jdUrlImagen(?string $nombre): ?string
{
    if ($nombre === null) {
        return null;
    }
    if (function_exists('urlImagen')) {
        return urlImagen($nombre);
    }
    // PROVISIONAL: app.imagenes.url-base del Java vale "/imagenes/" por defecto
    return '/imagenes/' . $nombre;
}

// ---------------------------------------------------------------- Fases (parte 9)

/** 403 FASE_INCORRECTA si no estamos en una de las fases indicadas. FaseService.exigir */
function jdExigirFase(string $accion, string ...$permitidas): void
{
    if (function_exists('exigirFase')) {
        exigirFase($accion, ...$permitidas);
        return;
    }
    // PROVISIONAL: traducción directa de FaseService.exigir y FaseService.calcular
    $actual = jdFaseActualProvisional();
    if (!in_array($actual, $permitidas, true)) {
        jdError(403, 'FASE_INCORRECTA', 'No se puede ' . $accion . ' en la fase actual (' . $actual . ')');
    }
}

function jdFaseActualProvisional(): string
{
    $c = jdBd()->query(
        'SELECT inicio_subida, fin_subida, inicio_votacion, fin_votacion, fin_jurado, publicacion_resultados
         FROM configuracion WHERE id = 1'
    )->fetch(PDO::FETCH_ASSOC);

    $orden = ['inicio_subida', 'fin_subida', 'inicio_votacion', 'fin_votacion', 'fin_jurado', 'publicacion_resultados'];
    $utc = new DateTimeZone('UTC');
    $fechas = [];
    foreach ($orden as $campo) {
        if (!$c || $c[$campo] === null) {
            return 'PREPARACION'; // configuración incompleta
        }
        $fechas[$campo] = new DateTimeImmutable($c[$campo], $utc);
    }
    $ahora = new DateTimeImmutable('now', $utc);

    if ($ahora < $fechas['inicio_subida']) return 'PREPARACION';
    if ($ahora < $fechas['fin_subida']) return 'SUBIDA';
    if ($ahora < $fechas['inicio_votacion']) return 'ESPERA';
    if ($ahora < $fechas['fin_votacion']) return 'VOTACION';
    if ($ahora < $fechas['fin_jurado']) return 'DECISION_JURADO';
    if ($ahora < $fechas['publicacion_resultados']) return 'ESPERA_RESULTADOS';
    return 'RESULTADOS';
}

// ---------------------------------------------------------------- Ranking (parte 14)
//
// Cada posición es un array con las claves de PosicionRanking del Java que usa este módulo:
//   ['jerseyId' => int, 'imagenUrl' => string, 'imagenTraseraUrl' => ?string, 'autor' => string, 'puntos' => int]

/**
 * Los jerseys que comparten el primer puesto, con al menos un voto.
 * [] = nadie tiene votos; uno = ganador claro; dos o más = empate que decide el jurado.
 */
function jdEnCabeza(): array
{
    if (function_exists('enCabeza')) {
        return enCabeza();
    }
    // PROVISIONAL: RankingService.calcular + enCabeza. Con un voto por persona (MAX_VOTOS = 1),
    // los puntos son el número de votos válidos (no anulados, a jerseys APROBADO).
    $filas = jdBd()->query(
        "SELECT j.id, j.imagen_nombre, j.imagen_trasera_nombre, u.nombre AS autor,
                COALESCE(SUM(v.puntos), 0) AS puntos
         FROM jerseys j
         JOIN usuarios u ON u.id = j.usuario_id
         LEFT JOIN votos v ON v.jersey_id = j.id AND v.anulado = FALSE
         WHERE j.estado = 'APROBADO'
         GROUP BY j.id, j.imagen_nombre, j.imagen_trasera_nombre, u.nombre
         ORDER BY puntos DESC, j.id ASC"
    )->fetchAll(PDO::FETCH_ASSOC);

    if ($filas === [] || (int) $filas[0]['puntos'] === 0) {
        return [];
    }
    $maximo = (int) $filas[0]['puntos'];
    $primeros = [];
    foreach ($filas as $f) {
        if ((int) $f['puntos'] !== $maximo) {
            break;
        }
        $primeros[] = [
            'jerseyId' => (int) $f['id'],
            'imagenUrl' => jdUrlImagen($f['imagen_nombre']),
            'imagenTraseraUrl' => jdUrlImagen($f['imagen_trasera_nombre']),
            'autor' => $f['autor'],
            'puntos' => (int) $f['puntos'],
        ];
    }
    return $primeros;
}

/**
 * El ganador del voto popular, o null. Con empate en cabeza, el que el admin haya marcado
 * como POPULAR (si está entre los empatados); mientras no lo marque, null.
 */
function jdGanadorPopular(): ?array
{
    if (function_exists('ganadorPopular')) {
        return ganadorPopular();
    }
    // PROVISIONAL: RankingService.ganadorPopular
    $primeros = jdEnCabeza();
    if (count($primeros) <= 1) {
        return $primeros[0] ?? null;
    }
    $st = jdBd()->prepare('SELECT jersey_id FROM ganadores_categoria WHERE categoria = ?');
    $st->execute(['POPULAR']);
    $elegido = $st->fetchColumn();
    if ($elegido === false) {
        return null;
    }
    foreach ($primeros as $p) {
        if ($p['jerseyId'] === (int) $elegido) {
            return $p;
        }
    }
    return null;
}
