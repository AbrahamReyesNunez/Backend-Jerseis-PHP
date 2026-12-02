<?php
declare(strict_types=1);

namespace Avisos;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;
use Throwable;

/*
 * Parte 13 · Avisos por correo a TODOS los participantes (traducción de aviso/AvisosService.java y
 * aviso/TareaAvisos.java). Lo ejecuta el cron del hosting cada minuto: cron/avisos.php.
 *
 * Cuándo, como el Java (cuentas verificadas, activas y sin borrar, menos el admin):
 *   1. empieza la VOTACION                          → «¡Ya puedes votar!»
 *   2. empieza DECISION_JURADO (o ESPERA_RESULTADOS) → «Se ha cerrado la votación»
 *   3. empiezan los RESULTADOS                      → «¡Ya tenemos ganadores!» (a los ganadores, con su premio)
 * Cada aviso solo se prepara una vez: la fecha queda en configuracion.aviso_*_enviado_en (con la fila
 * bloqueada, así dos crons a la vez no lo preparan dos veces). Y solo DURANTE su fase.
 *
 * Diferencia con el Java (a mejor): PHP corta los scripts largos, así que los correos no se mandan todos
 * de golpe. Se guardan ya escritos en correos_pendientes (con las plantillas de la parte 6) y cada vuelta
 * del cron manda unos 10: unos 600 por hora, por debajo del límite del servidor de correo (720).
 * Si uno falla, se reintenta en la siguiente vuelta (hasta 5 veces): un fallo del correo ya no pierde
 * el aviso entero. Si la fase cambia antes de mandarlos todos (el admin movió las fechas), los que
 * quedan de esa fase ya no se mandan.
 *
 * Usa: calcularFase() (parte 9), resultadosCalcular() (parte 15), mensajesVotacionAbierta(),
 * mensajesVotacionCerrada(), mensajesResultados() y enviarMensaje() (parte 6), y del núcleo bd(),
 * enTransaccion(), config() y ahora().
 */

require_once __DIR__ . '/../correo/correo.php';
require_once __DIR__ . '/../fase/fase.php';
require_once __DIR__ . '/../imagenes/imagenes.php';
require_once __DIR__ . '/../jurado/dependencias.php';
require_once __DIR__ . '/../jurado/categorias.php';
require_once __DIR__ . '/../jurado/jurado.php';
require_once __DIR__ . '/../jurado/resultados.php';

/** Correos por vuelta del cron (config 'avisos.por_vuelta'). Cada minuto: unos 600 por hora. */
const POR_VUELTA = 10;
/** Después de tantos fallos seguidos, un correo se deja (queda en la tabla, con ultimo_error). */
const MAX_INTENTOS = 5;
/** Mientras se manda, un correo queda reservado: otro cron a la vez no lo coge. */
const RESERVA_SEGUNDOS = 300;

/** En qué fases se puede mandar cada aviso. */
const FASES_DE_CADA_AVISO = [
    'VOTACION_ABIERTA' => ['VOTACION'],
    'VOTACION_CERRADA' => ['DECISION_JURADO', 'ESPERA_RESULTADOS'],
    'RESULTADOS' => ['RESULTADOS'],
];

/**
 * Una vuelta del cron: prepara el aviso de la fase si toca y manda los siguientes pendientes.
 * Devuelve qué ha hecho: ['fase' => ..., 'preparados' => n, 'descartados' => n, 'enviados' => n, 'fallidos' => n].
 *
 * @param callable|null $enviar solo para las pruebas (por defecto, enviarMensaje() de la parte 6)
 */
function ejecutar(PDO $bd, ?DateTimeImmutable $ahora = null, ?callable $enviar = null): array
{
    $ahora ??= \ahora();
    [$fase, $preparados, $descartados] = prepararAvisos($bd, $ahora);
    [$enviados, $fallidos] = mandarPendientes($bd, $ahora, $enviar ?? \enviarMensaje(...));
    return [
        'fase' => $fase,
        'preparados' => $preparados,
        'descartados' => $descartados,
        'enviados' => $enviados,
        'fallidos' => $fallidos,
    ];
}

/**
 * AvisosService.comprobar(): con la fila de configuracion bloqueada, si estamos en una fase cuyo aviso
 * no se ha preparado, lo marca y guarda un correo por participante. Devuelve [fase, preparados, descartados].
 */
