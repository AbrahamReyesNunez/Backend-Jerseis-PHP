<?php
declare(strict_types=1);

/*
 * Parte 9 · Fases del concurso y galería.
 * Del Java: FaseController, AdminController (solo /configuracion) y JerseyController.listar().
 * GET /api/jerseys es la galería; POST /api/jerseys y GET /api/jerseys/mios son de la parte 7.
 *
 * Del núcleo (parte 1): ruta(), responder(), cuerpoJson(), exigirRol(), usuarioActualOpcional() y bd().
 * El núcleo ya aplica las reglas de SeguridadConfig antes de llamar a estas funciones: /api/fase y
 * /api/jerseys (GET) son públicas, y /api/admin/** es solo del admin (401 / 403).
 * De la parte 8: urlImagen(), con una provisional en src/fase/provisional.php mientras no esté en main.
 */

require_once __DIR__ . '/../../src/fase/fase.php';

// Pública: el front la usa para decidir qué pantalla enseñar (y la parte 5, para ver si el backend responde)
ruta('GET', '/api/fase', function (): void {
    responder(200, Fase\estado(bd()));
});

ruta('GET', '/api/admin/configuracion', function (): void {
    exigirRol('ADMIN');
    responder(200, Fase\estado(bd()));
});

// Lo primero, exigirRol(): sin permiso no se lee el cuerpo (en el Java, el 401/403 va antes que el JSON)
ruta('PUT', '/api/admin/configuracion', function (): void {
    exigirRol('ADMIN');
    $fechas = Fase\leerFechas(cuerpoJson());
    responder(200, Fase\cambiarFechas(bd(), $fechas));
});

// Galería, pública desde VOTACION. Un token malo (caducado, de una cuenta bloqueada...) no da 401:
// cuenta como "sin sesión", igual que el FiltroJwt del Java. Eso hace usuarioActualOpcional().
ruta('GET', '/api/jerseys', function (): void {
    $yo = usuarioActualOpcional();
    responder(200, Fase\listarParaVotar(bd(), $yo === null ? null : $yo['id']));
});
