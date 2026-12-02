<?php
declare(strict_types=1);

/*
 * Parte 14 · Admin: votos, ranking y sospechosos.
 * De admin/AdminController.java (votos y sospechosos), ranking/RankingController.java,
 * ranking/RankingService.java, admin/AnalizadorSospechosos.java, PanelSospechososService.java,
 * SospechososDtos.java y voto/VotoService.java (listarParaAdmin y anular).
 *
 * Funciones para otras partes (parte 15): Ranking\enCabeza(bd()) y Ranking\ganadorPopular(bd()).
 *
 * Funciones de otras partes que usa este módulo.
 * Con el nombre del documento de reparto:
 *   Parte 1:  error(int $http, string $codigo, string $mensaje, ?array $campos = null): never
 *             exigirRol(string $rol): array      devuelve el usuario de la sesión, con su 'id'
 *   Parte 9:  exigirFase(string $accion, string ...$permitidas): string
 *             403 FASE_INCORRECTA "No se puede <accion> en la fase actual (<FASE>)"
 * Con un nombre propuesto (los mismos que la parte 10), que hay que ajustar cuando exista la versión buena:
 *   Parte 1:  ruta(string $metodo, string $ruta, callable $funcion)   $funcion recibe los {trozos} de la URL
 *             responder(int $http, mixed $datos): void
 *   Parte 2:  bd(): PDO                          con ERRMODE_EXCEPTION, utf8mb4 y UTC
 *   Parte 6:  enviarVotoAnulado(string $email, string $nombre, int $puntos, string $motivo): void
 *   Parte 8:  urlImagen(string $nombre): string
 * Las dos últimas tienen una versión provisional en src/ranking/provisional.php.
 *
 * Columnas que se usan (las de las migraciones Java V1-V13):
 *   votos: id, usuario_id, jersey_id, puntos, fecha, ip_hash, user_agent, anulado, anulado_por
 *   usuarios: id, email, nombre, verificado, activo, fecha_registro, ip_registro_hash, borrada_en
 *   jerseys: id, usuario_id, imagen_nombre, imagen_trasera_nombre, estado
 *   ganadores_categoria: categoria, jersey_id
 */

require_once __DIR__ . '/../../src/ranking/provisional.php';
require_once __DIR__ . '/../../src/ranking/comun.php';
require_once __DIR__ . '/../../src/ranking/votos.php';
require_once __DIR__ . '/../../src/ranking/ranking.php';
require_once __DIR__ . '/../../src/ranking/sospechosos.php';

// En todas, lo primero es exigirRol(): sin permiso no se mira ni el id.
// Sin sesión → 401 NO_AUTENTICADO; con sesión sin rol ADMIN → 403 SIN_PERMISO (lo hace el núcleo).

ruta('GET', '/api/admin/votos', function (): void {
    exigirRol('ADMIN');
    responder(200, Ranking\listarVotosAdmin(bd()));
});

ruta('PATCH', '/api/admin/votos/{id}/anular', function (string $id): void {
    $admin = exigirRol('ADMIN');
    $votoId = Ranking\idDeLaUrl($id);
    Ranking\anularVoto(bd(), (int) $admin['id'], $votoId);
    Ranking\sinContenido();
});

ruta('GET', '/api/ranking', function (): void {
    exigirRol('ADMIN');
    responder(200, Ranking\calcularRanking(bd()));
});

ruta('GET', '/api/admin/sospechosos', function (): void {
    exigirRol('ADMIN');
    responder(200, Ranking\panelSospechosos(bd()));
});
