<?php
declare(strict_types=1);

namespace Jerseys;

use PDO;
use PDOException;
use Throwable;

// Traducción de jersey/JerseyService.java: subir() y misJerseys()

/**
 * Cuántos jerseys activos (no eliminados) puede tener cada usuario.
 * Como en el Java (MAX_JERSEYS_POR_USUARIO): UNO, con una o dos fotos.
 */
const MAX_JERSEYS_POR_USUARIO = 1;

/**
 * POST /api/jerseys. Foto de delante obligatoria y de detrás opcional.
 * $delante es null si no vino el campo "foto"; '' si vino vacío. $detras, igual.
 */
function subirJersey(PDO $bd, int $usuarioId, ?string $delante, ?string $detras): array
{
    if ($delante === null) {
        error(400, 'FALTA_ARCHIVO', "Falta el archivo 'foto'");
    }
    exigirFase('subir jerseys', 'SUBIDA');

    $bd->beginTransaction();
    $guardadas = [];
    try {
        // Bloqueamos la fila del usuario hasta el final de la transacción. Si sube dos jerseys a la vez
        // (doble clic, dos pestañas...), la segunda subida espera aquí a que termine la primera, y al
        // contar ya ve el jersey nuevo. Sin esto, las dos contarían "0" y se colarían dos jerseys.
        $consulta = $bd->prepare('SELECT id, rol FROM usuarios WHERE id = :id FOR UPDATE');
        $consulta->execute(['id' => $usuarioId]);
        $usuario = $consulta->fetch(PDO::FETCH_ASSOC);
        if ($usuario === false) {
            fallar($bd, 404, 'USUARIO_NO_ENCONTRADO', 'Usuario no encontrado');
        }
        // La cuenta de administración no participa en el concurso
        if ($usuario['rol'] === 'ADMIN') {
            fallar($bd, 403, 'ADMIN_NO_PARTICIPA',
                'La cuenta de administración no participa en el concurso: no puede presentar jerseys');
        }
        // Los eliminados no cuentan: si el admin te retira el jersey, puedes subir otro
        $cuenta = $bd->prepare("SELECT COUNT(*) FROM jerseys WHERE usuario_id = :id AND estado <> 'ELIMINADO'");
        $cuenta->execute(['id' => $usuarioId]);
        if ((int) $cuenta->fetchColumn() >= MAX_JERSEYS_POR_USUARIO) {
            fallar($bd, 409, 'LIMITE_DE_JERSEYS', 'Ya tienes un jersey en el concurso. Solo se permite uno por persona.');
        }

        // Primero se comprueban LAS DOS fotos y solo después se guarda nada: si la de detrás no vale,
        // no queremos haber dejado la de delante guardada.
        $fotoDelante = procesar($bd, $delante, '');
        $fotoDetras = $detras === null || $detras === '' ? null : procesar($bd, $detras, 'Foto de detrás: ');

        // Nombres aleatorios: imposibles de adivinar y sin datos del usuario
        $nombreDelante = uuid() . '.jpg';
        $nombreDetras = $fotoDetras === null ? null : uuid() . '.jpg';

        guardarImagen($nombreDelante, $fotoDelante);
        $guardadas[] = $nombreDelante;
        if ($nombreDetras !== null) {
            guardarImagen($nombreDetras, $fotoDetras);
            $guardadas[] = $nombreDetras;
        }

        $ahora = gmdate('Y-m-d H:i:s');
        $alta = $bd->prepare("INSERT INTO jerseys (usuario_id, imagen_nombre, imagen_trasera_nombre, estado, fecha_subida)
                              VALUES (:usuario, :delante, :detras, 'APROBADO', :ahora)");
        $alta->execute([
            'usuario' => $usuarioId,
            'delante' => $nombreDelante,
            'detras' => $nombreDetras,
            'ahora' => $ahora,
        ]);
        $id = (int) $bd->lastInsertId();
        $bd->commit();
    } catch (Throwable $e) {
        // Si falla algo (el disco, la BD...), borramos lo que ya se hubiera guardado para no dejar basura
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        foreach ($guardadas as $nombre) {
            sinFallar("borrar la imagen $nombre", fn() => borrarImagen($nombre));
        }
        // Una restricción de la BD (UNIQUE, CHECK...): el Java responde 409 CONFLICTO (ManejadorErrores)
        if ($e instanceof PDOException && str_starts_with((string) $e->getCode(), '23')) {
            error_log('Restricción de la BD violada: ' . $e->getMessage());
            error(409, 'CONFLICTO', 'La operación choca con datos existentes');
        }
        throw $e;
    }

    return miJersey([
        'id' => $id,
        'imagen_nombre' => $nombreDelante,
        'imagen_trasera_nombre' => $nombreDetras,
        'estado' => 'APROBADO',
        'motivo_eliminacion' => null,
        'fecha_subida' => $ahora,
    ]);
}

/** GET /api/jerseys/mios. Todos sus jerseys, también los eliminados (para que vea el motivo). */
function misJerseys(PDO $bd, int $usuarioId): array
{
    $consulta = $bd->prepare('SELECT id, imagen_nombre, imagen_trasera_nombre, estado, motivo_eliminacion, fecha_subida
                              FROM jerseys WHERE usuario_id = :id
                              ORDER BY fecha_subida DESC, id DESC');
    $consulta->execute(['id' => $usuarioId]);
    $lista = $consulta->fetchAll(PDO::FETCH_ASSOC);
    $activos = count(array_filter($lista, fn(array $j) => $j['estado'] !== 'ELIMINADO'));
    return [
        'maximo' => MAX_JERSEYS_POR_USUARIO,
        'activos' => $activos,
        'jerseys' => array_map(miJersey(...), $lista),
    ];
}

/** MiJerseyResponse del Java. Un jersey eliminado no tiene URL: sus fotos ya se borraron. */
function miJersey(array $j): array
{
    $eliminado = $j['estado'] === 'ELIMINADO';
    $trasera = $j['imagen_trasera_nombre'];
    return [
        'id' => (int) $j['id'],
        'imagenUrl' => $eliminado ? null : urlImagen($j['imagen_nombre']),
        'imagenTraseraUrl' => $eliminado || $trasera === null ? null : urlImagen($trasera),
        'estado' => $j['estado'],
        'motivoEliminacion' => $j['motivo_eliminacion'],
        'fechaSubida' => fechaIso($j['fecha_subida']),
    ];
}

/**
 * Pasa una foto por la parte 8 (ProcesadorImagenes.procesar). Si no vale: 400 con su código.
 * En la de detrás, el mensaje empieza por "Foto de detrás: " para que el usuario sepa cuál cambiar.
 */
function procesar(PDO $bd, string $contenido, string $prefijo): string
{
    if ($contenido === '') {
        fallar($bd, 400, 'FOTO_VACIA', $prefijo . 'No has enviado ninguna foto');
    }
    try {
        return procesarImagen($contenido);
    } catch (\FotoNoValida $e) {
        fallar($bd, 400, $e->codigo, $prefijo . $e->getMessage());
    }
}

/** Deshace la transacción y responde con el error (error() no vuelve). */
function fallar(PDO $bd, int $http, string $codigo, string $mensaje): never
{
    if ($bd->inTransaction()) {
        $bd->rollBack();
    }
    error($http, $codigo, $mensaje);
}

/** Como UUID.randomUUID() de Java: versión 4, en minúsculas. */
function uuid(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

/** DATETIME de la BD (siempre en UTC) → "2026-12-10T11:00:00Z". */
function fechaIso(?string $fecha): ?string
{
    return $fecha === null
        ? null
        : (new \DateTimeImmutable($fecha, new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
}

function sinFallar(string $accion, callable $tarea): void
{
    try {
        $tarea();
    } catch (Throwable $e) {
        error_log("No se pudo $accion: " . $e->getMessage());
    }
}
