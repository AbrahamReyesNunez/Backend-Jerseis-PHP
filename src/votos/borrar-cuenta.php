<?php
declare(strict_types=1);

/**
 * PARTE 12 · Borrar cuenta (traducción de cuenta/CuentaService.borrar, Usuario.borrarDatosPersonales
 * y JerseyService.retirarPorBajaDelAutor).
 *
 * Derecho de supresión: se borran SIEMPRE los datos personales (email, nombre, contraseña e IP).
 * La fila del usuario nunca se borra, porque votos, jerseys y ganadores apuntan a ella.
 * Con el jersey y los votos depende de la fase:
 *  - Hasta que acaba la votación: se retiran sus jerseys (y se borran sus fotos) y se borran sus
 *    votos. A quien hubiera votado su jersey se le avisa por correo de que ese voto ya no cuenta.
 *  - Después (jurado, espera y resultados): el jersey y los votos se quedan, sin nombre ni IP,
 *    para que los ganadores no cambien por sorpresa. El autor sale como "Cuenta borrada".
 */

require_once __DIR__ . '/votos.php';

/** Orden de las fases: lo que va después de VOTACION ya tiene los premios en juego. */
const CUENTA_FASES = ['PREPARACION', 'SUBIDA', 'ESPERA', 'VOTACION', 'DECISION_JURADO',
    'ESPERA_RESULTADOS', 'RESULTADOS'];

function borrarCuenta(int $usuarioId, string $password): void
{
    $bd = bd();
    $fotosABorrar = [];
    $avisos = [];

    $bd->beginTransaction();
    try {
        $st = $bd->prepare('SELECT id, password_hash, rol FROM usuarios WHERE id = ? FOR UPDATE');
        $st->execute([$usuarioId]);
        $usuario = $st->fetch(PDO::FETCH_ASSOC);
        if ($usuario === false) {
            error(404, 'USUARIO_NO_ENCONTRADO', 'Usuario no encontrado');
        }
        if (!password_verify($password, $usuario['password_hash'])) {
            error(400, 'PASSWORD_INCORRECTA', 'La contraseña no es correcta');
        }
        if ($usuario['rol'] === 'ADMIN') {
            error(403, 'ADMIN_NO_PUEDE_BORRARSE',
                'Un administrador no puede borrar su cuenta. Pide a otro admin que te quite el rol antes.');
        }

        $ahora = gmdate('Y-m-d H:i:s');
        $premiosEnJuego = array_search(faseActual(), CUENTA_FASES, true)
            > array_search('VOTACION', CUENTA_FASES, true);
        if ($premiosEnJuego) {
            anonimizarVotosDe($bd, $usuarioId);
        } else {
            borrarVotosDe($bd, $usuarioId);
            [$retirados, $fotosABorrar] = cuentaRetirarJerseysDe($bd, $usuarioId, $ahora);
            $avisos = anularVotosA($bd, $retirados);
        }

        $bd->prepare('DELETE FROM tokens_verificacion WHERE usuario_id = ?')->execute([$usuarioId]);

        // Una contraseña aleatoria que nadie conoce: con esta cuenta ya no se puede entrar
        $hashInservible = password_hash(base64_encode(random_bytes(32)), PASSWORD_BCRYPT);
        $emailBorrado = 'borrada-' . $usuarioId . '@cuenta-borrada.invalid';
        $bd->prepare("UPDATE usuarios SET
                          email = ?, email_normalizado = ?, nombre = 'Cuenta borrada', password_hash = ?,
                          google_sub = NULL, ip_registro_hash = NULL, rol = 'USUARIO',
                          verificado = FALSE, activo = FALSE, version_sesion = version_sesion + 1,
                          borrada_en = ?
                      WHERE id = ?")
            ->execute([$emailBorrado, $emailBorrado, $hashInservible, $ahora, $usuarioId]);

        $bd->commit();
    } catch (Throwable $e) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        throw $e;
    }

    // Después del commit: si algo hubiera fallado antes, las fotos y los correos seguirían intactos
    foreach ($fotosABorrar as $nombre) {
        try {
            borrarImagen($nombre);
        } catch (Throwable $e) {
            error_log('No se pudo borrar la foto ' . $nombre . ': ' . $e->getMessage());
        }
    }
    mandarAvisosVotoAnulado($avisos);
}

/**
 * retirarPorBajaDelAutor del Java: sus jerseys no eliminados pasan a ELIMINADO.
 * Devuelve [ids de los jerseys retirados, nombres de las fotos que hay que borrar].
 */
function cuentaRetirarJerseysDe(PDO $bd, int $usuarioId, string $ahora): array
{
    $st = $bd->prepare("SELECT id, imagen_nombre, imagen_trasera_nombre FROM jerseys
                        WHERE usuario_id = ? AND estado <> 'ELIMINADO'
                        FOR UPDATE");
    $st->execute([$usuarioId]);
    $eliminar = $bd->prepare("UPDATE jerseys SET estado = 'ELIMINADO', eliminado_por = ?,
                                  motivo_eliminacion = 'El autor ha borrado su cuenta', fecha_eliminacion = ?
                              WHERE id = ?");
    $ids = [];
    $fotos = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $j) {
        $eliminar->execute([$usuarioId, $ahora, $j['id']]);
        $ids[] = (int) $j['id'];
        $fotos[] = $j['imagen_nombre'];
        if ($j['imagen_trasera_nombre'] !== null) {
            $fotos[] = $j['imagen_trasera_nombre'];
        }
    }
    return [$ids, $fotos];
}
