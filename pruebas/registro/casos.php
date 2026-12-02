<?php
declare(strict_types=1);

/*
 * Casos de la parte 3. Uso, con MySQL o MariaDB en marcha (en XAMPP, usuario root sin contraseña):
 *
 *     php pruebas/registro/casos.php
 *
 * Crea la base de datos "jerseys_pruebas_parte3" (y la BORRA al empezar y al acabar), arranca
 * servidor.php y llama a las rutas por HTTP. Las tablas son las mínimas para estas rutas, sacadas
 * de las migraciones V1 a V13: las de verdad son las de sql/esquema.sql (parte 2).
 * Otra conexión: variables BD_HOST, BD_PUERTO, BD_USUARIO y BD_PASSWORD.
 * Sin MySQL a mano: PRUEBAS_SQLITE=1 php pruebas/registro/casos.php (vale para la lógica; la prueba buena es con MySQL).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../../src/registro/email.php'; // para probar las funciones sueltas

const BASE = 'jerseys_pruebas_parte3';
const PUERTO_WEB = 8098;
const CLAVE_HASH = 'clave-de-pruebas-de-la-parte-3-solo-local'; // la de servidor.php
const ENLACE = 'http://localhost:8080/api/auth/verificar?token=';
const DESTINO = 'http://localhost:8080/verificacion.html?resultado=';
const CREADA = [201, ['mensaje' => 'Cuenta creada. Revisa tu correo para activarla.']];
const REENVIADO = [200, ['mensaje' => 'Si la cuenta existe y no está verificada, te hemos enviado otro correo.']];

date_default_timezone_set('UTC');
mb_internal_encoding('UTF-8');
$sqlite = (bool) getenv('PRUEBAS_SQLITE');
$carpeta = sys_get_temp_dir() . '/' . BASE . '_' . getmypid();
mkdir($carpeta);

// ----- Preparar la base de datos y el servidor -----

if ($sqlite) {
    $dsn = "sqlite:$carpeta/pruebas.sqlite";
    $usuarioBd = $passwordBd = '';
    $bd = new PDO($dsn, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $bd->exec('PRAGMA journal_mode = WAL');
    $bd->exec("CREATE TABLE usuarios (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        email VARCHAR(254) NOT NULL UNIQUE,
        email_normalizado VARCHAR(254) NOT NULL UNIQUE,
        nombre VARCHAR(60) NOT NULL,
        password_hash VARCHAR(100) NOT NULL,
        rol VARCHAR(20) NOT NULL DEFAULT 'USUARIO',
        verificado BOOLEAN NOT NULL DEFAULT 0,
        activo BOOLEAN NOT NULL DEFAULT 1,
        fecha_registro DATETIME NOT NULL,
        ip_registro_hash VARCHAR(64),
        privacidad_aceptada_en DATETIME NOT NULL,
        privacidad_version VARCHAR(20) NOT NULL,
        consentimiento_en DATETIME NOT NULL,
        mayor_18_confirmado BOOLEAN NOT NULL DEFAULT 0,
        version_sesion INTEGER NOT NULL DEFAULT 0,
        borrada_en DATETIME,
        google_sub VARCHAR(255) UNIQUE)");
    $bd->exec("CREATE TABLE tokens_verificacion (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        usuario_id INTEGER NOT NULL REFERENCES usuarios (id) ON DELETE CASCADE,
        token VARCHAR(64) NOT NULL UNIQUE,
        tipo VARCHAR(30) NOT NULL CHECK (tipo IN ('VERIFICACION_EMAIL', 'RECUPERAR_PASSWORD')),
        expira DATETIME NOT NULL,
        usado BOOLEAN NOT NULL DEFAULT 0)");
} else {
    $servidorBd = 'mysql:host=' . (getenv('BD_HOST') ?: '127.0.0.1') . ';port=' . (getenv('BD_PUERTO') ?: '3306') . ';charset=utf8mb4';
    $usuarioBd = getenv('BD_USUARIO') ?: 'root';
    $passwordBd = (string) getenv('BD_PASSWORD');
    $bd = new PDO($servidorBd, $usuarioBd, $passwordBd, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $bd->exec('DROP DATABASE IF EXISTS ' . BASE);
    $bd->exec('CREATE DATABASE ' . BASE . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $bd->exec('USE ' . BASE);
    $bd->exec("SET time_zone = '+00:00'");
    $dsn = $servidorBd . ';dbname=' . BASE;
    $bd->exec("CREATE TABLE usuarios (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(254) COLLATE utf8mb4_bin NOT NULL UNIQUE,
        email_normalizado VARCHAR(254) COLLATE utf8mb4_bin NOT NULL UNIQUE,
        nombre VARCHAR(60) NOT NULL,
        password_hash VARCHAR(100) NOT NULL,
        rol VARCHAR(20) NOT NULL DEFAULT 'USUARIO',
        verificado BOOLEAN NOT NULL DEFAULT FALSE,
        activo BOOLEAN NOT NULL DEFAULT TRUE,
        fecha_registro DATETIME NOT NULL,
        ip_registro_hash VARCHAR(64),
        privacidad_aceptada_en DATETIME NOT NULL,
        privacidad_version VARCHAR(20) NOT NULL,
        consentimiento_en DATETIME NOT NULL,
        mayor_18_confirmado BOOLEAN NOT NULL DEFAULT FALSE,
        version_sesion INT NOT NULL DEFAULT 0,
        borrada_en DATETIME NULL,
        google_sub VARCHAR(255) COLLATE utf8mb4_bin UNIQUE
    ) ENGINE=InnoDB");
    $bd->exec("CREATE TABLE tokens_verificacion (
        id BIGINT AUTO_INCREMENT PRIMARY KEY,
        usuario_id BIGINT NOT NULL,
        token VARCHAR(64) COLLATE utf8mb4_bin NOT NULL UNIQUE,
        tipo VARCHAR(30) NOT NULL CHECK (tipo IN ('VERIFICACION_EMAIL', 'RECUPERAR_PASSWORD')),
        expira DATETIME NOT NULL,
        usado BOOLEAN NOT NULL DEFAULT FALSE,
        FOREIGN KEY (usuario_id) REFERENCES usuarios (id) ON DELETE CASCADE
    ) ENGINE=InnoDB");
}

$servidor = proc_open(
    [PHP_BINARY, ...(php_ini_loaded_file() ? ['-c', php_ini_loaded_file()] : []), '-S', '127.0.0.1:' . PUERTO_WEB, __DIR__ . '/servidor.php'],
    [1 => ['file', "$carpeta/servidor.log", 'a'], 2 => ['file', "$carpeta/servidor.log", 'a']],
    $tubos,
    null,
    // Varios procesos a la vez, para la prueba de los registros simultáneos
    ['PRUEBAS_DSN' => $dsn, 'PRUEBAS_USUARIO' => $usuarioBd, 'PRUEBAS_PASSWORD' => $passwordBd,
        'PRUEBAS_CARPETA' => $carpeta, 'PHP_CLI_SERVER_WORKERS' => '4'] + getenv()
);
register_shutdown_function(function () use ($bd, $servidor, $carpeta, $sqlite): void {
    proc_terminate($servidor);
    proc_close($servidor);
    if (!$sqlite) {
        $bd->exec('DROP DATABASE IF EXISTS ' . BASE);
    }
    if (getenv('PRUEBAS_LOG')) {
        echo file_get_contents("$carpeta/servidor.log");
    }
    array_map('unlink', glob("$carpeta/*"));
    rmdir($carpeta);
});
for ($i = 0; !($conexion = @fsockopen('127.0.0.1', PUERTO_WEB)) && $i < 50; $i++) {
    usleep(100_000);
}
$conexion ? fclose($conexion) : exit("El servidor de pruebas no arranca\n");

// ----- Ayudantes -----

/** Devuelve [código HTTP, JSON]. $cuerpo: array (se convierte a JSON), texto tal cual o null. */
function pedir(string $metodo, string $ruta, array|string|null $cuerpo = null): array
{
    $respuesta = file_get_contents('http://127.0.0.1:' . PUERTO_WEB . $ruta, false, stream_context_create(['http' => [
        'method' => $metodo, 'header' => ['Content-Type: application/json'], 'ignore_errors' => true,
        'follow_location' => 0,
        'content' => is_array($cuerpo) ? json_encode((object) $cuerpo, JSON_UNESCAPED_UNICODE) : (string) $cuerpo,
    ]]));
    return [(int) explode(' ', $http_response_header[0])[1], json_decode($respuesta, true)];
}

