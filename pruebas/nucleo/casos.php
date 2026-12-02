<?php
/*
 * Casos de prueba del núcleo (parte 1). Uso, con MySQL (o el MariaDB de XAMPP) encendido:
 *
 *     php pruebas/nucleo/casos.php
 *
 * Conexión a MySQL: variables BD_HOST, BD_PUERTO, BD_USUARIO y BD_PASSWORD (por defecto
 * 127.0.0.1, 3306, root y sin contraseña, como XAMPP).
 *
 * Crea la base de datos "jerseys_pruebas_nucleo" (la BORRA al empezar y al acabar) y una
 * configuración temporal (no toca vuestro config.php), arranca servidor.php con el servidor de
 * desarrollo de PHP y llama por HTTP a las rutas de prueba de rutas.php.
 */

declare(strict_types=1);

use Firebase\JWT\JWT;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const BASE = 'jerseys_pruebas_nucleo';
const PUERTO_WEB = 8097;
const ORIGEN_FRONT = 'http://localhost:5500';
const CLAVE_JWT = 'clave-de-pruebas-del-jwt-con-mas-de-32-caracteres';
const CLAVE_HASH = 'clave-de-pruebas-del-hash-con-mas-de-32-caracteres';

// ----- Base de datos de prueba -----

$host = getenv('BD_HOST') ?: '127.0.0.1';
$puerto = getenv('BD_PUERTO') ?: '3306';
$usuarioBd = getenv('BD_USUARIO') ?: 'root';
$passwordBd = (string) getenv('BD_PASSWORD');

