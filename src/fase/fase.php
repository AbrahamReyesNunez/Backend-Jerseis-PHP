<?php
/**
 * Parte 9 · Fases del concurso y galería. Un solo require para todo el módulo, DESPUÉS del núcleo.
 * En las rutas no hace falta: lo carga api/rutas/fase.php, y el núcleo carga todos los archivos de
 * api/rutas/ antes de atender la petición. Un script que no carga las rutas (el cron de la parte 13):
 *     require_once RAIZ_BACKEND . '/src/fase/fase.php';
 *
 * Funciones que da a las demás partes (globales, sin namespace):
 *   faseActual(): string
 *       La fase de ahora: PREPARACION, SUBIDA, ESPERA, VOTACION, DECISION_JURADO,
 *       ESPERA_RESULTADOS o RESULTADOS.
 *   exigirFase(string $accion, string ...$permitidas): string
 *       Si la fase actual no es una de las permitidas: 403 FASE_INCORRECTA
 *       "No se puede <accion> en la fase actual (<FASE>)". Si lo es, la devuelve.
 *   calcularFase(array $configuracion, DateTimeImmutable $ahora): string
 *       La fase a partir de una fila de la tabla configuracion ya leída. Para la parte 13,
 *       que lee la fila bloqueada (FOR UPDATE), como AvisosService del Java.
 *
 * Las partes 7, 10, 12, 14 y 15 ya las llaman así (y en sus pruebas usan una exigirFase() falsa).
 * Usa del núcleo: bd(), error() y ahora().
 */

declare(strict_types=1);

require_once __DIR__ . '/calculo.php';
require_once __DIR__ . '/configuracion.php';
require_once __DIR__ . '/galeria.php';

function faseActual(): string
{
    return Fase\calcular(Fase\cargar(bd()), ahora());
}

function exigirFase(string $accion, string ...$permitidas): string
{
    $actual = faseActual();
    if (!in_array($actual, $permitidas, true)) {
        error(403, 'FASE_INCORRECTA', "No se puede $accion en la fase actual ($actual)");
    }
    return $actual;
}

function calcularFase(array $configuracion, DateTimeImmutable $ahora): string
{
    return Fase\calcular($configuracion, $ahora);
}
