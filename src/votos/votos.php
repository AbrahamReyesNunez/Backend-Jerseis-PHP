<?php
declare(strict_types=1);

/**
 * PARTE 12 · Votos (traducción de voto/VotoService.java).
 *
 * Reglas del voto popular: UN VOTO POR PERSONA (cada voto vale 1 punto).
 *  - Solo en fase VOTACION, y una única vez por usuario (no se puede rectificar).
 *  - Se vota un solo jersey, y no puede ser uno de los tuyos.
 *  - Si te ANULAN el voto (el admin, o porque se retira el jersey), puedes volver a votar a otro
 *    jersey mientras dure la votación. No puedes volver a votar el jersey cuyo voto te anularon.
 *  - El admin no vota (ADMIN_NO_PARTICIPA).
 *
 * Como en el Java, el código es general ("puntos pendientes"): con MAX_VOTOS = 1 los pendientes
 * son [1] si aún no has votado (o te anularon el voto) y [] si ya votaste.
 *
 * Funciones para otras partes: anularVotosA(), borrarVotosDe(), anonimizarVotosDe() y
 * mandarAvisosVotoAnulado() (la parte 14 la usa al anular un voto a mano).
 */

const VOTOS_MAX = 1;

/**
 * Lo que le queda por votar a un usuario.
 *  - candidatos: jerseys que puede votar (aprobados, no suyos y que no haya votado ya,
 *    aunque ese voto se anulara), por id.
 *  - yaVotados: ids de los jerseys que ha votado alguna vez.
 *  - pendientes: puntuaciones que no tiene en ningún voto que cuente, de mayor a menor,
 *    y como mucho tantas como candidatos queden.
 */
function votosPapeleta(PDO $bd, int $usuarioId): array
{
    $st = $bd->prepare('SELECT jersey_id, puntos, anulado FROM votos WHERE usuario_id = ?');
    $st->execute([$usuarioId]);
    $suyos = $st->fetchAll(PDO::FETCH_ASSOC);

    $puntosQueCuentan = [];
    $yaVotados = [];
    foreach ($suyos as $v) {
        if (!(bool) $v['anulado']) {
            $puntosQueCuentan[(int) $v['puntos']] = true;
        }
        $yaVotados[(int) $v['jersey_id']] = true;
    }

    $st = $bd->prepare("SELECT id, imagen_nombre FROM jerseys
                        WHERE estado = 'APROBADO' AND usuario_id <> ?
                        ORDER BY fecha_subida ASC");
    $st->execute([$usuarioId]);
    $candidatos = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $j) {
        if (!isset($yaVotados[(int) $j['id']])) {
            $candidatos[(int) $j['id']] = $j;
        }
    }

    $faltan = [];
    for ($p = VOTOS_MAX; $p >= 1; $p--) {
        if (!isset($puntosQueCuentan[$p])) {
            $faltan[] = $p;
        }
    }
    $pendientes = array_slice($faltan, 0, min(count($faltan), count($candidatos)));

    return [
        'haVotadoAntes' => count($suyos) > 0,
        'candidatos' => $candidatos,
        'yaVotados' => $yaVotados,
        'pendientes' => $pendientes,
    ];
}

/** GET /api/votos/pendientes: [] si no es la votación, si es el admin o si ya ha votado. */
function votosPendientes(int $usuarioId): array
{
    if (faseActual() !== 'VOTACION' || votosEsAdmin(bd(), $usuarioId, false)) {
        return [];
    }
    return votosPapeleta(bd(), $usuarioId)['pendientes'];
}

/**
 * POST /api/votos. $items ya validados: [['jerseyId' => int, 'puntos' => int], ...].
 * Devuelve la lista de MiVoto que se ha guardado.
 *
 * Dos clics a la vez: la fila del usuario se bloquea (FOR UPDATE), así que la segunda petición
 * espera a la primera y luego ve su voto (YA_HAS_VOTADO). Si aun así algo se cuela, los índices
 * únicos de la tabla votos lo rechazan (409 CONFLICTO, como el ManejadorErrores del Java).
 */
