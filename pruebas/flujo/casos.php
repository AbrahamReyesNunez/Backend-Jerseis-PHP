<?php
/*
 * Prueba de TODO el backend junto (como FlujoCompletoTest.java): el concurso de principio a fin,
 * por HTTP, con api/index.php de verdad, todas las rutas y el cron de los avisos.
 *
 *     php pruebas/flujo/casos.php
 *
 * Necesita MySQL (o el MariaDB de XAMPP) encendido. Conexión: variables BD_HOST, BD_PUERTO,
 * BD_USUARIO y BD_PASSWORD (por defecto 127.0.0.1, 3306, root y sin contraseña, como XAMPP).
 *
 * Crea la base de datos "jerseys_pruebas_flujo" con sql/esquema.sql (la BORRA al empezar y al acabar),
 * una configuración temporal (no toca vuestro config.php) y arranca el backend con el servidor de
 * desarrollo de PHP. Los correos no se envían: se escriben en un archivo temporal, y de ahí se sacan
 * los enlaces (verificar la cuenta, cambiar la contraseña).
 * Sale con 0 si todo va bien y con 1 si algún caso falla.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const BASE = 'jerseys_pruebas_flujo';
const PUERTO_WEB = 8098;
const RAIZ = __DIR__ . '/../..';
const PASSWORD = 'clave-de-prueba-1';

// ----- Base de datos, carpeta y configuración de prueba -----

$host = getenv('BD_HOST') ?: '127.0.0.1';
$puerto = getenv('BD_PUERTO') ?: '3306';
$usuarioBd = getenv('BD_USUARIO') ?: 'root';
$passwordBd = (string) getenv('BD_PASSWORD');

$servidorBd = new PDO("mysql:host=$host;port=$puerto;charset=utf8mb4", $usuarioBd, $passwordBd,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$servidorBd->exec('DROP DATABASE IF EXISTS ' . BASE);
$servidorBd->exec('CREATE DATABASE ' . BASE . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_bin');
$bd = new PDO("mysql:host=$host;port=$puerto;dbname=" . BASE . ';charset=utf8mb4', $usuarioBd, $passwordBd, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$bd->exec("SET time_zone = '+00:00'");
ejecutarArchivoSql($bd, RAIZ . '/sql/esquema.sql');

$carpeta = sys_get_temp_dir() . '/' . BASE . '_' . getmypid();
mkdir($carpeta . '/imagenes', 0777, true);
$correos = $carpeta . '/correos.log';
touch($correos);
$config = $carpeta . '/config.php';
file_put_contents($config, '<?php return ' . var_export([
    'bd' => [
        'dsn' => "mysql:host=$host;port=$puerto;dbname=" . BASE . ';charset=utf8mb4',
        'usuario' => $usuarioBd,
        'password' => $passwordBd,
    ],
    'jwt' => ['secreto' => 'clave-de-pruebas-del-flujo-con-mas-de-32-caracteres', 'expiracion_horas' => 12],
    'hash' => ['secreto' => 'otra-clave-de-pruebas-del-flujo-con-mas-de-32-caracteres'],
    'url_publica' => 'http://127.0.0.1:' . PUERTO_WEB,
    'privacidad' => ['version_actual' => '2026-12'],
    'admin' => ['email' => 'admin@flujo.local', 'password' => 'admin-del-flujo-1', 'nombre' => 'Administrador'],
    'correo' => ['host' => '', 'obligatorio' => false, 'archivo_local' => $correos],
    'avisos' => ['por_vuelta' => 2],
    'cors' => ['origenes' => []],
    'imagenes' => ['directorio' => $carpeta . '/imagenes', 'url_base' => '/imagenes/'],
    'captcha' => ['activado' => false, 'secreto' => ''],
    'google' => ['client_id' => ''],
], true) . ';');

$entorno = getenv();
$entorno['CONFIG_JERSEYS'] = $config;
$web = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . PUERTO_WEB, 'api/index.php'],
    [1 => ['file', $carpeta . '/servidor.log', 'a'], 2 => ['file', $carpeta . '/servidor.log', 'a']],
    $tuberias, realpath(RAIZ), $entorno);
esperarServidor();

$fallos = 0;
$total = 0;
$t = []; // tokens
$jersey = []; // ids de los jerseys

try {
    // =================================================================
    grupo('Arranque');

    caso('crear-admin.php crea el admin y el backend responde (fase PREPARACION)', function () use ($bd, $config) {
        [$codigo, $salida] = ejecutar(['sql/crear-admin.php'], $config);
        comprobar($codigo === 0, "crear-admin.php salió con $codigo: $salida");
        comprobar((int) valor($bd, "SELECT COUNT(*) FROM usuarios WHERE rol = 'ADMIN'") === 1, 'no hay admin');
        $r = pedir('GET', '/api/fase');
        comprobar($r['estado'] === 200 && ($r['json']['fase'] ?? null) === 'PREPARACION', ver($r));
    });

    caso('El admin entra y pone la fase SUBIDA', function () use (&$t) {
        $r = pedir('POST', '/api/auth/login', ['email' => 'admin@flujo.local', 'password' => 'admin-del-flujo-1']);
        comprobar($r['estado'] === 200 && ($r['json']['usuario']['rol'] ?? null) === 'ADMIN', ver($r));
        comprobar(($r['json']['expiraEnSegundos'] ?? null) === 12 * 3600, 'expiraEnSegundos');
        $t['admin'] = $r['json']['token'];
        cambiarFase('SUBIDA', $t['admin']);
    });

    // =================================================================
    grupo('Cuentas: registro, verificación, login (partes 3, 4, 6 y 11)');

    caso('Se registran Ana, Bruno y Carla', function () {
        foreach (['ana', 'bruno', 'carla'] as $nombre) {
            $r = pedir('POST', '/api/auth/registro', ['email' => "$nombre@flujo.local", 'nombre' => ucfirst($nombre),
                'password' => PASSWORD, 'aceptaPrivacidad' => true, 'aceptaConsentimiento' => true, 'mayorDe18' => true]);
            comprobar($r['estado'] === 201, "$nombre: " . ver($r));
        }
    });

    caso('Sin verificar no se entra: 403 CUENTA_NO_VERIFICADA', function () {
        $r = pedir('POST', '/api/auth/login', ['email' => 'ana@flujo.local', 'password' => PASSWORD]);
        comprobar(esError($r, 403, 'CUENTA_NO_VERIFICADA'), ver($r));
    });

    caso('El enlace del correo verifica la cuenta y redirige a verificacion.html?resultado=ok', function () {
        foreach (['ana', 'bruno', 'carla'] as $nombre) {
            $token = enlaceDelCorreo("$nombre@flujo.local", '#/api/auth/verificar\?token=([A-Za-z0-9_-]+)#');
            $r = pedir('GET', '/api/auth/verificar?token=' . $token);
            comprobar($r['estado'] === 302 && str_ends_with($r['cabeceras']['location'] ?? '', '/verificacion.html?resultado=ok'),
                "$nombre: " . ver($r));
        }
    });

    caso('Entran los tres; /api/auth/yo dice quién es', function () use (&$t) {
        foreach (['ana', 'bruno', 'carla'] as $nombre) {
            $t[$nombre] = entrar("$nombre@flujo.local", PASSWORD);
        }
        $r = pedir('GET', '/api/auth/yo', null, $t['ana']);
        comprobar($r['estado'] === 200 && $r['json']['email'] === 'ana@flujo.local' && $r['json']['nombre'] === 'Ana'
            && $r['json']['rol'] === 'USUARIO' && !isset($r['json']['passwordHash']), ver($r));
    });

    caso('Contraseña mala: 401 CREDENCIALES_INCORRECTAS (y el mismo mensaje con un email que no existe)', function () {
        $r1 = pedir('POST', '/api/auth/login', ['email' => 'ana@flujo.local', 'password' => 'mala-mala-1']);
        $r2 = pedir('POST', '/api/auth/login', ['email' => 'nadie@flujo.local', 'password' => 'mala-mala-1']);
        comprobar(esError($r1, 401, 'CREDENCIALES_INCORRECTAS') && $r1['json'] == $r2['json'], ver($r1) . ' / ' . ver($r2));
    });

    // =================================================================
    grupo('Jerseys y fotos (partes 7 y 8)');

    caso('Ana sube su jersey (delante JPG con EXIF, detrás PNG): 201, y las fotos quedan sin EXIF', function () use (&$t, &$jersey, $carpeta) {
        $r = subir($t['ana'], fotoJpg(1200, 900, 'GPS 40.4168 N'), fotoPng(600, 800));
        comprobar($r['estado'] === 201 && str_starts_with($r['json']['imagenUrl'] ?? '', '/imagenes/')
            && str_starts_with($r['json']['imagenTraseraUrl'] ?? '', '/imagenes/'), ver($r));
        $jersey['ana'] = $r['json']['id'];
        $archivo = $carpeta . '/imagenes/' . basename($r['json']['imagenUrl']);
        comprobar(is_file($archivo) && !str_contains((string) file_get_contents($archivo), 'GPS 40.4168'),
            'la foto no está o conserva el EXIF');
    });

    caso('Un segundo jersey de Ana: 409 LIMITE_DE_JERSEYS', function () use (&$t) {
        comprobar(esError($r = subir($t['ana'], fotoJpg(800, 600)), 409, 'LIMITE_DE_JERSEYS'), ver($r));
    });

    caso('Bruno sube el suyo; Carla, un .php disfrazado: 400 FORMATO_NO_VALIDO', function () use (&$t, &$jersey) {
        $r = subir($t['bruno'], fotoJpg(1000, 1000));
        comprobar($r['estado'] === 201, ver($r));
        $jersey['bruno'] = $r['json']['id'];
        comprobar(esError($r = subir($t['carla'], '<?php echo 1; ?>'), 400, 'FORMATO_NO_VALIDO'), ver($r));
    });

    caso('El admin no participa: 403 ADMIN_NO_PARTICIPA', function () use (&$t) {
        comprobar(esError($r = subir($t['admin'], fotoJpg(800, 600)), 403, 'ADMIN_NO_PARTICIPA'), ver($r));
    });

    caso('Mis jerseys (Ana): 1 activo de 1', function () use (&$t) {
        $r = pedir('GET', '/api/jerseys/mios', null, $t['ana']);
        comprobar($r['estado'] === 200 && $r['json']['maximo'] === 1 && $r['json']['activos'] === 1, ver($r));
    });

    // =================================================================
    grupo('Votación y avisos (partes 9, 12, 13 y 14)');

    caso('Empieza la VOTACION: dos crons a la vez mandan «empieza la votación» una sola vez a cada uno', function () use (&$t, $config, $bd) {
        cambiarFase('VOTACION', $t['admin']);
        $antes = count(correos());
        // Dos crons a la vez (y por_vuelta = 2: hacen falta las dos vueltas para los tres participantes)
        $a = lanzar(['cron/avisos.php'], $config);
        $b = lanzar(['cron/avisos.php'], $config);
        $codigoA = esperar($a);
        $codigoB = esperar($b);
        comprobar($codigoA === 0 && $codigoB === 0, 'un cron ha fallado: ' . trim($GLOBALS['salidas'][(int) $a] . ' '
            . $GLOBALS['salidas'][(int) $b]));
        ejecutar(['cron/avisos.php'], $config); // por si los dos cogieron la misma vuelta
        $nuevos = array_slice(correos(), $antes);
        $para = array_map(fn($c) => $c['para'], $nuevos);
        sort($para);
        comprobar($para === ['ana@flujo.local', 'bruno@flujo.local', 'carla@flujo.local'],
            'correos a: ' . implode(', ', $para));
        comprobar((int) valor($bd, "SELECT COUNT(*) FROM correos_pendientes WHERE tipo = 'VOTACION_ABIERTA'
                                      AND enviado_en IS NOT NULL") === 3, 'correos_pendientes no los da por enviados');
        ejecutar(['cron/avisos.php'], $config);
        comprobar(count(correos()) === $antes + 3, 'otra vuelta del cron ha vuelto a mandar algo');
    });

    caso('La galería es pública: 2 jerseys; con sesión, esPropio marca el tuyo', function () use (&$t, &$jersey) {
        $r = pedir('GET', '/api/jerseys');
        comprobar($r['estado'] === 200 && count($r['json']) === 2, ver($r));
        $r = pedir('GET', '/api/jerseys', null, $t['ana']);
        $propios = array_values(array_filter($r['json'], fn($j) => $j['esPropio']));
        comprobar(count($propios) === 1 && $propios[0]['id'] === $jersey['ana'], ver($r));
    });

    caso('Carla vota a Ana: 201; votar otra vez: 409 YA_HAS_VOTADO', function () use (&$t, &$jersey) {
        comprobar(($r = votar($t['carla'], $jersey['ana']))['estado'] === 201, ver($r));
        comprobar(esError($r = votar($t['carla'], $jersey['bruno']), 409, 'YA_HAS_VOTADO'), ver($r));
    });

    caso('Ana no puede votarse a sí misma (400 VOTO_PROPIO); vota a Bruno, y Bruno a Ana', function () use (&$t, &$jersey) {
        comprobar(esError($r = votar($t['ana'], $jersey['ana']), 400, 'VOTO_PROPIO'), ver($r));
        comprobar(votar($t['ana'], $jersey['bruno'])['estado'] === 201, 'Ana');
        comprobar(votar($t['bruno'], $jersey['ana'])['estado'] === 201, 'Bruno');
    });

    caso('El admin no vota: 403 ADMIN_NO_PARTICIPA; un usuario no ve el ranking: 403', function () use (&$t, &$jersey) {
        comprobar(esError($r = votar($t['admin'], $jersey['ana']), 403, 'ADMIN_NO_PARTICIPA'), ver($r));
        comprobar(($r = pedir('GET', '/api/ranking', null, $t['ana']))['estado'] === 403, ver($r));
    });

    caso('Ranking del admin: Ana 2, Bruno 1', function () use (&$t, &$jersey) {
        $r = pedir('GET', '/api/ranking', null, $t['admin']);
        comprobar($r['estado'] === 200 && $r['json'][0]['jerseyId'] === $jersey['ana'] && $r['json'][0]['puntos'] === 2
            && $r['json'][1]['puntos'] === 1, ver($r));
    });

    caso('El admin anula el voto de Carla (204): le llega un correo y puede votar a otro jersey', function () use (&$t, &$jersey, $bd) {
        $votoId = (int) valor($bd, "SELECT v.id FROM votos v JOIN usuarios u ON u.id = v.usuario_id
                                    WHERE u.email = 'carla@flujo.local'");
        $antes = count(correos());
        comprobar(($r = pedir('PATCH', "/api/admin/votos/$votoId/anular", null, $t['admin']))['estado'] === 204, ver($r));
        $nuevos = array_slice(correos(), $antes);
        comprobar(count($nuevos) === 1 && $nuevos[0]['para'] === 'carla@flujo.local', 'no le ha llegado el correo');
        comprobar(($r = votar($t['carla'], $jersey['bruno']))['estado'] === 201, ver($r));
        $r = pedir('GET', '/api/votos/mios', null, $t['carla']);
        comprobar($r['estado'] === 200 && count($r['json']) === 2, ver($r));
    });

    // =================================================================
    grupo('Jurado y resultados (partes 13, 14 y 15)');

    caso('DECISION_JURADO: el cron avisa del cierre; los resultados aún no se ven (403)', function () use (&$t, $config) {
        cambiarFase('DECISION_JURADO', $t['admin']);
        $antes = count(correos());
        ejecutar(['cron/avisos.php'], $config);
        ejecutar(['cron/avisos.php'], $config);
        comprobar(count(correos()) === $antes + 3, 'correos: ' . (count(correos()) - $antes));
        comprobar(esError($r = pedir('GET', '/api/resultados'), 403, 'FASE_INCORRECTA'), ver($r));
    });

    caso('El admin marca a Ana como «El más navideño» (Bruno gana el popular: 2 a 1)', function () use (&$t, &$jersey) {
        $r = pedir('PUT', '/api/jurado/ganadores/NAVIDENO', ['jerseyId' => $jersey['ana']], $t['admin']);
        comprobar($r['estado'] === 200, ver($r));
    });

    caso('RESULTADOS: públicos (4 premios) y a cada ganador le llega su premio', function () use (&$t, &$jersey, $config) {
        cambiarFase('RESULTADOS', $t['admin']);
        $r = pedir('GET', '/api/resultados');
        comprobar($r['estado'] === 200 && count($r['json']['premios']) === 4, ver($r));
        $ganadores = [];
        foreach ($r['json']['premios'] as $p) {
            $ganadores[$p['categoria']] = $p['ganador']['jerseyId'] ?? null;
        }
        comprobar($ganadores['POPULAR'] === $jersey['bruno'] && $ganadores['NAVIDENO'] === $jersey['ana'], json_encode($ganadores));
        $antes = count(correos());
        ejecutar(['cron/avisos.php'], $config);
        ejecutar(['cron/avisos.php'], $config);
        $asuntos = [];
        foreach (array_slice(correos(), $antes) as $c) {
            $asuntos[$c['para']] = $c['asunto'];
        }
        comprobar(count($asuntos) === 3, 'correos: ' . count($asuntos));
        comprobar(str_contains($asuntos['ana@flujo.local'] ?? '', 'El más navideño')
            && str_contains($asuntos['bruno@flujo.local'] ?? '', 'El favorito del público')
            && !str_contains($asuntos['carla@flujo.local'] ?? 'Has ganado', 'Has ganado'), json_encode($asuntos));
    });

    // =================================================================
    grupo('Contraseñas y cuenta (partes 4 y 12)');

    caso('«He olvidado mi contraseña»: el enlace vale una vez, cierra las sesiones y la nueva entra', function () use (&$t) {
        $r = pedir('POST', '/api/auth/olvide-password', ['email' => 'carla@flujo.local']);
        comprobar($r['estado'] === 200, ver($r));
        $token = enlaceDelCorreo('carla@flujo.local', '#/restablecer-password\.html\?token=([A-Za-z0-9_-]+)#');
        $r = pedir('POST', '/api/auth/restablecer-password', ['token' => $token, 'password' => 'nueva-clave-1']);
        comprobar($r['estado'] === 200, ver($r));
        comprobar(esError($r = pedir('POST', '/api/auth/restablecer-password', ['token' => $token,
            'password' => 'otra-clave-1']), 400, 'ENLACE_NO_VALIDO'), ver($r));
        comprobar(pedir('GET', '/api/auth/yo', null, $t['carla'])['estado'] === 401, 'el token viejo sigue valiendo');
        $t['carla'] = entrar('carla@flujo.local', 'nueva-clave-1');
    });

    caso('Una cuenta que no existe: la misma respuesta y ningún correo', function () {
        $antes = count(correos());
        $r = pedir('POST', '/api/auth/olvide-password', ['email' => 'nadie@flujo.local']);
        comprobar($r['estado'] === 200 && count(correos()) === $antes, ver($r));
    });

    caso('Cambiar la contraseña: con la actual mal, 400 PASSWORD_INCORRECTA; bien, token nuevo y el viejo deja de valer', function () use (&$t) {
        $r = pedir('POST', '/api/cuenta/cambiar-password', ['passwordActual' => 'mala-mala-1',
            'passwordNueva' => 'nueva-de-bruno-1'], $t['bruno']);
        comprobar(esError($r, 400, 'PASSWORD_INCORRECTA'), ver($r));
        $r = pedir('POST', '/api/cuenta/cambiar-password', ['passwordActual' => PASSWORD,
            'passwordNueva' => 'nueva-de-bruno-1'], $t['bruno']);
        comprobar($r['estado'] === 200 && isset($r['json']['token']), ver($r));
        comprobar(pedir('GET', '/api/auth/yo', null, $t['bruno'])['estado'] === 401, 'el token viejo sigue valiendo');
        comprobar(pedir('GET', '/api/auth/yo', null, $r['json']['token'])['estado'] === 200, 'el nuevo no vale');
    });

    caso('Borrar la cuenta: con la contraseña mal, 400; bien, 200 y ya no se puede entrar; el admin no puede', function () use (&$t) {
        $r = pedir('POST', '/api/cuenta/borrar', ['password' => 'mala-mala-1'], $t['carla']);
        comprobar(esError($r, 400, 'PASSWORD_INCORRECTA'), ver($r));
        $r = pedir('POST', '/api/cuenta/borrar', ['password' => 'nueva-clave-1'], $t['carla']);
        comprobar($r['estado'] === 200, ver($r));
        $r = pedir('POST', '/api/auth/login', ['email' => 'carla@flujo.local', 'password' => 'nueva-clave-1']);
        comprobar(esError($r, 401, 'CREDENCIALES_INCORRECTAS'), ver($r));
        $r = pedir('POST', '/api/cuenta/borrar', ['password' => 'admin-del-flujo-1'], $t['admin']);
        comprobar(esError($r, 403, 'ADMIN_NO_PUEDE_BORRARSE'), ver($r));
    });

    // =================================================================
    grupo('Seguridad (partes 1 y 11)');

    caso('Sin sesión: 401; con un token inventado: 401', function () {
        comprobar(pedir('GET', '/api/votos/mios')['estado'] === 401, 'sin sesión');
        comprobar(pedir('GET', '/api/votos/mios', null, 'a.b.c')['estado'] === 401, 'token inventado');
    });

    caso('«Continuar con Google» sin client_id en config.php: 503 GOOGLE_NO_CONFIGURADO', function () {
        $r = pedir('POST', '/api/auth/google', ['credential' => 'a.b.c']);
        comprobar(esError($r, 503, 'GOOGLE_NO_CONFIGURADO'), ver($r));
    });

    caso('Demasiados logins desde la misma IP: 429 DEMASIADAS_PETICIONES', function () {
        $ultimo = null;
        for ($i = 0; $i < 31; $i++) {
            $ultimo = pedir('POST', '/api/auth/login', ['email' => 'ana@flujo.local', 'password' => 'mala-mala-1']);
            if ($ultimo['estado'] === 429) {
                break;
            }
        }
        comprobar(esError($ultimo, 429, 'DEMASIADAS_PETICIONES'), ver($ultimo));
    });
} finally {
    proc_terminate($web);
    proc_close($web);
    $servidorBd->exec('DROP DATABASE IF EXISTS ' . BASE);
    if ($fallos > 0) {
        // Para ver qué ha pasado: el log del servidor (errores de PHP) y los correos escritos
        echo "\nSe conserva $carpeta (servidor.log y correos.log)\n";
        $carpeta = null;
    }
    foreach ($carpeta === null ? [] : array_merge(glob($carpeta . '/imagenes/{,.}*', GLOB_BRACE) ?: [],
        glob($carpeta . '/*') ?: []) as $f) {
        if (is_file($f)) {
            @unlink($f);
        }
    }
    if ($carpeta !== null) {
        @rmdir($carpeta . '/imagenes');
        @rmdir($carpeta);
    }
}

echo "\n" . ($total - $fallos) . " de $total casos bien.\n";
exit($fallos === 0 ? 0 : 1);

// =====================================================================
// Ayudantes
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

function valor(PDO $bd, string $sql): mixed
{
    return $bd->query($sql)->fetchColumn();
}

/** Una petición al backend. Devuelve ['estado', 'json', 'cuerpo', 'cabeceras' (en minúsculas)]. */
function pedir(string $metodo, string $ruta, ?array $json = null, ?string $token = null, ?array $multipart = null): array
{
    $curl = curl_init('http://127.0.0.1:' . PUERTO_WEB . $ruta);
    $cabeceras = [];
    $enviar = [];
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
    $estado = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    return ['estado' => $estado, 'json' => json_decode($cuerpo, true), 'cuerpo' => $cuerpo, 'cabeceras' => $cabeceras];
}

