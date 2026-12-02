<?php
/**
 * Pruebas de la parte 9 (fases y galería), sacadas de FaseServiceTest, FlujoCompletoTest y del código Java.
 * Se ejecuta desde la raíz del repositorio:
 *     php pruebas/fase/casos.php
 *
 * Usa el núcleo de verdad (parte 1), con una configuración temporal: no toca vuestro config.php
 * (variable CONFIG_JERSEYS, como pruebas/nucleo/casos.php).
 *
 * Parte A: sin base de datos (cálculo de la fase, lectura y orden de las fechas, barajado).
 * Parte B: con MySQL o MariaDB (en XAMPP, usuario root sin contraseña). Crea la base de datos
 *   "jerseys_pruebas_parte09" y la BORRA al empezar y al acabar. Otra conexión: variables BD_HOST,
 *   BD_PUERTO, BD_USUARIO y BD_PASSWORD. Si no puede conectar, se saltan las partes B y C.
 *   Las tablas son las de verdad, de sql/esquema.sql (parte 2). Mientras ese archivo no esté en main,
 *   unas mínimas con las mismas columnas.
 * Parte C: con la misma base de datos, arranca servidor.php (el backend de verdad, con php -S en
 *   127.0.0.1:8009) y llama a las 4 rutas por HTTP con tokens de verdad. Comprueba lo que la B no ve:
 *   el 401/403, el cuerpo del PUT y los tokens malos en la galería. Necesita vendor/ (composer install).
 */

declare(strict_types=1);

use Firebase\JWT\JWT;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const BASE = 'jerseys_pruebas_parte09';
const PUERTO_WEB = 8009;
const CLAVE_JWT = 'clave-de-pruebas-del-jwt-de-la-parte-9-con-mas-de-32-caracteres';
const CLAVE_HASH = 'clave-de-pruebas-del-hash-de-la-parte-9-con-mas-de-32-caracteres';
const ADMIN = 1;
const ANA = 2;
const BETO = 3;
const CARLA = 4;
const DESACTIVADO = 5;
const CAMBIO_PASSWORD = 6; // cambió la contraseña: sus tokens viejos (versión de sesión 0) ya no valen

// ----- Conexión con MySQL y configuración temporal -----

$host = getenv('BD_HOST') ?: '127.0.0.1';
$puerto = getenv('BD_PUERTO') ?: '3306';
$usuarioBd = getenv('BD_USUARIO') ?: 'root';
$passwordBd = (string) getenv('BD_PASSWORD');
$dsnBd = "mysql:host=$host;port=$puerto;charset=utf8mb4";

$config = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'config-pruebas-parte09-' . getmypid() . '.php';
file_put_contents($config, '<?php return ' . var_export([
    'bd' => ['dsn' => "mysql:host=$host;port=$puerto;dbname=" . BASE . ';charset=utf8mb4',
        'usuario' => $usuarioBd, 'password' => $passwordBd],
    'jwt' => ['secreto' => CLAVE_JWT, 'expiracion_horas' => 12],
    'hash' => ['secreto' => CLAVE_HASH],
    'imagenes' => ['url_base' => '/imagenes/'],
], true) . ';');
putenv("CONFIG_JERSEYS=$config");
register_shutdown_function(fn() => @unlink($config));

// El núcleo de verdad: error() lanza ErrorApi, bd() abre la BD de prueba, ahora() es la hora UTC...
require_once __DIR__ . '/../../src/nucleo/arranque.php';
require_once __DIR__ . '/../../src/fase/fase.php';

// ----- Mini marco de pruebas -----

$fallos = 0;
$total = 0;

function caso(string $numero, string $nombre, callable $prueba): void
{
    global $fallos, $total;
    $total++;
    try {
        $prueba();
        echo "  OK    $numero  $nombre\n";
    } catch (Throwable $e) {
        $fallos++;
        echo "  FALLA $numero  $nombre\n        " . get_class($e) . ': ' . $e->getMessage() . "\n";
    }
}

function igual(mixed $esperado, mixed $obtenido, string $que = ''): void
{
    if ($esperado !== $obtenido) {
        $json = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        throw new RuntimeException(($que === '' ? '' : "$que: ") . 'esperado ' . json_encode($esperado, $json)
            . ', obtenido ' . json_encode($obtenido, $json));
    }
}

/** Comprueba que $hacer termina en error(): estado y codigo; y, si se dan, mensaje y campos. */
function daError(callable $hacer, int $estado, string $codigo, ?string $mensaje = null, ?array $campos = null): void
{
    try {
        $hacer();
    } catch (ErrorApi $e) {
        igual([$estado, $codigo], [$e->estado, $e->codigo], 'error');
        if ($mensaje !== null) {
            igual($mensaje, $e->getMessage(), 'mensaje');
        }
        if ($campos !== null) {
            igual($campos, $e->campos, 'campos');
        }
        return;
    }
    throw new RuntimeException("Tenía que dar $estado $codigo y no dio ningún error");
}

// ----- Ayudantes -----

function enUtc(string $texto): DateTimeImmutable
{
    return new DateTimeImmutable($texto, new DateTimeZone('UTC'));
}

/** Una hora de diciembre de 2026 en España (UTC+1), como espana() de FaseServiceTest. */
function espana(int $dia, int $hora, int $minuto): DateTimeImmutable
{
    $local = sprintf('2026-12-%02d %02d:%02d:00', $dia, $hora, $minuto);
    return (new DateTimeImmutable($local, new DateTimeZone('Europe/Madrid')))->setTimezone(new DateTimeZone('UTC'));
}

/** Fila de la tabla configuracion (DATETIME en UTC) con las fechas en el orden del Java. Las que falten, null. */
function fila(?DateTimeImmutable ...$fechas): array
{
    $fila = [];
    foreach (array_values(Fase\FECHAS) as $i => $columna) {
        $fila[$columna] = isset($fechas[$i]) ? fechaBd($fechas[$i]) : null;
    }
    return $fila;
}

