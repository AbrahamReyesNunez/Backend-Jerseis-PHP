<?php
/*
 * Contrato con el front: hace las MISMAS peticiones que static/js/main.js del front (mismas rutas,
 * mismos cuerpos, mismos formatos de fecha) y comprueba que en cada respuesta están los campos que lee
 * el front, con su tipo. Si el front no cambia, esto es lo que no se puede romper.
 *
 *     php pruebas/front/casos.php
 *
 * Necesita MySQL (o el MariaDB de XAMPP): variables BD_HOST, BD_PUERTO, BD_USUARIO y BD_PASSWORD
 * (por defecto 127.0.0.1, 3306, root y sin contraseña). Crea la base de datos "jerseys_pruebas_front"
 * (la BORRA al empezar y al acabar), una configuración temporal y arranca el backend con
 * "php -S" como en vuestro ordenador (el front con Live Server en el 5500, la API en este puerto).
 * Sale con 0 si todo va bien y con 1 si algún caso falla.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const BASE = 'jerseys_pruebas_front';
const PUERTO_WEB = 8096;
const RAIZ = __DIR__ . '/../..';
const FRONT = 'http://localhost:5500'; // Live Server
const PASSWORD = 'clave-del-front-1';

$host = getenv('BD_HOST') ?: '127.0.0.1';
$puerto = getenv('BD_PUERTO') ?: '3306';
$usuarioBd = getenv('BD_USUARIO') ?: 'root';
$passwordBd = (string) getenv('BD_PASSWORD');

$servidorBd = new PDO("mysql:host=$host;port=$puerto;charset=utf8mb4", $usuarioBd, $passwordBd,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$servidorBd->exec('DROP DATABASE IF EXISTS ' . BASE);
$servidorBd->exec('CREATE DATABASE ' . BASE . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_bin');
$bd = new PDO("mysql:host=$host;port=$puerto;dbname=" . BASE . ';charset=utf8mb4', $usuarioBd, $passwordBd,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
ejecutarArchivoSql($bd, RAIZ . '/sql/esquema.sql');

$carpeta = sys_get_temp_dir() . '/' . BASE . '_' . getmypid();
mkdir($carpeta . '/imagenes', 0777, true);
$correos = $carpeta . '/correos.log';
touch($correos);
$config = $carpeta . '/config.php';
file_put_contents($config, '<?php return ' . var_export([
    'bd' => ['dsn' => "mysql:host=$host;port=$puerto;dbname=" . BASE . ';charset=utf8mb4',
        'usuario' => $usuarioBd, 'password' => $passwordBd],
    'jwt' => ['secreto' => 'clave-de-pruebas-del-front-con-mas-de-32-caracteres', 'expiracion_horas' => 12],
    'hash' => ['secreto' => 'otra-clave-de-pruebas-del-front-con-mas-de-32-caracteres'],
    'url_publica' => 'http://localhost:' . PUERTO_WEB,
    'privacidad' => ['version_actual' => '2026-12'],
    'admin' => ['email' => 'admin@front.local', 'password' => 'admin-del-front-1', 'nombre' => 'Administrador'],
    'correo' => ['host' => '', 'obligatorio' => false, 'archivo_local' => $correos],
    'cors' => ['origenes' => [FRONT, 'http://127.0.0.1:5500']],
    'imagenes' => ['directorio' => $carpeta . '/imagenes', 'url_base' => '/imagenes/'],
    'captcha' => ['activado' => false, 'secreto' => ''],
    'google' => ['client_id' => '859593160770-p0pfcnfdcrtg8mtmo0v559dk6ivsqmpm.apps.googleusercontent.com'],
], true) . ';');

$entorno = getenv();
$entorno['CONFIG_JERSEYS'] = $config;
$web = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . PUERTO_WEB, 'api/index.php'],
    [1 => ['file', $carpeta . '/servidor.log', 'a'], 2 => ['file', $carpeta . '/servidor.log', 'a']],
    $tuberias, realpath(RAIZ), $entorno);
esperarServidor();

$fallos = 0;
$total = 0;
$t = [];
$j = [];

try {
    // ===== Preparación: admin, fechas y tres cuentas, como las crea el front =====
    $proceso = proc_open([PHP_BINARY, 'sql/crear-admin.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tub, realpath(RAIZ), $entorno);
    stream_get_contents($tub[1]);
    stream_get_contents($tub[2]);
    proc_close($proceso);

    grupo('Cabecera, fechas y sesión (todas las páginas)');

    caso('GET /api/fase sin fechas: fase y las 6 fechas (null) y ahora', function () {
        $r = pedir('GET', '/api/fase');
        comprobar($r['estado'] === 200, ver($r));
        tiene($r['json'], ['fase' => 'string', 'ahora' => 'iso', 'inicioSubida' => 'iso?', 'finSubida' => 'iso?',
            'inicioVotacion' => 'iso?', 'finVotacion' => 'iso?', 'finJurado' => 'iso?', 'publicacionResultados' => 'iso?']);
    });

    caso('POST /api/auth/login del admin: token, expiraEnSegundos y usuario {id, email, nombre, rol}', function () use (&$t) {
        $r = pedir('POST', '/api/auth/login', ['email' => 'admin@front.local', 'password' => 'admin-del-front-1']);
        comprobar($r['estado'] === 200, ver($r));
        tiene($r['json'], ['token' => 'string', 'expiraEnSegundos' => 'int', 'usuario' => 'array']);
        tiene($r['json']['usuario'], ['id' => 'int', 'email' => 'string', 'nombre' => 'string', 'rol' => 'string']);
        $t['admin'] = $r['json']['token'];
    });

    caso('PUT /api/admin/configuracion con fechas de toISOString() (con milisegundos): fase y fechas', function () use (&$t) {
        $r = fase('SUBIDA', $t['admin']);
        tiene($r['json'], ['fase' => 'string', 'inicioSubida' => 'iso', 'finSubida' => 'iso', 'inicioVotacion' => 'iso',
            'finVotacion' => 'iso', 'finJurado' => 'iso', 'publicacionResultados' => 'iso']);
        $r = pedir('GET', '/api/admin/configuracion', null, $t['admin']);
        comprobar($r['estado'] === 200 && $r['json']['fase'] === 'SUBIDA', ver($r));
    });

    caso('Registro como el front (captchaToken null, sin CAPTCHA en local): 201 {mensaje}', function () {
        foreach (['ana', 'bruno', 'carla'] as $n) {
            $r = pedir('POST', '/api/auth/registro', ['nombre' => ucfirst($n), 'email' => "$n@front.local",
                'password' => PASSWORD, 'mayorDe18' => true, 'aceptaPrivacidad' => true, 'aceptaConsentimiento' => true,
                'captchaToken' => null]);
            comprobar($r['estado'] === 201, "$n: " . ver($r));
            tiene($r['json'], ['mensaje' => 'string']);
        }
    });

    caso('Errores de formulario: {codigo, mensaje, campos} y los textos de campos son los que enseña el front', function () {
        $r = pedir('POST', '/api/auth/registro', ['nombre' => '', 'email' => 'no-es-un-email', 'password' => 'x',
            'mayorDe18' => false, 'aceptaPrivacidad' => true, 'aceptaConsentimiento' => true, 'captchaToken' => null]);
        comprobar($r['estado'] === 400 && $r['json']['codigo'] === 'DATOS_INVALIDOS', ver($r));
        tiene($r['json'], ['codigo' => 'string', 'mensaje' => 'string', 'campos' => 'array']);
        comprobar(count($r['json']['campos']) >= 3 && array_filter($r['json']['campos'], 'is_string') === $r['json']['campos'],
            json_encode($r['json']['campos']));
        $r = pedir('POST', '/api/auth/login', ['email' => 'ana@front.local', 'password' => PASSWORD]);
        comprobar($r['json']['codigo'] === 'CUENTA_NO_VERIFICADA' && $r['json']['campos'] === null, ver($r));
    });

    caso('El enlace del correo: 302 a /verificacion.html?resultado=ok, y uno malo a resultado=invalido', function () {
        foreach (['ana', 'bruno', 'carla'] as $n) {
            $r = pedir('GET', '/api/auth/verificar?token=' . enlace("$n@front.local", '#verificar\?token=([A-Za-z0-9_-]+)#'));
            comprobar($r['estado'] === 302 && ($r['cabeceras']['location'] ?? '') === 'http://localhost:' . PUERTO_WEB
                . '/verificacion.html?resultado=ok', "$n: " . ver($r) . ' ' . ($r['cabeceras']['location'] ?? ''));
        }
        $r = pedir('GET', '/api/auth/verificar?token=no-vale');
        comprobar(str_ends_with($r['cabeceras']['location'] ?? '', '/verificacion.html?resultado=invalido'), ver($r));
    });

    caso('POST /api/auth/reenviar-verificacion: 200 {mensaje}', function () {
        $r = pedir('POST', '/api/auth/reenviar-verificacion', ['email' => 'ana@front.local']);
        comprobar($r['estado'] === 200, ver($r));
        tiene($r['json'], ['mensaje' => 'string']);
    });

    caso('Login y GET /api/auth/yo: {id, email, nombre, rol}', function () use (&$t) {
        foreach (['ana', 'bruno', 'carla'] as $n) {
            $r = pedir('POST', '/api/auth/login', ['email' => "$n@front.local", 'password' => PASSWORD]);
            comprobar($r['estado'] === 200 && $r['json']['usuario']['rol'] === 'USUARIO', "$n: " . ver($r));
            $t[$n] = $r['json']['token'];
        }
        $r = pedir('GET', '/api/auth/yo', null, $t['ana']);
        tiene($r['json'], ['id' => 'int', 'email' => 'string', 'nombre' => 'string', 'rol' => 'string']);
    });

    grupo('Participar (participar.html)');

    caso('POST /api/jerseys (FormData foto + fotoTrasera): el jersey con id, imagenUrl, imagenTraseraUrl, fechaSubida', function () use (&$t, &$j) {
        $r = subir($t['ana'], jpg(1200, 900), jpg(900, 1200));
        comprobar($r['estado'] === 201, ver($r));
        tiene($r['json'], ['id' => 'int', 'imagenUrl' => 'string', 'imagenTraseraUrl' => 'string', 'fechaSubida' => 'iso',
            'estado' => 'string', 'motivoEliminacion' => 'string?']);
        $j['ana'] = $r['json']['id'];
        foreach (['bruno', 'carla'] as $n) {
            $r = subir($t[$n], jpg(1000, 1000));
            comprobar($r['estado'] === 201 && $r['json']['imagenTraseraUrl'] === null, "$n: " . ver($r));
            $j[$n] = $r['json']['id'];
        }
    });

    caso('Las fotos se ven desde el front en local: GET http://localhost:8080/imagenes/… da la imagen', function () use (&$t) {
        $r = pedir('GET', '/api/jerseys/mios', null, $t['ana']);
        $url = $r['json']['jerseys'][0]['imagenUrl'];
        comprobar(str_starts_with($url, '/imagenes/'), $url);
        $foto = pedir('GET', $url);
        comprobar($foto['estado'] === 200 && ($foto['cabeceras']['content-type'] ?? '') === 'image/jpeg'
            && str_starts_with($foto['cuerpo'], "\xFF\xD8"), ver($foto));
    });

    caso('GET /api/jerseys/mios: {maximo, activos, jerseys: [{id, estado, imagenUrl, imagenTraseraUrl, fechaSubida, motivoEliminacion}]}', function () use (&$t) {
        $r = pedir('GET', '/api/jerseys/mios', null, $t['ana']);
        comprobar($r['estado'] === 200, ver($r));
        tiene($r['json'], ['maximo' => 'int', 'activos' => 'int', 'jerseys' => 'array']);
        tiene($r['json']['jerseys'][0], ['id' => 'int', 'estado' => 'string', 'imagenUrl' => 'string?',
            'imagenTraseraUrl' => 'string?', 'fechaSubida' => 'iso', 'motivoEliminacion' => 'string?']);
    });

    caso('Una foto mala: el front enseña el «mensaje» del backend', function () use (&$t) {
        $r = subir($t['ana'], 'no es una foto');
        comprobar($r['estado'] >= 400 && is_string($r['json']['mensaje'] ?? null), ver($r));
    });

    grupo('Panel admin: jerseys y retirar (admin.html)');

    caso('GET /api/admin/jerseys: id, usuarioId, usuarioNombre, usuarioEmail, estado, fotos, fechas y motivo', function () use (&$t) {
        $r = pedir('GET', '/api/admin/jerseys', null, $t['admin']);
        comprobar($r['estado'] === 200 && count($r['json']) === 3, ver($r));
        tiene($r['json'][0], ['id' => 'int', 'usuarioId' => 'int', 'usuarioNombre' => 'string?', 'usuarioEmail' => 'string?',
            'estado' => 'string', 'imagenUrl' => 'string?', 'imagenTraseraUrl' => 'string?', 'fechaSubida' => 'iso',
            'fechaEliminacion' => 'iso?', 'motivoEliminacion' => 'string?']);
    });

    caso('POST /api/admin/jerseys/{id}/eliminar {motivo}: retira el de Carla y sale con fecha y motivo', function () use (&$t, &$j) {
        $r = pedir('POST', "/api/admin/jerseys/{$j['carla']}/eliminar", ['motivo' => 'No se ve el jersey'], $t['admin']);
        comprobar($r['estado'] === 200, ver($r));
        $r = pedir('GET', '/api/admin/jerseys', null, $t['admin']);
        $carla = array_values(array_filter($r['json'], fn($x) => $x['id'] === $j['carla']))[0];
        comprobar($carla['estado'] === 'ELIMINADO' && $carla['motivoEliminacion'] === 'No se ve el jersey'
            && is_string($carla['fechaEliminacion']), json_encode($carla));
    });

    grupo('Votar (votar.html)');

    caso('VOTACION. GET /api/jerseys sin sesión: [{id, imagenUrl, imagenTraseraUrl, esPropio: false}]', function () use (&$t) {
        fase('VOTACION', $t['admin']);
        $r = pedir('GET', '/api/jerseys');
        comprobar($r['estado'] === 200 && count($r['json']) === 2, ver($r));
        tiene($r['json'][0], ['id' => 'int', 'imagenUrl' => 'string', 'imagenTraseraUrl' => 'string?', 'esPropio' => 'bool']);
        comprobar(array_filter($r['json'], fn($x) => $x['esPropio']) === [], 'esPropio sin sesión');
    });

    caso('Con sesión: GET /api/votos/pendientes {puntos: [1]} y GET /api/votos/mios []', function () use (&$t) {
        $r = pedir('GET', '/api/votos/pendientes', null, $t['carla']);
        comprobar($r['estado'] === 200 && $r['json']['puntos'] === [1], ver($r));
        $r = pedir('GET', '/api/votos/mios', null, $t['carla']);
        comprobar($r['estado'] === 200 && $r['json'] === [], ver($r));
    });

    caso('POST /api/votos {votos: [{jerseyId, puntos: 1}]} y después pendientes [] y mios [{jerseyId, anulado}]', function () use (&$t, &$j) {
        foreach ([['carla', 'ana'], ['bruno', 'ana'], ['ana', 'bruno']] as [$quien, $a]) {
            $r = pedir('POST', '/api/votos', ['votos' => [['jerseyId' => $j[$a], 'puntos' => 1]]], $t[$quien]);
            comprobar($r['estado'] === 201, "$quien: " . ver($r));
        }
        $r = pedir('GET', '/api/votos/pendientes', null, $t['carla']);
        comprobar($r['json']['puntos'] === [], ver($r));
        $r = pedir('GET', '/api/votos/mios', null, $t['carla']);
        tiene($r['json'][0], ['jerseyId' => 'int', 'anulado' => 'bool']);
    });

    grupo('Panel admin: votos, sospechosos, cuentas y premios');

    caso('GET /api/admin/votos: id, jerseyId, puntos, fecha, anulado, votanteId, votanteEmail, ipHash', function () use (&$t) {
        $r = pedir('GET', '/api/admin/votos', null, $t['admin']);
        comprobar($r['estado'] === 200 && count($r['json']) === 3, ver($r));
        tiene($r['json'][0], ['id' => 'int', 'jerseyId' => 'int', 'puntos' => 'int', 'fecha' => 'iso', 'anulado' => 'bool',
            'votanteId' => 'int', 'votanteEmail' => 'string?', 'ipHash' => 'string?']);
    });

    caso('GET /api/ranking: [{jerseyId, puntos, autor}], primero el de Ana con 2', function () use (&$t, &$j) {
        $r = pedir('GET', '/api/ranking', null, $t['admin']);
        comprobar($r['estado'] === 200, ver($r));
        tiene($r['json'][0], ['jerseyId' => 'int', 'puntos' => 'int', 'autor' => 'string']);
        comprobar($r['json'][0]['jerseyId'] === $j['ana'] && $r['json'][0]['puntos'] === 2, ver($r));
    });

    caso('GET /api/admin/sospechosos: {grupos: [{ipHash, numCuentas, senales, explicaciones, cuentas: [...]}]}', function () use (&$t) {
        // Las tres cuentas se han registrado desde la misma IP (127.0.0.1) en menos de 10 minutos
        $r = pedir('GET', '/api/admin/sospechosos', null, $t['admin']);
        comprobar($r['estado'] === 200 && is_array($r['json']['grupos'] ?? null) && $r['json']['grupos'] !== [], ver($r));
        $g = $r['json']['grupos'][0];
        tiene($g, ['ipHash' => 'string', 'numCuentas' => 'int', 'senales' => 'array', 'explicaciones' => 'array',
            'cuentas' => 'array']);
        tiene($g['cuentas'][0], ['id' => 'int', 'email' => 'string?', 'nombre' => 'string?', 'verificado' => 'bool',
            'activo' => 'bool', 'fechaRegistro' => 'iso?']);
        comprobar(array_key_exists('fechaVoto', $g['cuentas'][0]), 'falta fechaVoto');
    });

    caso('PATCH /api/admin/votos/{id}/anular: 2xx sin cuerpo que el front tenga que leer', function () use (&$t, $bd) {
        $id = (int) $bd->query("SELECT v.id FROM votos v JOIN usuarios u ON u.id = v.usuario_id
                                WHERE u.email = 'carla@front.local'")->fetchColumn();
        $r = pedir('PATCH', "/api/admin/votos/$id/anular", null, $t['admin']);
        comprobar($r['estado'] >= 200 && $r['estado'] < 300, ver($r));
        $r = pedir('GET', '/api/votos/mios', null, $t['carla']);
        comprobar($r['json'][0]['anulado'] === true, ver($r));
    });

    caso('GET /api/admin/usuarios: [{id, nombre, email, rol, verificado, activo, borradaEn, fechaRegistro}]', function () use (&$t) {
        $r = pedir('GET', '/api/admin/usuarios', null, $t['admin']);
        comprobar($r['estado'] === 200 && count($r['json']) === 4, ver($r));
        tiene($r['json'][0], ['id' => 'int', 'nombre' => 'string', 'email' => 'string', 'rol' => 'string',
            'verificado' => 'bool', 'activo' => 'bool', 'borradaEn' => 'iso?', 'fechaRegistro' => 'iso']);
    });

    caso('PATCH /api/admin/usuarios/{id}/activo {activo}: devuelve la cuenta (el front la mezcla con Object.assign)', function () use (&$t, $bd) {
        $id = (int) $bd->query("SELECT id FROM usuarios WHERE email = 'bruno@front.local'")->fetchColumn();
        $r = pedir('PATCH', "/api/admin/usuarios/$id/activo", ['activo' => false], $t['admin']);
        comprobar($r['estado'] === 200 && $r['json']['activo'] === false && $r['json']['id'] === $id, ver($r));
        $r = pedir('PATCH', "/api/admin/usuarios/$id/activo", ['activo' => true], $t['admin']);
        comprobar($r['json']['activo'] === true, ver($r));
    });

    caso('Premios: GET /api/admin/resultados {premios: [{categoria, nombre, descripcion, ganador}]}; PUT y DELETE del jurado', function () use (&$t, &$j) {
        fase('DECISION_JURADO', $t['admin']);
        $r = pedir('PUT', '/api/jurado/ganadores/ORIGINAL', ['jerseyId' => $j['bruno']], $t['admin']);
        comprobar($r['estado'] === 200, 'PUT: ' . ver($r));
        $r = pedir('GET', '/api/admin/resultados', null, $t['admin']);
        comprobar($r['estado'] === 200 && count($r['json']['premios']) === 4, ver($r));
        foreach ($r['json']['premios'] as $p) {
            tiene($p, ['categoria' => 'string', 'nombre' => 'string', 'descripcion' => 'string', 'ganador' => 'array?']);
            if ($p['ganador'] !== null) {
                tiene($p['ganador'], ['jerseyId' => 'int', 'imagenUrl' => 'string', 'imagenTraseraUrl' => 'string?',
                    'autor' => 'string']);
            }
        }
        $r = pedir('DELETE', '/api/jurado/ganadores/ORIGINAL', null, $t['admin']);
        comprobar($r['estado'] >= 200 && $r['estado'] < 300, 'DELETE: ' . ver($r));
        pedir('PUT', '/api/jurado/ganadores/ORIGINAL', ['jerseyId' => $j['bruno']], $t['admin']);
    });

    caso('premios.html: GET /api/resultados en RESULTADOS; con empate sin decidir, POPULAR sin ganador («Desierto»)', function () use (&$t, &$j) {
        // Tras anular el voto de Carla, Ana y Bruno van 1 a 1: el empate lo decide el jurado y aquí nadie lo marcó
        fase('RESULTADOS', $t['admin']);
        $r = pedir('GET', '/api/resultados');
        comprobar($r['estado'] === 200 && count($r['json']['premios']) === 4, ver($r));
        $ganadores = array_column(array_map(fn($p) => ['c' => $p['categoria'], 'j' => $p['ganador']['jerseyId'] ?? null],
            $r['json']['premios']), 'j', 'c');
        comprobar($ganadores['POPULAR'] === null && $ganadores['ORIGINAL'] === $j['bruno'], json_encode($ganadores));
    });

    grupo('Mi cuenta y contraseñas (cuenta.html, recuperar.html, restablecer-password.html)');

    caso('POST /api/cuenta/cambiar-password: {token, usuario} nuevos (el front los guarda)', function () use (&$t) {
        $r = pedir('POST', '/api/cuenta/cambiar-password', ['passwordActual' => PASSWORD, 'passwordNueva' => 'otra-clave-del-front-1'],
            $t['bruno']);
        comprobar($r['estado'] === 200, ver($r));
        tiene($r['json'], ['token' => 'string', 'usuario' => 'array']);
        tiene($r['json']['usuario'], ['id' => 'int', 'email' => 'string', 'nombre' => 'string', 'rol' => 'string']);
        $t['bruno'] = $r['json']['token'];
    });

    caso('Olvidé (200 {mensaje}) y el enlace /restablecer-password.html?token=… que lee la página', function () {
        $r = pedir('POST', '/api/auth/olvide-password', ['email' => 'ana@front.local']);
        comprobar($r['estado'] === 200, ver($r));
        tiene($r['json'], ['mensaje' => 'string']);
        $token = enlace('ana@front.local', '#http://localhost:' . PUERTO_WEB . '/restablecer-password\.html\?token=([A-Za-z0-9_-]+)#');
        $r = pedir('POST', '/api/auth/restablecer-password', ['token' => $token, 'password' => 'nueva-del-front-1']);
        comprobar($r['estado'] === 200, ver($r));
        $r = pedir('POST', '/api/auth/restablecer-password', ['token' => $token, 'password' => 'nueva-del-front-1']);
        comprobar(($r['json']['codigo'] ?? null) === 'ENLACE_NO_VALIDO' && is_string($r['json']['mensaje']), ver($r));
    });

    caso('POST /api/cuenta/borrar {password}: 200 {mensaje}', function () use (&$t) {
        $r = pedir('POST', '/api/cuenta/borrar', ['password' => PASSWORD], $t['carla']);
        comprobar($r['estado'] === 200, ver($r));
        tiene($r['json'], ['mensaje' => 'string']);
    });

    caso('«Continuar con Google» con un token falso: {codigo: GOOGLE_TOKEN_INVALIDO, mensaje}', function () {
        $r = pedir('POST', '/api/auth/google', ['credential' => 'a.b.c']);
        comprobar(in_array($r['json']['codigo'] ?? null, ['GOOGLE_TOKEN_INVALIDO', 'GOOGLE_NO_DISPONIBLE'], true)
            && is_string($r['json']['mensaje']), ver($r));
    });

    grupo('Live Server (front en el 5500, API en otro puerto): CORS');

    caso('Preflight OPTIONS con Authorization y PUT: permitido para http://localhost:5500', function () {
        $r = pedir('OPTIONS', '/api/admin/configuracion', null, null, null, [
            'Origin: ' . FRONT, 'Access-Control-Request-Method: PUT',
            'Access-Control-Request-Headers: authorization,content-type']);
        comprobar($r['estado'] >= 200 && $r['estado'] < 300, ver($r));
        comprobar(($r['cabeceras']['access-control-allow-origin'] ?? '') === FRONT, json_encode($r['cabeceras']));
        comprobar(str_contains(strtolower($r['cabeceras']['access-control-allow-headers'] ?? ''), 'authorization')
            && str_contains($r['cabeceras']['access-control-allow-methods'] ?? '', 'PUT'), json_encode($r['cabeceras']));
    });

    caso('Una petición normal desde el front lleva Access-Control-Allow-Origin', function () {
        $r = pedir('GET', '/api/fase', null, null, null, ['Origin: ' . FRONT]);
        comprobar(($r['cabeceras']['access-control-allow-origin'] ?? '') === FRONT, json_encode($r['cabeceras']));
    });
} finally {
    proc_terminate($web);
    proc_close($web);
    $servidorBd->exec('DROP DATABASE IF EXISTS ' . BASE);
    if ($fallos > 0) {
        echo "\nSe conserva $carpeta (servidor.log y correos.log)\n";
    } else {
        foreach (array_merge(glob($carpeta . '/imagenes/{,.}*', GLOB_BRACE) ?: [], glob($carpeta . '/*') ?: []) as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        @rmdir($carpeta . '/imagenes');
        @rmdir($carpeta);
    }
}

echo "\n" . ($total - $fallos) . " de $total casos bien.\n";
exit($fallos === 0 ? 0 : 1);

// =====================================================================

function grupo(string $nombre): void
{
    echo "\n$nombre\n";
}

function caso(string $nombre, callable $prueba): void
{
    global $fallos, $total;
    $total++;
    try {
        $prueba();
        echo "  OK     $nombre\n";
    } catch (Throwable $e) {
        $fallos++;
        echo "  FALLO  $nombre\n         " . $e->getMessage() . "\n";
    }
}

function comprobar(bool $condicion, string $mensaje): void
{
    if (!$condicion) {
        throw new RuntimeException($mensaje);
    }
}

/**
 * Comprueba que $objeto tiene esos campos con ese tipo: int, string, bool, array, iso (fecha
 * "2026-12-10T11:00:00Z"); con "?" al final, también null.
 */
