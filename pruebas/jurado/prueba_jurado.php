<?php
declare(strict_types=1);

// Solo para las pruebas: desde el navegador (si se subiera al hosting) no hace nada
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
ob_start(); // que el echo de los resultados no envíe las cabeceras
/*
 * SOLO PARA PRUEBAS. Prueba la parte 15 contra SQLite en memoria, con dobles del núcleo
 * (ruta, error, exigirRol, bd). Sin servidor ni MySQL: php pruebas/jurado/prueba_jurado.php
 * Las fases y el ranking usan las versiones provisionales de src/jurado/dependencias.php.
 */

class ErrorApi extends Exception {
    public function __construct(public int $estado, public string $codigo, string $mensaje, public ?array $campos = null) {
        parent::__construct($mensaje);
    }
}
function error(int $estado, string $codigo, string $mensaje, ?array $campos = null): never {
    throw new ErrorApi($estado, $codigo, $mensaje, $campos);
}
$GLOBALS['yo'] = null;
function usuarioActual(): array {
    if ($GLOBALS['yo'] === null) error(401, 'NO_AUTENTICADO', 'Inicia sesión');
    return $GLOBALS['yo'];
}
function exigirRol(string $rol): array {
    $u = usuarioActual();
    if ($u['rol'] !== $rol) error(403, 'SIN_PERMISO', 'No tienes permiso');
    return $u;
}
$rutas = [];
function ruta(string $metodo, string $ruta, callable $funcion): void {
    $GLOBALS['rutas'][] = [$metodo, $ruta, $funcion];
}
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
function bd(): PDO { return $GLOBALS['pdo']; }

