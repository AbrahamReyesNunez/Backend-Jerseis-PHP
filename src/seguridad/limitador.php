<?php
/**
 * Límite de peticiones por IP (traducción de seguridad/LimitadorPeticiones.java).
 * Frena a quien prueba contraseñas a lo bruto o crea cuentas con un script.
 *
 * Funciona como un CUBO DE FICHAS (igual que Bucket4j en el Java):
 *   - Cada IP tiene un cubo por acción, que empieza lleno (p. ej. 30 fichas).
 *   - Cada petición gasta 1 ficha. Si el cubo está vacío → 429 DEMASIADAS_PETICIONES.
 *   - El cubo se rellena poco a poco (30 fichas por minuto = una cada 2 segundos).
 *
 * Diferencia con el Java: en PHP cada petición es un proceso nuevo y no hay memoria
 * compartida, así que los cubos se guardan en la tabla limites_peticiones de MySQL
 * (con la fila bloqueada, para que dos peticiones a la vez no gasten la misma ficha).
 * No se guarda la IP, sino su hashSeguro().
 *
 * Uso, al principio de la ruta y ANTES de abrir ninguna transacción propia:
 *     comprobarLimite(LIMITE_LOGIN);
 */

declare(strict_types=1);

const LIMITE_LOGIN = 'LOGIN';
const LIMITE_REGISTRO = 'REGISTRO';
const LIMITE_REENVIAR_VERIFICACION = 'REENVIAR_VERIFICACION';
const LIMITE_RECUPERAR_PASSWORD = 'RECUPERAR_PASSWORD';

/**
 * Los mismos valores que app.limites.* en application.properties (periodo en segundos).
 * config.php puede cambiarlos con 'limites' => ['login' => ['capacidad' => 30, 'periodo' => 60], ...].
 */
const LIMITES_POR_DEFECTO = [
    LIMITE_LOGIN => ['capacidad' => 30, 'periodo' => 60],
    LIMITE_REGISTRO => ['capacidad' => 30, 'periodo' => 600],
    LIMITE_REENVIAR_VERIFICACION => ['capacidad' => 10, 'periodo' => 600],
    LIMITE_RECUPERAR_PASSWORD => ['capacidad' => 10, 'periodo' => 600],
];

/**
 * Gasta una ficha del cubo de esa IP para esa acción, o responde 429 si no quedan.
 *
 * @param string      $accion  una de las constantes LIMITE_*
 * @param string|null $ip      por defecto, ipRealCliente()
 * @param int|null    $ahoraMs solo para las pruebas (milisegundos desde 1970, UTC)
 */
function comprobarLimite(string $accion, ?string $ip = null, ?int $ahoraMs = null): void
{
    [$capacidad, $periodo] = limiteDe($accion);
    $claveIp = hashSeguro($ip ?? ipRealCliente());
    $ahoraMs ??= (int) floor(microtime(true) * 1000);
    $msPorFicha = $periodo * 1000 / $capacidad;

    $pdo = bd();
    $transaccionPropia = !$pdo->inTransaction();

    for ($intento = 1; ; $intento++) {
        try {
            if ($transaccionPropia) {
                $pdo->beginTransaction();
            }
            // Crea el cubo lleno si no existía; si ya existía, no lo toca (pero bloquea la fila)
            $pdo->prepare(
                'INSERT INTO limites_peticiones (accion, ip_hash, fichas, actualizado_ms) VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE accion = accion'
            )->execute([$accion, $claveIp, $capacidad, $ahoraMs]);

            $consulta = $pdo->prepare(
                'SELECT fichas, actualizado_ms FROM limites_peticiones WHERE accion = ? AND ip_hash = ? FOR UPDATE'
            );
            $consulta->execute([$accion, $claveIp]);
            $cubo = $consulta->fetch(PDO::FETCH_ASSOC);

            // Rellenar las fichas que tocan por el tiempo pasado, sin pasar de la capacidad
            $pasadoMs = max(0, $ahoraMs - (int) $cubo['actualizado_ms']);
            $fichas = min((float) $capacidad, (float) $cubo['fichas'] + $pasadoMs / $msPorFicha);

            $permitido = $fichas >= 1 - 1e-9;
            if ($permitido) {
                $fichas = max(0.0, $fichas - 1);
            }
            $pdo->prepare('UPDATE limites_peticiones SET fichas = ?, actualizado_ms = ? WHERE accion = ? AND ip_hash = ?')
                ->execute([$fichas, $ahoraMs, $accion, $claveIp]);

            if ($transaccionPropia) {
                $pdo->commit();
            }
            break;
        } catch (PDOException $e) {
            if ($transaccionPropia && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // Interbloqueo entre dos peticiones a la vez (SQLSTATE 40001): se reintenta
            if ($transaccionPropia && $intento < 3 && $e->getCode() === '40001') {
                continue;
            }
            throw $e;
        }
    }

    if ($transaccionPropia) {
        limpiarCubosViejos($ahoraMs);
    }

    if (!$permitido) {
        $segundos = max(1, (int) ceil((1 - $fichas) * $msPorFicha / 1000));
        error(429, 'DEMASIADAS_PETICIONES',
            'Demasiados intentos seguidos. Espera ' . $segundos . ' segundos y vuelve a probar.');
    }
}

/** [capacidad, periodo en segundos] de una acción. */
function limiteDe(string $accion): array
{
    if (!isset(LIMITES_POR_DEFECTO[$accion])) {
        throw new InvalidArgumentException('Acción de límite desconocida: ' . $accion);
    }
    $nombre = strtolower($accion);
    $capacidad = (int) config("limites.$nombre.capacidad", LIMITES_POR_DEFECTO[$accion]['capacidad']);
    $periodo = (int) config("limites.$nombre.periodo", LIMITES_POR_DEFECTO[$accion]['periodo']);
    if ($capacidad < 1 || $periodo < 1) {
        throw new RuntimeException("limites.$nombre: capacidad y periodo tienen que ser 1 o más");
    }
    return [$capacidad, $periodo];
}

/**
 * Un cubo que lleva un periodo entero sin usarse ya está lleno otra vez: es lo mismo que
 * no tenerlo. Una de cada 100 veces se borran esos, para que la tabla no crezca sin fin
 * (en el Java, el tope MAX_CUBOS cumple esta función).
 */
function limpiarCubosViejos(int $ahoraMs): void
{
    if (random_int(1, 100) !== 1) {
        return;
    }
    $periodoMaximo = 0;
    foreach (array_keys(LIMITES_POR_DEFECTO) as $accion) {
        $periodoMaximo = max($periodoMaximo, limiteDe($accion)[1]);
    }
    bd()->prepare('DELETE FROM limites_peticiones WHERE actualizado_ms < ?')
        ->execute([$ahoraMs - $periodoMaximo * 1000]);
}
