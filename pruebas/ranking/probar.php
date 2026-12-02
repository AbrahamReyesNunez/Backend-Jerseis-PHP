<?php
declare(strict_types=1);

/*
 * Pruebas de la parte 14 sin servidor ni MySQL: php pruebas/ranking/probar.php
 *  - El analizador de sospechosos, con los mismos casos que AnalizadorSospechososTest.java.
 *  - El ranking, enCabeza(), ganadorPopular(), la lista de votos y anular, sobre una BD SQLite
 *    en memoria con las columnas del esquema (núcleo, fases y correo sustituidos aquí).
 * Las rutas (401/403/400) se prueban contra XAMPP cuando esté el núcleo: ver la lista del PR.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
date_default_timezone_set('UTC');

// ----- Sustitutos de otras partes, solo para esta prueba -----

final class ErrorApi extends Exception
{
    public function __construct(public int $http, public string $codigo, string $mensaje)
    {
        parent::__construct($mensaje);
    }
}

function error(int $http, string $codigo, string $mensaje, ?array $campos = null): never
{
    throw new ErrorApi($http, $codigo, $mensaje);
}

$GLOBALS['fase'] = 'VOTACION';
function exigirFase(string $accion, string ...$permitidas): string
{
    if (!in_array($GLOBALS['fase'], $permitidas, true)) {
        error(403, 'FASE_INCORRECTA', "No se puede $accion en la fase actual ({$GLOBALS['fase']})");
    }
    return $GLOBALS['fase'];
}

$GLOBALS['correos'] = [];
function enviarVotoAnulado(string $email, string $nombre, int $puntos, string $motivo): void
{
    $GLOBALS['correos'][] = [$email, $nombre, $puntos, $motivo];
}

// urlImagen() falsa (la de verdad, de la parte 8, lee config.php)
function urlImagen(string $nombre): string
{
    return '/imagenes/' . $nombre;
}

require __DIR__ . '/../../src/ranking/comun.php';
require __DIR__ . '/../../src/ranking/votos.php';
require __DIR__ . '/../../src/ranking/ranking.php';
require __DIR__ . '/../../src/ranking/sospechosos.php';

// ----- Mini marco de pruebas -----

$fallos = 0;
$total = 0;
function comprobar(string $caso, mixed $obtenido, mixed $esperado): void
{
    global $fallos, $total;
    $total++;
    if ($obtenido === $esperado) {
        echo "  OK    $caso\n";
    } else {
        $fallos++;
        echo "  FALLO $caso\n        esperado: " . json_encode($esperado, JSON_UNESCAPED_UNICODE)
            . "\n        obtenido: " . json_encode($obtenido, JSON_UNESCAPED_UNICODE) . "\n";
    }
}

function codigoDeError(callable $tarea): string
{
    try {
        $tarea();
        return 'SIN_ERROR';
    } catch (ErrorApi $e) {
        return "$e->http $e->codigo";
    }
}

// ===================== Analizador (AnalizadorSospechososTest) =====================

function minuto(int $m): string
{
    return gmdate('Y-m-d H:i:s', strtotime('2026-12-10 09:00:00 UTC') + $m * 60);
}

function cuenta(int $id, string $ip, int $minutoRegistro): array
{
    return ['id' => $id, 'email' => "u$id@test.com", 'nombre' => "Usuario $id",
            'fechaRegistro' => minuto($minutoRegistro), 'verificado' => true, 'activo' => true,
            'ipRegistroHash' => $ip];
}

function voto(int $usuario, int $jersey, int $puntos, string $ip, int $minuto): array
{
    return ['usuarioId' => $usuario, 'jerseyId' => $jersey, 'puntos' => $puntos,
            'fecha' => minuto($minuto), 'ipHash' => $ip];
}

function papeletaDePrueba(int $usuario, string $ip, int $minuto): array
{
    return [voto($usuario, 12, 3, $ip, $minuto), voto($usuario, 3, 2, $ip, $minuto), voto($usuario, 7, 1, $ip, $minuto)];
}

echo "Analizador de sospechosos\n";

$panel = Ranking\analizarSospechosos([cuenta(1, 'ip-casa', 0), cuenta(2, 'ip-casa', 3), cuenta(3, 'ip-casa', 6)], []);
comprobar('ráfaga de registros: un grupo', count($panel['grupos']), 1);
comprobar('ráfaga de registros: ipHash', $panel['grupos'][0]['ipHash'], 'ip-casa');
comprobar('ráfaga de registros: numCuentas', $panel['grupos'][0]['numCuentas'], 3);
comprobar('ráfaga de registros: señales', $panel['grupos'][0]['senales'], ['RAFAGA_REGISTROS']);
comprobar('ráfaga de registros: explicación', $panel['grupos'][0]['explicaciones'][0],
    '3 cuentas registradas desde esta IP en menos de 10 minutos');

$cuentas = [];
$votos = [];
for ($i = 1; $i <= 6; $i++) {
    $cuentas[] = cuenta($i, 'ip-instituto', $i * 60);
    $votos[] = voto($i, 100 + $i, 1, 'ip-instituto', 1000 + $i * 60);
}
$panel = Ranking\analizarSospechosos($cuentas, $votos);
comprobar('una clase normal con la misma IP no es sospechosa', $panel, ['grupos' => [], 'papeletasIdenticas' => []]);

$panel = Ranking\analizarSospechosos(
    [cuenta(1, 'ip-x', 0), cuenta(2, 'ip-x', 60), cuenta(3, 'ip-x', 120), cuenta(4, 'ip-x', 180)],
    [voto(1, 12, 1, 'ip-x', 300), voto(2, 12, 1, 'ip-x', 360), voto(3, 12, 1, 'ip-x', 420), voto(4, 7, 1, 'ip-x', 480)]
);
comprobar('mismo favorito: señales', $panel['grupos'][0]['senales'], ['MISMO_FAVORITO']);
comprobar('mismo favorito: explicación', $panel['grupos'][0]['explicaciones'][0],
    '3 de las 4 cuentas que votaron desde esta IP eligieron el jersey #12');

$panel = Ranking\analizarSospechosos(
    [cuenta(1, 'ip-a', 0), cuenta(2, 'ip-b', 100), cuenta(3, 'ip-c', 200)],
    [voto(1, 5, 3, 'ip-z', 500), voto(2, 6, 3, 'ip-z', 502), voto(3, 7, 3, 'ip-z', 504)]
);
comprobar('votos en ráfaga: ipHash', $panel['grupos'][0]['ipHash'], 'ip-z');
comprobar('votos en ráfaga: señales', $panel['grupos'][0]['senales'], ['RAFAGA_VOTOS']);
comprobar('votos en ráfaga: cuentas', array_column($panel['grupos'][0]['cuentas'], 'id'), [1, 2, 3]);
comprobar('votos en ráfaga: fechaVoto', $panel['grupos'][0]['cuentas'][0]['fechaVoto'], '2026-12-10T17:20:00Z');

$votos = array_merge(papeletaDePrueba(1, 'ip-a', 300), papeletaDePrueba(2, 'ip-b', 400),
    [voto(3, 9, 3, 'ip-c', 500), voto(3, 8, 2, 'ip-c', 500), voto(3, 7, 1, 'ip-c', 500)]);
$panel = Ranking\analizarSospechosos([cuenta(1, 'ip-a', 0), cuenta(2, 'ip-b', 100), cuenta(3, 'ip-c', 200)], $votos);
comprobar('papeletas idénticas: una', count($panel['papeletasIdenticas']), 1);
comprobar('papeletas idénticas: cuentas', array_column($panel['papeletasIdenticas'][0]['cuentas'], 'id'), [1, 2]);
comprobar('papeletas idénticas: papeleta', $panel['papeletasIdenticas'][0]['papeleta'],
    [['jerseyId' => 12, 'puntos' => 3], ['jerseyId' => 3, 'puntos' => 2], ['jerseyId' => 7, 'puntos' => 1]]);

$panel = Ranking\analizarSospechosos([cuenta(1, 'ip-a', 0), cuenta(2, 'ip-b', 100)],
    [voto(1, 12, 3, 'ip-a', 300), voto(1, 3, 2, 'ip-a', 300), voto(2, 12, 3, 'ip-b', 400), voto(2, 3, 2, 'ip-b', 400)]);
comprobar('papeletas de menos de 3 votos no cuentan', $panel['papeletasIdenticas'], []);

comprobar('ventana deslizante: vacía', Ranking\maximoEnVentana([]), 0);
comprobar('ventana deslizante: 0,10,11,30 → 2',
    Ranking\maximoEnVentana([minuto(0), minuto(10), minuto(11), minuto(30)]), 2);
comprobar('ventana deslizante: da igual el orden → 3',
    Ranking\maximoEnVentana([minuto(20), minuto(0), minuto(5), minuto(9), minuto(40)]), 3);

$cuentas = [];
for ($i = 1; $i <= 4; $i++) {
    $c = cuenta($i, 'ip-local', 0);
    $c['fechaRegistro'] = '2026-12-10 09:00:0' . $i;
    $cuentas[] = $c;
}
$panel = Ranking\analizarSospechosos($cuentas, []);
comprobar('FlujoCompleto: 4 registros seguidos → numCuentas 4', $panel['grupos'][0]['numCuentas'], 4);
comprobar('FlujoCompleto: senales[0] = RAFAGA_REGISTROS', $panel['grupos'][0]['senales'][0], 'RAFAGA_REGISTROS');
comprobar('FlujoCompleto: papeletasIdenticas vacío', $panel['papeletasIdenticas'], []);

$panel = Ranking\analizarSospechosos([cuenta(1, 'ip-sola', 0)], [voto(1, 5, 1, 'ip-sola', 1)]);
comprobar('una IP con una sola cuenta no sale', $panel['grupos'], []);

$panel = Ranking\analizarSospechosos(
    [cuenta(1, 'ip-a', 0), cuenta(2, 'ip-a', 1), cuenta(3, 'ip-a', 2), cuenta(4, 'ip-b', 0), cuenta(5, 'ip-b', 1),
     cuenta(6, 'ip-b', 2), cuenta(7, 'ip-b', 600)],
    [voto(4, 9, 1, 'ip-b', 700), voto(5, 9, 1, 'ip-b', 701), voto(6, 9, 1, 'ip-b', 702)]
);
comprobar('orden: más señales primero', array_column($panel['grupos'], 'ipHash'), ['ip-b', 'ip-a']);
comprobar('orden: señales del primero', $panel['grupos'][0]['senales'], ['RAFAGA_REGISTROS', 'RAFAGA_VOTOS', 'MISMO_FAVORITO']);

$json = json_encode(Ranking\analizarSospechosos([cuenta(1, '000111', 0), cuenta(2, '000111', 1), cuenta(3, '000111', 2)], []));
comprobar('un hash de solo dígitos sale como texto', str_contains($json, '"ipHash":"000111"'), true);

// ===================== Ranking, votos y anular (SQLite en memoria) =====================

echo "\nRanking, votos y anular\n";

$bd = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$bd->exec("CREATE TABLE usuarios (id INTEGER PRIMARY KEY, email TEXT, nombre TEXT, verificado BOOLEAN,
           activo BOOLEAN, fecha_registro DATETIME, ip_registro_hash TEXT, borrada_en DATETIME)");
$bd->exec("CREATE TABLE jerseys (id INTEGER PRIMARY KEY, usuario_id INTEGER, imagen_nombre TEXT,
           imagen_trasera_nombre TEXT, estado TEXT)");
$bd->exec("CREATE TABLE votos (id INTEGER PRIMARY KEY, usuario_id INTEGER, jersey_id INTEGER, puntos INTEGER,
           fecha DATETIME, ip_hash TEXT, user_agent TEXT, anulado BOOLEAN DEFAULT FALSE, anulado_por INTEGER)");
$bd->exec("CREATE TABLE ganadores_categoria (categoria TEXT PRIMARY KEY, jersey_id INTEGER)");

foreach ([[1, 'Admin'], [2, 'Ana'], [3, 'Beto'], [4, 'Carla'], [5, 'Dani']] as [$id, $nombre]) {
    $bd->prepare("INSERT INTO usuarios VALUES (?, ?, ?, 1, 1, '2026-12-01 10:00:00', 'ip', NULL)")
        ->execute([$id, strtolower($nombre) . '@test.com', $nombre]);
}
// Jerseys: 10 de Ana, 11 de Beto (con foto trasera), 12 de Carla, 13 de Dani (eliminado)
$bd->exec("INSERT INTO jerseys VALUES (10, 2, 'ana.jpg', NULL, 'APROBADO'), (11, 3, 'beto.jpg', 'beto-t.jpg', 'APROBADO'),
           (12, 4, 'carla.jpg', NULL, 'APROBADO'), (13, 5, 'dani.jpg', NULL, 'ELIMINADO')");

$ranking = Ranking\calcularRanking($bd);
comprobar('sin votos: salen los 3 aprobados', array_column($ranking, 'jerseyId'), [10, 11, 12]);
comprobar('sin votos: enCabeza vacío', Ranking\enCabeza($bd), []);
comprobar('sin votos: sin ganador popular', Ranking\ganadorPopular($bd), null);
comprobar('0 votos: votosPorPuntuacion = {"1":0}', json_encode($ranking[0]['votosPorPuntuacion']), '{"1":0}');

// Ana y Carla votan a Beto; Dani vota a Ana pero el voto está anulado
$bd->exec("INSERT INTO votos (id, usuario_id, jersey_id, puntos, fecha, ip_hash, user_agent, anulado) VALUES
           (100, 2, 11, 1, '2026-12-10 11:00:00', 'h1', 'UA', FALSE),
           (101, 4, 11, 1, '2026-12-10 12:00:00', 'h2', 'UA', FALSE),
           (102, 5, 10, 1, '2026-12-10 13:00:00', NULL, NULL, TRUE),
           (103, 3, 13, 1, '2026-12-10 14:00:00', 'h3', 'UA', FALSE)");

$ranking = Ranking\calcularRanking($bd);
comprobar('ranking: 3 filas (el eliminado no sale)', count($ranking), 3);
comprobar('ranking: primero Beto con 2 puntos', [$ranking[0]['jerseyId'], $ranking[0]['puntos'], $ranking[0]['autor']], [11, 2, 'Beto']);
comprobar('ranking: posiciones 1,2,3', array_column($ranking, 'posicion'), [1, 2, 3]);
comprobar('ranking: los de 0 votos por id', array_column($ranking, 'jerseyId'), [11, 10, 12]);
comprobar('ranking: el voto anulado no cuenta', $ranking[1]['puntos'], 0);
comprobar('ranking: JSON de la primera fila', json_encode($ranking[0], JSON_UNESCAPED_SLASHES),
    '{"posicion":1,"jerseyId":11,"imagenUrl":"/imagenes/beto.jpg","imagenTraseraUrl":"/imagenes/beto-t.jpg",'
    . '"autor":"Beto","puntos":2,"numeroVotos":2,"votosPorPuntuacion":{"1":2}}');
comprobar('ranking: sin foto trasera → null', $ranking[1]['imagenTraseraUrl'], null);
comprobar('ganador claro', Ranking\ganadorPopular($bd)['jerseyId'], 11);

$votos = Ranking\listarVotosAdmin($bd);
comprobar('votos admin: todos, del más reciente al más antiguo', array_column($votos, 'id'), [103, 102, 101, 100]);
comprobar('votos admin: JSON de un voto', json_encode($votos[3], JSON_UNESCAPED_SLASHES),
    '{"id":100,"votanteId":2,"votanteEmail":"ana@test.com","jerseyId":11,"puntos":1,'
    . '"fecha":"2026-12-10T11:00:00Z","ipHash":"h1","userAgent":"UA","anulado":false}');
comprobar('votos admin: el anulado sale con anulado = true', $votos[1]['anulado'], true);

// Anular
comprobar('anular: id que no existe → 404', codigoDeError(fn() => Ranking\anularVoto($bd, 1, 999)), '404 VOTO_NO_ENCONTRADO');
comprobar('anular: el voto de Ana a Beto → sin error', codigoDeError(fn() => Ranking\anularVoto($bd, 1, 100)), 'SIN_ERROR');
comprobar('anular: queda anulado y con anulado_por',
    $bd->query('SELECT anulado, anulado_por FROM votos WHERE id = 100')->fetch(PDO::FETCH_NUM), [1, 1]);
comprobar('anular: correo a Ana', $GLOBALS['correos'],
    [['ana@test.com', 'Ana', 1, 'La organización lo ha anulado al revisar los votos.']]);
Ranking\anularVoto($bd, 1, 100);
comprobar('anular dos veces: no hay segundo correo', count($GLOBALS['correos']), 1);
comprobar('anular: ya no cuenta en el ranking', Ranking\calcularRanking($bd)[0]['puntos'], 1);

$bd->exec("UPDATE usuarios SET borrada_en = '2026-12-10 15:00:00' WHERE id = 4");
Ranking\anularVoto($bd, 1, 101);
comprobar('anular el voto de una cuenta borrada: sin correo', count($GLOBALS['correos']), 1);

$GLOBALS['fase'] = 'DECISION_JURADO';
comprobar('anular fuera de VOTACION → 403', codigoDeError(fn() => Ranking\anularVoto($bd, 1, 103)), '403 FASE_INCORRECTA');
comprobar('anular un id que no existe fuera de VOTACION → 403 (la fase va antes)',
    codigoDeError(fn() => Ranking\anularVoto($bd, 1, 999)), '403 FASE_INCORRECTA');

comprobar('id "abc" → 400', codigoDeError(fn() => Ranking\idDeLaUrl('abc')), '400 PARAMETRO_INVALIDO');
comprobar('id demasiado grande → 400', codigoDeError(fn() => Ranking\idDeLaUrl('99999999999999999999')), '400 PARAMETRO_INVALIDO');
comprobar('id "007" → 7', Ranking\idDeLaUrl('007'), 7);

// Empate en cabeza: Ana y Beto con 1 voto cada uno
$bd->exec("UPDATE votos SET anulado = FALSE WHERE id IN (100, 101)");
$bd->exec("INSERT INTO votos (id, usuario_id, jersey_id, puntos, fecha, anulado) VALUES (104, 3, 10, 1, '2026-12-10 16:00:00', FALSE)");
$bd->exec("DELETE FROM votos WHERE id = 101");
comprobar('empate: enCabeza = los dos, por id', array_column(Ranking\enCabeza($bd), 'jerseyId'), [10, 11]);
comprobar('empate sin marcar: sin ganador popular', Ranking\ganadorPopular($bd), null);
$bd->exec("INSERT INTO ganadores_categoria VALUES ('POPULAR', 11)");
comprobar('empate marcado: gana el marcado', Ranking\ganadorPopular($bd)['jerseyId'], 11);
$bd->exec("UPDATE ganadores_categoria SET jersey_id = 12");
comprobar('marcado uno que no está empatado: sin ganador', Ranking\ganadorPopular($bd), null);

echo "\n" . ($total - $fallos) . " de $total casos bien\n";
exit($fallos === 0 ? 0 : 1);