function tiene(mixed $objeto, array $campos): void
{
    comprobar(is_array($objeto), 'no es un objeto: ' . json_encode($objeto));
    foreach ($campos as $campo => $tipo) {
        comprobar(array_key_exists($campo, $objeto), "falta «{$campo}» en " . mb_substr(json_encode($objeto), 0, 200));
        $valor = $objeto[$campo];
        $opcional = str_ends_with($tipo, '?');
        $tipo = rtrim($tipo, '?');
        if ($valor === null) {
            comprobar($opcional, "«{$campo}» es null");
            continue;
        }
        $bien = match ($tipo) {
            'int' => is_int($valor),
            'string' => is_string($valor),
            'bool' => is_bool($valor),
            'array' => is_array($valor),
            'iso' => is_string($valor) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?Z$/', $valor) === 1,
        };
        comprobar($bien, "«{$campo}» no es $tipo: " . json_encode($valor));
    }
}

function pedir(string $metodo, string $ruta, ?array $json = null, ?string $token = null, ?array $multipart = null,
               array $extra = []): array
{
    $curl = curl_init('http://127.0.0.1:' . PUERTO_WEB . $ruta);
    $cabeceras = [];
    $enviar = $extra;
    if ($token !== null) {
        $enviar[] = 'Authorization: Bearer ' . $token;
    }
    if ($json !== null) {
        $enviar[] = 'Content-Type: application/json';
        curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($json));
    } elseif ($multipart !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, $multipart);
    }
    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST => $metodo,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $enviar,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HEADERFUNCTION => function ($curl, string $linea) use (&$cabeceras): int {
            if (str_contains($linea, ':')) {
                [$nombre, $valor] = explode(':', $linea, 2);
                $cabeceras[strtolower(trim($nombre))] = trim($valor);
            }
            return strlen($linea);
        },
    ]);
    $cuerpo = (string) curl_exec($curl);
    return ['estado' => (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'json' => json_decode($cuerpo, true),
        'cuerpo' => $cuerpo, 'cabeceras' => $cabeceras];
}

