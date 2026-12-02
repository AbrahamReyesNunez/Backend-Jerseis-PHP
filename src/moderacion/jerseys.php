<?php
declare(strict_types=1);

namespace Moderacion;

use PDO;

// Traducción de jersey/JerseyService.java: listarParaAdmin() y eliminar()

const ESTADOS_JERSEY = ['APROBADO', 'ELIMINADO'];
const MAX_MOTIVO = 500;

const CONSULTA_JERSEYS = 'SELECT j.id, j.imagen_nombre, j.imagen_trasera_nombre, j.estado, j.usuario_id,
                                 j.fecha_subida, j.motivo_eliminacion, j.fecha_eliminacion,
                                 u.nombre AS usuario_nombre, u.email AS usuario_email
                          FROM jerseys j JOIN usuarios u ON u.id = j.usuario_id';

/** Lee ?estado=. Vacío o ausente = todos (null). */
function leerEstado(?string $valor): ?string
{
    if ($valor === null || $valor === '') {
        return null;
    }
    $estado = trim($valor);
    if (!in_array($estado, ESTADOS_JERSEY, true)) {
        error(400, 'PARAMETRO_INVALIDO', "El valor de 'estado' no es válido");
    }
    return $estado;
}

/** Todos los jerseys con su autor, los más recientes primero. */
function listarJerseys(PDO $bd, ?string $estado): array
{
    $consulta = $bd->prepare(CONSULTA_JERSEYS
        . ($estado === null ? '' : ' WHERE j.estado = :estado')
        . ' ORDER BY j.fecha_subida DESC, j.id DESC');
    $consulta->execute($estado === null ? [] : ['estado' => $estado]);
    return array_map(jerseyAdmin(...), $consulta->fetchAll(PDO::FETCH_ASSOC));
}

/** Retira un jersey: queda ELIMINADO con su motivo, se borran sus fotos y se avisa al autor. */
function eliminarJersey(PDO $bd, int $adminId, int $jerseyId, string $motivo): array
{
    $fase = exigirFase('eliminar jerseys', 'SUBIDA', 'ESPERA');

    if (buscarJersey($bd, $jerseyId) === null) {
        error(404, 'JERSEY_NO_ENCONTRADO', 'No existe ese jersey');
    }
    // Si llegan dos peticiones a la vez, solo una cambia la fila: no salen dos correos
    $cambio = $bd->prepare("UPDATE jerseys
                            SET estado = 'ELIMINADO', eliminado_por = :admin, motivo_eliminacion = :motivo,
                                fecha_eliminacion = :ahora
                            WHERE id = :id AND estado <> 'ELIMINADO'");
    $cambio->execute([
        'admin' => $adminId,
        'motivo' => $motivo,
        'ahora' => gmdate('Y-m-d H:i:s'),
        'id' => $jerseyId,
    ]);
    if ($cambio->rowCount() === 0) {
        error(409, 'YA_ELIMINADO', 'Ese jersey ya estaba eliminado');
    }

    // A partir de aquí el jersey ya está retirado: si falla una foto o el correo, se apunta y se sigue
    $jersey = buscarJersey($bd, $jerseyId);
    foreach ([$jersey['imagen_nombre'], $jersey['imagen_trasera_nombre']] as $foto) {
        if ($foto !== null) {
            sinFallar("borrar la imagen $foto", fn() => borrarImagen($foto));
        }
    }
    sinFallar("avisar al autor del jersey $jerseyId", fn() => enviarJerseyEliminado(
        $jersey['usuario_email'],
        $jersey['usuario_nombre'],
        $motivo,
        $fase === 'SUBIDA'
    ));

    return jerseyAdmin($jersey);
}

/** Lee "motivo" del cuerpo de la petición. Se guarda tal cual, sin recortar espacios. */
function leerMotivo(array $cuerpo): string
{
    $motivo = $cuerpo['motivo'] ?? '';
    if (!is_string($motivo)) {
        jsonInvalido();
    }
    if (trim($motivo, "\x00..\x20") === '') {
        datosInvalidos('motivo', 'Indica el motivo');
    }
    // Java cuenta en UTF-16: un emoji vale 2
    if (strlen(mb_convert_encoding($motivo, 'UTF-16LE', 'UTF-8')) / 2 > MAX_MOTIVO) {
        datosInvalidos('motivo', 'el tamaño debe estar entre 0 y ' . MAX_MOTIVO);
    }
    return $motivo;
}

function buscarJersey(PDO $bd, int $id): ?array
{
    $consulta = $bd->prepare(CONSULTA_JERSEYS . ' WHERE j.id = :id');
    $consulta->execute(['id' => $id]);
    return $consulta->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** JerseyAdminResponse del Java. Un jersey eliminado no tiene URL: sus fotos ya se borraron. */
function jerseyAdmin(array $j): array
{
    $eliminado = $j['estado'] === 'ELIMINADO';
    $trasera = $j['imagen_trasera_nombre'];
    return [
        'id' => (int) $j['id'],
        'imagenUrl' => $eliminado ? null : urlImagen($j['imagen_nombre']),
        'imagenTraseraUrl' => $eliminado || $trasera === null ? null : urlImagen($trasera),
        'estado' => $j['estado'],
        'usuarioId' => (int) $j['usuario_id'],
        'usuarioNombre' => $j['usuario_nombre'],
        'usuarioEmail' => $j['usuario_email'],
        'fechaSubida' => fechaIso($j['fecha_subida']),
        'motivoEliminacion' => $j['motivo_eliminacion'],
        'fechaEliminacion' => fechaIso($j['fecha_eliminacion']),
    ];
}

function sinFallar(string $accion, callable $tarea): void
{
    try {
        $tarea();
    } catch (\Throwable $e) {
        error_log("No se pudo $accion: " . $e->getMessage());
    }
}
