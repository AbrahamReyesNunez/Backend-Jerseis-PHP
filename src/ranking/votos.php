<?php
declare(strict_types=1);

namespace Ranking;

use PDO;

// Traducción de voto/VotoService.java: listarParaAdmin() y anular()

/** GET /api/admin/votos: todos los votos (también los anulados), los más recientes primero. */
function listarVotosAdmin(PDO $bd): array
{
    $consulta = $bd->query('SELECT v.id, v.usuario_id, u.email, v.jersey_id, v.puntos, v.fecha,
                                   v.ip_hash, v.user_agent, v.anulado
                            FROM votos v
                            JOIN usuarios u ON u.id = v.usuario_id
                            JOIN jerseys j ON j.id = v.jersey_id
                            ORDER BY v.fecha DESC, v.id DESC');
    return array_map(fn(array $v) => [
        'id' => (int) $v['id'],
        'votanteId' => (int) $v['usuario_id'],
        'votanteEmail' => $v['email'],
        'jerseyId' => (int) $v['jersey_id'],
        'puntos' => (int) $v['puntos'],
        'fecha' => fechaIso($v['fecha']),
        'ipHash' => $v['ip_hash'],
        'userAgent' => $v['user_agent'],
        'anulado' => (bool) $v['anulado'],
    ], $consulta->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * PATCH /api/admin/votos/{id}/anular. Solo durante la VOTACION (después el jurado ya está
 * eligiendo sin contar el ganador popular). Si ya estaba anulado no se hace nada ni se avisa.
 */
function anularVoto(PDO $bd, int $adminId, int $votoId): void
{
    exigirFase('anular votos', 'VOTACION');

    $consulta = $bd->prepare('SELECT v.puntos, v.anulado, u.email, u.nombre, u.borrada_en
                              FROM votos v JOIN usuarios u ON u.id = v.usuario_id
                              WHERE v.id = :id');
    $consulta->execute(['id' => $votoId]);
    $voto = $consulta->fetch(PDO::FETCH_ASSOC);
    if ($voto === false) {
        error(404, 'VOTO_NO_ENCONTRADO', 'No existe ese voto');
    }
    if ((bool) $voto['anulado']) {
        return; // ya estaba anulado: no avisamos otra vez
    }

    // Si llegan dos peticiones a la vez, solo una cambia la fila: no salen dos correos
    $cambio = $bd->prepare('UPDATE votos SET anulado = TRUE, anulado_por = :admin
                            WHERE id = :id AND anulado = FALSE');
    $cambio->execute(['admin' => $adminId, 'id' => $votoId]);
    if ($cambio->rowCount() === 0) {
        return;
    }

    if ($voto['borrada_en'] === null) {
        sinFallar("avisar del voto anulado $votoId", fn() => enviarVotoAnulado(
            $voto['email'],
            $voto['nombre'],
            (int) $voto['puntos'],
            'La organización lo ha anulado al revisar los votos.'
        ));
    }
}
