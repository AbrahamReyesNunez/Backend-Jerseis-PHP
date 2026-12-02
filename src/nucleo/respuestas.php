<?php
/*
 * Respuestas de la API. Una ruta termina llamando a UNA de estas funciones:
 *
 *     responder(200, $datos);       // JSON (arrays, números, textos, null...)
 *     responder(201, $creado);      // lo que en Java es @ResponseStatus(HttpStatus.CREATED)
 *     sinContenido();               // 204 sin cuerpo, el @ResponseStatus(HttpStatus.NO_CONTENT)
 *     redirigir($url);              // 302, como GET /api/auth/verificar
 *
 * Si una ruta termina sin llamar a ninguna, responde 200 sin cuerpo (como un método void en Java).
 * La respuesta no se envía en el momento: se envía al acabar la ruta. Si después salta un error(),
 * se envía el error.
 *
 * OJO con los arrays vacíos: PHP no distingue lista de objeto, y [] sale como lista "[]".
 * Si el front espera un objeto vacío "{}", usad (object) [] o new stdClass().
 */

declare(strict_types=1);

/** Opciones del JSON: ñ y acentos tal cual (como el Java), y "/" sin escapar. */
const OPCIONES_JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;

function responder(int $estado, mixed $datos): void
{
    EstadoNucleo::$respuesta = [
        'estado' => $estado,
        'cuerpo' => json_encode($datos, OPCIONES_JSON | JSON_THROW_ON_ERROR),
        'cabeceras' => ['Content-Type' => 'application/json; charset=utf-8'],
    ];
}

function sinContenido(): void
{
    EstadoNucleo::$respuesta = ['estado' => 204, 'cuerpo' => null, 'cabeceras' => []];
}

function redirigir(string $url, int $estado = 302): void
{
    EstadoNucleo::$respuesta = ['estado' => $estado, 'cuerpo' => null, 'cabeceras' => ['Location' => $url]];
}

/** Respuesta de error (la usa atenderPeticion()): no puede fallar aunque el mensaje traiga basura. */
function responderError(int $estado, array $cuerpo): void
{
    EstadoNucleo::$respuesta = [
        'estado' => $estado,
        'cuerpo' => json_encode($cuerpo, OPCIONES_JSON | JSON_INVALID_UTF8_SUBSTITUTE)
            ?: '{"codigo":"ERROR_INTERNO","mensaje":"Ha ocurrido un error inesperado","campos":null}',
        'cabeceras' => ['Content-Type' => 'application/json; charset=utf-8'],
    ];
}