/** Las 6 fechas como las deja leerFechas(): nombre del JSON => fecha. */
function fechas(DateTimeImmutable ...$f): array
{
    return array_combine(array_keys(Fase\FECHAS), $f);
}

/** Cuerpo del PUT con las 6 fechas en texto. */
function cuerpo(string ...$textos): array
{
    return array_combine(array_keys(Fase\FECHAS), $textos);
}

/** Las 6 fechas a tantas horas de ahora (negativas = pasado), como hace FlujoCompletoTest. */
function aHoras(int ...$horas): array
{
    $ahora = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    return fechas(...array_map(fn(int $h) => $ahora->modify(sprintf('%+d hours', $h)), $horas));
}

/** Horas de cada fecha para estar en cada fase. */
const EN_FASE = [
    'PREPARACION' => [1, 2, 3, 4, 5, 6],
    'SUBIDA' => [-1, 1, 2, 3, 4, 5],
    'ESPERA' => [-3, -2, 1, 2, 3, 4],
    'VOTACION' => [-3, -2, -1, 1, 2, 3],
    'DECISION_JURADO' => [-4, -3, -2, -1, 1, 2],
    'ESPERA_RESULTADOS' => [-5, -4, -3, -2, -1, 1],
    'RESULTADOS' => [-6, -5, -4, -3, -2, -1],
];

function ponerFase(string $fase): array
{
    return Fase\cambiarFechas(bd(), aHoras(...EN_FASE[$fase]));
}