function ver(array $r): string
{
    return $r['estado'] . ' ' . substr($r['cuerpo'], 0, 300);
}

/** Como el admin del front: las 6 fechas con toISOString() (milisegundos y Z) para que AHORA sea esa fase. */
function fase(string $fase, string $tokenAdmin): array
{
    $horas = match ($fase) {
        'SUBIDA' => [-1, 1, 2, 3, 4, 5],
        'VOTACION' => [-4, -3, -2, 1, 2, 3],
        'DECISION_JURADO' => [-5, -4, -3, -1, 1, 2],
        'RESULTADOS' => [-6, -5, -4, -3, -2, -1],
    };
    $fechas = [];
    foreach (['inicioSubida', 'finSubida', 'inicioVotacion', 'finVotacion', 'finJurado', 'publicacionResultados'] as $i => $k) {
        $fechas[$k] = gmdate('Y-m-d\TH:i:s', time() + $horas[$i] * 3600) . '.000Z';
    }
    $r = pedir('PUT', '/api/admin/configuracion', $fechas, $tokenAdmin);
    comprobar($r['estado'] === 200 && ($r['json']['fase'] ?? null) === $fase, "fase $fase: " . ver($r));
    return $r;
}

function subir(string $token, string $delante, ?string $detras = null): array
{
    global $carpeta;
    $campos = [];
    foreach (['foto' => $delante, 'fotoTrasera' => $detras] as $campo => $contenido) {
        if ($contenido !== null) {
            file_put_contents($archivo = "$carpeta/subida-$campo.jpg", $contenido);
            $campos[$campo] = new CURLFile($archivo, 'image/jpeg', "$campo.jpg");
        }
    }
    return pedir('POST', '/api/jerseys', null, $token, $campos);
}