/** GET /api/auth/verificar. Devuelve [código HTTP, cabecera Location]. */
function verificar(?string $consulta): array
{
    file_get_contents('http://127.0.0.1:' . PUERTO_WEB . '/api/auth/verificar' . ($consulta === null ? '' : "?$consulta"),
        false, stream_context_create(['http' => ['ignore_errors' => true, 'follow_location' => 0]]));
    $location = null;
    foreach ($http_response_header as $cabecera) {
        if (stripos($cabecera, 'Location:') === 0) {
            $location = trim(substr($cabecera, 9));
        }
    }
    return [(int) explode(' ', $http_response_header[0])[1], $location];
}

function conToken(string $token): array
{
    return verificar('token=' . rawurlencode($token));
}

/** Cuerpo de un registro correcto, con los cambios que se pidan. */
function datos(string $email, array $cambios = []): array
{
    return array_merge(['email' => $email, 'nombre' => 'Ana', 'password' => 'password123', 'aceptaPrivacidad' => true,
        'aceptaConsentimiento' => true, 'mayorDe18' => true, 'captchaToken' => 'bueno'], $cambios);
}

function registro(array|string $cuerpo): array
{
    return pedir('POST', '/api/auth/registro', $cuerpo);
}

function reenviar(array|string $cuerpo): array
{
    return pedir('POST', '/api/auth/reenviar-verificacion', $cuerpo);
}