function prepararAvisos(PDO $bd, DateTimeImmutable $ahora): array
{
    return conReintentos(fn() => \enTransaccion(function (PDO $bd) use ($ahora): array {
        // Bloqueamos la fila: si hubiera dos crons a la vez, el segundo espera y ya ve el aviso marcado
        $c = $bd->query('SELECT * FROM configuracion WHERE id = 1 FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
        if ($c === false) {
            throw new RuntimeException('Falta la fila de configuración (id = 1): ver sql/esquema.sql');
        }
        $fase = \calcularFase($c, $ahora); // PREPARACION si falta alguna fecha: no se avisa de nada
        $preparados = 0;
        $enlace = urlPublica();

        if ($fase === 'VOTACION' && $c['aviso_votacion_enviado_en'] === null) {
            marcarAviso($bd, 'aviso_votacion_enviado_en', $ahora);
            $todos = participantes($bd);
            $preparados += guardar($bd, 'VOTACION_ABIERTA', $todos,
                \mensajesVotacionAbierta($todos, utc($c['fin_votacion']), $enlace), $ahora);
        }
        if (in_array($fase, ['DECISION_JURADO', 'ESPERA_RESULTADOS'], true)
            && $c['aviso_fin_votacion_enviado_en'] === null) {
            marcarAviso($bd, 'aviso_fin_votacion_enviado_en', $ahora);
            $todos = participantes($bd);
            $preparados += guardar($bd, 'VOTACION_CERRADA', $todos,
                \mensajesVotacionCerrada($todos, utc($c['publicacion_resultados']), $enlace), $ahora);
        }
        if ($fase === 'RESULTADOS' && $c['aviso_resultados_enviado_en'] === null) {
            marcarAviso($bd, 'aviso_resultados_enviado_en', $ahora);
            $todos = participantes($bd);
            [$premios, $premioPorEmail] = premios($bd);
            $preparados += guardar($bd, 'RESULTADOS', $todos,
                \mensajesResultados($todos, $premios, $premioPorEmail, $enlace), $ahora);
        }
        if ($preparados > 0) {
            error_log("Avisos: $preparados correos preparados (fase $fase)");
        }
        return [$fase, $preparados, descartarFueraDeFase($bd, $fase)];
    }));
}

/**
 * Manda los siguientes pendientes (como mucho avisos.por_vuelta). Primero los reserva en una transacción
 * corta (otro cron a la vez coge los siguientes) y después los manda uno a uno. Devuelve [enviados, fallidos].
 */
function mandarPendientes(PDO $bd, DateTimeImmutable $ahora, callable $enviar): array
{
    $momento = $ahora->format('Y-m-d H:i:s');
    $ids = conReintentos(fn() => \enTransaccion(function (PDO $bd) use ($ahora, $momento): array {
        $consulta = $bd->prepare('SELECT id FROM correos_pendientes
                                  WHERE enviado_en IS NULL AND intentos < ' . MAX_INTENTOS . '
                                    AND (reservado_hasta IS NULL OR reservado_hasta <= ?)
                                  ORDER BY id LIMIT ' . porVuelta() . ' FOR UPDATE');
        $consulta->execute([$momento]);
        $ids = array_map('intval', $consulta->fetchAll(PDO::FETCH_COLUMN));
        if ($ids !== []) {
            $marcas = implode(', ', array_fill(0, count($ids), '?'));
            $bd->prepare("UPDATE correos_pendientes SET reservado_hasta = ? WHERE id IN ($marcas)")
                ->execute([$ahora->modify('+' . RESERVA_SEGUNDOS . ' seconds')->format('Y-m-d H:i:s'), ...$ids]);
        }
        return $ids;
    }));

    $enviados = 0;
    $fallidos = 0;
    $leer = $bd->prepare('SELECT para, asunto, texto, html FROM correos_pendientes WHERE id = ?');
    foreach ($ids as $id) {
        $leer->execute([$id]);
        $mensaje = $leer->fetch(PDO::FETCH_ASSOC);
        if ($mensaje === false) {
            continue; // lo ha borrado otro cron (la fase cambió): ya no se manda
        }
        try {
            $enviar($mensaje);
            $bd->prepare('UPDATE correos_pendientes SET enviado_en = ?, reservado_hasta = NULL WHERE id = ?')
                ->execute([$momento, $id]);
            $enviados++;
        } catch (Throwable $e) {
            $fallidos++;
            error_log("Avisos: no se pudo enviar el correo $id a {$mensaje['para']}: " . $e->getMessage());
            $bd->prepare('UPDATE correos_pendientes
                          SET intentos = intentos + 1, ultimo_error = ?, reservado_hasta = NULL WHERE id = ?')
                ->execute([mb_substr($e->getMessage(), 0, 500), $id]);
        }
    }
    return [$enviados, $fallidos];
}

// ===================== Por dentro =====================

/**
 * A quién se avisa: las cuentas que pueden entrar (verificadas, activas y sin borrar) MENOS el admin, que
 * no participa. Con las claves que piden las plantillas de la parte 6.
 */
function participantes(PDO $bd): array
{
    $consulta = $bd->query("SELECT id, email, nombre FROM usuarios
                            WHERE verificado = 1 AND activo = 1 AND borrada_en IS NULL AND rol <> 'ADMIN'
                            ORDER BY id");
    return $consulta->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Guarda un correo por participante. Las plantillas de la parte 6 devuelven un mensaje por persona, en
 * el mismo orden. Si quedaban correos sin mandar de este mismo aviso (se volvió a abrir su fase), se
 * cambian por los nuevos.
 */
function guardar(PDO $bd, string $tipo, array $destinatarios, array $mensajes, DateTimeImmutable $ahora): int
{
    if (count($mensajes) !== count($destinatarios)) {
        throw new RuntimeException("Avisos: la plantilla de $tipo no ha devuelto un correo por participante");
    }
    $bd->prepare('DELETE FROM correos_pendientes WHERE tipo = ? AND enviado_en IS NULL')->execute([$tipo]);
    $insertar = $bd->prepare('INSERT INTO correos_pendientes (tipo, usuario_id, para, asunto, texto, html, creado_en)
                              VALUES (?, ?, ?, ?, ?, ?, ?)');
    foreach ($mensajes as $i => $m) {
        $insertar->execute([$tipo, (int) $destinatarios[$i]['id'], $m['para'], $m['asunto'], $m['texto'], $m['html'],
            $ahora->format('Y-m-d H:i:s')]);
    }
    return count($mensajes);
}

/** Los que quedan sin mandar de un aviso cuya fase ya ha pasado (o aún no ha llegado) no se mandan. */
function descartarFueraDeFase(PDO $bd, string $fase): int
{
    $validos = array_keys(array_filter(FASES_DE_CADA_AVISO, fn(array $fases) => in_array($fase, $fases, true)));
    $sql = 'DELETE FROM correos_pendientes WHERE enviado_en IS NULL';
    if ($validos !== []) {
        $sql .= ' AND tipo NOT IN (' . implode(', ', array_fill(0, count($validos), '?')) . ')';
    }
    $borrar = $bd->prepare($sql);
    $borrar->execute($validos);
    if ($borrar->rowCount() > 0) {
        error_log("Avisos: {$borrar->rowCount()} correos sin mandar descartados (la fase ahora es $fase)");
    }
    return $borrar->rowCount();
}

/** Columna de configuracion de un aviso (solo estas tres: el nombre va dentro del SQL). */
function marcarAviso(PDO $bd, string $columna, DateTimeImmutable $ahora): void
{
    if (!in_array($columna, ['aviso_votacion_enviado_en', 'aviso_fin_votacion_enviado_en',
        'aviso_resultados_enviado_en'], true)) {
        throw new RuntimeException("Columna de aviso desconocida: $columna");
    }
    $bd->prepare("UPDATE configuracion SET $columna = ? WHERE id = 1")->execute([$ahora->format('Y-m-d H:i:s')]);
}

/**
 * AvisosService.avisarResultados(): la lista de premios con su ganador (para todos) y, para cada autor
 * de un jersey ganador, el nombre de su premio. Los premios, de ResultadosService (parte 15).
 */
function premios(PDO $bd): array
{
    $lista = [];
    $premioPorEmail = [];
    $autorDe = $bd->prepare('SELECT u.email FROM jerseys j JOIN usuarios u ON u.id = j.usuario_id WHERE j.id = ?');
    foreach (\resultadosCalcular()['premios'] as $p) {
        $lista[] = ['premio' => $p['nombre'], 'autor' => $p['ganador']['autor'] ?? null];
        if ($p['ganador'] !== null) {
            $autorDe->execute([(int) $p['ganador']['jerseyId']]);
            $email = $autorDe->fetchColumn();
            if ($email !== false) {
                $premioPorEmail[$email] = $p['nombre'];
            }
        }
    }
    return [$lista, $premioPorEmail];
}

/**
 * Si dos crons a la vez chocan en la BD (interbloqueo, SQLSTATE 40001), MySQL deshace la transacción de
 * uno de los dos: se repite (hasta 3 veces), como hace la parte 11 con el límite de peticiones.
 */
function conReintentos(callable $trabajo): mixed
{
    for ($intento = 1; ; $intento++) {
        try {
            return $trabajo();
        } catch (\PDOException $e) {
            if ($intento >= 3 || $e->getCode() !== '40001') {
                throw $e;
            }
            usleep(random_int(50_000, 250_000));
        }
    }
}

function porVuelta(): int
{
    return max(1, (int) \config('avisos.por_vuelta', POR_VUELTA));
}

/** La web, para el botón de los correos (app.url-publica del Java). */
function urlPublica(): string
{
    $url = \config('url_publica');
    if (!is_string($url) || $url === '') {
        throw new RuntimeException('Falta url_publica en config.php');
    }
    return $url;
}

/** Un DATETIME de la BD (en UTC) como fecha, para las plantillas (que lo pasan a la hora de Madrid). */
function utc(string $fecha): DateTimeImmutable
{
    return new DateTimeImmutable($fecha, new DateTimeZone('UTC'));
}
