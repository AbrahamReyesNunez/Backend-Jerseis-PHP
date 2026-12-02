<?php
declare(strict_types=1);

namespace Fase;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use PDO;
use RuntimeException;

// Traducción de fase/Fase.java, fase/Configuracion.java y fase/FaseService.java (calcular y estado)
// Del núcleo (src/nucleo/fechas.php): ahora(), fechaIso() y fechaBd(). La hora es siempre la del
// SERVIDOR, en UTC; nunca la del navegador, que el usuario podría cambiar.

/** Las fases del concurso, en orden. */
const FASES = ['PREPARACION', 'SUBIDA', 'ESPERA', 'VOTACION', 'DECISION_JURADO', 'ESPERA_RESULTADOS', 'RESULTADOS'];

/** Las 6 fechas: nombre en el JSON => columna de la tabla configuracion, en el orden del Java. */
const FECHAS = [
    'inicioSubida' => 'inicio_subida',
    'finSubida' => 'fin_subida',
    'inicioVotacion' => 'inicio_votacion',
    'finVotacion' => 'fin_votacion',
    'finJurado' => 'fin_jurado',
    'publicacionResultados' => 'publicacion_resultados',
];

/** La tabla configuracion tiene una sola fila, con id = 1. */
const ID_CONFIGURACION = 1;

function utc(): DateTimeZone
{
    static $utc = null;
    return $utc ??= new DateTimeZone('UTC');
}

/**
 * La fila de configuracion con las 6 fechas (columnas de la BD).
 * Si no está, falta instalar el esquema: error interno (500), igual que el Java.
 */
function cargar(PDO $bd): array
{
    $consulta = $bd->prepare('SELECT ' . implode(', ', FECHAS) . ' FROM configuracion WHERE id = :id');
    $consulta->execute(['id' => ID_CONFIGURACION]);
    $fila = $consulta->fetch(PDO::FETCH_ASSOC);
    if ($fila === false) {
        throw new RuntimeException('Falta la fila de configuración (id = 1): ver sql/esquema.sql');
    }
    return $fila;
}

/** DATETIME de la BD (guardado en UTC) → fecha. null si está vacío. */
function fechaDeBd(mixed $valor): ?DateTimeImmutable
{
    if ($valor === null) {
        return null;
    }
    if ($valor instanceof DateTimeInterface) {
        return DateTimeImmutable::createFromInterface($valor)->setTimezone(utc());
    }
    return new DateTimeImmutable((string) $valor, utc());
}

/** Fecha → "2026-12-06T11:00:00Z" (formato del JSON, el mismo que fechaIso() del núcleo). null si no hay. */
function iso(?DateTimeImmutable $fecha): ?string
{
    return $fecha?->setTimezone(utc())->format('Y-m-d\TH:i:s\Z');
}

/**
 * FaseService.calcular(): la fase según las fechas de la fila de configuracion.
 * Cada fecha es el primer instante de su fase: a las 12:00:00 ya es la fase nueva.
 * Si falta alguna de las 6 fechas, PREPARACION (el admin todavía no las ha puesto).
 */
function calcular(array $fila, DateTimeImmutable $ahora): string
{
    $f = [];
    foreach (FECHAS as $campo => $columna) {
        $f[$campo] = fechaDeBd($fila[$columna] ?? null);
        if ($f[$campo] === null) {
            return 'PREPARACION';
        }
    }
    return match (true) {
        $ahora < $f['inicioSubida'] => 'PREPARACION',
        $ahora < $f['finSubida'] => 'SUBIDA',
        $ahora < $f['inicioVotacion'] => 'ESPERA',
        $ahora < $f['finVotacion'] => 'VOTACION',
        $ahora < $f['finJurado'] => 'DECISION_JURADO',
        $ahora < $f['publicacionResultados'] => 'ESPERA_RESULTADOS',
        default => 'RESULTADOS',
    };
}

/**
 * FaseResponse del Java (GET /api/fase y GET /api/admin/configuracion):
 * la fase, la hora del servidor y las 6 fechas, en este orden. Las fechas sin poner van como null.
 */
function estado(PDO $bd): array
{
    $fila = cargar($bd);
    $ahora = \ahora();
    $respuesta = ['fase' => calcular($fila, $ahora), 'ahora' => iso($ahora)];
    foreach (FECHAS as $campo => $columna) {
        $respuesta[$campo] = \fechaIso($fila[$columna]);
    }
    return $respuesta;
}