$fallos = 0;
function caso(string $numero, string $que, mixed $esperado, mixed $obtenido): void
{
    global $fallos;
    $bien = $esperado === $obtenido;
    $fallos += $bien ? 0 : 1;
    echo $bien ? 'OK    ' : 'FALLA ', str_pad($numero, 5), $que, "\n";
    if (!$bien) {
        echo '      esperado: ', json_encode($esperado, JSON_UNESCAPED_UNICODE), "\n";
        echo '      obtenido: ', json_encode($obtenido, JSON_UNESCAPED_UNICODE), "\n";
    }
}

/** Comprueba el código HTTP, el "codigo" y el mensaje de un error. */
function casoError(string $numero, string $que, array $respuesta, int $http, string $codigo, string $mensaje, ?array $campos = null): void
{
    caso($numero, $que, [$http, ['codigo' => $codigo, 'mensaje' => $mensaje, 'campos' => $campos]], $respuesta);
}

function invalidos(string $numero, string $que, array $respuesta, array $campos): void
{
    casoError($numero, $que, $respuesta, 400, 'DATOS_INVALIDOS', 'Revisa los datos enviados', $campos);
}

function jsonInvalido(string $numero, string $que, array $respuesta): void
{
    casoError($numero, $que, $respuesta, 400, 'JSON_INVALIDO', 'El cuerpo de la petición no es un JSON válido');
}

function lineas(string $archivo): array
{
    global $carpeta;
    $lineas = is_file("$carpeta/$archivo") ? file("$carpeta/$archivo", FILE_IGNORE_NEW_LINES) : [];
    return array_map(fn($linea) => json_decode($linea, true), $lineas);
}

/** Lo que ha pasado en servidor.php desde la última vez: [límites, CAPTCHAs, correos]. */
function llamadas(): array
{
    static $vistas = [0, 0, 0];
    $todas = [lineas('limites.txt'), lineas('captcha.txt'), lineas('correos.txt')];
    $nuevas = [];
    foreach ($todas as $i => $lista) {
        $nuevas[] = array_slice($lista, $vistas[$i]);
        $vistas[$i] = count($lista);
    }
    return $nuevas;
}

/** Acciones del límite que responden 429 (como si esa IP se hubiera pasado). */
function agotar(string ...$acciones): void
{
    global $carpeta;
    file_put_contents("$carpeta/agotado.txt", implode("\n", $acciones));
}

function usuario(string $email): array|false
{
    global $bd;
    $consulta = $bd->prepare('SELECT * FROM usuarios WHERE email = ?');
    $consulta->execute([$email]);
    return $consulta->fetch(PDO::FETCH_ASSOC);
}

function cuentas(): int
{
    global $bd;
    return (int) $bd->query('SELECT COUNT(*) FROM usuarios')->fetchColumn();
}