function avisos(): array
{
    return array_values(bd()->query('SELECT aviso_votacion_enviado_en, aviso_fin_votacion_enviado_en,
                                            aviso_resultados_enviado_en
                                     FROM configuracion WHERE id = 1')->fetch(PDO::FETCH_ASSOC));
}

function marcarAvisos(): void
{
    bd()->exec("UPDATE configuracion SET aviso_votacion_enviado_en = '2026-12-01 10:00:00',
                                         aviso_fin_votacion_enviado_en = '2026-12-01 10:00:00',
                                         aviso_resultados_enviado_en = '2026-12-01 10:00:00'");
}

function configuracion(): array
{
    return bd()->query('SELECT * FROM configuracion')->fetch(PDO::FETCH_ASSOC);
}

/**
 * Ejecuta un archivo .sql sentencia a sentencia, como ejecutarArchivoSql() de pruebas/bd/casos.php
 * (parte 2): se saltan las líneas de comentario (--) y cada sentencia acaba en ";" al final de una línea.
 */
function cargarSql(PDO $bd, string $archivo): void
{
    $lineas = file($archivo);
    if ($lineas === false) {
        throw new RuntimeException("No se puede leer $archivo");
    }
    $lineas = array_filter($lineas, fn(string $l) => !str_starts_with(ltrim($l), '--'));
    foreach (preg_split('/;\s*$/m', implode('', $lineas)) as $sentencia) {
        if (trim($sentencia) !== '') {
            $bd->exec($sentencia);
        }
    }
}

// ----- Ayudantes de la parte C (HTTP) -----

/** Un token de sesión de verdad (como el del login, parte 4), con esa versión de sesión. */
function token(int $usuario, int $versionSesion = 0): string
{
    return crearToken($usuario, $versionSesion);
}

/** Un token bien firmado pero que caducó ayer. */
function tokenCaducado(int $usuario): string
{
    return JWT::encode(['sub' => (string) $usuario, 'ses' => 0, 'iat' => time() - 2 * 86400, 'exp' => time() - 86400],
        CLAVE_JWT, 'HS256');
}

/** Petición a servidor.php: [código HTTP, JSON]. $token: lo que va detrás de "Bearer ", o null. */
function pedir(string $metodo, string $ruta, ?string $token = null, string $cuerpo = ''): array
{
    $cabeceras = ['Content-Type: application/json'];
    if ($token !== null) {
        $cabeceras[] = "Authorization: Bearer $token";
    }
    $contexto = stream_context_create(['http' => [
        'method' => $metodo, 'header' => $cabeceras, 'content' => $cuerpo, 'ignore_errors' => true,
    ]]);
    $flujo = @fopen('http://127.0.0.1:' . PUERTO_WEB . $ruta, 'r', false, $contexto);
    if ($flujo === false) {
        throw new RuntimeException("servidor.php no responde a $metodo $ruta");
    }
    $estado = (int) explode(' ', stream_get_meta_data($flujo)['wrapper_data'][0])[1];
    $texto = (string) stream_get_contents($flujo);
    fclose($flujo);
    $json = json_decode($texto, true);
    if ($json === null) {
        throw new RuntimeException("$metodo $ruta dio $estado sin JSON: " . mb_substr($texto, 0, 300));
    }
    return [$estado, $json];
}

/** Comprueba una respuesta de error entera: estado HTTP y {"codigo", "mensaje", "campos"}. */
function respuestaError(array $respuesta, int $estado, string $codigo, string $mensaje, ?array $campos = null): void
{
    igual([$estado, ['codigo' => $codigo, 'mensaje' => $mensaje, 'campos' => $campos]], $respuesta);
}

/** Cuerpo del PUT con las 6 fechas a tantas horas de ahora, como las manda un navegador (toISOString). */
function cuerpoIso(int ...$horas): array
{
    return array_map(fn(DateTimeImmutable $f) => $f->format('Y-m-d\TH:i:s.v\Z'), aHoras(...$horas));
}

// ===================== Parte A: sin base de datos =====================

echo "Parte A: sin base de datos\n";

$calendario = fila(espana(6, 12, 0), espana(10, 12, 0), espana(10, 12, 0), espana(13, 12, 0),
    espana(14, 12, 0), espana(16, 12, 0));

caso('A1', 'Calendario real: las fases cambian a las 12:00 de España', function () use ($calendario): void {
    $esperado = [
        [6, 11, 59, 'PREPARACION'],
        [6, 12, 0, 'SUBIDA'],
        [10, 11, 59, 'SUBIDA'],
        [10, 12, 0, 'VOTACION'], // la subida acaba justo cuando empieza la votación: no hay ESPERA
        [13, 11, 59, 'VOTACION'],
        [13, 12, 0, 'DECISION_JURADO'],
        [14, 12, 0, 'ESPERA_RESULTADOS'],
        [16, 11, 59, 'ESPERA_RESULTADOS'],
        [16, 12, 0, 'RESULTADOS'],
    ];
    foreach ($esperado as [$dia, $hora, $minuto, $fase]) {
        igual($fase, calcularFase($calendario, espana($dia, $hora, $minuto)), "$dia dic $hora:$minuto");
    }
});

caso('A2', 'Las 12:00 de España son las 11:00Z', function (): void {
    igual('2026-12-06T11:00:00Z', Fase\iso(espana(6, 12, 0)));
    igual('2026-12-16T11:00:00Z', Fase\iso(espana(16, 12, 0)));
});

caso('A3', 'Sin todas las fechas: PREPARACION', function () use ($calendario): void {
    igual('PREPARACION', calcularFase(fila(), espana(10, 12, 0)), 'sin ninguna');
    $sinUna = $calendario;
    $sinUna['fin_jurado'] = null;
    igual('PREPARACION', calcularFase($sinUna, espana(16, 12, 0)), 'sin fin_jurado');
});

caso('A4', 'Un minuto antes y un minuto después de cada fecha', function (): void {
    $dias = [6, 10, 11, 13, 14, 16]; // con un día de ESPERA entre la subida y la votación
    $c = fila(...array_map(fn(int $dia) => espana($dia, 12, 0), $dias));
    $antesYDespues = [
        ['PREPARACION', 'SUBIDA'], ['SUBIDA', 'ESPERA'], ['ESPERA', 'VOTACION'],
        ['VOTACION', 'DECISION_JURADO'], ['DECISION_JURADO', 'ESPERA_RESULTADOS'], ['ESPERA_RESULTADOS', 'RESULTADOS'],
    ];
    foreach ($dias as $i => $dia) {
        igual($antesYDespues[$i][0], calcularFase($c, espana($dia, 11, 59)), "$dia dic 11:59");
        igual($antesYDespues[$i][1], calcularFase($c, espana($dia, 12, 1)), "$dia dic 12:01");
    }
});

caso('A5', 'Fin del jurado = publicación: no hay ESPERA_RESULTADOS', function (): void {
    $c = fila(espana(6, 12, 0), espana(10, 12, 0), espana(10, 12, 0), espana(13, 12, 0),
        espana(14, 12, 0), espana(14, 12, 0));
    igual('DECISION_JURADO', calcularFase($c, espana(14, 11, 59)));
    igual('RESULTADOS', calcularFase($c, espana(14, 12, 0)));
});

caso('A6', 'Fechas en UTC con Z', function (): void {
    $f = Fase\leerFechas(cuerpo('2026-12-06T11:00:00Z', '2026-12-10T11:00:00Z', '2026-12-10T11:00:00Z',
        '2026-12-13T11:00:00Z', '2026-12-14T11:00:00Z', '2026-12-16T11:00:00Z'));
    igual('2026-12-06T11:00:00Z', Fase\iso($f['inicioSubida']));
    igual('2026-12-13T11:00:00Z', Fase\iso($f['finVotacion']));
    igual('2026-12-16T11:00:00Z', Fase\iso($f['publicacionResultados']));
});

caso('A7', 'Fechas con desfase: se pasan a UTC', function (): void {
    igual('2026-12-06T11:00:00Z', Fase\iso(Fase\leerFecha('2026-12-06T12:00:00+01:00')));
    igual('2026-12-06T17:30:00Z', Fase\iso(Fase\leerFecha('2026-12-06T12:00:00-05:30')));
    igual('2026-12-06T11:00:00Z', Fase\iso(Fase\leerFecha('2026-12-06T12:00+01')));
    igual('2026-12-05T23:30:00Z', Fase\iso(Fase\leerFecha('2026-12-06T00:30:00+01:00')), 'cambia de día');
});

caso('A8', 'Sin segundos, con decimales, en minúsculas o con espacios', function (): void {
    igual('2026-12-06T11:00:00Z', Fase\iso(Fase\leerFecha('2026-12-06T11:00Z')));
    igual('2026-12-06T11:00:00Z', Fase\iso(Fase\leerFecha('2026-12-06T11:00:00.999999Z')), 'decimales cortados');
    igual('2026-12-06T11:00:00Z', Fase\iso(Fase\leerFecha('2026-12-06t11:00:00z')));
    igual('2026-12-06T11:00:00Z', Fase\iso(Fase\leerFecha('  2026-12-06T11:00:00Z  ')));
});

caso('A9', 'Un número (o un número entre comillas) son segundos desde 1970', function (): void {
    igual('2026-12-06T11:00:00Z', Fase\iso(Fase\leerFecha(1796554800)));
    igual('2026-12-06T11:00:00Z', Fase\iso(Fase\leerFecha('1796554800')));
    igual('2026-12-06T11:00:00Z', Fase\iso(Fase\leerFecha(1796554800.75)));
});

caso('A10', 'Falta una fecha, es null o es "": 400 DATOS_INVALIDOS', function (): void {
    $bien = cuerpo(...array_fill(0, 6, '2026-12-06T11:00:00Z'));
    $sinCampo = $bien;
    unset($sinCampo['finJurado']);
    $conNull = $bien;
    $conNull['finJurado'] = null;
    $vacia = $bien;
    $vacia['finJurado'] = '  ';
    foreach ([$sinCampo, $conNull, $vacia] as $c) {
        daError(fn() => Fase\leerFechas($c), 400, 'DATOS_INVALIDOS', 'Revisa los datos enviados',
            ['finJurado' => 'no debe ser nulo']);
    }
});

caso('A11', 'Faltan todas: las 6 en "campos"', function (): void {
    daError(fn() => Fase\leerFechas([]), 400, 'DATOS_INVALIDOS', null,
        array_fill_keys(array_keys(Fase\FECHAS), 'no debe ser nulo'));
});

caso('A12', 'Fecha que no se puede leer: 400 JSON_INVALIDO', function (): void {
    $malas = ['mañana', '2026-12-06', '2026-12-06T11:00:00', '2026-12-06 11:00:00Z', '2026-02-30T11:00:00Z',
        '2026-12-06T24:00:00Z', '2026-12-06T11:60:00Z', '2026-12-06T11:00:00+19:00', '06/12/2026',
        true, ['2026-12-06T11:00:00Z'], new stdClass(), 1.0e30];
    foreach ($malas as $mala) {
        daError(fn() => Fase\leerFecha($mala), 400, 'JSON_INVALIDO', 'El cuerpo de la petición no es un JSON válido');
    }
});

caso('A13', 'Una ilegible y otra que falta: gana JSON_INVALIDO (como Jackson)', function (): void {
    $c = cuerpo(...array_fill(0, 6, '2026-12-06T11:00:00Z'));
    unset($c['inicioSubida']);
    $c['publicacionResultados'] = 'mañana';
    daError(fn() => Fase\leerFechas($c), 400, 'JSON_INVALIDO');
});

caso('A14', 'Calendario real: el orden es correcto', function (): void {
    Fase\comprobarOrden(fechas(espana(6, 12, 0), espana(10, 12, 0), espana(10, 12, 0), espana(13, 12, 0),
        espana(14, 12, 0), espana(16, 12, 0)));
});

caso('A15', 'Fin del jurado antes que fin de la votación: 400 FECHAS_INCORRECTAS', function (): void {
    $t = enUtc('2026-12-02 10:00:00');
    $mas = fn(int $segundos) => $t->modify("+$segundos seconds");
    daError(fn() => Fase\comprobarOrden(fechas($t, $mas(10), $mas(20), $mas(30), $mas(25), $mas(40))),
        400, 'FECHAS_INCORRECTAS', 'Las fechas deben ir en orden: inicio subida < fin subida <= inicio votación '
        . '< fin votación < fin jurado <= publicación de resultados');
});

caso('A16', 'Bordes del orden: < y <= como el Java', function (): void {
    $hora = fn(int $horas) => enUtc('2026-12-06 11:00:00')->modify("+$horas hours");
    $casos = [
        [[0, 0, 2, 3, 4, 5], false], // inicio subida = fin subida
        [[0, 2, 1, 3, 4, 5], false], // fin subida después de inicio votación
        [[0, 1, 1, 3, 4, 5], true],  // fin subida = inicio votación (sin ESPERA)
        [[0, 1, 2, 2, 4, 5], false], // inicio votación = fin votación
        [[0, 1, 2, 3, 3, 5], false], // fin votación = fin jurado
        [[0, 1, 2, 3, 4, 4], true],  // fin jurado = publicación (sin ESPERA_RESULTADOS)
        [[0, 1, 2, 3, 5, 4], false], // publicación antes que fin jurado
    ];
    foreach ($casos as [$horas, $vale]) {
        $f = fechas(...array_map($hora, $horas));
        if ($vale) {
            Fase\comprobarOrden($f);
        } else {
            daError(fn() => Fase\comprobarOrden($f), 400, 'FECHAS_INCORRECTAS');
        }
    }
});

caso('A17', 'Barajado: el mismo orden que Collections.shuffle(lista, new Random(semilla))', function (): void {
    // Sacado ejecutando el Java: [semilla, cuántos, orden]
    $java = [
        [1, 3, [1, 2, 0]], [1, 5, [2, 3, 1, 4, 0]], [1, 10, [6, 9, 7, 8, 4, 2, 0, 3, 1, 5]],
        [2, 3, [2, 0, 1]], [2, 5, [4, 0, 2, 1, 3]], [2, 10, [2, 1, 9, 5, 0, 3, 4, 7, 6, 8]],
        [7, 3, [0, 2, 1]], [7, 5, [4, 3, 0, 2, 1]], [7, 10, [0, 1, 9, 3, 7, 4, 8, 5, 2, 6]],
        [42, 0, []], [42, 1, [0]], [42, 2, [0, 1]],
        [42, 3, [1, 0, 2]], [42, 5, [1, 2, 3, 4, 0]], [42, 10, [4, 6, 2, 1, 7, 9, 8, 5, 3, 0]],
        [123456789, 3, [0, 2, 1]], [123456789, 5, [1, 4, 2, 3, 0]],
        [123456789, 10, [9, 2, 1, 6, 4, 8, 7, 3, 0, 5]],
    ];
    foreach ($java as [$semilla, $cuantos, $orden]) {
        $lista = $cuantos === 0 ? [] : range(0, $cuantos - 1);
        igual($orden, Fase\barajar($lista, new Fase\AzarJava($semilla)), "semilla $semilla, $cuantos jerseys");
    }
});

caso('A18', 'new Random(42).nextInt(10) = 0 y nextInt(16) = 11, como en Java', function (): void {
    igual(0, (new Fase\AzarJava(42))->enteroMenorQue(10));
    igual(11, (new Fase\AzarJava(42))->enteroMenorQue(16));
});

caso('A19', 'Barajar al azar no pierde ni repite jerseys', function (): void {
    $lista = range(1, 50);
    $barajada = Fase\barajar($lista, new Fase\AzarJava(random_int(0, PHP_INT_MAX)));
    sort($barajada);
    igual($lista, $barajada);
});

// ===================== Parte B: con base de datos =====================

echo "\nParte B: con base de datos\n";

// Esta conexión solo crea y borra la base de datos de prueba; las funciones usan bd() del núcleo
try {
    $servidor = new PDO($dsnBd, $usuarioBd, $passwordBd,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
} catch (PDOException $e) {
    $servidor = null;
    echo "  (saltadas las partes B y C: no se puede conectar con MySQL: {$e->getMessage()})\n";
}

if ($servidor !== null) {
    $servidor->exec('DROP DATABASE IF EXISTS ' . BASE);
    // utf8mb4_bin, como pide la parte 2 (docs/parte-02-base-de-datos.md)
    $servidor->exec('CREATE DATABASE ' . BASE . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_bin');
    register_shutdown_function(fn() => $servidor->exec('DROP DATABASE IF EXISTS ' . BASE));
    $servidor->exec('USE ' . BASE);
    $esquema = dirname(__DIR__, 2) . '/sql/esquema.sql';
    if (is_file($esquema)) {
        cargarSql($servidor, $esquema);
        echo "  (con las tablas de verdad de sql/esquema.sql, parte 2)\n";
    } else {
        // Hasta que la parte 2 esté en main: lo mínimo de sus tablas, con las mismas columnas obligatorias
        echo "  (todavía no está sql/esquema.sql: con tablas mínimas)\n";
        $servidor->exec('CREATE TABLE configuracion (
            id INT NOT NULL PRIMARY KEY,
            inicio_subida DATETIME NULL,
            fin_subida DATETIME NULL,
            inicio_votacion DATETIME NULL,
            fin_votacion DATETIME NULL,
            fin_jurado DATETIME NULL,
            publicacion_resultados DATETIME NULL,
            aviso_votacion_enviado_en DATETIME NULL,
            aviso_fin_votacion_enviado_en DATETIME NULL,
            aviso_resultados_enviado_en DATETIME NULL
        ) ENGINE=InnoDB');
        $servidor->exec('INSERT INTO configuracion (id) VALUES (1)');
        $servidor->exec("CREATE TABLE usuarios (
            id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            email VARCHAR(254) NOT NULL UNIQUE,
            email_normalizado VARCHAR(254) NOT NULL UNIQUE,
            nombre VARCHAR(60) NOT NULL,
            password_hash VARCHAR(100) NOT NULL,
            rol VARCHAR(20) NOT NULL DEFAULT 'USUARIO',
            verificado BOOLEAN NOT NULL DEFAULT FALSE,
            activo BOOLEAN NOT NULL DEFAULT TRUE,
            privacidad_aceptada_en DATETIME NOT NULL,
            privacidad_version VARCHAR(20) NOT NULL,
            consentimiento_en DATETIME NOT NULL,
            version_sesion INT NOT NULL DEFAULT 0,
            borrada_en DATETIME NULL
        ) ENGINE=InnoDB");
        $servidor->exec("CREATE TABLE jerseys (
            id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            usuario_id BIGINT NOT NULL,
            imagen_nombre VARCHAR(100) NOT NULL UNIQUE,
            imagen_trasera_nombre VARCHAR(100) NULL UNIQUE,
            estado VARCHAR(20) NOT NULL DEFAULT 'APROBADO',
            fecha_subida DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (usuario_id) REFERENCES usuarios (id)
        ) ENGINE=InnoDB");
    }
    // Para la sesión del núcleo (parte C). La contraseña no se usa: los tokens se crean con crearToken()
    $servidor->exec("INSERT INTO usuarios (id, email, email_normalizado, nombre, password_hash, rol, verificado,
                                           activo, privacidad_aceptada_en, privacidad_version, consentimiento_en,
                                           version_sesion) VALUES
        (" . ADMIN . ", 'admin@test.local', 'admin@test.local', 'Admin', 'sin-uso', 'ADMIN', 1, 1, UTC_TIMESTAMP(), '2026-12', UTC_TIMESTAMP(), 0),
        (" . ANA . ", 'ana@test.com', 'ana@test.com', 'Ana', 'sin-uso', 'USUARIO', 1, 1, UTC_TIMESTAMP(), '2026-12', UTC_TIMESTAMP(), 0),
        (" . BETO . ", 'beto@test.com', 'beto@test.com', 'Beto', 'sin-uso', 'USUARIO', 1, 1, UTC_TIMESTAMP(), '2026-12', UTC_TIMESTAMP(), 0),
        (" . CARLA . ", 'carla@test.com', 'carla@test.com', 'Carla', 'sin-uso', 'USUARIO', 1, 1, UTC_TIMESTAMP(), '2026-12', UTC_TIMESTAMP(), 0),
        (" . DESACTIVADO . ", 'desactivado@test.com', 'desactivado@test.com', 'Desactivado', 'sin-uso', 'USUARIO', 1, 0, UTC_TIMESTAMP(), '2026-12', UTC_TIMESTAMP(), 0),
        (" . CAMBIO_PASSWORD . ", 'cambio@test.com', 'cambio@test.com', 'Cambio', 'sin-uso', 'USUARIO', 1, 1, UTC_TIMESTAMP(), '2026-12', UTC_TIMESTAMP(), 1)");
    // Como en FlujoCompletoTest: Ana con dos fotos, a Beto le retiran uno y sube otro, Carla con una
    $servidor->exec("INSERT INTO jerseys (usuario_id, imagen_nombre, imagen_trasera_nombre, estado, fecha_subida) VALUES
        (" . ANA . ", 'ana-delante.jpg', 'ana-detras.jpg', 'APROBADO', '2026-12-06 11:10:00'),
        (" . BETO . ", 'beto-retirado.jpg', NULL, 'ELIMINADO', '2026-12-06 11:20:00'),
        (" . CARLA . ", 'carla.jpg', NULL, 'APROBADO', '2026-12-06 11:30:00'),
        (" . BETO . ", 'beto.jpg', NULL, 'APROBADO', '2026-12-06 11:40:00')");
    $jersey = array_map('intval', $servidor->query('SELECT imagen_nombre, id FROM jerseys')
        ->fetchAll(PDO::FETCH_KEY_PAIR));

    caso('B1', 'Sin fechas: PREPARACION, las 6 a null y la hora del servidor', function (): void {
        $e = Fase\estado(bd());
        igual(['fase', 'ahora', 'inicioSubida', 'finSubida', 'inicioVotacion', 'finVotacion', 'finJurado',
            'publicacionResultados'], array_keys($e), 'campos y su orden');
        igual('PREPARACION', $e['fase']);
        igual(1, preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $e['ahora']), 'formato de ahora');
        igual(array_fill(0, 6, null), array_values(array_slice($e, 2)), 'fechas');
    });

    caso('B2', 'Cambiar las fechas: responde la fase nueva y quedan guardadas', function (): void {
        foreach (array_keys(EN_FASE) as $fase) {
            $f = aHoras(...EN_FASE[$fase]);
            $e = Fase\cambiarFechas(bd(), $f);
            igual($fase, $e['fase'], 'fase devuelta');
            igual($fase, faseActual(), 'faseActual()');
            igual(Fase\iso($f['finJurado']), $e['finJurado'], 'finJurado devuelto');
            igual(fechaBd($f['inicioSubida']),
                bd()->query('SELECT inicio_subida FROM configuracion')->fetchColumn(), 'inicio_subida en la BD');
        }
    });

    caso('B3', 'exigirFase(): devuelve la fase si toca; si no, 403 FASE_INCORRECTA', function (): void {
        ponerFase('SUBIDA');
        igual('SUBIDA', exigirFase('subir jerseys', 'SUBIDA'));
        igual('SUBIDA', exigirFase('eliminar jerseys', 'SUBIDA', 'ESPERA'));
        daError(fn() => exigirFase('votar', 'VOTACION'), 403, 'FASE_INCORRECTA',
            'No se puede votar en la fase actual (SUBIDA)');
    });

    caso('B4', 'Fechas desordenadas: 400 y la BD no cambia', function (): void {
        ponerFase('SUBIDA');
        $antes = bd()->query('SELECT * FROM configuracion')->fetch(PDO::FETCH_ASSOC);
        daError(fn() => Fase\cambiarFechas(bd(), aHoras(1, 2, 3, 4, 3, 6)), 400, 'FECHAS_INCORRECTAS');
        igual($antes, bd()->query('SELECT * FROM configuracion')->fetch(PDO::FETCH_ASSOC));
    });

    caso('B5', 'Avisos: si su fecha vuelve a estar en el futuro, se borran', function (): void {
        marcarAvisos();
        ponerFase('PREPARACION');
        igual([null, null, null], avisos());
    });

    caso('B6', 'Avisos: si su fecha sigue en el pasado, se mantienen', function (): void {
        marcarAvisos();
        ponerFase('RESULTADOS');
        igual(array_fill(0, 3, '2026-12-01 10:00:00'), avisos());
    });

    caso('B7', 'Avisos: en VOTACION se mantiene el de la votación y se borran los otros dos', function (): void {
        marcarAvisos();
        ponerFase('VOTACION');
        igual(['2026-12-01 10:00:00', null, null], avisos());
    });

    caso('B8', 'Galería en PREPARACION, SUBIDA y ESPERA: 403 FASE_INCORRECTA, con y sin sesión', function (): void {
        foreach (['PREPARACION', 'SUBIDA', 'ESPERA'] as $fase) {
            ponerFase($fase);
            foreach ([ANA, null] as $quien) {
                daError(fn() => Fase\listarParaVotar(bd(), $quien), 403, 'FASE_INCORRECTA',
                    "No se puede ver los jerseys a votar en la fase actual ($fase)");
            }
        }
    });

    caso('B9', 'Galería en VOTACION con sesión: 3 jerseys, uno propio, una foto trasera', function () use ($jersey): void {
        ponerFase('VOTACION');
        $lista = Fase\listarParaVotar(bd(), ANA);
        igual(3, count($lista), 'cuántos');
        $porId = array_column($lista, null, 'id');
        igual(false, isset($porId[$jersey['beto-retirado.jpg']]), 'el retirado no sale');
        igual(['id' => $jersey['ana-delante.jpg'], 'imagenUrl' => '/imagenes/ana-delante.jpg',
            'imagenTraseraUrl' => '/imagenes/ana-detras.jpg', 'esPropio' => true], $porId[$jersey['ana-delante.jpg']]);
        igual(['id' => $jersey['carla.jpg'], 'imagenUrl' => '/imagenes/carla.jpg', 'imagenTraseraUrl' => null,
            'esPropio' => false], $porId[$jersey['carla.jpg']]);
        igual(1, count(array_filter(array_column($lista, 'esPropio'))), 'propios');
        igual(1, count(array_filter(array_column($lista, 'imagenTraseraUrl'))), 'con foto de detrás');
    });

    caso('B10', 'Galería sin sesión: los 3, ninguno propio', function (): void {
        ponerFase('VOTACION');
        igual([false, false, false], array_column(Fase\listarParaVotar(bd(), null), 'esPropio'));
    });

    caso('B11', 'Galería del admin: los 3, ninguno propio', function (): void {
        ponerFase('VOTACION');
        igual([false, false, false], array_column(Fase\listarParaVotar(bd(), ADMIN), 'esPropio'));
    });

    caso('B12', 'Orden: el mismo que el Java para cada usuario, y siempre igual', function () use ($jersey): void {
        ponerFase('VOTACION');
        // Por fecha de subida: Ana, Carla, Beto. Java con 3: semilla 2 → [2, 0, 1]; semilla 1 → [1, 2, 0]
        $porFecha = [$jersey['ana-delante.jpg'], $jersey['carla.jpg'], $jersey['beto.jpg']];
        $ids = fn(?int $quien) => array_column(Fase\listarParaVotar(bd(), $quien), 'id');
        igual([$porFecha[2], $porFecha[0], $porFecha[1]], $ids(ANA), 'Ana (id 2)');
        igual([$porFecha[1], $porFecha[2], $porFecha[0]], $ids(ADMIN), 'admin (id 1)');
        igual($ids(ANA), $ids(ANA), 'Ana dos veces');
    });

    caso('B13', 'Galería en DECISION_JURADO, ESPERA_RESULTADOS y RESULTADOS: se sigue viendo', function (): void {
        foreach (['DECISION_JURADO', 'ESPERA_RESULTADOS', 'RESULTADOS'] as $fase) {
            ponerFase($fase);
            igual(3, count(Fase\listarParaVotar(bd(), null)), $fase);
        }
    });

    caso('B14', 'Sin jerseys en concurso: lista vacía', function (): void {
        ponerFase('VOTACION');
        bd()->exec("UPDATE jerseys SET estado = 'ELIMINADO'");
        igual([], Fase\listarParaVotar(bd(), ANA));
    });

    caso('B15', 'Sin la fila de configuracion: fallo interno (500 en el router)', function (): void {
        bd()->exec('DELETE FROM configuracion');
        try {
            faseActual();
        } catch (ErrorApi $e) {
            throw new RuntimeException("Dio {$e->codigo}: tenía que ser un fallo interno");
        } catch (RuntimeException $e) {
            igual(true, str_contains($e->getMessage(), 'Falta la fila de configuración'), 'mensaje');
            return;
        }
        throw new RuntimeException('Tenía que fallar');
    });

    // ===================== Parte C: las rutas por HTTP =====================

    echo "\nParte C: las rutas por HTTP (servidor.php)\n";

    // B14 y B15 dejan la BD sin jerseys en concurso y sin configuración: se deja como estaba
    bd()->exec('INSERT IGNORE INTO configuracion (id) VALUES (1)');
    bd()->exec("UPDATE jerseys SET estado = 'APROBADO' WHERE imagen_nombre <> 'beto-retirado.jpg'");

    $conexion = false;
    if (!class_exists(JWT::class)) {
        echo "  (saltada: falta vendor/ para los tokens; ejecuta \"composer install\" en la carpeta del backend)\n";
    } else {
        $registro = sys_get_temp_dir() . DIRECTORY_SEPARATOR . BASE . '_' . getmypid() . '.log';
        $web = proc_open(
            [PHP_BINARY, ...(php_ini_loaded_file() ? ['-c', php_ini_loaded_file()] : []),
                '-S', '127.0.0.1:' . PUERTO_WEB, __DIR__ . '/servidor.php'],
            [1 => ['file', $registro, 'a'], 2 => ['file', $registro, 'a']],
            $tubos,
            dirname(__DIR__, 2),
            ['CONFIG_JERSEYS' => $config] + getenv()
        );
        register_shutdown_function(function () use ($web, $registro): void {
            if ($web !== false) {
                proc_terminate($web);
                proc_close($web);
            }
            @unlink($registro);
        });
        for ($i = 0; $web !== false && !($conexion = @fsockopen('127.0.0.1', PUERTO_WEB)) && $i < 50; $i++) {
            usleep(100_000);
        }
        if ($conexion === false) {
            echo "  (saltada: servidor.php no arranca en el puerto " . PUERTO_WEB . ")\n";
        }
    }
    if ($conexion !== false) {
        fclose($conexion);
        $fallosAntesDeC = $fallos;
        $noAutenticado = [401, 'NO_AUTENTICADO', 'Tienes que iniciar sesión'];
        $sinPermiso = [403, 'SIN_PERMISO', 'No tienes permiso para hacer esto'];
        $jsonInvalido = [400, 'JSON_INVALIDO', 'El cuerpo de la petición no es un JSON válido'];

        caso('C1', 'GET /api/fase sin sesión y con un token malo: 200 con la fase', function (): void {
            ponerFase('SUBIDA');
            foreach ([null, 'basura', tokenCaducado(ANA)] as $token) {
                [$estado, $json] = pedir('GET', '/api/fase', $token);
                igual(200, $estado, 'estado');
                igual('SUBIDA', $json['fase'], 'fase');
                igual(['fase', 'ahora', 'inicioSubida', 'finSubida', 'inicioVotacion', 'finVotacion', 'finJurado',
                    'publicacionResultados'], array_keys($json), 'campos y su orden');
            }
        });

        caso('C2', 'GET /api/admin/configuracion: 401 sin sesión, 403 sin ser admin, 200 el admin',
            function () use ($noAutenticado, $sinPermiso): void {
                respuestaError(pedir('GET', '/api/admin/configuracion'), ...$noAutenticado);
                respuestaError(pedir('GET', '/api/admin/configuracion', 'basura'), ...$noAutenticado);
                respuestaError(pedir('GET', '/api/admin/configuracion', tokenCaducado(ADMIN)), ...$noAutenticado);
                respuestaError(pedir('GET', '/api/admin/configuracion', token(DESACTIVADO)), ...$noAutenticado);
                respuestaError(pedir('GET', '/api/admin/configuracion', token(ANA)), ...$sinPermiso);
                [$estado, $json] = pedir('GET', '/api/admin/configuracion', token(ADMIN));
                igual(200, $estado, 'estado del admin');
                $publica = pedir('GET', '/api/fase')[1];
                unset($json['ahora'], $publica['ahora']);
                igual($publica, $json, 'lo mismo que GET /api/fase');
            });

        caso('C3', 'PUT sin sesión o sin ser admin: 401 / 403 sin mirar el cuerpo, y no cambia nada',
            function () use ($noAutenticado, $sinPermiso): void {
                ponerFase('SUBIDA');
                $antes = configuracion();
                $bueno = json_encode(cuerpoIso(...EN_FASE['VOTACION']));
                respuestaError(pedir('PUT', '/api/admin/configuracion', null, '{roto'), ...$noAutenticado);
                respuestaError(pedir('PUT', '/api/admin/configuracion', null, $bueno), ...$noAutenticado);
                respuestaError(pedir('PUT', '/api/admin/configuracion', token(ANA), '{roto'), ...$sinPermiso);
                respuestaError(pedir('PUT', '/api/admin/configuracion', token(ANA), $bueno), ...$sinPermiso);
                igual($antes, configuracion(), 'configuracion');
            });

        caso('C4', 'PUT del admin con un cuerpo malo: 400 con el código del Java, y no cambia nada',
            function () use ($jsonInvalido): void {
                ponerFase('SUBIDA');
                $antes = configuracion();
                $pedir = fn(string $cuerpo) => pedir('PUT', '/api/admin/configuracion', token(ADMIN), $cuerpo);
                respuestaError($pedir('{roto'), ...$jsonInvalido);
                respuestaError($pedir('[]'), ...$jsonInvalido);
                respuestaError($pedir('{}'), 400, 'DATOS_INVALIDOS', 'Revisa los datos enviados',
                    array_fill_keys(array_keys(Fase\FECHAS), 'no debe ser nulo'));
                $ilegible = cuerpoIso(...EN_FASE['VOTACION']);
                $ilegible['finJurado'] = 'mañana';
                respuestaError($pedir(json_encode($ilegible)), ...$jsonInvalido);
                respuestaError($pedir(json_encode(cuerpoIso(1, 2, 3, 4, 3, 6))), 400, 'FECHAS_INCORRECTAS',
                    Fase\MENSAJE_ORDEN);
                igual($antes, configuracion(), 'configuracion');
            });

        caso('C5', 'PUT del admin correcto: 200 con la fase nueva, y GET /api/fase da lo mismo', function (): void {
            ponerFase('SUBIDA');
            $cuerpo = cuerpoIso(...EN_FASE['VOTACION']);
            [$estado, $json] = pedir('PUT', '/api/admin/configuracion', token(ADMIN), json_encode($cuerpo));
            igual(200, $estado, 'estado');
            igual('VOTACION', $json['fase'], 'fase');
            foreach ($cuerpo as $campo => $texto) {
                igual(substr($texto, 0, 19) . 'Z', $json[$campo], "$campo (sin los milisegundos)");
            }
            $publica = pedir('GET', '/api/fase')[1];
            unset($json['ahora'], $publica['ahora']);
            igual($json, $publica, 'GET /api/fase después');
        });

        caso('C6', 'GET /api/jerseys en SUBIDA: 403 FASE_INCORRECTA, con y sin sesión', function (): void {
            ponerFase('SUBIDA');
            foreach ([null, token(ANA), 'basura'] as $token) {
                respuestaError(pedir('GET', '/api/jerseys', $token), 403, 'FASE_INCORRECTA',
                    'No se puede ver los jerseys a votar en la fase actual (SUBIDA)');
            }
        });

        caso('C7', 'GET /api/jerseys en VOTACION: Ana ve el suyo como propio y en el orden del Java; sin sesión, ninguno',
            function () use ($jersey): void {
                ponerFase('VOTACION');
                [$estado, $lista] = pedir('GET', '/api/jerseys', token(ANA));
                igual(200, $estado, 'estado con Ana');
                // El mismo orden que B12: por fecha de subida Ana, Carla, Beto; Java con semilla 2 → [2, 0, 1]
                $porFecha = [$jersey['ana-delante.jpg'], $jersey['carla.jpg'], $jersey['beto.jpg']];
                igual([$porFecha[2], $porFecha[0], $porFecha[1]], array_column($lista, 'id'), 'orden de Ana');
                igual(['id' => $porFecha[0], 'imagenUrl' => '/imagenes/ana-delante.jpg',
                    'imagenTraseraUrl' => '/imagenes/ana-detras.jpg', 'esPropio' => true], $lista[1], 'el de Ana');
                [$estado, $anonima] = pedir('GET', '/api/jerseys');
                igual(200, $estado, 'estado sin sesión');
                igual([false, false, false], array_column($anonima, 'esPropio'), 'sin sesión');
            });

        caso('C8', 'GET /api/jerseys con un token malo: 200 como sin sesión, no 401 (FiltroJwt)', function (): void {
            ponerFase('VOTACION');
            $tokens = [
                'que no es un JWT' => 'basura',
                'caducado de Ana (que tiene un jersey)' => tokenCaducado(ANA),
                'de un usuario que no existe' => token(999),
                'de una cuenta desactivada' => token(DESACTIVADO),
                'de antes de cambiar la contraseña' => token(CAMBIO_PASSWORD, 0),
            ];
            foreach ($tokens as $cual => $token) {
                [$estado, $lista] = pedir('GET', '/api/jerseys', $token);
                igual(200, $estado, "estado con un token $cual");
                igual([false, false, false], array_column($lista, 'esPropio'), "propios con un token $cual");
            }
        });

        caso('C9', 'GET /api/jerseys/mios y POST /api/jerseys sin sesión: siguen dando 401 (solo la galería es pública)',
            function () use ($noAutenticado): void {
                respuestaError(pedir('GET', '/api/jerseys/mios'), ...$noAutenticado);
                respuestaError(pedir('POST', '/api/jerseys'), ...$noAutenticado);
            });

        if ($fallos > $fallosAntesDeC && is_file($registro)) {
            echo "\n  Lo que ha escrito servidor.php:\n" . file_get_contents($registro);
        }
    }
}

echo "\n" . ($total - $fallos) . " de $total casos OK\n";
exit($fallos === 0 ? 0 : 1);