function votosVotar(int $usuarioId, array $items, array $cliente): array
{
    exigirFase('votar', 'VOTACION');

    $bd = bd();
    $bd->beginTransaction();
    try {
        if (votosEsAdmin($bd, $usuarioId, true)) {
            error(403, 'ADMIN_NO_PARTICIPA',
                'La cuenta de administración no participa en el concurso: no puede votar');
        }

        $papeleta = votosPapeleta($bd, $usuarioId);
        $pendientes = $papeleta['pendientes'];
        if (count($pendientes) === 0) {
            if ($papeleta['haVotadoAntes']) {
                error(409, 'YA_HAS_VOTADO', 'Ya has votado. Los votos no se pueden cambiar.');
            }
            error(409, 'NO_HAY_JERSEYS', 'No hay jerseys que puedas votar');
        }
        $puntosTexto = implode(', ', $pendientes);
        if (count($items) !== count($pendientes)) {
            error(400, 'NUMERO_DE_VOTOS_INCORRECTO', count($pendientes) === 1
                ? 'Solo puedes votar a un jersey'
                : 'Tienes que repartir exactamente ' . count($pendientes) . ' votos (' . $puntosTexto . ')');
        }

        $vistos = [];
        foreach ($items as $item) {
            $jerseyId = $item['jerseyId'];
            if (isset($vistos[$jerseyId])) {
                error(400, 'JERSEY_REPETIDO', 'No puedes votar dos veces el mismo jersey');
            }
            $vistos[$jerseyId] = true;
            if (!isset($papeleta['candidatos'][$jerseyId])) {
                votosPorQueNoSePuedeVotar($bd, $usuarioId, $jerseyId, $papeleta);
            }
            // Se bloquea el jersey (compartido) y se vuelve a mirar su estado: si a la vez se está
            // retirando (su autor borra la cuenta), esperamos y no votamos un jersey ya retirado.
            $st = $bd->prepare('SELECT estado FROM jerseys WHERE id = ? LOCK IN SHARE MODE');
            $st->execute([$jerseyId]);
            if ($st->fetchColumn() !== 'APROBADO') {
                error(400, 'JERSEY_NO_VALIDO', 'El jersey ' . $jerseyId . ' no está en el concurso');
            }
        }

        // Las puntuaciones deben ser exactamente las pendientes, una vez cada una
        $recibidas = array_values(array_unique(array_map(fn($i) => $i['puntos'], $items)));
        $esperadas = $pendientes;
        sort($recibidas);
        sort($esperadas);
        if ($recibidas !== $esperadas || count($recibidas) !== count($items)) {
            error(400, 'PUNTOS_INCORRECTOS', 'Debes usar una vez cada puntuación: ' . $puntosTexto);
        }

        $ahora = gmdate('Y-m-d H:i:s');
        $ipHash = $cliente['ip'] === null ? null : hashSeguro($cliente['ip']);
        $insertar = $bd->prepare('INSERT INTO votos (usuario_id, jersey_id, puntos, fecha, ip_hash, user_agent)
                                  VALUES (?, ?, ?, ?, ?, ?)');
        $respuesta = [];
        foreach ($items as $item) {
            $insertar->execute([$usuarioId, $item['jerseyId'], $item['puntos'], $ahora, $ipHash,
                $cliente['userAgent']]);
            $respuesta[] = votosAMiVoto($item['jerseyId'],
                $papeleta['candidatos'][$item['jerseyId']]['imagen_nombre'], $item['puntos'], $ahora, false);
        }
        $bd->commit();
        return $respuesta;
    } catch (PDOException $e) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        if ($e->getCode() === '23000') { // índice único: otra petición votó a la vez
            error(409, 'CONFLICTO', 'La operación choca con datos existentes');
        }
        throw $e;
    } catch (Throwable $e) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        throw $e;
    }
}