function esError(array $r, int $estado, string $codigo): bool
{
    return $r['estado'] === $estado && ($r['json']['codigo'] ?? null) === $codigo;
}

function ver(array $r): string
{
    return $r['estado'] . ' ' . substr($r['cuerpo'], 0, 300);
}

function entrar(string $email, string $password): string
{
    $r = pedir('POST', '/api/auth/login', ['email' => $email, 'password' => $password]);
    comprobar($r['estado'] === 200 && is_string($r['json']['token'] ?? null), "login de $email: " . ver($r));
    return $r['json']['token'];
}

function votar(string $token, int $jerseyId): array
{
    return pedir('POST', '/api/votos', ['votos' => [['jerseyId' => $jerseyId, 'puntos' => 1]]], $token);
}

/** POST /api/jerseys (multipart): la foto de delante y, si se da, la de detrás. */
function subir(string $token, string $delante, ?string $detras = null): array
{
    global $carpeta;
    $campos = [];
    foreach (['foto' => $delante, 'fotoTrasera' => $detras] as $campo => $contenido) {
        if ($contenido !== null) {
            $archivo = $carpeta . '/subida-' . $campo . '.jpg';
            file_put_contents($archivo, $contenido);
            $campos[$campo] = new CURLFile($archivo, 'image/jpeg', $campo . '.jpg');
        }
    }
    return pedir('POST', '/api/jerseys', null, $token, $campos);
}

