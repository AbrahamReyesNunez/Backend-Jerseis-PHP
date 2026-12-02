<?php
declare(strict_types=1);

/*
 * Parte 10 · Admin: cuentas y retirar jerseys (de AdminController.java, solo estas 4 rutas).
 *
 * Funciones de otras partes que usa este módulo.
 * Con el nombre del documento de reparto:
 *   Parte 1:  error(int $http, string $codigo, string $mensaje, ?array $campos = null): never
 *             exigirRol(string $rol): array      devuelve el usuario de la sesión, con su 'id'
 *   Parte 9:  exigirFase(string $accion, string ...$permitidas): string      devuelve la fase actual
 * Con un nombre propuesto, que hay que ajustar cuando exista la versión buena:
 *   Parte 1:  ruta(string $metodo, string $ruta, callable $funcion)   $funcion recibe los {trozos} de la URL
 *             cuerpoJson(): array                400 JSON_INVALIDO si el cuerpo no es un objeto JSON
 *             responder(int $http, mixed $datos): void
 *   Parte 2:  bd(): PDO                          con ERRMODE_EXCEPTION, utf8mb4 y UTC
 *   Parte 6:  enviarJerseyEliminado(string $email, string $nombre, string $motivo, bool $puedeResubir): void
 *   Parte 8:  borrarImagen(string $nombre): void
 *             urlImagen(string $nombre): string
 */

require_once __DIR__ . '/../../src/moderacion/comun.php';
require_once __DIR__ . '/../../src/moderacion/usuarios.php';
require_once __DIR__ . '/../../src/moderacion/jerseys.php';

// En todas, lo primero es exigirRol(): sin permiso no se mira ni el id ni el cuerpo.

ruta('GET', '/api/admin/usuarios', function (): void {
    exigirRol('ADMIN');
    responder(200, Moderacion\buscarUsuarios(bd(), Moderacion\parametro('buscar')));
});

ruta('PATCH', '/api/admin/usuarios/{id}/activo', function (string $id): void {
    $admin = exigirRol('ADMIN');
    $usuarioId = Moderacion\idDeLaUrl($id);
    $activo = Moderacion\leerActivo(cuerpoJson());
    responder(200, Moderacion\cambiarActivo(bd(), (int) $admin['id'], $usuarioId, $activo));
});

ruta('GET', '/api/admin/jerseys', function (): void {
    exigirRol('ADMIN');
    $estado = Moderacion\leerEstado(Moderacion\parametro('estado'));
    responder(200, Moderacion\listarJerseys(bd(), $estado));
});

ruta('POST', '/api/admin/jerseys/{id}/eliminar', function (string $id): void {
    $admin = exigirRol('ADMIN');
    $jerseyId = Moderacion\idDeLaUrl($id);
    $motivo = Moderacion\leerMotivo(cuerpoJson());
    responder(200, Moderacion\eliminarJersey(bd(), (int) $admin['id'], $jerseyId, $motivo));
});
