<?php
declare(strict_types=1);

namespace Moderacion;

/** Convierte el {id} de la URL en número. Si no lo es (o no cabe): 400 PARAMETRO_INVALIDO, como el Java. */
function idDeLaUrl(string $valor): int
{
    // filter_var no admite ceros a la izquierda y Java sí
    $id = filter_var(preg_replace('/^([+-]?)0+(?=\d)/', '$1', $valor), FILTER_VALIDATE_INT);
    if ($id === false) {
        error(400, 'PARAMETRO_INVALIDO', "El valor de 'id' no es válido");
    }
    return $id;
}

/** Un parámetro de ?nombre=valor, o null si no viene (o viene como lista: ?nombre[]=...). */
function parametro(string $nombre): ?string
{
    $valor = $_GET[$nombre] ?? null;
    return is_string($valor) ? mb_scrub($valor, 'UTF-8') : null;
}

/** DATETIME de la BD (siempre en UTC) → "2026-12-10T11:00:00Z". */
function fechaIso(?string $fecha): ?string
{
    return $fecha === null
        ? null
        : (new \DateTimeImmutable($fecha, new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
}

function datosInvalidos(string $campo, string $mensaje): never
{
    error(400, 'DATOS_INVALIDOS', 'Revisa los datos enviados', [$campo => $mensaje]);
}

function jsonInvalido(): never
{
    error(400, 'JSON_INVALIDO', 'El cuerpo de la petición no es un JSON válido');
}