$pdo->exec("
CREATE TABLE usuarios (id INTEGER PRIMARY KEY, nombre TEXT NOT NULL, rol TEXT NOT NULL);
CREATE TABLE jerseys (id INTEGER PRIMARY KEY, usuario_id INT NOT NULL, imagen_nombre TEXT NOT NULL,
  imagen_trasera_nombre TEXT, estado TEXT NOT NULL, fecha_subida TEXT NOT NULL);
CREATE TABLE votos (id INTEGER PRIMARY KEY, usuario_id INT, jersey_id INT, puntos INT, anulado BOOLEAN NOT NULL DEFAULT FALSE);
CREATE TABLE configuracion (id INT PRIMARY KEY, inicio_subida TEXT, fin_subida TEXT, inicio_votacion TEXT,
  fin_votacion TEXT, fin_jurado TEXT, publicacion_resultados TEXT);
CREATE TABLE ganadores_categoria (categoria VARCHAR(20) PRIMARY KEY
  CHECK (categoria IN ('POPULAR','NAVIDENO','ORIGINAL','EXTRAVAGANTE')),
  jersey_id INT NOT NULL UNIQUE, elegido_por INT NOT NULL, fecha TEXT NOT NULL);
INSERT INTO configuracion (id) VALUES (1);
");

$raiz = dirname(__DIR__, 2); // raíz del repositorio
require $raiz . '/src/jurado/dependencias.php';
require $raiz . '/src/jurado/categorias.php';
require $raiz . '/src/jurado/jurado.php';
require $raiz . '/src/jurado/resultados.php';
require $raiz . '/api/rutas/jurado.php';

// --- ayudantes
function fase(string $f): void {
    $h = fn(int $horas) => gmdate('Y-m-d H:i:s', time() + $horas * 3600);
    $offsets = [
        'VOTACION' => [-3, -2, -1, 1, 2, 3],
        'DECISION_JURADO' => [-4, -3, -2, -1, 1, 2],
        'ESPERA_RESULTADOS' => [-5, -4, -3, -2, -1, 1],
        'RESULTADOS' => [-6, -5, -4, -3, -2, -1],
    ][$f];
    bd()->prepare('UPDATE configuracion SET inicio_subida=?, fin_subida=?, inicio_votacion=?, fin_votacion=?,
        fin_jurado=?, publicacion_resultados=? WHERE id=1')->execute(array_map($h, $offsets));
    if (jdFaseActualProvisional() !== $f) throw new RuntimeException("fase mal: $f");
}
/** Llama a una ruta como lo haría el router y devuelve [estado, json]. */
function pedir(string $metodo, string $ruta, ?array $yo, ?string $cuerpo = null): array {
    global $rutas;
    $GLOBALS['yo'] = $yo;
    foreach ($rutas as [$m, $patron, $fn]) {
        $re = '#^' . preg_replace('#\{(\w+)\}#', '(?P<$1>[^/]+)', $patron) . '$#';
        if ($m === $metodo && preg_match($re, $ruta, $mm)) {
            $params = array_values(array_filter($mm, 'is_string', ARRAY_FILTER_USE_KEY));
            ob_start();
            try {
                $fn(...$params);
                $salida = ob_get_clean();
                return [http_response_code(), $salida === '' ? null : json_decode($salida, true)];
            } catch (ErrorApi $e) {
                ob_end_clean();
                return [$e->estado, ['codigo' => $e->codigo, 'mensaje' => $e->getMessage(), 'campos' => $e->campos]];
            }
        }
    }
    throw new RuntimeException("sin ruta $metodo $ruta");
}
$ok = 0; $fallos = 0;
function comprobar(string $caso, bool $cond, $extra = null): void {
    global $ok, $fallos;
    if ($cond) { $ok++; fwrite(STDOUT, "  OK   $caso\n"); }
    else { $fallos++; fwrite(STDOUT, "  FALLO $caso " . json_encode($extra, JSON_UNESCAPED_UNICODE) . "\n"); }
}
function esperar(string $caso, array $r, int $estado, ?string $codigo = null): void {
    comprobar($caso, $r[0] === $estado && ($codigo === null || ($r[1]['codigo'] ?? null) === $codigo), $r);
}
function usuario(int $id, string $nombre, string $rol = 'USUARIO'): array {
    bd()->prepare('INSERT INTO usuarios (id, nombre, rol) VALUES (?,?,?)')->execute([$id, $nombre, $rol]);
    return ['id' => $id, 'rol' => $rol];
}
function jersey(int $id, int $usuario, int $orden, ?string $trasera = null, string $estado = 'APROBADO'): int {
    bd()->prepare('INSERT INTO jerseys VALUES (?,?,?,?,?,?)')
        ->execute([$id, $usuario, "j$id.jpg", $trasera, $estado, gmdate('Y-m-d H:i:s', 1000 + $orden)]);
    return $id;
}
function votar(int $usuario, int $jersey, bool $anulado = false): void {
    bd()->prepare('INSERT INTO votos (usuario_id, jersey_id, puntos, anulado) VALUES (?,?,1,?)')
        ->execute([$usuario, $jersey, $anulado ? 1 : 0]);
}
// file_get_contents('php://input') no se puede falsear en CLI: el PUT se prueba igual que la ruta,
// pero leyendo el cuerpo de la prueba.
function put(string $cat, ?array $yo, string $cuerpo): array {
    global $rutas;
    $GLOBALS['yo'] = $yo;
    ob_start();
    try {
        jdExigirAdmin();
        $c = juradoCategoriaDeRuta($cat);
        $id = juradoLeerJerseyId($cuerpo);
        $r = juradoElegir((int) $yo['id'], $c, $id);
        ob_end_clean();
        return [200, json_decode(json_encode($r), true)];
    } catch (ErrorApi $e) {
        ob_end_clean();
        return [$e->estado, ['codigo' => $e->codigo, 'mensaje' => $e->getMessage(), 'campos' => $e->campos]];
    }
}
function elegir(string $cat, ?array $yo, int $jersey): array { return put($cat, $yo, '{"jerseyId":' . $jersey . '}'); }
function ids(array $lista): array { $x = array_column($lista, 'id'); sort($x); return $x; }
function buscar(array $lista, string $campo, $valor): ?array {
    foreach ($lista as $e) if ($e[$campo] === $valor) return $e; return null;
}

// ===================================================================== Flujo completo
$admin = usuario(1, 'Admin', 'ADMIN');
$ana = usuario(2, 'Ana'); $beto = usuario(3, 'Beto'); $carla = usuario(4, 'Carla');
$jAna = jersey(10, 2, 1, 'j10b.jpg'); $jBeto = jersey(11, 3, 2); $jCarla = jersey(12, 4, 3);
jersey(13, 4, 4, null, 'ELIMINADO');
votar(2, $jBeto); votar(4, $jBeto); votar(3, $jAna, true); // el de Beto a Ana, anulado

fwrite(STDOUT, "Permisos\n");
esperar('1 categorias con usuario normal → 403', pedir('GET', '/api/jurado/categorias', $ana), 403, 'SIN_PERMISO');
esperar('2 PUT POPULAR con usuario normal → 403', elegir('POPULAR', $ana, $jBeto), 403, 'SIN_PERMISO');
foreach (['GET /api/jurado/categorias', 'GET /api/jurado/jerseys', 'DELETE /api/jurado/ganadores/NAVIDENO',
          'GET /api/admin/resultados'] as $r) {
    [$m, $u] = explode(' ', $r);
    esperar("3 $r sin token → 401", pedir($m, $u, null), 401, 'NO_AUTENTICADO');
}
esperar('3 PUT sin token → 401', elegir('NAVIDENO', null, $jAna), 401, 'NO_AUTENTICADO');

fwrite(STDOUT, "Fase VOTACION\n");
fase('VOTACION');
$r = pedir('GET', '/api/jurado/categorias', $admin);
comprobar('5 categorias: 3, NAVIDENO, "El más navideño", ganador null',
    $r[0] === 200 && count($r[1]) === 3 && $r[1][0]['categoria'] === 'NAVIDENO'
    && $r[1][0]['nombre'] === 'El más navideño' && array_key_exists('ganador', $r[1][0]) && $r[1][0]['ganador'] === null
    && array_column($r[1], 'categoria') === ['NAVIDENO', 'ORIGINAL', 'EXTRAVAGANTE'], $r);
$r = elegir('NAVIDENO', $admin, $jAna);
esperar('6 PUT NAVIDENO → 403 FASE_INCORRECTA', $r, 403, 'FASE_INCORRECTA');
comprobar('6 mensaje de fase', $r[1]['mensaje'] === 'No se puede elegir ganadores en la fase actual (VOTACION)', $r);
esperar('7 /api/resultados → 403', pedir('GET', '/api/resultados', null), 403, 'FASE_INCORRECTA');
esperar('8 jerseys → 403', pedir('GET', '/api/jurado/jerseys', $admin), 403, 'FASE_INCORRECTA');
$r = pedir('DELETE', '/api/jurado/ganadores/NAVIDENO', $admin);
esperar('8 DELETE → 403', $r, 403, 'FASE_INCORRECTA');
comprobar('8 mensaje DELETE', $r[1]['mensaje'] === 'No se puede cambiar los ganadores en la fase actual (VOTACION)', $r);

fwrite(STDOUT, "Fase DECISION_JURADO, ganador claro\n");
fase('DECISION_JURADO');
$r = pedir('GET', '/api/jurado/jerseys', $admin);
comprobar('9 jerseys → Ana y Carla, sin Beto ni el eliminado', $r[0] === 200 && ids($r[1]) === [$jAna, $jCarla], $r);
comprobar('9 forma del candidato', $r[1][0] === ['id' => 10, 'imagenUrl' => '/imagenes/j10.jpg',
    'imagenTraseraUrl' => '/imagenes/j10b.jpg', 'esPropio' => false, 'ganadorDe' => null], $r[1][0]);
esperar('10 NAVIDENO Beto → 409', elegir('NAVIDENO', $admin, $jBeto), 409, 'YA_TIENE_PREMIO');
comprobar('10 mensaje', elegir('NAVIDENO', $admin, $jBeto)[1]['mensaje']
    === 'Ese jersey ya ha ganado «El favorito del público». Solo hay un premio por jersey');
esperar('11 POPULAR Ana → 400 CATEGORIA_NO_VALIDA', elegir('POPULAR', $admin, $jAna), 400, 'CATEGORIA_NO_VALIDA');
$r = elegir('NAVIDENO', $admin, $jAna);
comprobar('12 NAVIDENO Ana → 200', $r[0] === 200 && $r[1]['categoria'] === 'NAVIDENO' && $r[1]['ganador']['id'] === $jAna
    && $r[1]['ganador']['ganadorDe'] === 'NAVIDENO' && $r[1]['nombre'] === 'El más navideño', $r);
$r = elegir('ORIGINAL', $admin, $jAna);
esperar('13 ORIGINAL Ana → 409', $r, 409, 'YA_TIENE_PREMIO');
comprobar('13 mensaje exacto', $r[1]['mensaje'] === 'Ese jersey ya ha ganado «El más navideño». Solo hay un premio por jersey', $r);
$r = pedir('DELETE', '/api/jurado/ganadores/NAVIDENO', $admin);
comprobar('14 DELETE NAVIDENO → 204 sin cuerpo', $r[0] === 204 && $r[1] === null, $r);
esperar('14 ORIGINAL Ana → 200', elegir('ORIGINAL', $admin, $jAna), 200);
$r = pedir('GET', '/api/jurado/jerseys', $admin);
comprobar('15 jerseys: Ana ORIGINAL, Carla null', buscar($r[1], 'id', $jAna)['ganadorDe'] === 'ORIGINAL'
    && buscar($r[1], 'id', $jCarla)['ganadorDe'] === null, $r);
$r = pedir('GET', '/api/jurado/categorias', $admin);
comprobar('15 categorias: NAVIDENO null, ORIGINAL Ana', buscar($r[1], 'categoria', 'NAVIDENO')['ganador'] === null
    && buscar($r[1], 'categoria', 'ORIGINAL')['ganador']['id'] === $jAna, $r);
$r = pedir('GET', '/api/admin/resultados', $admin);
comprobar('16 admin/resultados: POPULAR Beto', $r[0] === 200 && $r[1]['premios'][0]['categoria'] === 'POPULAR'
    && $r[1]['premios'][0]['ganador']['autor'] === 'Beto', $r);
esperar('16 /api/resultados sigue en 403', pedir('GET', '/api/resultados', null), 403, 'FASE_INCORRECTA');

esperar('17 ORIGINAL Carla sustituye a Ana', elegir('ORIGINAL', $admin, $jCarla), 200);
$r = pedir('GET', '/api/jurado/jerseys', $admin);
comprobar('17 Ana vuelve a ganadorDe null', buscar($r[1], 'id', $jAna)['ganadorDe'] === null
    && buscar($r[1], 'id', $jCarla)['ganadorDe'] === 'ORIGINAL', $r);
esperar('18 mismo PUT repetido → 200', elegir('ORIGINAL', $admin, $jCarla), 200);
elegir('ORIGINAL', $admin, $jAna); // se deja como en el test
$r = elegir('NAVIDENO', $admin, 99999);
esperar('19 jersey inexistente → 400', $r, 400, 'JERSEY_NO_VALIDO');
comprobar('19 mensaje', $r[1]['mensaje'] === 'El jersey 99999 no está en el concurso', $r);
esperar('19 jersey ELIMINADO → 400', elegir('NAVIDENO', $admin, 13), 400, 'JERSEY_NO_VALIDO');
$r = elegir('DIVERTIDO', $admin, $jCarla);
esperar('20 /DIVERTIDO → 400 PARAMETRO_INVALIDO', $r, 400, 'PARAMETRO_INVALIDO');
comprobar('20 mensaje', $r[1]['mensaje'] === "El valor de 'categoria' no es válido", $r);
esperar('20 /navideno → 400', elegir('navideno', $admin, $jCarla), 400, 'PARAMETRO_INVALIDO');
esperar('20 DELETE /DIVERTIDO → 400', pedir('DELETE', '/api/jurado/ganadores/DIVERTIDO', $admin), 400, 'PARAMETRO_INVALIDO');
$r = put('NAVIDENO', $admin, '{}');
comprobar('21 {} → 400 DATOS_INVALIDOS con campos', $r[0] === 400 && $r[1]['codigo'] === 'DATOS_INVALIDOS'
    && $r[1]['mensaje'] === 'Revisa los datos enviados' && $r[1]['campos'] === ['jerseyId' => 'Indica el jersey'], $r);
esperar('21 {"jerseyId":null} → DATOS_INVALIDOS', put('NAVIDENO', $admin, '{"jerseyId":null}'), 400, 'DATOS_INVALIDOS');
foreach (['hola', '', '[]', 'null', '{"jerseyId":true}', '{"jerseyId":"12"}', '{"jerseyId":99999999999999999999}'] as $c) {
    esperar("21 cuerpo $c → JSON_INVALIDO", put('NAVIDENO', $admin, $c), 400, 'JSON_INVALIDO');
}
esperar('21 campos de más se ignoran', put('EXTRAVAGANTE', $admin, '{"jerseyId":12,"otro":1}'), 200);
pedir('DELETE', '/api/jurado/ganadores/EXTRAVAGANTE', $admin);
esperar('21 cuerpo mal en fase incorrecta: antes el 400', (function () use ($admin) { fase('VOTACION');
    $r = put('NAVIDENO', $admin, '{}'); fase('DECISION_JURADO'); return $r; })(), 400, 'DATOS_INVALIDOS');
esperar('22 DELETE sin ganador → 204', pedir('DELETE', '/api/jurado/ganadores/EXTRAVAGANTE', $admin), 204);

// 24: la tabla rechaza a la segunda (se simula metiendo la fila "a la vez" por detrás)
bd()->exec("INSERT INTO ganadores_categoria VALUES ('NAVIDENO', 12, 1, '2026-12-13 12:00:00')");
bd()->exec("DELETE FROM ganadores_categoria WHERE categoria = 'NAVIDENO'");
// Simulación: un trigger que inserta la misma categoría justo antes, como haría otra petición
bd()->exec("CREATE TRIGGER carrera BEFORE INSERT ON ganadores_categoria WHEN NEW.categoria = 'EXTRAVAGANTE'
            BEGIN INSERT OR IGNORE INTO ganadores_categoria VALUES ('NAVIDENO', NEW.jersey_id, 1, 'x'); END");
$r = elegir('EXTRAVAGANTE', $admin, $jCarla);
esperar('24 choque con la restricción → 409 CONFLICTO', $r, 409, 'CONFLICTO');
comprobar('24 sin transacción colgada', !bd()->inTransaction());
bd()->exec('DROP TRIGGER carrera');

fwrite(STDOUT, "ESPERA_RESULTADOS y RESULTADOS\n");
fase('ESPERA_RESULTADOS');
esperar('32 /api/resultados → 403', pedir('GET', '/api/resultados', null), 403, 'FASE_INCORRECTA');
esperar('32 admin/resultados → 200', pedir('GET', '/api/admin/resultados', $admin), 200);
fase('RESULTADOS');
esperar('33 PUT NAVIDENO → 403', elegir('NAVIDENO', $admin, $jAna), 403, 'FASE_INCORRECTA');
$r = pedir('GET', '/api/resultados', null);
$p = $r[1]['premios'];
comprobar('34 4 premios en orden', $r[0] === 200
    && array_column($p, 'categoria') === ['POPULAR', 'NAVIDENO', 'ORIGINAL', 'EXTRAVAGANTE'], $r);
comprobar('34 POPULAR Beto, sin puntos', $p[0]['ganador'] === ['jerseyId' => $jBeto, 'imagenUrl' => '/imagenes/j11.jpg',
    'imagenTraseraUrl' => null, 'autor' => 'Beto'] && $p[0]['nombre'] === 'El favorito del público', $p[0]);
comprobar('34 ORIGINAL Ana, NAVIDENO desierto', $p[2]['ganador']['autor'] === 'Ana' && $p[1]['ganador'] === null, $p);
bd()->exec("UPDATE usuarios SET nombre = 'Cuenta borrada' WHERE id = 2");
comprobar('35 cuenta borrada', pedir('GET', '/api/resultados', null)[1]['premios'][2]['ganador']['autor'] === 'Cuenta borrada');

// ===================================================================== Empate
fwrite(STDOUT, "Empate en el popular\n");
bd()->exec('DELETE FROM votos; DELETE FROM ganadores_categoria; DELETE FROM jerseys; DELETE FROM usuarios WHERE id > 1');
$lola = usuario(20, 'Lola'); $mario = usuario(21, 'Mario'); usuario(22, 'Nora'); usuario(23, 'Oscar');
$jLola = jersey(30, 20, 1); $jMario = jersey(31, 21, 2); $jNora = jersey(32, 22, 3);
votar(20, $jMario); votar(22, $jMario); votar(21, $jLola); votar(23, $jLola);
fase('DECISION_JURADO');
comprobar('25 admin/resultados: popular null', pedir('GET', '/api/admin/resultados', $admin)[1]['premios'][0]['ganador'] === null);
$r = pedir('GET', '/api/jurado/jerseys', $admin);
comprobar('25 sin desempatar salen los 3', ids($r[1]) === [$jLola, $jMario, $jNora], $r);
esperar('26 POPULAR Nora → NO_ESTA_EMPATADO', elegir('POPULAR', $admin, $jNora), 400, 'NO_ESTA_EMPATADO');
$r = elegir('POPULAR', $admin, $jMario);
comprobar('27 POPULAR Mario → 200', $r[0] === 200 && $r[1]['categoria'] === 'POPULAR' && $r[1]['ganador']['id'] === $jMario, $r);
$r = pedir('GET', '/api/admin/resultados', $admin);
comprobar('27 popular = Mario', $r[1]['premios'][0]['ganador']['jerseyId'] === $jMario
    && $r[1]['premios'][0]['ganador']['autor'] === 'Mario', $r);
esperar('28 NAVIDENO Mario → 409', elegir('NAVIDENO', $admin, $jMario), 409, 'YA_TIENE_PREMIO');
$r = pedir('GET', '/api/jurado/jerseys', $admin);
comprobar('29 Mario no sale, Lola sí', !in_array($jMario, ids($r[1]), true) && in_array($jLola, ids($r[1]), true), $r);
esperar('30 DELETE POPULAR → 204', pedir('DELETE', '/api/jurado/ganadores/POPULAR', $admin), 204);
comprobar('30 popular vuelve a null', pedir('GET', '/api/admin/resultados', $admin)[1]['premios'][0]['ganador'] === null);
esperar('31 Lola gana NAVIDENO', elegir('NAVIDENO', $admin, $jLola), 200);
$r = elegir('POPULAR', $admin, $jLola);
esperar('31 POPULAR Lola → 409', $r, 409, 'YA_TIENE_PREMIO');
comprobar('31 mensaje', $r[1]['mensaje'] === 'Ese jersey ya ha ganado «El más navideño». Solo hay un premio por jersey', $r);

// ===================================================================== Sin votos y jersey propio
fwrite(STDOUT, "Sin votos y jersey propio\n");
bd()->exec('DELETE FROM votos; DELETE FROM ganadores_categoria');
comprobar('23 sin votos: popular null', pedir('GET', '/api/admin/resultados', $admin)[1]['premios'][0]['ganador'] === null);
comprobar('23 sin votos: salen todos', count(pedir('GET', '/api/jurado/jerseys', $admin)[1]) === 3);
esperar('23 sin votos: POPULAR → CATEGORIA_NO_VALIDA', elegir('POPULAR', $admin, $jLola), 400, 'CATEGORIA_NO_VALIDA');
jersey(40, 1, 9); // jersey del admin metido a mano en la BD
$r = pedir('GET', '/api/jurado/jerseys', $admin);
comprobar('esPropio true en el del admin', buscar($r[1], 'id', 40)['esPropio'] === true, $r);
$r = elegir('NAVIDENO', $admin, 40);
esperar('JERSEY_PROPIO → 400', $r, 400, 'JERSEY_PROPIO');
comprobar('JERSEY_PROPIO mensaje', $r[1]['mensaje'] === 'No puedes elegir tu propio jersey. Que lo marque otro miembro del jurado', $r);

fwrite(STDOUT, "\n$ok correctos, $fallos fallos\n");
exit($fallos === 0 ? 0 : 1);