/** Las 6 fechas para que AHORA sea esa fase (PUT /api/admin/configuracion). */
function cambiarFase(string $fase, string $tokenAdmin): void
{
    $horas = match ($fase) {
        'SUBIDA' => [-1, 1, 2, 3, 4, 5],
        'VOTACION' => [-4, -3, -2, 1, 2, 3],
        'DECISION_JURADO' => [-5, -4, -3, -1, 1, 2],
        'RESULTADOS' => [-6, -5, -4, -3, -2, -1],
    };
    $campos = ['inicioSubida', 'finSubida', 'inicioVotacion', 'finVotacion', 'finJurado', 'publicacionResultados'];
    $fechas = [];
    foreach ($campos as $i => $campo) {
        $fechas[$campo] = gmdate('Y-m-d\TH:i:s\Z', time() + $horas[$i] * 3600);
    }
    $r = pedir('PUT', '/api/admin/configuracion', $fechas, $tokenAdmin);
    comprobar($r['estado'] === 200, "cambiar a $fase: " . ver($r));
    $r = pedir('GET', '/api/fase');
    comprobar(($r['json']['fase'] ?? null) === $fase, "la fase no es $fase: " . ver($r));
}

/** Los correos escritos hasta ahora (sin SMTP, parte 6): [['para', 'asunto', 'texto'], ...]. */
function correos(): array
{
    global $correos;
    clearstatcache();
    preg_match_all('/^Para: ([^\r\n]*)\RAsunto: ([^\r\n]*)\R(.*?)\R={20,}/msu', (string) file_get_contents($correos), $m, PREG_SET_ORDER);
    return array_map(fn($c) => ['para' => trim($c[1]), 'asunto' => trim($c[2]), 'texto' => $c[3]], $m);
}