/** El token de verificación más reciente de ese email (en un caso real llega por correo). */
function tokenDe(string $email): string
{
    global $bd;
    $consulta = $bd->prepare('SELECT t.token FROM tokens_verificacion t JOIN usuarios u ON u.id = t.usuario_id
                              WHERE u.email = ? ORDER BY t.id DESC LIMIT 1');
    $consulta->execute([$email]);
    return (string) $consulta->fetchColumn();
}

function filaToken(string $token): array|false
{
    global $bd;
    $consulta = $bd->prepare('SELECT * FROM tokens_verificacion WHERE token = ?');
    $consulta->execute([$token]);
    return $consulta->fetch(PDO::FETCH_ASSOC);
}

function sentencia(string $sql, array $valores = []): void
{
    global $bd;
    $bd->prepare($sql)->execute($valores);
}

// =====================================================================
// Funciones sueltas (los tests unitarios del Java y algo más)
// =====================================================================

// NormalizadorEmailTest
caso('U1', 'Gmail: quita puntos y alias', 'pepegarcia@gmail.com', Registro\normalizarEmail('Pepe.Garcia+concurso@Gmail.com'));
caso('U1', 'googlemail.com es gmail.com', 'pepegarcia@gmail.com', Registro\normalizarEmail('pepegarcia@googlemail.com'));
caso('U1', 'Otros dominios: solo el alias', 'ana.lopez@instituto.es', Registro\normalizarEmail(' Ana.Lopez+x@Instituto.es '));
caso('U1', 'Alias vacío', 'pepe@gmail.com', Registro\normalizarEmail('pepe+@gmail.com'));
caso('U1', 'Sin @ o con la @ al principio: solo minúsculas', ['ana', '@gmail.com'],
    [Registro\normalizarEmail(' ANA '), Registro\normalizarEmail('@Gmail.com')]);
caso('U1', 'Mayúsculas con tilde', 'josé@correo.es', Registro\normalizarEmail('JOSÉ@Correo.es'));

// DetectorCorreoTemporalTest
foreach (['pepe@mailinator.com', 'pepe@yopmail.com', 'pepe@10minutemail.com'] as $email) {
    caso('U2', "Temporal: $email", true, Registro\esCorreoTemporal($email));
}
caso('U2', 'No importan mayúsculas ni espacios', true, Registro\esCorreoTemporal('  Pepe@MAILINATOR.com '));
caso('U2', 'Subdominio de un temporal', true, Registro\esCorreoTemporal('pepe@loquesea.mailinator.com'));
foreach (['pepe@gmail.com', 'pepe@outlook.com', 'pepe@hotmail.com', 'ana@instituto.es'] as $email) {
    caso('U2', "Normal: $email", false, Registro\esCorreoTemporal($email));
}
caso('U2', 'No mira lo de antes de la @', false, Registro\esCorreoTemporal('mailinator.com@gmail.com'));

// @Email de Hibernate Validator
$validos = ['ana@test.com', 'Ana.Lopez+x@Instituto.es', 'josé@correo.es', 'ana@localhost', 'a@b', 'ana@x_y.com',
    'ana@ñandú.es', '"ana pérez"@test.com', '"a@b"@test.com', 'ana@[192.168.0.1]', 'ana@[IPv6:::1]', "o'neil@test.com",
    'ana@a-b.c-d.es', str_repeat('a', 64) . '@test.com', 'ana@' . str_repeat('a', 63) . '.com'];
foreach ($validos as $email) {
    caso('U3', "Email válido: $email", true, Registro\esEmailValido($email));
}
$noValidos = ['ana', 'ana@', '@test.com', 'ana@test.com.', 'ana@-test.com', 'ana@test-.com', 'ana..lopez@test.com',
    '.ana@test.com', 'ana.@test.com', 'ana lopez@test.com', ' ana@test.com', 'ana@test..com', 'ana@te st.com',
    'ana@test.com ', 'ana(x)@test.com', str_repeat('a', 65) . '@test.com', 'ana@' . str_repeat('a', 64) . '.com',
    'ana@[192.168.0.1', 'ana@.test.com'];
foreach ($noValidos as $email) {
    caso('U3', "Email no válido: $email", false, Registro\esEmailValido($email));
}
$inicio = microtime(true);
Registro\esEmailValido('ana@' . str_repeat('a-', 120) . ' ');
caso('U4', 'Un dominio largo y malo no deja colgado el servidor', true, microtime(true) - $inicio < 0.5);

// =====================================================================
// POST /api/auth/registro: validación
// =====================================================================

$todosLosCampos = ['email' => 'El email es obligatorio', 'nombre' => 'El nombre es obligatorio',
    'password' => 'La contraseña es obligatoria', 'aceptaPrivacidad' => 'Debes aceptar la política de privacidad',
    'aceptaConsentimiento' => 'Debes dar tu consentimiento', 'mayorDe18' => 'Debes tener 18 años o más para participar'];

invalidos('R1', 'Sin aceptar la privacidad (FlujoCompletoTest)', registro(datos('sin@casillas.com', ['aceptaPrivacidad' => false])),
    ['aceptaPrivacidad' => 'Debes aceptar la política de privacidad']);
invalidos('R1', 'Sin dar el consentimiento', registro(datos('sin@casillas.com', ['aceptaConsentimiento' => false])),
    ['aceptaConsentimiento' => 'Debes dar tu consentimiento']);
invalidos('R2', 'Sin ser mayor de 18 (FlujoCompletoTest)', registro(datos('menor@test.com', ['mayorDe18' => false])),
    ['mayorDe18' => 'Debes tener 18 años o más para participar']);
invalidos('R3', 'Cuerpo {}: todos los campos', registro([]), $todosLosCampos);
invalidos('R3', 'Todo a null', registro(array_fill_keys(array_keys($todosLosCampos), null)), $todosLosCampos);
invalidos('R3', 'Textos en blanco', registro(datos(" \t ", ['nombre' => '  ', 'password' => '        '])),
    array_slice($todosLosCampos, 0, 3));
foreach (['no-es-un-email', 'ana@', 'ana @test.com', 'ana@test.com.'] as $email) {
    invalidos('R4', "Email «{$email}»", registro(datos($email)), ['email' => 'No es un email válido']);
}
// 64 + 1 + 190 = 255: un email bien formado, pero de un carácter de más
$largo = str_repeat('a', 64) . '@' . str_repeat('b', 63) . '.' . str_repeat('c', 63) . '.' . str_repeat('d', 59) . '.es';
invalidos('R5', 'Email de 255 caracteres', registro(datos($largo)), ['email' => 'el tamaño debe estar entre 0 y 254']);
foreach (['A' => 'Un carácter', str_repeat('n', 61) => '61 caracteres', str_repeat('🎄', 31) => '31 emojis (62 en Java)']
         as $nombre => $que) {
    invalidos('R6', "Nombre: $que", registro(datos('nombre@test.com', ['nombre' => $nombre])),
        ['nombre' => 'El nombre debe tener entre 2 y 60 caracteres']);
}
foreach ([['1234567', '7 caracteres'], [str_repeat('x', 33), '33 caracteres'], [str_repeat('ñ', 33), '33 eñes']] as [$password, $que]) {
    invalidos('R7', "Contraseña: $que", registro(datos('clave@test.com', ['password' => $password])),
        ['password' => 'La contraseña debe tener entre 8 y 32 caracteres']);
}
invalidos('R8', 'captchaToken de 2049', registro(datos('captcha@test.com', ['captchaToken' => str_repeat('x', 2049)])),
    ['captchaToken' => 'el tamaño debe estar entre 0 y 2048']);
caso('R8', 'Nada de lo anterior ha creado cuentas', 0, cuentas());

jsonInvalido('R9', 'JSON roto', registro('{"email":'));
jsonInvalido('R9', 'Cuerpo vacío', registro(''));
jsonInvalido('R9', 'Una lista en vez de un objeto', registro('[]'));
jsonInvalido('R9', 'Email como número', registro(datos('x', ['email' => 123])));
jsonInvalido('R9', 'Nombre como lista', registro(datos('tipos@test.com', ['nombre' => ['Ana']])));
jsonInvalido('R9', 'mayorDe18 como texto "true"', registro(datos('tipos@test.com', ['mayorDe18' => 'true'])));
jsonInvalido('R9', 'aceptaPrivacidad como 1', registro(datos('tipos@test.com', ['aceptaPrivacidad' => 1])));
jsonInvalido('R9', 'captchaToken como número', registro(datos('tipos@test.com', ['captchaToken' => 5])));
$sinCasillas = datos('casillas@test.com');
unset($sinCasillas['aceptaPrivacidad'], $sinCasillas['aceptaConsentimiento']);
invalidos('R10', 'Casillas que no vienen: valen false', registro($sinCasillas + ['mayorDe18' => null]),
    ['aceptaPrivacidad' => 'Debes aceptar la política de privacidad', 'aceptaConsentimiento' => 'Debes dar tu consentimiento']);
llamadas();
registro(datos('no-es-un-email'));
registro('{"email":');
caso('R11', 'Un 400 no gasta intentos ni llama al CAPTCHA', [[], [], []], llamadas());

// =====================================================================
// POST /api/auth/registro: límite, CAPTCHA y correos temporales
// =====================================================================

agotar('REGISTRO');
casoError('R12', 'Límite agotado', registro(datos('limite@test.com')), 429, 'DEMASIADAS_PETICIONES',
    'Demasiados intentos seguidos. Espera 2 segundos y vuelve a probar.');
caso('R12', 'Ni CAPTCHA ni cuenta ni correo', [[['REGISTRO'], [], []], 0], [llamadas(), cuentas()]);
agotar();

casoError('R13', 'Sin captchaToken', registro(datos('captcha@test.com', ['captchaToken' => null])), 400, 'CAPTCHA_OBLIGATORIO',
    'Completa la verificación de seguridad antes de registrarte.');
casoError('R13', 'CAPTCHA rechazado por Cloudflare', registro(datos('captcha@test.com', ['captchaToken' => 'malo'])), 400,
    'CAPTCHA_INVALIDO', 'La verificación de seguridad ha fallado o ha caducado. Vuelve a hacerla.');
casoError('R13', 'Cloudflare no contesta', registro(datos('captcha@test.com', ['captchaToken' => 'caido'])), 503,
    'CAPTCHA_NO_DISPONIBLE', 'Ahora mismo no podemos comprobar la verificación de seguridad. Inténtalo en un momento.');
caso('R13', 'Primero el límite y luego el CAPTCHA; ni cuenta ni correo',
    [[['REGISTRO', 'REGISTRO', 'REGISTRO'], [null, 'malo', 'caido'], []], 0], [llamadas(), cuentas()]);

foreach (['tramposo@mailinator.com', 'Tramposo@MAILINATOR.com', 'tramposo@loquesea.yopmail.com'] as $email) {
    casoError('R14', "Correo temporal $email", registro(datos($email)), 400, 'EMAIL_TEMPORAL',
        'No se admiten correos temporales. Regístrate con tu correo habitual.');
}
caso('R14', 'Antes pasa por el límite y el CAPTCHA; ni cuenta ni correo',
    [[['REGISTRO', 'REGISTRO', 'REGISTRO'], ['bueno', 'bueno', 'bueno'], []], 0], [llamadas(), cuentas()]);

// =====================================================================
// POST /api/auth/registro: crear la cuenta
// =====================================================================

$antes = time();
caso('R15', 'Registro correcto: 201 y mensaje exacto', CREADA, registro(datos('ana@test.com', ['nombre' => '  Ana García ', 'password' => ' clave con espacios '])));
$ana = usuario('ana@test.com');
$tokenAna = tokenDe('ana@test.com');
caso('R16', 'Lo guardado (nombre sin los espacios de los extremos; el HMAC de la IP, no la IP)', [
    'ana@test.com', 'ana@test.com', 'Ana García', 'USUARIO', 0, 1, hash_hmac('sha256', '127.0.0.1', CLAVE_HASH), '2026-12', 1, 0, null, null,
], [
    $ana['email'], $ana['email_normalizado'], $ana['nombre'], $ana['rol'], (int) $ana['verificado'], (int) $ana['activo'],
    $ana['ip_registro_hash'], $ana['privacidad_version'], (int) $ana['mayor_18_confirmado'], (int) $ana['version_sesion'],
    $ana['borrada_en'], $ana['google_sub'],
]);
caso('R16', 'Contraseña con bcrypt de fuerza 10, con sus espacios', [true, true, false],
    [str_starts_with($ana['password_hash'], '$2y$10$'), password_verify(' clave con espacios ', $ana['password_hash']),
        password_verify('clave con espacios', $ana['password_hash'])]);
$fechas = array_map(fn($f) => strtotime($f . ' UTC'), [$ana['fecha_registro'], $ana['privacidad_aceptada_en'], $ana['consentimiento_en']]);
caso('R16', 'Fechas de registro y consentimiento: ahora, en UTC', true,
    min($fechas) >= $antes - 1 && max($fechas) <= time() + 1 && count(array_unique($fechas)) === 1);
$filaAna = filaToken($tokenAna);
caso('R17', 'Token: 43 caracteres Base64 URL, sin usar y de verificar el email', [1, 'VERIFICACION_EMAIL', 0],
    [preg_match('/\A[A-Za-z0-9_-]{43}\z/', $tokenAna), $filaAna['tipo'], (int) $filaAna['usado']]);
caso('R17', 'Caduca en 24 horas', true, abs(strtotime($filaAna['expira'] . ' UTC') - ($antes + 86400)) <= 2);
caso('R18', 'Correo a su email, con su nombre y el enlace', [[['REGISTRO'], ['bueno'], [['ana@test.com', 'Ana García', ENLACE . $tokenAna]]]],
    [llamadas()]);
caso('R16', 'Nombre " A ": el largo se mira con los espacios y se guarda sin ellos, como el Java', [CREADA, 'A'],
    [registro(datos('corto@test.com', ['nombre' => ' A '])), usuario('corto@test.com')['nombre'] ?? null]);

// El mismo buzón no puede registrarse dos veces (FlujoCompletoTest)
caso('R19', 'pepe.perez@gmail.com', CREADA, registro(datos('pepe.perez@gmail.com', ['nombre' => 'Pepe'])));
caso('R19', 'Queda sin verificar (el login daría CUENTA_NO_VERIFICADA)', 0, (int) usuario('pepe.perez@gmail.com')['verificado']);
foreach (['pepeperez+otra@gmail.com', 'PEPE.PEREZ@googlemail.com', 'p.e.p.e.perez@gmail.com'] as $email) {
    casoError('R19', "Mismo buzón: $email", registro(datos($email, ['nombre' => 'Pepe2'])), 409, 'EMAIL_YA_REGISTRADO',
        'Ya existe una cuenta con ese email');
}
casoError('R20', 'Mismo email con mayúsculas (no Gmail)', registro(datos('ANA@Test.com')), 409, 'EMAIL_YA_REGISTRADO',
    'Ya existe una cuenta con ese email');
caso('R20', 'Con +alias en otro dominio también', 409, registro(datos('ana+concurso@test.com'))[0]);
llamadas();

// La parte 12 borra los datos de la cuenta (Usuario.borrarDatosPersonales): el email queda libre
$pepe = usuario('pepe.perez@gmail.com');
sentencia("UPDATE usuarios SET email = ?, email_normalizado = ?, nombre = 'Cuenta borrada', activo = 0, borrada_en = ? WHERE id = ?",
    ["borrada-{$pepe['id']}@cuenta-borrada.invalid", "borrada-{$pepe['id']}@cuenta-borrada.invalid", gmdate('Y-m-d H:i:s'), $pepe['id']]);
sentencia('DELETE FROM tokens_verificacion WHERE usuario_id = ?', [$pepe['id']]);
caso('R21', 'Tras borrar la cuenta, el mismo email vuelve a registrarse', CREADA, registro(datos('pepe.perez@gmail.com')));

caso('R22', 'Falla el servidor de correo: 201 igual', CREADA, registro(datos('falla@test.com')));
caso('R22', 'La cuenta y el token existen (podrá pedir otro correo)', [true, 43],
    [usuario('falla@test.com') !== false, strlen(tokenDe('falla@test.com'))]);
llamadas();

$cuentas = cuentas();
casoError('R23', 'Contraseña de 25 € (25 caracteres, 75 bytes): como el Java, 500',
    registro(datos('euros@test.com', ['password' => str_repeat('€', 25)])), 500, 'ERROR_INTERNO', 'Ha ocurrido un error inesperado');
caso('R23', '32 eñes (64 bytes) sí valen', CREADA, registro(datos('enes@test.com', ['password' => str_repeat('ñ', 32)])));
caso('R23', '8 caracteres y 30 emojis en el nombre (60 en Java) también', CREADA,
    registro(datos('ocho@test.com', ['password' => '12345678', 'nombre' => str_repeat('🎄', 30)])));
caso('R23', 'Solo las dos buenas', $cuentas + 2, cuentas());

llamadas();
// Un email repetido que no se ve al comprobar (como dos registros a la vez): lo para el UNIQUE de la BD
sentencia("INSERT INTO usuarios (email, email_normalizado, nombre, password_hash, fecha_registro, privacidad_aceptada_en,
           privacidad_version, consentimiento_en) VALUES ('raro@test.com', 'otro@test.com', 'Raro', 'x', ?, ?, '2026-12', ?)",
    array_fill(0, 3, gmdate('Y-m-d H:i:s')));