function jpg(int $ancho, int $alto): string
{
    $img = imagecreatetruecolor($ancho, $alto);
    imagefilledrectangle($img, 0, 0, $ancho - 1, $alto - 1, imagecolorallocate($img, 20, 120, 60));
    ob_start();
    imagejpeg($img);
    return (string) ob_get_clean();
}

/** El token del último correo a $email con un enlace como $patron. */
function enlace(string $email, string $patron): string
{
    global $correos;
    preg_match_all('/^Para: ([^\r\n]*)\RAsunto: ([^\r\n]*)\R(.*?)\R={20,}/msu', (string) file_get_contents($correos), $m, PREG_SET_ORDER);
    foreach (array_reverse($m) as $c) {
        if (trim($c[1]) === $email && preg_match($patron, $c[3], $e) === 1) {
            return $e[1];
        }
    }
    throw new RuntimeException("No hay correo con enlace para $email");
}

function esperarServidor(): void
{
    for ($i = 0; $i < 50; $i++) {
        $conexion = @fsockopen('127.0.0.1', PUERTO_WEB, $errno, $errstr, 0.2);
        if ($conexion !== false) {
            fclose($conexion);
            return;
        }
        usleep(100_000);
    }
    throw new RuntimeException('El servidor de prueba no arranca en el puerto ' . PUERTO_WEB);
}

function ejecutarArchivoSql(PDO $bd, string $archivo): void
{
    $lineas = array_filter((array) file($archivo), fn($l) => !str_starts_with(ltrim((string) $l), '--'));
    foreach (preg_split('/;\s*$/m', implode('', $lineas)) as $sentencia) {
        if (trim($sentencia) !== '') {
            $bd->exec($sentencia);
        }
    }
}