/** El token del último correo a $email que tenga un enlace como $patron. */
function enlaceDelCorreo(string $email, string $patron): string
{
    foreach (array_reverse(correos()) as $c) {
        if ($c['para'] === $email && preg_match($patron, $c['texto'], $m) === 1) {
            return $m[1];
        }
    }
    throw new RuntimeException("No hay correo con enlace para $email");
}

function fotoJpg(int $ancho, int $alto, ?string $exif = null): string
{
    $img = imagecreatetruecolor($ancho, $alto);
    imagefilledrectangle($img, 0, 0, $ancho - 1, $alto - 1, imagecolorallocate($img, 200, 30, 30));
    ob_start();
    imagejpeg($img);
    $jpeg = (string) ob_get_clean();
    if ($exif === null) {
        return $jpeg;
    }
    $texto = $exif . "\0";
    $tiff = 'II' . pack('v', 42) . pack('V', 8) . pack('v', 1)
        . pack('v', 0x010E) . pack('v', 2) . pack('V', strlen($texto)) . pack('V', 8 + 2 + 12 + 4)
        . pack('V', 0) . $texto;
    return substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', 2 + 6 + strlen($tiff)) . "Exif\0\0" . $tiff . substr($jpeg, 2);
}

function fotoPng(int $ancho, int $alto): string
{
    $img = imagecreatetruecolor($ancho, $alto);
    imagefilledrectangle($img, 0, 0, $ancho - 1, $alto - 1, imagecolorallocate($img, 30, 30, 200));
    ob_start();
    imagepng($img);
    return (string) ob_get_clean();
}

