<?php
declare(strict_types=1);

namespace Fase;

use DateTimeImmutable;
use PDO;

// Traducción de FaseDtos.CambiarFechasRequest, FaseService.cambiarFechas()
// y Configuracion.reiniciarAvisosPendientes() (PUT /api/admin/configuracion)
// Del núcleo: jsonInvalido(), datosInvalidos() y error() (src/nucleo/errores.php), ahora() y fechaBd().

const MENSAJE_ORDEN = 'Las fechas deben ir en orden: inicio subida < fin subida <= inicio votación '
    . '< fin votación < fin jurado <= publicación de resultados';

/** Fecha ISO-8601 con zona: "2026-12-06T11:00:00Z", "2026-12-06T12:00+01:00", "...T11:00:00.5Z". */
const PATRON_ISO = '/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2})(?:\.\d{1,9})?)?'
    . '(Z|[+-]\d{2}(?::\d{2}(?::\d{2})?)?)$/iD';

/** Instant.MAX de Java, en segundos: más allá, Jackson no puede leer la fecha. */
const MAX_SEGUNDOS_INSTANT = 31556889864403199;

/**
 * Lee las 6 fechas del cuerpo, como hace el Java (Jackson y después @NotNull):
 *  - una fecha que no se puede leer (texto raro, sin zona, true, {}...) → 400 JSON_INVALIDO
 *  - después, las que faltan, son null o son "" → 400 DATOS_INVALIDOS, con todas en "campos"
 * Devuelve las fechas en UTC y sin decimales (la BD guarda DATETIME al segundo).
 */
function leerFechas(array $cuerpo): array
{
    $fechas = [];
    $faltan = [];
    foreach (array_keys(FECHAS) as $campo) {
        $fechas[$campo] = leerFecha($cuerpo[$campo] ?? null);
        if ($fechas[$campo] === null) {
            $faltan[$campo] = 'no debe ser nulo';
        }
    }
    if ($faltan !== []) {
        \datosInvalidos($faltan);
    }
    return $fechas;
}

/** Una fecha del JSON. null si no viene (o viene vacía). Si no se puede leer: 400 JSON_INVALIDO. */
function leerFecha(mixed $valor): ?DateTimeImmutable
{
    if ($valor === null) {
        return null;
    }
    // Jackson también acepta un número: segundos desde 1970 (en UTC)
    if (is_int($valor) || is_float($valor)) {
        return desde1970($valor);
    }
    if (!is_string($valor)) {
        jsonInvalido();
    }
    $texto = trim($valor, "\x00..\x20"); // el trim() de Java
    if ($texto === '') {
        return null; // Jackson convierte "" en null, y luego @NotNull da DATOS_INVALIDOS
    }
    if (preg_match('/^-?\d+(\.\d+)?$/D', $texto)) { // el número entre comillas también vale
        return desde1970((float) $texto);
    }
    if (!preg_match(PATRON_ISO, $texto, $p)) {
        jsonInvalido();
    }
    [, $anio, $mes, $dia, $hora, $minuto, $segundo, $zona] = $p;
    $segundo = $segundo === '' ? '00' : $segundo;
    $desfase = desfaseEnSegundos($zona);
    if (!checkdate((int) $mes, (int) $dia, (int) $anio) || $hora > 23 || $minuto > 59 || $segundo > 59
        || $desfase === null) {
        jsonInvalido();
    }
    $fecha = new DateTimeImmutable("$anio-$mes-$dia $hora:$minuto:$segundo", utc());
    // "12:00+01:00" son las 11:00 en UTC: se resta el desfase
    return $desfase === 0 ? $fecha : $fecha->modify(sprintf('%+d seconds', -$desfase));
}

/** "Z" → 0; "+01:00" → 3600; "-05:30" → -19800. null si no es un desfase válido (más de 18 h). */
function desfaseEnSegundos(string $zona): ?int
{
    if (strtoupper($zona) === 'Z') {
        return 0;
    }
    preg_match('/^([+-])(\d{2})(?::(\d{2})(?::(\d{2}))?)?$/D', $zona, $p);
    $horas = (int) $p[2];
    $minutos = (int) ($p[3] ?? 0);
    $segundos = (int) ($p[4] ?? 0);
    $total = $horas * 3600 + $minutos * 60 + $segundos;
    if ($minutos > 59 || $segundos > 59 || $total > 18 * 3600) {
        return null;
    }
    return $p[1] === '-' ? -$total : $total;
}

/** Segundos desde 1970 → fecha (sin decimales). Fuera del rango de Instant de Java: JSON_INVALIDO. */
function desde1970(int|float $segundos): DateTimeImmutable
{
    if (!is_finite((float) $segundos) || abs($segundos) > MAX_SEGUNDOS_INSTANT) {
        jsonInvalido();
    }
    return (new DateTimeImmutable('@' . (int) floor($segundos)))->setTimezone(utc());
}

/**
 * Orden obligatorio, como el Java:
 * inicio subida < fin subida <= inicio votación < fin votación < fin jurado <= publicación de resultados.
 * Puede no haber ESPERA (fin subida = inicio votación) ni ESPERA_RESULTADOS (fin jurado = publicación).
 */
function comprobarOrden(array $f): void
{
    $enOrden = $f['inicioSubida'] < $f['finSubida']
        && $f['finSubida'] <= $f['inicioVotacion']
        && $f['inicioVotacion'] < $f['finVotacion']
        && $f['finVotacion'] < $f['finJurado']
        && $f['finJurado'] <= $f['publicacionResultados'];
    if (!$enOrden) {
        error(400, 'FECHAS_INCORRECTAS', MENSAJE_ORDEN);
    }
}

/**
 * Guarda las 6 fechas (ya leídas con leerFechas) y devuelve el estado nuevo, como GET /api/fase.
 * Si el momento de un aviso por correo vuelve a quedar en el futuro (p. ej. el admin abrió la votación
 * por error y luego la retrasó), ese aviso se borra para que la parte 13 lo pueda mandar otra vez.
 * Si las fechas no van en orden, no se guarda nada.
 */
function cambiarFechas(PDO $bd, array $f): array
{
    comprobarOrden($f);
    $ahora = \ahora();
    $datos = [
        'reiniciar_votacion' => $f['inicioVotacion'] > $ahora ? 1 : 0,
        'reiniciar_fin_votacion' => $f['finVotacion'] > $ahora ? 1 : 0,
        'reiniciar_resultados' => $f['publicacionResultados'] > $ahora ? 1 : 0,
        'id' => ID_CONFIGURACION,
    ];
    foreach (FECHAS as $campo => $columna) {
        $datos[$columna] = \fechaBd($f[$campo]);
    }
    $cambio = $bd->prepare(
        'UPDATE configuracion
         SET inicio_subida = :inicio_subida, fin_subida = :fin_subida,
             inicio_votacion = :inicio_votacion, fin_votacion = :fin_votacion,
             fin_jurado = :fin_jurado, publicacion_resultados = :publicacion_resultados,
             aviso_votacion_enviado_en = IF(:reiniciar_votacion = 1, NULL, aviso_votacion_enviado_en),
             aviso_fin_votacion_enviado_en = IF(:reiniciar_fin_votacion = 1, NULL, aviso_fin_votacion_enviado_en),
             aviso_resultados_enviado_en = IF(:reiniciar_resultados = 1, NULL, aviso_resultados_enviado_en)
         WHERE id = :id'
    );
    $cambio->execute($datos);
    return estado($bd);
}
