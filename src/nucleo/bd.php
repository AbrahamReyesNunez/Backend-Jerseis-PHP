<?php
/*
 * Conexión con MySQL. Los datos (dsn, usuario, contraseña) están en config.php → 'bd'.
 *
 * Reglas del equipo:
 *  - Consultas preparadas SIEMPRE. Nunca se mete un dato del usuario dentro del texto SQL:
 *        $consulta = bd()->prepare('SELECT nombre FROM usuarios WHERE id = ?');
 *        $consulta->execute([$id]);
 *        $fila = $consulta->fetch();            // array asociativo, o false si no hay
 *  - Horas en UTC: la conexión se pone en UTC al abrirse.
 *
 * Cómo salen los datos (consultas preparadas de verdad, sin emular):
 *  - Números enteros como int de PHP; DECIMAL y DATETIME como texto.
 *  - BOOLEAN es TINYINT en MySQL: sale 0 o 1. Para el JSON, (bool) $fila['activo'].
 */

declare(strict_types=1);

/** La conexión (una por petición: se abre la primera vez que se pide). */
function bd(): PDO
{
    if (EstadoNucleo::$bd === null) {
        $pdo = new PDO((string) config('bd.dsn'), (string) config('bd.usuario'), (string) config('bd.password'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 10,
        ]);
        $pdo->exec('SET NAMES utf8mb4');
        $pdo->exec("SET time_zone = '+00:00'");
        // Cada consulta ve lo último que han guardado las demás transacciones. Con el que trae MySQL
        // (REPEATABLE READ) fallan las protecciones de "dos peticiones a la vez" (votar, subir jerseys...).
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        EstadoNucleo::$bd = $pdo;
    }
    return EstadoNucleo::$bd;
}

/**
 * Ejecuta $trabajo dentro de una transacción (lo que en Java es @Transactional):
 * si todo va bien, la confirma; si salta cualquier error (también un error()), la deshace.
 * Si ya había una transacción abierta, se une a ella.
 *
 *     $voto = enTransaccion(function (PDO $bd) use ($usuarioId) {
 *         $bd->prepare('SELECT id FROM usuarios WHERE id = ? FOR UPDATE')->execute([$usuarioId]);
 *         ...
 *         return $nuevoVoto;
 *     });
 */
function enTransaccion(callable $trabajo): mixed
{
    $pdo = bd();
    if ($pdo->inTransaction()) {
        return $trabajo($pdo);
    }
    $pdo->beginTransaction();
    try {
        $resultado = $trabajo($pdo);
        $pdo->commit();
        return $resultado;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
