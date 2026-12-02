<?php
declare(strict_types=1);

/*
 * Pruebas de la parte 6 · Correos. Sacadas de CorreoServiceTest.java y de AdminController.correoDePrueba.
 *
 *     php pruebas/correo/casos.php
 *
 * Necesita PHPMailer: la carpeta vendor/ del repositorio (composer install) o la variable de entorno
 * PRUEBAS_PHPMAILER con la carpeta src/ de PHPMailer.
 *
 * Como GreenMail en el Java, arranca un servidor de correo FALSO (servidor-smtp.php) con STARTTLS y un
 * certificado hecho al momento, y mira los correos que le llegan: no sale nada a internet.
 * Lo que hacen otras partes (núcleo y base de datos) va simulado aquí abajo.
 */

if (PHP_SAPI !== 'cli') {
    exit;
}

date_default_timezone_set('UTC');
mb_internal_encoding('UTF-8');

// ===================== Preparar: certificado y servidor de correo falso =====================

// PHPMailer comprueba el certificado del servidor (como debe). Para que acepte el de prueba, este
// script se vuelve a lanzar con PHP confiando en él (openssl.cafile).
if (getenv('CORREO_PRUEBAS_CARPETA') === false) {
    $carpeta = str_replace('\\', '/', sys_get_temp_dir()) . '/pruebas-correo-' . getmypid();
    mkdir($carpeta);
    crearCertificado($carpeta);
    putenv("CORREO_PRUEBAS_CARPETA=$carpeta");
    $hijo = proc_open([PHP_BINARY, '-d', "openssl.cafile=$carpeta/certificado.pem", __FILE__],
        [STDIN, STDOUT, STDERR], $tuberias);
    $resultado = proc_close($hijo);
    borrarCarpeta($carpeta);
    exit($resultado);
}

