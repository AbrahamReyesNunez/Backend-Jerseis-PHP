<?php
declare(strict_types=1);

/*
 * Parte 15 · Jurado y resultados (de premio/JuradoController.java, ResultadosController.java
 * y la ruta /api/admin/resultados de AdminController.java).
 *
 * Funciones de otras partes que usa este módulo (todas pasan por src/jurado/dependencias.php).
 * Con el nombre del documento de reparto:
 *   Parte 1:  error(int $http, string $codigo, string $mensaje, ?array $campos = null): never
 *             exigirRol(string $rol)             devuelve el usuario de la sesión, con su 'id'
 *   Parte 14: enCabeza(): array, ganadorPopular(): ?array
 * Con un nombre propuesto (los mismos que usa la parte 10), que hay que ajustar cuando exista la versión buena:
 *   Parte 1:  ruta(string $metodo, string $ruta, callable $funcion)   $funcion recibe los {trozos} de la URL
 *             responder(int $http, mixed $datos): void
 *   Parte 2:  bd(): PDO
 *   Parte 8:  urlImagen(string $nombre): string
 *   Parte 9:  exigirFase(string $accion, string ...$permitidas)
 * Si no existen las de las partes 8, 9 y 14, se usa una versión provisional sacada del mismo Java.
 *
 * Orden de las comprobaciones, igual que en Spring: sesión y rol → {categoria} de la URL →
 * cuerpo JSON → fase y reglas del servicio.
 */

require_once __DIR__ . '/../../src/jurado/dependencias.php';
require_once __DIR__ . '/../../src/jurado/categorias.php';
require_once __DIR__ . '/../../src/jurado/jurado.php';
require_once __DIR__ . '/../../src/jurado/resultados.php';

// Las 3 categorías del jurado, con el ganador elegido (null si aún no). Solo ADMIN, cualquier fase.
ruta('GET', '/api/jurado/categorias', function (): void {
    $yo = jdExigirAdmin();
    jdResponder(200, juradoCategorias($yo));
});

// Jerseys entre los que elegir (sin el ganador popular). Solo ADMIN, fase DECISION_JURADO.
ruta('GET', '/api/jurado/jerseys', function (): void {
    $yo = jdExigirAdmin();
    jdResponder(200, juradoCandidatos($yo));
});

// Marca el ganador de una categoría: {"jerseyId": 12}. Si ya había uno, lo sustituye.
ruta('PUT', '/api/jurado/ganadores/{categoria}', function (string $categoria): void {
    $yo = jdExigirAdmin();
    $categoria = juradoCategoriaDeRuta($categoria);
    $jerseyId = juradoLeerJerseyId((string) file_get_contents('php://input'));
    jdResponder(200, juradoElegir($yo, $categoria, $jerseyId));
});

// Deja la categoría sin ganador. 204 sin cuerpo.
ruta('DELETE', '/api/jurado/ganadores/{categoria}', function (string $categoria): void {
    jdExigirAdmin();
    $categoria = juradoCategoriaDeRuta($categoria);
    juradoQuitar($categoria);
    jdResponder(204, null);
});

// Ganadores de los 4 premios. Pública, pero solo en la fase RESULTADOS (antes, 403 FASE_INCORRECTA).
ruta('GET', '/api/resultados', function (): void {
    jdResponder(200, resultadosPublicos());
});

// Los mismos resultados en cualquier fase, para que el admin los revise antes de publicarlos.
ruta('GET', '/api/admin/resultados', function (): void {
    jdExigirAdmin();
    jdResponder(200, resultadosCalcular());
});