/** GET /api/votos/mios: los votos del usuario, también los anulados. */
function votosMisVotos(int $usuarioId): array
{
    $st = bd()->prepare('SELECT v.jersey_id, j.imagen_nombre, v.puntos, v.fecha, v.anulado
                         FROM votos v JOIN jerseys j ON j.id = v.jersey_id
                         WHERE v.usuario_id = ?
                         ORDER BY v.puntos DESC, v.id ASC');
    $st->execute([$usuarioId]);
    return array_map(fn($v) => votosAMiVoto((int) $v['jersey_id'], $v['imagen_nombre'], (int) $v['puntos'],
        $v['fecha'], (bool) $v['anulado']), $st->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Los jerseys se han retirado del concurso (su autor ha borrado la cuenta): los votos que tenían
 * dejan de contar. Se llama DENTRO de la transacción de quien retira los jerseys.
 * Devuelve los avisos por correo, que hay que mandar DESPUÉS del commit con mandarAvisosVotoAnulado().
 */
function anularVotosA(PDO $bd, array $jerseyIds): array
{
    $motivo = 'El jersey al que se lo diste se ha retirado del concurso.';
    $buscar = $bd->prepare('SELECT v.id, v.puntos, u.email, u.nombre, u.borrada_en
                            FROM votos v JOIN usuarios u ON u.id = v.usuario_id
                            WHERE v.jersey_id = ? AND v.anulado = FALSE
                            FOR UPDATE');
    // anulado_por = NULL: nadie lo ha anulado a mano, ha desaparecido el jersey
    $anular = $bd->prepare('UPDATE votos SET anulado = TRUE, anulado_por = NULL WHERE id = ?');
    $avisos = [];
    foreach ($jerseyIds as $jerseyId) {
        $buscar->execute([$jerseyId]);
        foreach ($buscar->fetchAll(PDO::FETCH_ASSOC) as $voto) {
            $anular->execute([$voto['id']]);
            if ($voto['borrada_en'] === null) {
                $avisos[] = ['email' => $voto['email'], 'nombre' => $voto['nombre'],
                    'puntos' => (int) $voto['puntos'], 'motivo' => $motivo];
            }
        }
    }
    return $avisos;
}

/** Manda los correos de "tu voto ya no cuenta". Siempre después del commit. */
function mandarAvisosVotoAnulado(array $avisos): void
{
    foreach ($avisos as $a) {
        enviarVotoAnulado($a['email'], $a['nombre'], $a['puntos'], $a['motivo']);
    }
}

/** Al borrar la cuenta durante la votación (o antes): sus votos desaparecen, como si no hubiera votado. */
function borrarVotosDe(PDO $bd, int $usuarioId): void
{
    $bd->prepare('DELETE FROM votos WHERE usuario_id = ?')->execute([$usuarioId]);
}

/** Al borrar la cuenta después de la votación: los votos se quedan (ya cuentan para los premios), sin IP. */
function anonimizarVotosDe(PDO $bd, int $usuarioId): void
{
    $bd->prepare('UPDATE votos SET ip_hash = NULL, user_agent = NULL WHERE usuario_id = ?')->execute([$usuarioId]);
}

// ----- Ayudantes privados de este módulo -----

/** ¿Es la cuenta de administración? Con $bloquear, además bloquea su fila hasta el commit. */
function votosEsAdmin(PDO $bd, int $usuarioId, bool $bloquear): bool
{
    $st = $bd->prepare('SELECT rol FROM usuarios WHERE id = ?' . ($bloquear ? ' FOR UPDATE' : ''));
    $st->execute([$usuarioId]);
    return $st->fetchColumn() === 'ADMIN';
}

function votosPorQueNoSePuedeVotar(PDO $bd, int $usuarioId, int $jerseyId, array $papeleta): never
{
    if (isset($papeleta['yaVotados'][$jerseyId])) {
        error(400, 'JERSEY_YA_VOTADO', 'Ya votaste ese jersey. Elige otro para los puntos que te faltan');
    }
    $st = $bd->prepare('SELECT usuario_id FROM jerseys WHERE id = ?');
    $st->execute([$jerseyId]);
    $autor = $st->fetchColumn();
    if ($autor !== false && (int) $autor === $usuarioId) {
        error(400, 'VOTO_PROPIO', 'No puedes votar tu propio jersey');
    }
    error(400, 'JERSEY_NO_VALIDO', 'El jersey ' . $jerseyId . ' no está en el concurso');
}

/** MiVotoResponse del Java: {jerseyId, imagenUrl, puntos, fecha, anulado}. */
function votosAMiVoto(int $jerseyId, string $imagenNombre, int $puntos, string $fechaUtc, bool $anulado): array
{
    return [
        'jerseyId' => $jerseyId,
        'imagenUrl' => urlImagen($imagenNombre),
        'puntos' => $puntos,
        'fecha' => fechaIso($fechaUtc),
        'anulado' => $anulado,
    ];
}