function crearCertificado(string $carpeta): void
{
    $ajustes = ['digest_alg' => 'sha256', 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
    $cnf = getenv('OPENSSL_CONF') ?: dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf';
    if (is_file($cnf)) {
        $ajustes['config'] = $cnf;
    }
    $clave = openssl_pkey_new($ajustes);
    $peticion = $clave ? openssl_csr_new(['commonName' => 'localhost'], $clave, $ajustes) : false;
    $certificado = $peticion ? openssl_csr_sign($peticion, null, $clave, 2, $ajustes, random_int(1, PHP_INT_MAX)) : false;
    if (!$certificado || !openssl_x509_export($certificado, $pemCertificado)
        || !openssl_pkey_export($clave, $pemClave, null, $ajustes)) {
        fwrite(STDERR, "No se ha podido crear el certificado de prueba: " . openssl_error_string() . "\n");
        exit(1);
    }
    file_put_contents("$carpeta/certificado.pem", $pemCertificado);
    file_put_contents("$carpeta/servidor.pem", $pemCertificado . $pemClave);
}

function borrarCarpeta(string $carpeta): void
{
    foreach (glob("$carpeta/{,*/}*", GLOB_BRACE) ?: [] as $archivo) {
        is_file($archivo) && @unlink($archivo);
    }
    @rmdir("$carpeta/buzon");
    @rmdir($carpeta);
}

$CARPETA = getenv('CORREO_PRUEBAS_CARPETA');
$BUZON = "$CARPETA/buzon";
mkdir($BUZON);
ini_set('error_log', "$CARPETA/php-errores.log"); // lo que el código apunta en el log, para mirarlo

$servidorSmtp = proc_open([PHP_BINARY, __DIR__ . '/servidor-smtp.php', $BUZON, "$CARPETA/servidor.pem"],
    [1 => ['pipe', 'w'], 2 => STDERR], $tuberias);
$PUERTO = (int) fgets($tuberias[1]);
register_shutdown_function(fn() => proc_terminate($servidorSmtp));
if ($PUERTO === 0) {
    fwrite(STDERR, "No ha arrancado el servidor SMTP de pruebas\n");
    exit(1);
}

// ===================== Simulado: lo de otras partes =====================

/** Lo que el núcleo mandaría al navegador: aquí se lanza para poder mirarlo. */
final class Respuesta extends Exception
{
    public function __construct(public readonly int $http, public readonly mixed $datos)
    {
        parent::__construct("HTTP $http");
    }
}

$CONFIG = [];
$RUTAS = [];
$SESION = null;

function config(string $clave, mixed $porDefecto = null): mixed
{
    return $GLOBALS['CONFIG'][$clave] ?? $porDefecto;
}

function error(int $http, string $codigo, string $mensaje, ?array $campos = null): never
{
    throw new Respuesta($http, ['codigo' => $codigo, 'mensaje' => $mensaje, 'campos' => $campos]);
}

function responder(int $http, mixed $datos): void
{
    throw new Respuesta($http, $datos);
}

function ruta(string $metodo, string $ruta, callable $funcion): void
{
    $GLOBALS['RUTAS']["$metodo $ruta"] = $funcion;
}

function exigirRol(string $rol): array
{
    $yo = $GLOBALS['SESION'];
    if ($yo === null) {
        error(401, 'NO_AUTENTICADO', 'Tienes que iniciar sesión');
    }
    if ($yo['rol'] !== $rol) {
        error(403, 'SIN_PERMISO', 'No tienes permiso para hacer esto');
    }
    return $yo;
}

function bd(): PDO
{
    static $bd = null;
    if ($bd === null) {
        $bd = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $bd->exec('CREATE TABLE usuarios (id INTEGER PRIMARY KEY, email TEXT, rol TEXT)');
        $bd->exec("INSERT INTO usuarios VALUES (1, 'admin@test.com', 'ADMIN'), (2, 'ana@test.com', 'USUARIO')");
    }
    return $bd;
}

// ===================== Cargar la parte 6 =====================

$autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
if (is_file($autoload)) {
    require $autoload;
} elseif (getenv('PRUEBAS_PHPMAILER') !== false) {
    foreach (['Exception', 'PHPMailer', 'SMTP'] as $clase) {
        require getenv('PRUEBAS_PHPMAILER') . "/$clase.php";
    }
} else {
    fwrite(STDERR, "Falta PHPMailer: haz composer install o define PRUEBAS_PHPMAILER (carpeta src/ de PHPMailer)\n");
    exit(1);
}
require dirname(__DIR__, 2) . '/src/correo/correo.php';
require dirname(__DIR__, 2) . '/api/rutas/correo.php';

// ===================== Ayudantes =====================

$total = 0;
$fallos = 0;

function caso(string $id, string $descripcion, mixed $esperado, mixed $obtenido): void
{
    global $total, $fallos;
    $total++;
    if ($esperado === $obtenido) {
        echo "  OK     $id  $descripcion\n";
        return;
    }
    $fallos++;
    $json = fn($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    echo "  FALLA  $id  $descripcion\n         esperado: {$json($esperado)}\n         obtenido: {$json($obtenido)}\n";
}

/** Los trozos que NO aparecen en el texto ([] = están todos). */
function faltan(?string $texto, string ...$trozos): array
{
    return array_values(array_filter($trozos, fn($t) => $texto === null || !str_contains($texto, $t)));
}

/** La configuración de las pruebas, con lo que cambie cada caso. */
function configurar(array $cambios = []): void
{
    $GLOBALS['CONFIG'] = array_merge([
        'correo.host' => 'localhost',
        'correo.puerto' => $GLOBALS['PUERTO'],
        'correo.usuario' => 'usuario.smtp@test.com',
        'correo.password' => 'buena',
        'correo.remitente' => 'concurso@test.com',
        'correo.nombre_remitente' => 'El hilo que nos une',
        'correo.archivo_local' => $GLOBALS['CARPETA'] . '/correos-local.log',
    ], $cambios);
}

function vaciarBuzon(): void
{
    foreach (glob($GLOBALS['BUZON'] . '/*.eml') ?: [] as $archivo) {
        unlink($archivo);
    }
    foreach (['correos-local.log', 'php-errores.log'] as $archivo) {
        @unlink($GLOBALS['CARPETA'] . "/$archivo");
    }
}

function leerArchivo(string $nombre): string
{
    $ruta = $GLOBALS['CARPETA'] . "/$nombre";
    return is_file($ruta) ? file_get_contents($ruta) : '';
}

/** La petición a la ruta del correo de prueba: [código HTTP, JSON]. */
function llamar(array $get = [], array $post = []): array
{
    $_GET = $get;
    $_POST = $post;
    try {
        ($GLOBALS['RUTAS']['POST /api/admin/correo/prueba'])();
        return [0, 'la ruta no ha respondido'];
    } catch (Respuesta $r) {
        return [$r->http, $r->datos];
    }
}

/** Los correos que han llegado al servidor falso, en orden, ya leídos. */
function recibidos(): array
{
    $archivos = glob($GLOBALS['BUZON'] . '/*.eml') ?: [];
    sort($archivos);
    return array_map(fn($a) => leerCorreo(file_get_contents($a)), $archivos);
}

function separarCabeceras(string $crudo): array
{
    [$cabeza, $cuerpo] = array_pad(preg_split("/\r?\n\r?\n/", $crudo, 2), 2, '');
    $cabeceras = [];
    foreach (preg_split("/\r?\n/", preg_replace("/\r?\n[ \t]+/", ' ', $cabeza)) as $linea) {
        if (str_contains($linea, ':')) {
            [$nombre, $valor] = explode(':', $linea, 2);
            $cabeceras[strtolower(trim($nombre))] = trim($valor);
        }
    }
    return [$cabeceras, $cuerpo];
}

/** Las partes finales del correo (texto, HTML, imagen...), ya decodificadas. */
function hojas(string $crudo): array
{
    [$cabeceras, $cuerpo] = separarCabeceras($crudo);
    if (preg_match('/^multipart\/.*boundary="?([^";]+)"?/i', $cabeceras['content-type'] ?? '', $m)) {
        $partes = [];
        foreach (array_slice(explode('--' . $m[1], $cuerpo), 1) as $trozo) {
            if (str_starts_with($trozo, '--')) {
                break;
            }
            $partes = array_merge($partes, hojas(preg_replace("/^\r?\n/", '', $trozo)));
        }
        return $partes;
    }
    $contenido = match (strtolower($cabeceras['content-transfer-encoding'] ?? '')) {
        'quoted-printable' => quoted_printable_decode($cuerpo),
        'base64' => base64_decode($cuerpo),
        default => $cuerpo,
    };
    return [['cabeceras' => $cabeceras, 'contenido' => $contenido]];
}

function leerCorreo(string $crudo): array
{
    [$cabeceras] = separarCabeceras($crudo);
    $partes = hojas($crudo);
    $deTipo = function (string $tipo) use ($partes): ?string {
        foreach ($partes as $p) {
            if (str_starts_with(strtolower($p['cabeceras']['content-type'] ?? ''), $tipo)) {
                return str_replace("\r\n", "\n", $p['contenido']);
            }
        }
        return null;
    };
    // iconv y no mb_decode_mimeheader: este último no convierte "_" en espacio (codificación Q)
    $decodificar = fn(string $v) => iconv_mime_decode($v, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
    return [
        'cabeceras' => $cabeceras,
        'de' => $decodificar($cabeceras['from'] ?? ''),
        'sobrePara' => $cabeceras['x-sobre-para'] ?? '',
        'asunto' => $decodificar($cabeceras['subject'] ?? ''),
        'texto' => $deTipo('text/plain'),
        'html' => $deTipo('text/html'),
        'partes' => $partes,
    ];
}

$ADMIN = ['id' => 1, 'rol' => 'ADMIN', 'email' => 'admin@test.com'];
$ENVIADO = fn(string $a) => [200, ['mensaje' => "Correo de prueba enviado a $a. Revisa la bandeja (y el spam)."]];
$codigo = fn(array $r) => [$r[0], $r[1]['codigo'] ?? null];

// ===================== La ruta POST /api/admin/correo/prueba =====================

echo "\nRuta POST /api/admin/correo/prueba\n";
configurar();

vaciarBuzon();
$SESION = null;
caso('1', 'Sin sesión: 401 NO_AUTENTICADO y no sale ningún correo',
    [401, 'NO_AUTENTICADO', 0], [...$codigo(llamar()), count(recibidos())]);

vaciarBuzon();
$SESION = ['id' => 2, 'rol' => 'USUARIO', 'email' => 'ana@test.com'];
caso('2', 'Un usuario normal: 403 SIN_PERMISO y no sale ningún correo',
    [403, 'SIN_PERMISO', 0], [...$codigo(llamar()), count(recibidos())]);
echo "  ---    3  Token caducado o con ses viejo: 401, lo prueba la parte 1 (exigirRol)\n";

$SESION = $ADMIN;
vaciarBuzon();
$r = llamar();
caso('4', 'Sin ?para: 200 y va al email del admin', [$ENVIADO('admin@test.com'), ['<admin@test.com>']],
    [$r, array_column(recibidos(), 'sobrePara')]);
$c = recibidos()[0] ?? null;
caso('4', 'Es el correo de prueba', [[], [], 'Correo de prueba · El hilo que nos une'],
    [faltan($c['texto'] ?? null, 'Si lees esto, el correo del concurso está bien configurado.'),
        faltan($c['html'] ?? null, '>&iexcl;Funciona!</h1>', 'src="cid:logo"'), $c['asunto'] ?? null]);

vaciarBuzon();
$SESION = ['id' => 1, 'rol' => 'ADMIN']; // si exigirRol() no trae el email, se lee de la base de datos
caso('4', 'Sin email en la sesión: se busca en la base de datos', $ENVIADO('admin@test.com'), llamar());
$SESION = $ADMIN;

vaciarBuzon();
$r = llamar(['para' => 'otro@test.com']);
caso('5', '?para=otro@test.com: 200 y va a ese email', [$ENVIADO('otro@test.com'), ['<otro@test.com>']],
    [$r, array_column(recibidos(), 'sobrePara')]);

vaciarBuzon();
caso('6', '?para vacío o con espacios: va al admin', [$ENVIADO('admin@test.com'), $ENVIADO('admin@test.com')],
    [llamar(['para' => '']), llamar(['para' => '   '])]);

vaciarBuzon();
$r = llamar(['para' => '  otro@test.com  ']);
caso('7', '?para con espacios alrededor: se quitan', [$ENVIADO('otro@test.com'), ['<otro@test.com>']],
    [$r, array_column(recibidos(), 'sobrePara')]);

vaciarBuzon();
caso('7', 'para en un formulario (como @RequestParam)', $ENVIADO('otro@test.com'), llamar([], ['para' => 'otro@test.com']));

vaciarBuzon();
configurar(['correo.host' => '']);
caso('8', 'Sin servidor SMTP: 503 CORREO_NO_CONFIGURADO y no se escribe nada',
    [[503, ['codigo' => 'CORREO_NO_CONFIGURADO',
        'mensaje' => 'No hay servidor de correo configurado (MAIL_HOST): los correos solo se escriben en la consola',
        'campos' => null]], ''],
    [llamar(), leerArchivo('correos-local.log')]);

configurar(['correo.host' => '127.0.0.1', 'correo.puerto' => 1]);
$inicio = microtime(true);
$r = llamar();
$segundos = microtime(true) - $inicio;
caso('9', 'El servidor de correo no responde: 503 CORREO_NO_ENVIADO con el error, en menos de 11 s',
    [503, 'CORREO_NO_ENVIADO', true, true],
    [...$codigo($r), str_starts_with($r[1]['mensaje'] ?? '', 'El servidor de correo ha rechazado el envío: '),
        $segundos < 11]);

vaciarBuzon();
configurar(['correo.password' => 'mala']);
caso('10', 'Contraseña SMTP mala: 503 CORREO_NO_ENVIADO y no sale nada', [503, 'CORREO_NO_ENVIADO', 0],
    [...$codigo(llamar()), count(recibidos())]);

configurar();
vaciarBuzon();
caso('11', '?para=no-es-email: 503 CORREO_NO_ENVIADO', [503, 'CORREO_NO_ENVIADO', 0],
    [...$codigo(llamar(['para' => 'no-es-email'])), count(recibidos())]);

$r = llamar(['para' => 'rechaza@test.com']);
caso('11', 'El servidor rechaza el destinatario: 503 CORREO_NO_ENVIADO con su error', [503, 'CORREO_NO_ENVIADO', [], 0],
    [...$codigo($r), faltan($r[1]['mensaje'] ?? null, 'rechaza@test.com'), count(recibidos())]);

echo "  ---    12  Llega a Gmail y a Outlook con el logo y sin ir a spam: A MANO, con el SMTP de verdad\n";

// ===================== Los correos (CorreoServiceTest.java) =====================

echo "\nPlantillas y envío\n";
configurar();

vaciarBuzon();
$enlace = 'http://localhost:8080/api/auth/verificar?token=abc&x=1';
enviarVerificacion('ana@test.com', 'Ana <b>', $enlace);
$c = recibidos()[0] ?? null;
caso('13', 'Verificación: remitente con nombre y asunto', [true, true, 'Confirma tu cuenta · El hilo que nos une'],
    [str_contains($c['de'] ?? '', 'concurso@test.com'), str_contains($c['de'] ?? '', 'El hilo que nos une'),
        $c['asunto'] ?? null]);
caso('13', 'Verificación: texto plano con el enlace y el nombre tal cual', [],
    faltan($c['texto'] ?? null, $enlace, 'Hola Ana <b>:', 'concurso de jerséis navideños', '¡Gracias por apuntarte!'));
caso('13', 'Verificación: HTML con el botón y lo del usuario escapado', [[], false],
    [faltan($c['html'] ?? null, 'href="http://localhost:8080/api/auth/verificar?token=abc&amp;x=1"',
        'Hola Ana &lt;b&gt;:', 'concurso de jerséis navideños'), str_contains($c['html'] ?? '', 'Ana <b>')]);

$logo = null;
foreach ($c['partes'] ?? [] as $parte) {
    if (($parte['cabeceras']['content-id'] ?? null) === '<logo>') {
        $logo = $parte;
    }
}
caso('14', 'El logo va dentro del correo: cid:logo, PNG, inline (no adjunto)', [true, true, true, true, true],
    [str_contains($c['html'] ?? '', 'src="cid:logo"'), $logo !== null,
        str_starts_with($logo['cabeceras']['content-type'] ?? '', 'image/png'),
        str_starts_with($logo['cabeceras']['content-disposition'] ?? '', 'inline'),
        ($logo['contenido'] ?? null) === file_get_contents(dirname(__DIR__, 2) . '/src/correo/logo.png')]);

vaciarBuzon();
$enlace = 'http://localhost:8080/restablecer-password.html?token=xyz';
enviarRecuperacionPassword('ana@test.com', 'Ana', $enlace);
$c = recibidos()[0] ?? null;
caso('15', 'Recuperar contraseña: asunto, enlace, caducidad y la ñ escapada en el HTML',
    ['Cambia tu contraseña · El hilo que nos une', [], []],
    [$c['asunto'] ?? null, faltan($c['texto'] ?? null, $enlace, 'caduca en 1 hora'),
        faltan($c['html'] ?? null, 'href="' . $enlace . '"', 'Poner una contrase&ntilde;a nueva')]);

vaciarBuzon();
$todos = [['email' => 'ana@test.com', 'nombre' => 'Ana'], ['email' => 'beto@test.com', 'nombre' => 'Beto']];
// 13 de diciembre a las 11:00 UTC = a las 12:00 en España
foreach (mensajesVotacionAbierta($todos, '2026-12-13T11:00:00Z', 'https://web.test') as $mensaje) {
    enviarMensaje($mensaje);
}
$c = recibidos();
caso('16', 'Votación abierta: un correo a cada uno, con la fecha en hora de España',
    [2, '¡Ya puedes votar! · El hilo que nos une', [], []],
    [count($c), $c[0]['asunto'] ?? null,
        faltan($c[0]['texto'] ?? null, 'Hola Ana:', 'mira los jerséis', 'Tienes hasta el 13 de diciembre a las 12:00.'),
        faltan($c[1]['texto'] ?? null, 'Hola Beto:')]);

vaciarBuzon();
$premios = [['premio' => 'El favorito del público', 'autor' => 'Beto'], ['premio' => 'El más navideño', 'autor' => null]];
foreach (mensajesResultados($todos, $premios, ['beto@test.com' => 'El favorito del público'], 'https://web.test') as $mensaje) {
    enviarMensaje($mensaje);
}
[$paraAna, $paraBeto] = array_pad(recibidos(), 2, null);
caso('17', 'Resultados: los demás reciben la lista (desierto incluido) sin enhorabuena',
    ['¡Ya tenemos ganadores! · El hilo que nos une', [], false],
    [$paraAna['asunto'] ?? null, faltan($paraAna['texto'] ?? null, '- El favorito del público: Beto', '- El más navideño: Desierto'),
        str_contains($paraAna['texto'] ?? 'Enhorabuena', 'Enhorabuena')]);
caso('17', 'Resultados: el ganador recibe su asunto y su enhorabuena',
    ['¡Has ganado «El favorito del público»! · El hilo que nos une', []],
    [$paraBeto['asunto'] ?? null, faltan($paraBeto['texto'] ?? null, '¡Enhorabuena! Tu jersey ha ganado «El favorito del público».')]);

vaciarBuzon();
enviarVotoAnulado('ana@test.com', 'Ana', 1, 'El jersey se ha retirado del concurso.');
caso('18', 'Voto anulado: el motivo y que se puede volver a votar', [],
    faltan(recibidos()[0]['texto'] ?? null, 'Tu voto ya no cuenta.', 'Motivo: El jersey se ha retirado del concurso.',
        'puedes volver a votar a otro jersey'));

vaciarBuzon();
enviarJerseyEliminado('beto@test.com', 'Beto', 'Foto borrosa', false);
$c = recibidos()[0] ?? null;
caso('19', 'Jersey retirado fuera de SUBIDA: asunto, motivo, título y no puede resubir',
    ['Hemos retirado tu jersey del concurso · El hilo que nos une', [], []],
    [$c['asunto'] ?? null, faltan($c['texto'] ?? null, 'Motivo: Foto borrosa', 'no podrás subir otra foto'),
        faltan($c['html'] ?? null, '>Hemos retirado tu jersey</h1>')]);

echo "  ---    20  Esperar al commit: no aplica en PHP; quien llama envía después de commit()\n";

vaciarBuzon();
configurar(['correo.remitente' => '', 'correo.usuario' => 'concurso.jerseys@gmail.com']);
enviarVerificacion('ana@test.com', 'Ana', 'http://enlace');
caso('21', 'Sin remitente se usa la cuenta SMTP', true, str_contains(recibidos()[0]['de'] ?? '', 'concurso.jerseys@gmail.com'));

vaciarBuzon();
configurar(['correo.host' => '127.0.0.1', 'correo.puerto' => 1]);
$lanza = fn(callable $f) => (function () use ($f) {
    try {
        $f();
        return 'no lanza';
    } catch (Throwable $e) {
        return 'lanza';
    }
})();
caso('22', 'Servidor caído: un correo normal no rompe la operación, solo se apunta en el log', ['no lanza', []],
    [$lanza(fn() => enviarVerificacion('ana@test.com', 'Ana', 'http://enlace')),
        faltan(leerArchivo('php-errores.log'), 'No se pudo enviar el correo «Confirma tu cuenta · El hilo que nos une» a ana@test.com')]);
caso('22', 'Servidor caído: enviarMensaje() lanza el error (la parte 13 reintenta)', 'lanza',
    $lanza(fn() => enviarMensaje(mensajePrueba('ana@test.com'))));

vaciarBuzon();
configurar(['correo.host' => '', 'correo.obligatorio' => true]);
$antesLocal = leerArchivo('correos-local.log');
caso('23', 'Sin SMTP y correo.obligatorio (como el Java, que no arrancaba): exigirCorreoSiEsObligatorio() y enviarMensaje() fallan, y no se escribe nada',
    ['lanza', 'lanza', 'no lanza', true],
    [$lanza(fn() => exigirCorreoSiEsObligatorio()),
        $lanza(fn() => enviarMensaje(mensajeVerificacion('ana@test.com', 'Ana', 'http://x/verificar?token=t0'))),
        $lanza(fn() => enviarVerificacion('ana@test.com', 'Ana', 'http://x/verificar?token=t0')),
        leerArchivo('correos-local.log') === $antesLocal]);

configurar(['correo.host' => '', 'url_publica' => 'https://elhiloquenosune.es']);
caso('23', 'Sin SMTP en una web con https (el hosting): obligatorio aunque falte correo.obligatorio',
    ['lanza'], [$lanza(fn() => exigirCorreoSiEsObligatorio())]);

vaciarBuzon();
configurar(['correo.host' => '']);
caso('24', 'Sin SMTP (desarrollo): el correo se escribe en el archivo y no falla',
    ['no lanza', []],
    [$lanza(fn() => enviarVerificacion('ana@test.com', 'Ana', 'http://localhost/verificar?token=t1')),
        faltan(leerArchivo('correos-local.log'), 'CORREO (no enviado: no hay SMTP configurado)', 'Para: ana@test.com',
            'Asunto: Confirma tu cuenta · El hilo que nos une', 'http://localhost/verificar?token=t1')]);

configurar();
vaciarBuzon();
enviarJerseyEliminado('beto@test.com', 'Beto', 'Foto borrosa', true);
caso('25', 'Jersey retirado en SUBIDA: puede subir otra foto', [],
    faltan(recibidos()[0]['texto'] ?? null, 'Todavía está abierto el plazo de subida, así que puedes subir otra foto.'));

vaciarBuzon();
foreach (mensajesVotacionCerrada($todos, '2026-12-16 11:00:00', 'https://web.test') as $mensaje) {
    enviarMensaje($mensaje);
}
$c = recibidos()[0] ?? null;
caso('26', 'Votación cerrada: asunto y fecha de resultados (texto de la base de datos)',
    [2, 'Se ha cerrado la votación · El hilo que nos une', []],
    [count(recibidos()), $c['asunto'] ?? null, faltan($c['texto'] ?? null, 'Los ganadores se publican el 16 de diciembre a las 12:00.')]);

caso('27', 'Avisos con la lista vacía: ningún mensaje', [[], [], []],
    [mensajesVotacionAbierta([], '2026-12-13T11:00:00Z', 'x'), mensajesVotacionCerrada([], '2026-12-16T11:00:00Z', 'x'),
        mensajesResultados([], $premios, [], 'x')]);

vaciarBuzon();
enviarJerseyEliminado('beto@test.com', '<script>alert(1)</script>', 'a & <b>b</b>', false);
$c = recibidos()[0] ?? null;
caso('28', 'Lo que escribe el usuario: escapado en el HTML, tal cual en el texto', [[], false, []],
    [faltan($c['html'] ?? null, 'Hola &lt;script&gt;alert(1)&lt;/script&gt;:', 'a &amp; &lt;b&gt;b&lt;/b&gt;'),
        str_contains($c['html'] ?? '<script>', '<script>'), faltan($c['texto'] ?? null, 'Hola <script>alert(1)</script>:', 'Motivo: a & <b>b</b>')]);

caso('29', 'Fechas: día sin cero, hora de España en invierno y en verano, DateTime o texto',
    ['6 de diciembre a las 12:00', '1 de julio a las 12:00', '13 de diciembre a las 12:00'],
    [fechaCorreo('2026-12-06T11:00:00Z'), fechaCorreo('2026-07-01 10:00:00'),
        fechaCorreo(new DateTimeImmutable('2026-12-13 11:00:00', new DateTimeZone('UTC')))]);

vaciarBuzon();
foreach (mensajesResultados([['email' => 'ana@test.com', 'nombre' => 'Ana']], [], ['ana@test.com' => "Premio\r\nBcc: espia@test.com"], 'x') as $mensaje) {
    enviarMensaje($mensaje);
}
$c = recibidos()[0] ?? null;
caso('30', 'Un salto de línea en el asunto no crea cabeceras nuevas', [false, '<ana@test.com>'],
    [isset($c['cabeceras']['bcc']), $c['sobrePara'] ?? null]);

// ===================== Resultado =====================

echo "\n" . ($fallos === 0 ? "Todo bien: $total comprobaciones" : "$fallos de $total comprobaciones FALLAN") . "\n";
exit($fallos === 0 ? 0 : 1);