$mysql = new PDO("mysql:host=$host;port=$puerto;charset=utf8mb4", $usuarioBd, $passwordBd,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$mysql->exec('DROP DATABASE IF EXISTS ' . BASE);
$mysql->exec('CREATE DATABASE ' . BASE . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$mysql->exec('USE ' . BASE);
// Solo las columnas de usuarios que usa el núcleo (la tabla de verdad es la de sql/esquema.sql, parte 2)
$mysql->exec("CREATE TABLE usuarios (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(254) COLLATE utf8mb4_bin NOT NULL UNIQUE,
    rol VARCHAR(20) NOT NULL DEFAULT 'USUARIO',
    verificado BOOLEAN NOT NULL DEFAULT TRUE,
    activo BOOLEAN NOT NULL DEFAULT TRUE,
    version_sesion INT NOT NULL DEFAULT 0,
    borrada_en DATETIME NULL
) ENGINE = InnoDB");
$mysql->exec('CREATE TABLE pruebas_unicas (valor VARCHAR(50) NOT NULL UNIQUE) ENGINE = InnoDB');
$mysql->exec('CREATE TABLE pruebas_check (numero INT NOT NULL, CONSTRAINT solo_positivos CHECK (numero > 0)) ENGINE = InnoDB');
$mysql->exec("INSERT INTO usuarios (id, email, rol, verificado, activo, version_sesion, borrada_en) VALUES
    (1, 'admin@pruebas.local', 'ADMIN', 1, 1, 0, NULL),
    (2, 'ana@pruebas.local', 'USUARIO', 1, 1, 0, NULL),
    (3, 'bloqueada@pruebas.local', 'USUARIO', 1, 0, 0, NULL),
    (4, 'sinverificar@pruebas.local', 'USUARIO', 0, 1, 0, NULL),
    (5, 'borrada@pruebas.local', 'USUARIO', 1, 1, 0, '2026-12-01 10:00:00'),
    (6, 'cambio@pruebas.local', 'USUARIO', 1, 1, 1, NULL)");

// ----- Configuración temporal -----

$config = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'config-pruebas-nucleo-' . getmypid() . '.php';
file_put_contents($config, '<?php return ' . var_export([
    'bd' => [
        'dsn' => "mysql:host=$host;port=$puerto;dbname=" . BASE . ';charset=utf8mb4',
        'usuario' => $usuarioBd,
        'password' => $passwordBd,
    ],
    'jwt' => ['secreto' => CLAVE_JWT, 'expiracion_horas' => 12],
    'hash' => ['secreto' => CLAVE_HASH],
    'url_publica' => 'http://localhost:8080',
    'cors' => ['origenes' => [ORIGEN_FRONT]],
], true) . ';');
putenv("CONFIG_JERSEYS=$config");

// El núcleo también aquí, para crear los tokens y probar las funciones sueltas
require_once __DIR__ . '/../../src/nucleo/arranque.php';

// ----- Servidor -----

$log = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'servidor-pruebas-nucleo.log';
$proceso = proc_open(
    [PHP_BINARY, '-d', 'upload_max_filesize=12M', '-d', 'post_max_size=25M',
        '-S', '127.0.0.1:' . PUERTO_WEB, __DIR__ . '/servidor.php'],
    [0 => ['pipe', 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']],
    $tuberias,
    dirname(__DIR__, 2),
    ['CONFIG_JERSEYS' => $config] + getenv()
);
for ($intento = 0; $intento < 50 && @fsockopen('127.0.0.1', PUERTO_WEB) === false; $intento++) {
    usleep(100_000);
}

// ----- Ayudantes -----

$resultados = [];

function caso(string $nombre, bool $correcto, string $detalle = ''): void
{
    global $resultados;
    $resultados[] = $correcto;
    echo ($correcto ? '  OK     ' : '  FALLO  ') . $nombre
        . ($correcto || $detalle === '' ? '' : PHP_EOL . '           obtenido: ' . $detalle) . PHP_EOL;
}

function grupo(string $nombre): void
{
    echo PHP_EOL . $nombre . PHP_EOL;
}

function pedir(string $metodo, string $ruta, ?string $cuerpo = null, array $cabeceras = []): array
{
    $contexto = stream_context_create(['http' => [
        'method' => $metodo,
        'header' => implode("\r\n", $cabeceras),
        'content' => $cuerpo ?? '',
        'ignore_errors' => true,
        'follow_location' => 0,
        'timeout' => 30,
    ]]);
    $texto = (string) file_get_contents('http://127.0.0.1:' . PUERTO_WEB . $ruta, false, $contexto);
    $lineas = function_exists('http_get_last_response_headers')
        ? (http_get_last_response_headers() ?? [])
        : ($http_response_header ?? []);
    $respuestaCabeceras = [];
    foreach (array_slice($lineas, 1) as $linea) {
        $partes = explode(':', $linea, 2);
        $respuestaCabeceras[strtolower(trim($partes[0]))] = trim($partes[1] ?? '');
    }
    return [
        'estado' => (int) (explode(' ', $lineas[0] ?? '')[1] ?? 0),
        'texto' => $texto,
        'json' => json_decode($texto, true),
        'cabeceras' => $respuestaCabeceras,
    ];
}

function con(string $token, array $mas = []): array
{
    return ["Authorization: Bearer $token", ...$mas];
}

function ver(array $r): string
{
    return $r['estado'] . ' ' . mb_substr($r['texto'], 0, 160);
}

/** El error tiene el estado y el JSON exactos del Java (con "campos": null). */
function esError(array $r, int $estado, string $codigo, string $mensaje): bool
{
    return $r['estado'] === $estado
        && $r['texto'] === json_encode(['codigo' => $codigo, 'mensaje' => $mensaje, 'campos' => null],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function multipart(array $archivos, array $campos = []): array
{
    $limite = '----limite' . bin2hex(random_bytes(8));
    $cuerpo = '';
    foreach ($campos as $nombre => $valor) {
        $cuerpo .= "--$limite\r\nContent-Disposition: form-data; name=\"$nombre\"\r\n\r\n$valor\r\n";
    }
    foreach ($archivos as $nombre => $contenido) {
        $cuerpo .= "--$limite\r\nContent-Disposition: form-data; name=\"$nombre\"; filename=\"foto.jpg\"\r\n"
            . "Content-Type: image/jpeg\r\n\r\n$contenido\r\n";
    }
    return [$cuerpo . "--$limite--\r\n", "Content-Type: multipart/form-data; boundary=$limite"];
}

function contarEnBd(string $valor): int
{
    global $mysql;
    $consulta = $mysql->prepare('SELECT COUNT(*) FROM pruebas_unicas WHERE valor = ?');
    $consulta->execute([$valor]);
    return (int) $consulta->fetchColumn();
}

$ana = crearToken(2, 0);
$admin = crearToken(1, 0);

try {
    // =====================================================================
    grupo('Acceso (las reglas de SeguridadConfig.java)');

    $r = pedir('GET', '/api/fase');
    caso('Ruta pública sin sesión: 200', $r['estado'] === 200 && $r['json'] === ['fase' => 'PRUEBA', 'usuario' => null], ver($r));

    $r = pedir('GET', '/api/fase', null, con($ana));
    caso('Ruta pública con sesión: sabe quién es', $r['estado'] === 200 && ($r['json']['usuario']['id'] ?? null) === 2, ver($r));

    $r = pedir('GET', '/api/fase', null, con('esto-no-es-un-token'));
    caso('Ruta pública con un token falso: lo ignora, como el Java', $r['estado'] === 200 && $r['json']['usuario'] === null, ver($r));

    $r = pedir('GET', '/api/votos/mios');
    caso('Ruta con sesión, sin token: 401 NO_AUTENTICADO', esError($r, 401, 'NO_AUTENTICADO', 'Tienes que iniciar sesión'), ver($r));

    $r = pedir('GET', '/api/votos/mios', null, con($ana));
    caso('Ruta con sesión, con token: usuarioActual() da id, email y rol',
        $r['estado'] === 200 && $r['json'] === ['id' => 2, 'email' => 'ana@pruebas.local', 'rol' => 'USUARIO'], ver($r));
    caso('La respuesta es JSON en UTF-8', str_starts_with($r['cabeceras']['content-type'] ?? '', 'application/json'),
        $r['cabeceras']['content-type'] ?? 'sin Content-Type');

    $caducado = JWT::encode(['sub' => '2', 'ses' => 0, 'iat' => time() - 7200, 'exp' => time() - 60], CLAVE_JWT, 'HS256');
    caso('Token caducado: 401', esError(pedir('GET', '/api/votos/mios', null, con($caducado)), 401, 'NO_AUTENTICADO', 'Tienes que iniciar sesión'));

    $otraClave = JWT::encode(['sub' => '2', 'ses' => 0, 'iat' => time(), 'exp' => time() + 600],
        'otra-clave-distinta-tambien-con-mas-de-32-caracteres', 'HS256');
    caso('Token firmado con otra clave: 401', pedir('GET', '/api/votos/mios', null, con($otraClave))['estado'] === 401);
    caso('Token de un usuario que no existe: 401', pedir('GET', '/api/votos/mios', null, con(crearToken(999, 0)))['estado'] === 401);
    caso('Token de antes de cambiar la contraseña (ses viejo): 401',
        pedir('GET', '/api/votos/mios', null, con(crearToken(6, 0)))['estado'] === 401);
    caso('Token con la versión de sesión actual: 200', pedir('GET', '/api/votos/mios', null, con(crearToken(6, 1)))['estado'] === 200);
    caso('Cuenta bloqueada: 401', pedir('GET', '/api/votos/mios', null, con(crearToken(3, 0)))['estado'] === 401);
    caso('Cuenta sin verificar: 401', pedir('GET', '/api/votos/mios', null, con(crearToken(4, 0)))['estado'] === 401);
    caso('Cuenta borrada: 401', pedir('GET', '/api/votos/mios', null, con(crearToken(5, 0)))['estado'] === 401);
    caso('Cabecera sin "Bearer ": 401', pedir('GET', '/api/votos/mios', null, ["Authorization: $ana"])['estado'] === 401);

    caso('Ruta de admin sin sesión: 401', pedir('GET', '/api/admin/prueba')['estado'] === 401);
    $r = pedir('GET', '/api/admin/prueba', null, con($ana));
    caso('Ruta de admin con un usuario: 403 SIN_PERMISO', esError($r, 403, 'SIN_PERMISO', 'No tienes permiso para hacer esto'), ver($r));
    $r = pedir('GET', '/api/admin/prueba', null, con($admin));
    caso('Ruta de admin con el admin: 200', $r['estado'] === 200 && ($r['json']['rol'] ?? null) === 'ADMIN', ver($r));
    caso('El núcleo protege la ruta aunque la ruta se olvide de exigirRol(): 403',
        pedir('GET', '/api/admin/jerseys/7', null, con($ana))['estado'] === 403);
    caso('...y aunque se olvide de usuarioActual(): 401', pedir('GET', '/api/votos/sin-respuesta')['estado'] === 401);
    caso('/api/ranking (sin nada detrás) también es solo del admin: 403', pedir('GET', '/api/ranking', null, con($ana))['estado'] === 403);
    caso('/api/jurado/... es solo del admin: 403 aunque no exista', pedir('GET', '/api/jurado/categorias', null, con($ana))['estado'] === 403);

    $r = pedir('GET', '/api/no-existe');
    caso('Ruta que no existe, sin sesión: 401 (como el Java: la seguridad va antes)', $r['estado'] === 401, ver($r));
    $r = pedir('GET', '/api/no-existe', null, con($ana));
    caso('Ruta que no existe, con sesión: 404 NO_ENCONTRADO', esError($r, 404, 'NO_ENCONTRADO', 'La ruta no existe'), ver($r));
    caso('Ruta que existe, con otro método: 404', pedir('DELETE', '/api/fase', null, con($ana))['estado'] === 404);

    // =====================================================================
    grupo('Router: {trozos} de la URL');

    $r = pedir('GET', '/api/admin/jerseys/7', null, con($admin));
    caso('{id} = 7', $r['json'] === ['id' => 7], ver($r));
    $r = pedir('GET', '/api/admin/jerseys/007', null, con($admin));
    caso("{id} = '007' vale 7 (como Long.valueOf)", $r['json'] === ['id' => 7], ver($r));
    $r = pedir('GET', '/api/admin/jerseys/abc', null, con($admin));
    caso("{id} no numérico: 400 PARAMETRO_INVALIDO", esError($r, 400, 'PARAMETRO_INVALIDO', "El valor de 'id' no es válido"), ver($r));
    caso('{id} que no cabe en 64 bits: 400', pedir('GET', '/api/admin/jerseys/99999999999999999999', null, con($admin))['estado'] === 400);
    $r = pedir('GET', '/api/admin/jerseys/3/fotos/foto%20delante.jpg', null, con($admin));
    caso('Dos trozos, con %20 decodificado', $r['json'] === ['id' => 3, 'nombre' => 'foto delante.jpg'], ver($r));
    $r = pedir('GET', '/api/admin/jerseys/todos', null, con($admin));
    caso('Gana la ruta más concreta (/todos antes que /{id})', $r['json'] === ['todos' => true], ver($r));

    $repetida = false;
    try {
        ruta('GET', '/api/prueba/{a}', fn () => null);
        ruta('GET', '/api/prueba/{b}', fn () => null);
    } catch (LogicException) {
        $repetida = true;
    }
    caso('Ruta registrada dos veces: el backend no arranca', $repetida);

    // =====================================================================
    grupo('Cuerpo JSON');

    $enviado = ['email' => 'ñandú@pruebas.es', 'numero' => 1, 'lista' => [1, 2], 'objeto' => ['activo' => true], 'nada' => null];
    $r = pedir('POST', '/api/auth/login', json_encode($enviado), ['Content-Type: application/json']);
    caso('cuerpoJson() lee el objeto, con lo de dentro', $r['estado'] === 200 && $r['json'] === $enviado, ver($r));
    caso('La ñ y los acentos salen tal cual (no \\u00f1)', str_contains($r['texto'], 'ñandú'), $r['texto']);

    $jsonInvalido = 'El cuerpo de la petición no es un JSON válido';
    caso('JSON roto: 400 JSON_INVALIDO', esError(pedir('POST', '/api/auth/login', '{"email": ', ['Content-Type: application/json']), 400, 'JSON_INVALIDO', $jsonInvalido));
    caso('Cuerpo vacío: 400 JSON_INVALIDO', esError(pedir('POST', '/api/auth/login', '', ['Content-Type: application/json']), 400, 'JSON_INVALIDO', $jsonInvalido));
    caso('Una lista en vez de un objeto: 400 JSON_INVALIDO', esError(pedir('POST', '/api/auth/login', '[1,2]', ['Content-Type: application/json']), 400, 'JSON_INVALIDO', $jsonInvalido));

    // =====================================================================
    grupo('Errores (ManejadorErrores.java)');

    $r = pedir('POST', '/api/auth/registro', '{}', ['Content-Type: application/json']);
    caso('datosInvalidos(): 400 DATOS_INVALIDOS con los campos', $r['estado'] === 400 && $r['json'] === [
        'codigo' => 'DATOS_INVALIDOS', 'mensaje' => 'Revisa los datos enviados',
        'campos' => ['email' => 'no es un email válido', 'nombre' => 'no debe estar vacío'],
    ], ver($r));

    $r = pedir('GET', '/api/jerseys');
    caso('error(): el estado, el código y el mensaje del Java, campos null',
        esError($r, 409, 'YA_HAS_VOTADO', 'Ya has votado. Los votos no se pueden cambiar.'), ver($r));

    $r = pedir('GET', '/api/resultados');
    caso('Excepción inesperada: 500 ERROR_INTERNO, sin detalles para el cliente',
        esError($r, 500, 'ERROR_INTERNO', 'Ha ocurrido un error inesperado') && !str_contains($r['texto'], 'contraseña'), ver($r));

    $r = pedir('POST', '/api/auth/olvide-password');
    caso('Aviso de PHP (índice que no existe): 500 ERROR_INTERNO', esError($r, 500, 'ERROR_INTERNO', 'Ha ocurrido un error inesperado'), ver($r));

    // =====================================================================
    grupo('Respuestas');

    $r = pedir('POST', '/api/auth/reenviar-verificacion');
    caso('responder(201, ...) y un echo suelto no rompe el JSON',
        $r['estado'] === 201 && $r['json'] === ['creado' => true, 'texto' => 'Navideño ñ €'], ver($r));

    $r = pedir('PATCH', '/api/admin/usuarios/2/activo', null, con($admin));
    caso('sinContenido(): 204 sin cuerpo', $r['estado'] === 204 && $r['texto'] === '', ver($r));

    $r = pedir('GET', '/api/auth/verificar');
    caso('redirigir(): 302 con Location', $r['estado'] === 302
        && ($r['cabeceras']['location'] ?? '') === 'http://localhost:8080/verificacion.html?resultado=ok', ver($r));

    $r = pedir('GET', '/api/votos/sin-respuesta', null, con($ana));
    caso('Ruta que no responde nada: 200 sin cuerpo (como un void del Java)', $r['estado'] === 200 && $r['texto'] === '', ver($r));

    // =====================================================================
    grupo('Base de datos');

    $r = pedir('POST', '/api/auth/google', '{"valor":"repetido"}', ['Content-Type: application/json']);
    caso('Se guarda una fila', $r['estado'] === 201, ver($r));
    $r = pedir('POST', '/api/auth/google', '{"valor":"repetido"}', ['Content-Type: application/json']);
    caso('La misma fila otra vez (UNIQUE): 409 CONFLICTO', esError($r, 409, 'CONFLICTO', 'La operación choca con datos existentes'), ver($r));

    $r = pedir('POST', '/api/votos', '{"numero":5}', con($ana, ['Content-Type: application/json']));
    caso('Un valor que cumple el CHECK: se guarda', $r['estado'] === 201, ver($r));
    $r = pedir('POST', '/api/votos', '{"numero":-1}', con($ana, ['Content-Type: application/json']));
    caso('Un CHECK incumplido (error 3819 de MySQL, sin SQLSTATE 23000): 409 CONFLICTO',
        esError($r, 409, 'CONFLICTO', 'La operación choca con datos existentes'), ver($r));

    $r = pedir('POST', '/api/auth/restablecer-password');
    caso('error() dentro de enTransaccion(): responde el error...', esError($r, 400, 'ENLACE_NO_VALIDO', 'El enlace no es válido'), ver($r));
    caso('...y no queda nada guardado', contarEnBd('deshecho-por-error') === 0);

    $r = pedir('POST', '/api/cuenta/cambiar-password', null, con($ana));
    caso('Transacción sin commit(): 500...', $r['estado'] === 500, ver($r));
    caso('...y no queda nada guardado', contarEnBd('sin-commit') === 0);

    // =====================================================================
    grupo('CORS (front en otro puerto, en vuestro ordenador)');

    $r = pedir('OPTIONS', '/api/votos/mios', null,
        ['Origin: ' . ORIGEN_FRONT, 'Access-Control-Request-Method: GET', 'Access-Control-Request-Headers: authorization']);
    caso('Pregunta CORS del front: 200 con los permisos', $r['estado'] === 200
        && ($r['cabeceras']['access-control-allow-origin'] ?? '') === ORIGEN_FRONT
        && str_contains($r['cabeceras']['access-control-allow-headers'] ?? '', 'Authorization'), ver($r));
    $r = pedir('OPTIONS', '/api/votos/mios', null, ['Origin: http://malo.example', 'Access-Control-Request-Method: GET']);
    caso('Pregunta CORS de otro origen: 403', $r['estado'] === 403, ver($r));
    $r = pedir('GET', '/api/votos/mios', null, ['Origin: ' . ORIGEN_FRONT]);
    caso('Los errores también llevan Access-Control-Allow-Origin (el front puede leerlos)',
        $r['estado'] === 401 && ($r['cabeceras']['access-control-allow-origin'] ?? '') === ORIGEN_FRONT, ver($r));
    $r = pedir('GET', '/api/fase', null, ['Origin: http://malo.example']);
    caso('Otro origen: sin Access-Control-Allow-Origin', !isset($r['cabeceras']['access-control-allow-origin']), ver($r));

    // =====================================================================
    grupo('Subidas (fotos)');

    [$cuerpo, $tipo] = multipart(['foto' => str_repeat('x', 1024)]);
    $r = pedir('POST', '/api/jerseys', $cuerpo, con($ana, [$tipo]));
    caso('Foto pequeña: llega', $r['estado'] === 201 && $r['json'] === ['tamano' => 1024], ver($r));

    [$cuerpo, $tipo] = multipart([], ['descripcion' => 'sin foto']);
    $r = pedir('POST', '/api/jerseys', $cuerpo, con($ana, [$tipo]));
    caso("Falta el archivo: 400 FALTA_ARCHIVO", esError($r, 400, 'FALTA_ARCHIVO', "Falta el archivo 'foto'"), ver($r));

    [$cuerpo, $tipo] = multipart(['foto' => str_repeat('x', (int) (10.5 * 1024 * 1024))]);
    $r = pedir('POST', '/api/jerseys', $cuerpo, con($ana, [$tipo]));
    caso('Foto de más de 10 MB: 413 ARCHIVO_DEMASIADO_GRANDE',
        esError($r, 413, 'ARCHIVO_DEMASIADO_GRANDE', 'La foto no puede pasar de 10 MB'), ver($r));
    $r = pedir('POST', '/api/jerseys', $cuerpo, [$tipo]);
    caso('La misma foto sin sesión: 401 antes que 413 (como el Java)', $r['estado'] === 401, ver($r));

    // =====================================================================
    grupo('Datos del cliente, hash, token y fechas');

    $r = pedir('GET', '/api/votos/cliente', null, con($ana, ['User-Agent: ' . str_repeat('ñ', 400)]));
    caso('datosCliente(): IP, y el navegador cortado a 300 caracteres',
        ($r['json']['ip'] ?? null) === '127.0.0.1' && mb_strlen($r['json']['userAgent'] ?? '') === 300, ver($r));
    caso('hashSeguro(): HMAC-SHA256 con la clave de config', ($r['json']['ipHash'] ?? null) === hash_hmac('sha256', '127.0.0.1', CLAVE_HASH));
    caso('hashSeguro(null) = null', hashSeguro(null) === null);

    $leido = leerToken(crearToken(2, 3));
    caso('leerToken(crearToken()) da el usuario y la versión', $leido === ['usuarioId' => 2, 'versionSesion' => 3], json_encode($leido));
    $datos = JWT::jsonDecode(JWT::urlsafeB64Decode(explode('.', crearToken(2, 0))[1]));
    caso('El token caduca a las 12 horas', $datos->exp - $datos->iat === 12 * 3600);
    caso('leerToken() de basura = null', leerToken('a.b.c') === null);

    caso("fechaIso('2026-12-10 11:00:00') = '2026-12-10T11:00:00Z'", fechaIso('2026-12-10 11:00:00') === '2026-12-10T11:00:00Z');
    caso('fechaIso(null) = null', fechaIso(null) === null);
    caso('fechaBd() pasa la hora de España a UTC',
        fechaBd(new DateTimeImmutable('2026-12-10 12:00:00', new DateTimeZone('Europe/Madrid'))) === '2026-12-10 11:00:00');

    $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'Bearer abc';
    unset($_SERVER['HTTP_AUTHORIZATION']);
    caso('La cabecera Authorization llega aunque Apache la pase como REDIRECT_HTTP_AUTHORIZATION', cabeceraAutorizacion() === 'Bearer abc');

    $corta = false;
    try {
        secretoDeConfig('bd.usuario');
    } catch (RuntimeException) {
        $corta = true;
    }
    caso('Una clave de menos de 32 caracteres no se acepta', $corta);

    caso("idDeLaUrl('+5') = 5 y idDeLaUrl('-3') = -3, como Long.valueOf", idDeLaUrl('+5') === 5 && idDeLaUrl('-3') === -3);

    $excepcionBd = function (string $sqlstate, int $codigoMysql): PDOException {
        $e = new PDOException('prueba');
        $e->errorInfo = [$sqlstate, $codigoMysql, 'prueba'];
        return $e;
    };
    caso('esViolacionDeRestriccion(): UNIQUE (23000/1062) y CHECK (HY000/3819) sí; tabla que no existe y otras excepciones, no',
        esViolacionDeRestriccion($excepcionBd('23000', 1062)) && esViolacionDeRestriccion($excepcionBd('HY000', 3819))
        && !esViolacionDeRestriccion($excepcionBd('42S02', 1146)) && !esViolacionDeRestriccion(new RuntimeException('x')));

    $hash = hashPassword('contraseña-de-prueba');
    caso('hashPassword(): bcrypt con coste 10, como el Java (PHP 8.4 usaría 12)',
        str_starts_with($hash, '$2y$10$') && password_get_info($hash)['options'] === ['cost' => 10], $hash);
    caso('password_verify() la reconoce, y no reconoce otra',
        password_verify('contraseña-de-prueba', $hash) && !password_verify('otra', $hash));

    // =====================================================================
    grupo('La entrada de verdad: api/index.php');

    // Otro servidor con api/index.php, como en el hosting (con las rutas de api/rutas/, no las de prueba)
    $entrada = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:' . (PUERTO_WEB + 1), 'api/index.php'],
        [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
        $tuberiasEntrada,
        dirname(__DIR__, 2),
        ['CONFIG_JERSEYS' => $config] + getenv()
    );
    for ($intento = 0; $intento < 50 && @fsockopen('127.0.0.1', PUERTO_WEB + 1) === false; $intento++) {
        usleep(100_000);
    }
    $r = json_decode((string) @file_get_contents('http://127.0.0.1:' . (PUERTO_WEB + 1) . '/api/no-existe',
        false, stream_context_create(['http' => ['ignore_errors' => true]])), true);
    caso('api/index.php arranca el núcleo y responde el JSON de error', ($r['codigo'] ?? null) === 'NO_AUTENTICADO', json_encode($r));
    $r = json_decode((string) @file_get_contents('http://127.0.0.1:' . (PUERTO_WEB + 1) . '/backend/api/no-existe',
        false, stream_context_create(['http' => ['ignore_errors' => true]])), true);
    caso('También con la API en una subcarpeta (https://x.es/backend/api/...)', ($r['codigo'] ?? null) === 'NO_AUTENTICADO', json_encode($r));
    proc_terminate($entrada);
    proc_close($entrada);
} finally {
    proc_terminate($proceso);
    proc_close($proceso);
    $mysql->exec('DROP DATABASE IF EXISTS ' . BASE);
    @unlink($config);
}

// ----- Lo que el servidor ha apuntado en su log -----
grupo('Log del servidor');
$registro = (string) file_get_contents($log);
caso('El error inesperado queda en el log, con su detalle', str_contains($registro, 'Detalle interno que el cliente no puede ver'));
caso('El texto suelto (echo) queda en el log', str_contains($registro, 'Texto escrito fuera de responder()'));
caso('La transacción sin commit() queda en el log', str_contains($registro, 'transacción sin confirmar'));

$fallos = count(array_filter($resultados, fn (bool $bien) => !$bien));
echo PHP_EOL . (count($resultados) - $fallos) . ' de ' . count($resultados) . ' casos correctos'
    . ($fallos > 0 ? " ($fallos fallan; el log del servidor está en $log)" : '') . PHP_EOL;
exit($fallos === 0 ? 0 : 1);