casoError('R24', 'Choque con un UNIQUE de la BD', registro(datos('raro@test.com')), 409, 'CONFLICTO',
    'La operación choca con datos existentes');
caso('R24', 'Sin correo', [], llamadas()[2]);

// 8 registros con el mismo email a la vez
$multi = curl_multi_init();
$peticiones = [];
for ($i = 0; $i < 8; $i++) {
    $peticion = curl_init('http://127.0.0.1:' . PUERTO_WEB . '/api/auth/registro');
    curl_setopt_array($peticion, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'], CURLOPT_POSTFIELDS => json_encode(datos('carrera@test.com'))]);
    curl_multi_add_handle($multi, $peticion);
    $peticiones[] = $peticion;
}
do {
    curl_multi_exec($multi, $activas);
    curl_multi_select($multi);
} while ($activas > 0);
$codigos = [];
foreach ($peticiones as $peticion) {
    $codigos[] = curl_getinfo($peticion, CURLINFO_RESPONSE_CODE) . ' ' . (json_decode(curl_multi_getcontent($peticion), true)['codigo'] ?? 'mensaje');
}
sort($codigos);
caso('R25', '8 registros a la vez con el mismo email: una cuenta', [1, 7, 1],
    [count(array_filter($codigos, fn($c) => $c === '201 mensaje')),
        count(array_filter($codigos, fn($c) => in_array($c, ['409 EMAIL_YA_REGISTRADO', '409 CONFLICTO'], true))),
        (int) $bd->query("SELECT COUNT(*) FROM usuarios WHERE email = 'carrera@test.com'")->fetchColumn()]);
llamadas();

// =====================================================================
// GET /api/auth/verificar
// =====================================================================

caso('V1', 'Enlace bueno: 302 a ?resultado=ok (FlujoCompletoTest)', [302, DESTINO . 'ok'], conToken($tokenAna));
caso('V1', 'Cuenta verificada y token gastado', [1, 1], [(int) usuario('ana@test.com')['verificado'], (int) filaToken($tokenAna)['usado']]);
caso('V2', 'Doble clic en el enlace: ok otra vez', [302, DESTINO . 'ok'], conToken($tokenAna));
caso('V3', 'Token inventado', [302, DESTINO . 'invalido'], conToken('no-existe'));
caso('V3', 'Token vacío', [302, DESTINO . 'invalido'], verificar('token='));
caso('V3', 'El token con otras mayúsculas no vale', [302, DESTINO . 'invalido'], conToken(strtoupper($tokenAna)));

$tokenEnes = tokenDe('enes@test.com');
sentencia('UPDATE tokens_verificacion SET expira = ? WHERE token = ?', [gmdate('Y-m-d H:i:s', time() - 1), $tokenEnes]);
caso('V4', 'Caducado (más de 24 h)', [302, DESTINO . 'caducado'], conToken($tokenEnes));
caso('V4', 'Y la cuenta sigue sin verificar', 0, (int) usuario('enes@test.com')['verificado']);
sentencia('UPDATE tokens_verificacion SET expira = ? WHERE token = ?', [gmdate('Y-m-d H:i:s', time() - 1), $tokenAna]);
caso('V5', 'Caducado, pero ya usado y con la cuenta verificada: ok', [302, DESTINO . 'ok'], conToken($tokenAna));

casoError('V6', 'Sin ?token: como el Java, 500', pedir('GET', '/api/auth/verificar'), 500, 'ERROR_INTERNO',
    'Ha ocurrido un error inesperado');
caso('V6', 'Sin redirección', [500, null], verificar(null));
caso('V6', 'Con token[]=x: igual', [500, null], verificar('token[]=x'));

$tokenOcho = tokenDe('ocho@test.com');
sentencia("UPDATE usuarios SET activo = 0 WHERE email = 'ocho@test.com'");
caso('V7', 'Cuenta bloqueada: se verifica igual (el Java no mira si está activa)', [[302, DESTINO . 'ok'], 1],
    [conToken($tokenOcho), (int) usuario('ocho@test.com')['verificado']]);

sentencia("INSERT INTO tokens_verificacion (usuario_id, token, tipo, expira, usado) VALUES (?, 'token-de-la-contrasena', 'RECUPERAR_PASSWORD', ?, 0)",
    [usuario('falla@test.com')['id'], gmdate('Y-m-d H:i:s', time() + 3600)]);
caso('V8', 'Un token de «olvidé mi contraseña» no verifica', [[302, DESTINO . 'invalido'], 0],
    [conToken('token-de-la-contrasena'), (int) usuario('falla@test.com')['verificado']]);

// =====================================================================
// POST /api/auth/reenviar-verificacion
// =====================================================================

llamadas();
invalidos('E1', 'Cuerpo {}', reenviar([]), ['email' => 'no debe estar vacío']);
invalidos('E1', 'Email en blanco', reenviar(['email' => '  ']), ['email' => 'no debe estar vacío']);
invalidos('E1', 'Email mal formado', reenviar(['email' => 'ana']), ['email' => 'debe ser una dirección de correo electrónico con formato correcto']);
jsonInvalido('E1', 'Email como número', reenviar(['email' => 5]));
jsonInvalido('E1', 'JSON roto', reenviar('{'));
caso('E1', 'Un 400 no gasta intentos', [[], [], []], llamadas());

agotar('REENVIAR_VERIFICACION');
casoError('E2', 'Límite agotado', reenviar(['email' => 'enes@test.com']), 429, 'DEMASIADAS_PETICIONES',
    'Demasiados intentos seguidos. Espera 2 segundos y vuelve a probar.');
caso('E2', 'Sin correo', [[['REENVIAR_VERIFICACION'], [], []]], [llamadas()]);
agotar();

caso('E3', 'Email que no existe: 200 y el mismo texto', REENVIADO, reenviar(['email' => 'nadie@test.com']));
caso('E3', 'Sin correo', [[['REENVIAR_VERIFICACION'], [], []]], [llamadas()]);

$tokensAna = (int) $bd->query("SELECT COUNT(*) FROM tokens_verificacion")->fetchColumn();
caso('E4', 'Cuenta ya verificada: 200 y el mismo texto', REENVIADO, reenviar(['email' => 'ana@test.com']));
caso('E4', 'Ni correo ni token nuevo', [[], $tokensAna], [llamadas()[2], (int) $bd->query("SELECT COUNT(*) FROM tokens_verificacion")->fetchColumn()]);

$viejo = tokenDe('enes@test.com');
sentencia('UPDATE tokens_verificacion SET expira = ? WHERE token = ?', [gmdate('Y-m-d H:i:s', time() + 3600), $viejo]);
caso('E5', 'Sin verificar: 200', REENVIADO, reenviar(['email' => 'enes@test.com']));
$nuevo = tokenDe('enes@test.com');
caso('E5', 'Correo con el enlace nuevo', [['enes@test.com', 'Ana', ENLACE . $nuevo]], llamadas()[2]);
caso('E5', 'El enlace viejo ya no vale (FlujoCompleto: solo vale el último)', [302, DESTINO . 'caducado'], conToken($viejo));
caso('E5', 'El nuevo sí', [302, DESTINO . 'ok'], conToken($nuevo));
caso('E5', 'Y el viejo, ya verificada la cuenta, da ok (como un doble clic)', [302, DESTINO . 'ok'], conToken($viejo));

registro(datos('Luis.Diaz@gmail.com', ['nombre' => 'Luis']));
llamadas();
caso('E6', 'Con +alias, sin puntos y en mayúsculas: 200', REENVIADO, reenviar(['email' => 'LUISDIAZ+x@googlemail.com']));
caso('E6', 'El correo va al email guardado', [['Luis.Diaz@gmail.com', 'Luis', ENLACE . tokenDe('Luis.Diaz@gmail.com')]], llamadas()[2]);

sentencia("UPDATE usuarios SET activo = 0 WHERE email = 'Luis.Diaz@gmail.com'");
caso('E7', 'Cuenta bloqueada sin verificar: se reenvía igual (como el Java)', [REENVIADO, 1],
    [reenviar(['email' => 'luis.diaz@gmail.com']), count(llamadas()[2])]);
caso('E8', 'Falla el servidor de correo: 200 igual', REENVIADO, reenviar(['email' => 'falla@test.com']));

echo $fallos === 0 ? "\nTodo bien\n" : "\n$fallos comprobaciones fallan\n";
exit($fallos === 0 ? 0 : 1);
