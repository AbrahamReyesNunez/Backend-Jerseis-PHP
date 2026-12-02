<?php
/*
 * El router: qué función atiende cada ruta.
 *
 * Cada parte registra SUS rutas en SU archivo api/rutas/<modulo>.php (se cargan todos solos):
 *
 *     ruta('GET', '/api/votos/mios', function (): void {
 *         $yo = usuarioActual();
 *         responder(200, votosMisVotos($yo['id']));
 *     });
 *
 *     // Los {trozos} de la URL llegan a la función como textos, en orden:
 *     ruta('PATCH', '/api/admin/votos/{id}/anular', function (string $id): void {
 *         exigirRol('ADMIN');
 *         $votoId = idDeLaUrl($id);       // 400 PARAMETRO_INVALIDO si no es un número
 *         ...
 *         sinContenido();
 *     });
 *
 * Las rutas son EXACTAMENTE las del Java. Si dos partes registran la misma, el backend no arranca
 * (mejor enterarse en vuestro ordenador que el día del concurso).
 */

declare(strict_types=1);

const METODOS_DE_RUTA = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

function ruta(string $metodo, string $ruta, callable $funcion): void
{
    $metodo = strtoupper($metodo);
    if (!in_array($metodo, METODOS_DE_RUTA, true)) {
        throw new InvalidArgumentException("ruta(): método no válido '$metodo'");
    }
    if (!str_starts_with($ruta, '/api/')) {
        throw new InvalidArgumentException("ruta(): las rutas empiezan por /api/ ('$ruta')");
    }

    // '/api/admin/votos/{id}/anular' → '#^/api/admin/votos/([^/]+)/anular$#D'
    $trozos = preg_split('#(\{[^}/]+\})#', $ruta, -1, PREG_SPLIT_DELIM_CAPTURE);
    $patron = '';
    foreach ($trozos as $i => $trozo) {
        $patron .= $i % 2 === 1 ? '([^/]+)' : preg_quote($trozo, '#');
    }

    $clave = $metodo . ' ' . preg_replace('#\{[^}/]+\}#', '{}', $ruta);
    if (isset(EstadoNucleo::$rutas[$clave])) {
        throw new LogicException("Ruta repetida: $metodo $ruta (¿la registran dos archivos de api/rutas/?)");
    }
    EstadoNucleo::$rutas[$clave] = [
        'metodo' => $metodo,
        'patron' => '#^' . $patron . '$#D',
        'trozosVariables' => intdiv(count($trozos), 2),
        'funcion' => $funcion,
    ];
}

/** Carga api/rutas/*.php (o los archivos que se le digan, para las pruebas). */
function cargarRutas(?array $archivos = null): void
{
    foreach ($archivos ?? glob(RAIZ_BACKEND . '/api/rutas/*.php') ?: [] as $archivo) {
        require_once $archivo;
    }
}

/**
 * Llama a la función de la ruta pedida. Si no hay ninguna (o la hay, pero con otro método):
 * 404 NO_ENCONTRADO. Si encajan varias, gana la que tiene menos {trozos} (la más concreta).
 */
function despachar(string $metodo, string $ruta): void
{
    $elegida = null;
    $valores = [];
    foreach (EstadoNucleo::$rutas as $candidata) {
        if ($candidata['metodo'] !== $metodo || preg_match($candidata['patron'], $ruta, $encontrados) !== 1) {
            continue;
        }
        if ($elegida === null || $candidata['trozosVariables'] < $elegida['trozosVariables']) {
            $elegida = $candidata;
            $valores = array_map('rawurldecode', array_slice($encontrados, 1));
        }
    }
    if ($elegida === null) {
        error(404, 'NO_ENCONTRADO', 'La ruta no existe');
    }
    ($elegida['funcion'])(...$valores);
}
