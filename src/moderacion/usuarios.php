<?php
declare(strict_types=1);

namespace Moderacion;

use PDO;

// Traducción de admin/AdminUsuariosService.java

const COLUMNAS_USUARIO = 'id, email, nombre, rol, verificado, activo, fecha_registro, ip_registro_hash, borrada_en';

/** Usuarios cuyo email o nombre contiene el texto (todos si no hay texto), los más recientes primero. */
function buscarUsuarios(PDO $bd, ?string $texto): array
{
    $texto = trim($texto ?? '');
    $sql = 'SELECT ' . COLUMNAS_USUARIO . ' FROM usuarios';
    $valores = [];
    if ($texto !== '') {
        // utf8mb4_bin: las tildes cuentan ("jose" no encuentra "José"), como en PostgreSQL
        $sql .= ' WHERE LOWER(email) COLLATE utf8mb4_bin LIKE LOWER(:en_email)
                     OR LOWER(nombre) COLLATE utf8mb4_bin LIKE LOWER(:en_nombre)';
        // La barra invertida se duplica porque MySQL la usa para escapar dentro de LIKE
        $patron = '%' . str_replace('\\', '\\\\', $texto) . '%';
        $valores = ['en_email' => $patron, 'en_nombre' => $patron];
    }
    // El id desempata dos registros en el mismo segundo
    $consulta = $bd->prepare($sql . ' ORDER BY fecha_registro DESC, id DESC');
    $consulta->execute($valores);
    return array_map(usuarioAdmin(...), $consulta->fetchAll(PDO::FETCH_ASSOC));
}

/** Bloquea o desbloquea una cuenta. Ni la propia ni una borrada. */
function cambiarActivo(PDO $bd, int $adminId, int $usuarioId, bool $activo): array
{
    if ($adminId === $usuarioId) {
        error(400, 'NO_PUEDES_BLOQUEARTE', 'No puedes bloquear tu propia cuenta');
    }

    // La condición va en el UPDATE para no tocar una cuenta que se esté borrando a la vez
    $cambio = $bd->prepare('UPDATE usuarios SET activo = :activo WHERE id = :id AND borrada_en IS NULL');
    $cambio->execute(['activo' => (int) $activo, 'id' => $usuarioId]);

    $consulta = $bd->prepare('SELECT ' . COLUMNAS_USUARIO . ' FROM usuarios WHERE id = :id');
    $consulta->execute(['id' => $usuarioId]);
    $usuario = $consulta->fetch(PDO::FETCH_ASSOC);
    if ($usuario === false) {
        error(404, 'USUARIO_NO_ENCONTRADO', 'No existe ese usuario');
    }
    if ($usuario['borrada_en'] !== null) {
        error(409, 'CUENTA_BORRADA', 'Esa cuenta la borró su dueño: ya no se puede cambiar');
    }
    return usuarioAdmin($usuario);
}

/** Lee "activo" del cuerpo de la petición. */
function leerActivo(array $cuerpo): bool
{
    $activo = $cuerpo['activo'] ?? null;
    if ($activo === null) {
        datosInvalidos('activo', 'no debe ser nulo');
    }
    if (!is_bool($activo)) {
        jsonInvalido();
    }
    return $activo;
}

/** UsuarioAdminResponse del Java. */
function usuarioAdmin(array $u): array
{
    return [
        'id' => (int) $u['id'],
        'email' => $u['email'],
        'nombre' => $u['nombre'],
        'rol' => $u['rol'],
        'verificado' => (bool) $u['verificado'],
        'activo' => (bool) $u['activo'],
        'fechaRegistro' => fechaIso($u['fecha_registro']),
        'ipRegistroHash' => $u['ip_registro_hash'],
        'borradaEn' => fechaIso($u['borrada_en']),
    ];
}