/** Ejecuta un script del backend con la configuración de prueba. Devuelve [código, salida]. */
function ejecutar(array $argumentos, string $config): array
{
    $proceso = lanzar($argumentos, $config);
    return [esperar($proceso), $GLOBALS['salidas'][(int) $proceso] ?? ''];
}

/** Arranca un script del backend sin esperar a que acabe. */
function lanzar(array $argumentos, string $config)
{
    $entorno = getenv();
    $entorno['CONFIG_JERSEYS'] = $config;
    $proceso = proc_open(array_merge([PHP_BINARY], $argumentos), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $tuberias, realpath(RAIZ), $entorno);
    $GLOBALS['tuberias'][(int) $proceso] = $tuberias;
    return $proceso;
}

function esperar($proceso): int
{
    [, $salida, $errores] = [null, ...$GLOBALS['tuberias'][(int) $proceso]];
    $texto = stream_get_contents($salida) . stream_get_contents($errores);
    fclose($salida);
    fclose($errores);
    $GLOBALS['salidas'][(int) $proceso] = $texto;
    return proc_close($proceso);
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

/** Ejecuta un archivo .sql sentencia a sentencia (como la pestaña Importar de phpMyAdmin). */
function ejecutarArchivoSql(PDO $bd, string $archivo): void
{
    $lineas = array_filter((array) file($archivo), fn($l) => !str_starts_with(ltrim((string) $l), '--'));
    foreach (preg_split('/;\s*$/m', implode('', $lineas)) as $sentencia) {
        if (trim($sentencia) !== '') {
            $bd->exec($sentencia);
        }
    }
}
