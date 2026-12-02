<?php
/**
 * Comprobación del hosting (parte 5). HERRAMIENTA TEMPORAL: no forma parte de la API.
 *
 * Revisa en el propio hosting la lista "Riesgos y hosting" del plan de migración: versión de
 * PHP, extensiones, límites de subida y memoria, base de datos, correo (puerto 587 y STARTTLS),
 * salida HTTPS a Google y Cloudflare, cron, .htaccess y mod_rewrite, que /imagenes/ no ejecute
 * nada, que la cabecera Authorization y los métodos PUT/PATCH/DELETE lleguen a PHP, y que no se
 * puedan descargar config.php, src/, sql/...
 *
 * Uso (detalle en docs/DESPLIEGUE.md):
 *   1. Copiar comprobar-hosting.config.ejemplo.php como comprobar-hosting.config.php y rellenarlo.
 *   2. Subir los dos archivos por FTP a la carpeta pública y abrir https://<dominio>/comprobar-hosting.php
 *   3. Prueba del cron: programar "php <ruta>/comprobar-hosting.php cron" cada minuto.
 *   4. Al terminar, BORRAR del hosting los dos archivos y comprobar-hosting-cron.log.
 *
 * No usa src/nucleo/: tiene que funcionar antes de que haya nada más subido.
 */

declare(strict_types=1);

date_default_timezone_set('UTC');
ini_set('display_errors', '0');
ini_set('log_errors', '1');

const MB = 1048576;
const FOTO_MAXIMA = 10 * MB;      // spring.servlet.multipart.max-file-size=10MB
const PETICION_MAXIMA = 21 * MB;  // spring.servlet.multipart.max-request-size=21MB (dos fotos)
const MEMORIA_MINIMA = 256 * MB;  // GD necesita mucha memoria para reducir una foto de móvil
const ARCHIVO_CONFIG = __DIR__ . '/comprobar-hosting.config.php';
const LOG_CRON = __DIR__ . '/comprobar-hosting-cron.log';
const PREFIJO = '_prueba-hosting';
const EXTENSIONES_EJECUTABLES = ['php', 'phtml', 'php5', 'phar'];

/** Lo que se va comprobando: [grupo, comprobación, OK|AVISO|FALLO|INFO, detalle]. */
final class Informe
{
    /** @var list<array{0: string, 1: string, 2: string, 3: string}> */
    public array $filas = [];

    public function add(string $grupo, string $nombre, string $estado, string $detalle = ''): void
    {
        $this->filas[] = [$grupo, $nombre, $estado, $detalle];
    }
}

// ---------------------------------------------------------------------------------------------
// Entrada
// ---------------------------------------------------------------------------------------------

function principal(): void
{
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex, nofollow');

    $config = leerConfig();
    if ($config === null) {
        http_response_code(503);
        header('Content-Type: text/plain; charset=utf-8');
        echo "Falta comprobar-hosting.config.php junto a este script, o su 'clave' tiene menos de 24 caracteres, o falta 'caduca'.\n";
        return;
    }
    if (gmdate('Y-m-d') > $config['caduca']) {
        http_response_code(404);
        return;
    }

    $metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $prueba = $_GET['prueba'] ?? null;

    if (is_string($prueba)) {
        if (!claveValida($config, $_SERVER['HTTP_X_CLAVE'] ?? null)) {
            sleep(2);
            json(['error' => 'clave'], 403);
        }
        if ($prueba === 'eco') {
            pruebaEco();
        }
        if ($prueba === 'subida') {
            pruebaSubida();
        }
        if ($metodo !== 'POST') {
            json(['error' => 'metodo'], 405);
        }
        if ($prueba === 'preparar') {
            prepararArchivos($config);
        }
        if ($prueba === 'limpiar') {
            borrarArchivosDePrueba($config);
            json(['ok' => true]);
        }
        json(['error' => 'prueba desconocida'], 404);
    }

    $clave = $_POST['clave'] ?? null;
    if ($metodo !== 'POST' || !is_string($clave)) {
        formulario(null);
        return;
    }
    if (!claveValida($config, $clave)) {
        sleep(2);
        http_response_code(403);
        formulario('Clave incorrecta');
        return;
    }
    pagina($config, $clave, comprobacionesDelServidor($config));
}

/** @return array<string, mixed>|null */
function leerConfig(): ?array
{
    if (!is_file(ARCHIVO_CONFIG)) {
        return null;
    }
    $c = require ARCHIVO_CONFIG;
    if (!is_array($c)
        || !is_string($c['clave'] ?? null) || strlen($c['clave']) < 24
        || !is_string($c['caduca'] ?? null) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $c['caduca']) !== 1) {
        return null;
    }
    $c['bd'] = (array) ($c['bd'] ?? []) + ['host' => '', 'puerto' => 3306, 'nombre' => '', 'usuario' => '', 'password' => ''];
    $c['smtp'] = (array) ($c['smtp'] ?? []) + ['host' => 'mail.victoriafp.com', 'puerto' => 587];
    $c['imagenes'] = (array) ($c['imagenes'] ?? []) + ['carpeta' => '', 'url' => '/imagenes/'];
    if ((string) $c['imagenes']['carpeta'] === '') {
        $c['imagenes']['carpeta'] = rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), '/\\') . '/imagenes';
    }
    $c['imagenes']['carpeta'] = rtrim((string) $c['imagenes']['carpeta'], '/\\');
    $c['imagenes']['url'] = '/' . trim((string) $c['imagenes']['url'], '/') . '/';
    $c['urls_privadas'] = array_values(array_filter((array) ($c['urls_privadas'] ?? []), 'is_string'));
    $c['api_prueba'] = (string) ($c['api_prueba'] ?? '/api/fase');
    return $c;
}

/** @param array<string, mixed> $config */
function claveValida(array $config, mixed $dada): bool
{
    return is_string($dada) && hash_equals($config['clave'], $dada);
}

/** @param array<string, mixed> $datos */
function json(array $datos, int $estado = 200): never
{
    http_response_code($estado);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function h(string $texto): string
{
    return htmlspecialchars($texto, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Para meter un valor dentro de un <script> sin que pueda cerrarlo. */
function js(mixed $valor): string
{
    return json_encode($valor, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/** "10M" → bytes. -1 = sin límite. */
function bytes(string|false $valor): int
{
    $valor = trim((string) $valor);
    if ($valor === '') {
        return 0;
    }
    if ($valor === '-1') {
        return -1;
    }
    $numero = (int) $valor;
    return match (strtolower(substr($valor, -1))) {
        'g' => $numero * 1024 * MB,
        'm' => $numero * MB,
        'k' => $numero * 1024,
        default => $numero,
    };
}

function enMb(int $bytes): string
{
    return $bytes < 0 ? 'sin límite' : round($bytes / MB, 1) . ' MB';
}

function primeraLinea(string $texto): string
{
    return trim(explode("\n", $texto, 2)[0]);
}

function urlDeEstaCarpeta(): string
{
    return rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
}

// ---------------------------------------------------------------------------------------------
// Comprobaciones que hace PHP en el servidor
// ---------------------------------------------------------------------------------------------

/** @param array<string, mixed> $config */
function comprobacionesDelServidor(array $config): Informe
{
    $inf = new Informe();
    comprobarPhp($inf);
    comprobarLimites($inf);
    comprobarCarpetas($inf, $config);
    comprobarConexion($inf);
    comprobarBd($inf, $config['bd']);
    comprobarCorreo($inf, $config['smtp']);
    comprobarHttpsSaliente($inf);
    comprobarCron($inf);
    return $inf;
}

function comprobarPhp(Informe $inf): void
{
    $inf->add('PHP', 'Versión (mínimo 8.1)', version_compare(PHP_VERSION, '8.1.0', '>=') ? 'OK' : 'FALLO', PHP_VERSION);
    $inf->add('PHP', '64 bits (ids BIGINT)', PHP_INT_SIZE === 8 ? 'OK' : 'FALLO', (PHP_INT_SIZE * 8) . ' bits');
    $inf->add('PHP', 'Servidor web', 'INFO', ($_SERVER['SERVER_SOFTWARE'] ?? '?') . ' · SAPI ' . PHP_SAPI);

    $usos = [
        'pdo_mysql' => 'base de datos (parte 2)',
        'gd' => 'fotos (parte 8)',
        'fileinfo' => 'saber si un archivo es una imagen (parte 8)',
        'openssl' => 'JWT, STARTTLS, HTTPS',
        'curl' => 'CAPTCHA y Google (partes 4 y 11)',
        'mbstring' => 'textos UTF-8',
    ];
    foreach ($usos as $extension => $uso) {
        $inf->add('Extensiones', $extension, extension_loaded($extension) ? 'OK' : 'FALLO', $uso);
    }
    if (extension_loaded('gd')) {
        $gd = gd_info();
        $inf->add('Extensiones', 'gd con JPEG', !empty($gd['JPEG Support']) ? 'OK' : 'FALLO', (string) ($gd['GD Version'] ?? ''));
        $inf->add('Extensiones', 'gd con PNG', !empty($gd['PNG Support']) ? 'OK' : 'FALLO');
        $inf->add('Extensiones', 'gd con WebP', 'INFO', !empty($gd['WebP Support']) ? 'sí' : 'no');
    }
    $inf->add('Extensiones', 'exif', 'INFO', extension_loaded('exif') ? 'sí (sirve para girar las fotos de móvil)' : 'no');

    $funciones = ['stream_socket_client', 'stream_socket_enable_crypto', 'curl_exec', 'set_time_limit', 'random_bytes', 'password_hash'];
    $faltan = array_values(array_filter($funciones, static fn (string $f): bool => !function_exists($f)));
    $inf->add('PHP', 'Funciones necesarias', $faltan === [] ? 'OK' : 'FALLO', $faltan === [] ? implode(', ', $funciones) : 'Desactivadas: ' . implode(', ', $faltan));
    $inf->add('PHP', 'Composer', 'INFO', 'No se puede comprobar desde la web: se sube la carpeta vendor/ por FTP');
}

function comprobarLimites(Informe $inf): void
{
    $subida = bytes(ini_get('upload_max_filesize'));
    $inf->add('Límites', 'upload_max_filesize ≥ 10 MB', $subida < 0 || $subida >= FOTO_MAXIMA ? 'OK' : 'FALLO', (string) ini_get('upload_max_filesize'));

    $post = bytes(ini_get('post_max_size'));
    $inf->add('Límites', 'post_max_size ≥ 21 MB', $post <= 0 || $post >= PETICION_MAXIMA ? 'OK' : 'FALLO', (string) ini_get('post_max_size') . ($post === 0 ? ' (sin límite)' : ''));

    $memoria = bytes(ini_get('memory_limit'));
    $inf->add('Límites', 'memory_limit ≥ 256 MB', $memoria < 0 || $memoria >= MEMORIA_MINIMA ? 'OK' : 'FALLO', (string) ini_get('memory_limit'));

    $inf->add('Límites', 'file_uploads activado', filter_var(ini_get('file_uploads'), FILTER_VALIDATE_BOOLEAN) ? 'OK' : 'FALLO');
    $maxArchivos = (int) ini_get('max_file_uploads');
    $inf->add('Límites', 'max_file_uploads ≥ 2', $maxArchivos >= 2 ? 'OK' : 'FALLO', (string) $maxArchivos);
    $inf->add('Límites', 'max_execution_time', 'INFO', ini_get('max_execution_time') . ' s (el cron de la parte 13 manda unos 10 correos por vuelta)');

    $mostrar = strtolower(trim((string) get_cfg_var('display_errors')));
    $encendido = in_array($mostrar, ['1', 'on', 'stdout', 'stderr', 'true', 'yes'], true);
    $inf->add('Límites', 'display_errors del hosting', $encendido ? 'AVISO' : 'OK', $encendido
        ? 'Encendido en el hosting: el código tiene que apagarlo al empezar (parte 11)'
        : 'Apagado');
    $inf->add('Límites', 'open_basedir', 'INFO', (string) ini_get('open_basedir') !== '' ? (string) ini_get('open_basedir') : 'sin límite');
    $inf->add('Límites', 'Zona horaria de PHP (php.ini)', 'INFO', (ini_get('date.timezone') ?: 'sin poner') . ' · el código fija UTC');
}

/** @param array<string, mixed> $config */
function comprobarCarpetas(Informe $inf, array $config): void
{
    $publica = rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), '/\\');
    $inf->add('Carpetas', 'Carpeta pública', 'INFO', $publica !== '' ? $publica : '?');
    $inf->add('Carpetas', 'Este script está en', 'INFO', __DIR__);

    $encima = dirname($publica);
    if ($publica !== '' && @is_dir($encima) && @is_writable($encima)) {
        $inf->add('Carpetas', 'Carpeta fuera de la pública para config.php y src/', 'OK', $encima);
    } else {
        $inf->add('Carpetas', 'Carpeta fuera de la pública para config.php y src/', 'AVISO',
            'PHP no puede escribir en ' . ($encima !== '' ? $encima : '?') . ' (o open_basedir no deja). Mirad en el FTP si hay una carpeta privada; si no, config.php y src/ van dentro con reglas que los bloqueen');
    }

    $imagenes = (string) $config['imagenes']['carpeta'];
    if (!@is_dir($imagenes)) {
        $inf->add('Carpetas', 'Carpeta de las fotos', 'AVISO', "No existe $imagenes: creadla (parte 8) para probar /imagenes/");
    } elseif (!@is_writable($imagenes)) {
        $inf->add('Carpetas', 'Carpeta de las fotos', 'FALLO', "PHP no puede escribir en $imagenes");
    } else {
        $inf->add('Carpetas', 'Carpeta de las fotos', 'OK', "$imagenes (PHP puede escribir)");
    }

    $temporal = (string) (ini_get('upload_tmp_dir') ?: sys_get_temp_dir());
    $inf->add('Carpetas', 'Carpeta temporal de subidas', @is_writable($temporal) ? 'OK' : 'AVISO', $temporal);
}

function comprobarConexion(Informe $inf): void
{
    $https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
        || strtolower((string) ($_SERVER['REQUEST_SCHEME'] ?? '')) === 'https';
    $inf->add('Conexión', 'Esta página ha llegado por HTTPS', $https ? 'OK' : 'FALLO', $https ? '' : 'Activad el certificado y la redirección de http a https');

    $cloudflare = isset($_SERVER['HTTP_CF_RAY']);
    $inf->add('Conexión', 'Pasa por Cloudflare', 'INFO', $cloudflare
        ? 'Sí: la IP real del visitante viene en CF-Connecting-IP (parte 11)'
        : 'No (no llega la cabecera CF-Ray)');

    $cabeceras = [];
    foreach (['HTTP_CF_CONNECTING_IP' => 'CF-Connecting-IP', 'HTTP_X_FORWARDED_FOR' => 'X-Forwarded-For', 'HTTP_X_REAL_IP' => 'X-Real-IP'] as $clave => $nombre) {
        if (!empty($_SERVER[$clave])) {
            $cabeceras[] = $nombre;
        }
    }
    $remota = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $publica = filter_var($remota, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    $inf->add('Conexión', 'IP del visitante', 'INFO',
        'REMOTE_ADDR es ' . ($publica ? 'pública' : 'privada (hay un proxy delante)')
        . ' · cabeceras con IP: ' . ($cabeceras === [] ? 'ninguna' : implode(', ', $cabeceras)));
    $inf->add('Conexión', 'Hora del servidor (UTC)', 'INFO', gmdate('Y-m-d H:i:s'));
}

/** @param array<string, mixed> $bd */
function comprobarBd(Informe $inf, array $bd): void
{
    if ((string) $bd['usuario'] === '') {
        $inf->add('Base de datos', 'Conexión', 'AVISO', 'Sin usuario en la config: no se prueba');
        return;
    }
    if (!extension_loaded('pdo_mysql')) {
        $inf->add('Base de datos', 'Conexión', 'FALLO', 'Falta pdo_mysql');
        return;
    }
    try {
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', (string) $bd['host'], (int) $bd['puerto'], (string) $bd['nombre']);
        $pdo = new PDO($dsn, (string) $bd['usuario'], (string) $bd['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 5,
        ]);
    } catch (PDOException $e) {
        $inf->add('Base de datos', 'Conexión', 'FALLO', 'No conecta: ' . $e->getMessage());
        return;
    }
    $inf->add('Base de datos', 'Conexión con PDO', 'OK', (string) $bd['host']);

    try {
        // Lo mismo que hará src/nucleo/Bd.php (parte 2): UTC y READ COMMITTED
        $pdo->exec("SET time_zone = '+00:00'");
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');

        $v = $pdo->query('SELECT VERSION() AS version, @@version_comment AS tipo, @@character_set_server AS juego,
                @@collation_server AS cotejo, @@default_storage_engine AS motor, @@sql_mode AS modo,
                NOW() AS ahora, UTC_TIMESTAMP() AS utc')->fetch();
        $inf->add('Base de datos', 'Versión', 'INFO', $v['version'] . ' · ' . $v['tipo']);
        $inf->add('Base de datos', 'Juego de caracteres utf8mb4', $v['juego'] === 'utf8mb4' ? 'OK' : 'AVISO', $v['juego'] . ' / ' . $v['cotejo'] . ' (el esquema fija utf8mb4 en cada tabla)');
        $inf->add('Base de datos', 'Motor InnoDB (FOR UPDATE y claves ajenas)', strcasecmp((string) $v['motor'], 'InnoDB') === 0 ? 'OK' : 'AVISO', (string) $v['motor']);
        $inf->add('Base de datos', 'sql_mode', 'INFO', (string) $v['modo']);

        $diferencia = abs(strtotime((string) $v['ahora']) - time());
        $inf->add('Base de datos', 'Hora en UTC (SET time_zone)', $v['ahora'] === $v['utc'] && $diferencia <= 5 ? 'OK' : 'AVISO',
            "NOW() = {$v['ahora']} · UTC_TIMESTAMP() = {$v['utc']} · diferencia con PHP: {$diferencia} s");

        try {
            $aislamiento = (string) $pdo->query('SELECT @@transaction_isolation')->fetchColumn();
        } catch (PDOException) {
            $aislamiento = (string) $pdo->query('SELECT @@tx_isolation')->fetchColumn(); // MariaDB antigua (XAMPP)
        }
        $inf->add('Base de datos', 'READ COMMITTED', $aislamiento === 'READ-COMMITTED' ? 'OK' : 'FALLO', $aislamiento);

        $tablas = (int) $pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
        $inf->add('Base de datos', 'Tablas', 'INFO', $tablas === 0 ? '0: todavía no se ha cargado sql/esquema.sql' : (string) $tablas);

        $permisos = strtoupper(implode(' ', $pdo->query('SHOW GRANTS FOR CURRENT_USER()')->fetchAll(PDO::FETCH_COLUMN)));
        $necesarios = ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'ALTER', 'INDEX', 'REFERENCES', 'DROP'];
        $faltan = str_contains($permisos, 'ALL PRIVILEGES') ? [] : array_values(array_filter($necesarios, static fn (string $p): bool => !str_contains($permisos, $p)));
        $inf->add('Base de datos', 'Permisos para cargar el esquema', $faltan === [] ? 'OK' : 'AVISO', $faltan === [] ? 'Completos' : 'Puede faltar: ' . implode(', ', $faltan));

        $c = $pdo->query("SELECT 'jose@x.es' = 'josé@x.es' AS normal, 'jose@x.es' = 'josé@x.es' COLLATE utf8mb4_bin AS bin")->fetch();
        $inf->add('Base de datos', 'utf8mb4_bin distingue jose@ de josé@', (int) $c['bin'] === 0 ? 'OK' : 'FALLO',
            'Sin utf8mb4_bin son ' . ((int) $c['normal'] === 1 ? 'iguales (por eso los emails llevan utf8mb4_bin)' : 'distintos'));
    } catch (PDOException $e) {
        $inf->add('Base de datos', 'Consultas', 'FALLO', $e->getMessage());
        return;
    }

    comprobarVotoUnico($inf, $pdo);
}

/**
 * El truco del esquema para el índice parcial de la V9 (un voto válido por usuario):
 * una columna calculada que vale NULL en los votos anulados, con índice único.
 * Se prueba en una tabla TEMPORAL: no toca nada de la base de datos.
 */
function comprobarVotoUnico(Informe $inf, PDO $pdo): void
{
    $nombre = 'Un voto válido por persona (columna calculada + índice único)';
    try {
        $pdo->exec('CREATE TEMPORARY TABLE _prueba_hosting (
            id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            usuario_id BIGINT NOT NULL,
            anulado BOOLEAN NOT NULL DEFAULT FALSE,
            usuario_si_valido BIGINT GENERATED ALWAYS AS (CASE WHEN anulado THEN NULL ELSE usuario_id END) STORED,
            UNIQUE KEY uk_prueba_hosting (usuario_si_valido)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    } catch (PDOException $e) {
        $inf->add('Base de datos', $nombre, 'AVISO', 'No se pudo crear la tabla temporal (¿falta el permiso CREATE TEMPORARY TABLES?): ' . $e->getMessage());
        return;
    }
    try {
        $insertar = $pdo->prepare('INSERT INTO _prueba_hosting (usuario_id, anulado) VALUES (?, ?)');
        $insertar->execute([1, 1]); // un voto anulado
        try {
            $insertar->execute([1, 0]); // un voto válido después del anulado: se tiene que poder
        } catch (PDOException $e) {
            $inf->add('Base de datos', $nombre, 'FALLO', 'Un voto tras uno anulado da error: ' . $e->getMessage());
            return;
        }
        try {
            $insertar->execute([1, 0]); // segundo voto válido: tiene que dar duplicado
            $inf->add('Base de datos', $nombre, 'FALLO', 'Un segundo voto válido NO da error');
        } catch (PDOException $e) {
            $duplicado = (int) ($e->errorInfo[1] ?? 0) === 1062;
            $inf->add('Base de datos', $nombre, $duplicado ? 'OK' : 'FALLO', $duplicado
                ? 'Tras uno anulado se puede votar; un segundo voto válido da 1062 (duplicado)'
                : 'Error inesperado: ' . $e->getMessage());
        }

        $pdo->beginTransaction();
        $pdo->query('SELECT id FROM _prueba_hosting WHERE usuario_id = 1 FOR UPDATE')->fetchAll();
        $pdo->commit();
        $inf->add('Base de datos', 'SELECT ... FOR UPDATE', 'OK');
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $inf->add('Base de datos', $nombre, 'FALLO', $e->getMessage());
    } finally {
        try {
            $pdo->exec('DROP TEMPORARY TABLE IF EXISTS _prueba_hosting');
        } catch (PDOException) {
            // se borra sola al cerrar la conexión
        }
    }
}

/**
 * Solo comprueba que se llega al servidor de correo y que STARTTLS funciona con un certificado
 * válido. No inicia sesión ni manda nada: eso es POST /api/admin/correo/prueba (parte 6).
 *
 * @param array<string, mixed> $smtp
 */
function comprobarCorreo(Informe $inf, array $smtp): void
{
    $host = (string) $smtp['host'];
    $puerto = (int) $smtp['puerto'];
    if (!function_exists('stream_socket_client')) {
        $inf->add('Correo', "Conexión a $host:$puerto", 'FALLO', 'stream_socket_client está desactivada');
        return;
    }
    $contexto = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $host]]);
    $numero = 0;
    $texto = '';
    $s = @stream_socket_client("tcp://$host:$puerto", $numero, $texto, 10, STREAM_CLIENT_CONNECT, $contexto);
    if ($s === false) {
        $inf->add('Correo', "Conexión a $host:$puerto", 'FALLO', "No conecta ($numero $texto). El hosting puede bloquear el puerto $puerto hacia fuera");
        return;
    }
    stream_set_timeout($s, 10);
    $ehlo = 'EHLO ' . (preg_replace('/[^A-Za-z0-9.-]/', '', (string) ($_SERVER['SERVER_NAME'] ?? '')) ?: 'localhost');
    try {
        $saludo = leerSmtp($s);
        if (!str_starts_with($saludo, '220')) {
            $inf->add('Correo', "Conexión a $host:$puerto", 'FALLO', 'Respuesta inesperada: ' . primeraLinea($saludo));
            return;
        }
        $inf->add('Correo', "Conexión a $host:$puerto", 'OK', primeraLinea($saludo));

        $capacidades = comandoSmtp($s, $ehlo);
        if (stripos($capacidades, 'STARTTLS') === false) {
            $inf->add('Correo', 'STARTTLS', 'FALLO', 'El servidor no lo ofrece');
            return;
        }
        $respuesta = comandoSmtp($s, 'STARTTLS');
        if (!str_starts_with($respuesta, '220')) {
            $inf->add('Correo', 'STARTTLS', 'FALLO', primeraLinea($respuesta));
            return;
        }
        $metodos = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT
            | (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT') ? STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT : 0);
        if (@stream_socket_enable_crypto($s, true, $metodos) !== true) {
            $inf->add('Correo', 'STARTTLS', 'FALLO', 'Falla el cifrado: certificado no válido para ' . $host . ' o TLS anterior a 1.2');
            return;
        }
        $inf->add('Correo', 'STARTTLS con certificado válido', 'OK');

        $capacidades = comandoSmtp($s, $ehlo);
        $auth = preg_match('/^250[ -]AUTH\b(.*)$/mi', $capacidades, $m) === 1 ? trim($m[1]) : null;
        $inf->add('Correo', 'Admite usuario y contraseña (AUTH)', $auth !== null ? 'OK' : 'AVISO', $auth ?? 'No anuncia AUTH');
        comandoSmtp($s, 'QUIT');
    } finally {
        fclose($s);
    }
}

/** @param resource $s */
function leerSmtp($s): string
{
    $todo = '';
    while (($linea = fgets($s, 1024)) !== false) {
        $todo .= $linea;
        if (strlen($linea) < 4 || $linea[3] === ' ') {
            break;
        }
    }
    return $todo;
}

/** @param resource $s */
function comandoSmtp($s, string $comando): string
{
    fwrite($s, $comando . "\r\n");
    return leerSmtp($s);
}

/** Lo que necesitarán las partes 4 (claves públicas de Google) y 11 (Turnstile). No se manda ningún dato. */
function comprobarHttpsSaliente(Informe $inf): void
{
    if (!function_exists('curl_init')) {
        $inf->add('HTTPS saliente', 'curl', 'FALLO', 'Falta la extensión curl');
        return;
    }
    $pruebas = [
        ['Google: claves de los ID token (parte 4)', 'https://www.googleapis.com/oauth2/v3/certs', null, '"keys"'],
        ['Cloudflare Turnstile: CAPTCHA (parte 11)', 'https://challenges.cloudflare.com/turnstile/v0/siteverify', '', '"success"'],
    ];
    foreach ($pruebas as [$nombre, $url, $cuerpo, $marca]) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        if ($cuerpo !== null) {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $cuerpo);
        }
        $respuesta = curl_exec($ch);
        $codigo = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $fallo = curl_error($ch);
        unset($ch);
        if (!is_string($respuesta)) {
            $inf->add('HTTPS saliente', $nombre, 'FALLO', $fallo);
        } else {
            $inf->add('HTTPS saliente', $nombre, str_contains($respuesta, $marca) ? 'OK' : 'AVISO', "HTTP $codigo");
        }
    }
}

function comprobarCron(Informe $inf): void
{
    $comando = 'php ' . __FILE__ . ' cron';
    $lineas = is_file(LOG_CRON) ? (file(LOG_CRON, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
    if ($lineas === []) {
        $inf->add('Cron', 'Tareas programadas', 'AVISO', "Todavía no ha corrido. Programad cada minuto: $comando");
        return;
    }
    $horas = array_map(static fn (string $l): int => (int) strtotime(explode(' ', $l, 2)[0]), $lineas);
    $ultima = end($horas);
    $intervalo = count($horas) >= 2 ? $horas[count($horas) - 1] - $horas[count($horas) - 2] : null;
    $hace = time() - $ultima;
    $inf->add('Cron', 'Tareas programadas', $hace <= 180 ? 'OK' : 'AVISO',
        count($lineas) . ' ejecuciones · la última hace ' . $hace . ' s'
        . ($intervalo !== null ? ' · intervalo ' . $intervalo . ' s (hace falta 60)' : ''));
    // El PHP del cron (línea de comandos) puede ser otra versión que el de la web
    $version = (string) (explode(' PHP ', (string) end($lineas), 2)[1] ?? '?');
    $inf->add('Cron', 'Versión de PHP del cron (mínimo 8.1)', version_compare($version, '8.1.0', '>=') ? 'OK' : 'FALLO', $version);
}

/** CLI: lo que ejecuta el cron. Apunta la hora para que la página vea cada cuánto corre. */
function modoCron(array $argv): int
{
    if (($argv[1] ?? '') !== 'cron') {
        fwrite(STDERR, "Uso: php comprobar-hosting.php cron\n");
        return 1;
    }
    $lineas = is_file(LOG_CRON) ? (file(LOG_CRON, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
    $lineas[] = gmdate('Y-m-d\TH:i:s\Z') . ' PHP ' . PHP_VERSION;
    file_put_contents(LOG_CRON, implode("\n", array_slice($lineas, -50)) . "\n", LOCK_EX);
    return 0;
}

// ---------------------------------------------------------------------------------------------
// Pruebas que lanza el navegador (la página llama a ?prueba=...)
// ---------------------------------------------------------------------------------------------

/** Devuelve el método y si llegaron la cabecera Authorization y el cuerpo JSON. */
function pruebaEco(): never
{
    $authorization = null;
    $donde = null;
    foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $clave) {
        if (!empty($_SERVER[$clave])) {
            $authorization = (string) $_SERVER[$clave];
            $donde = '$_SERVER[\'' . $clave . '\']';
            break;
        }
    }
    if ($authorization === null && function_exists('getallheaders')) {
        foreach (getallheaders() as $nombre => $valor) {
            if (strcasecmp((string) $nombre, 'Authorization') === 0) {
                $authorization = (string) $valor;
                $donde = 'getallheaders()';
            }
        }
    }
    json([
        'metodo' => $_SERVER['REQUEST_METHOD'] ?? '?',
        'authorization' => $authorization === 'Bearer prueba-hosting',
        'donde' => $donde,
        'cuerpo' => file_get_contents('php://input') === '{"prueba":true}',
    ]);
}

/** Devuelve qué archivos han llegado y con qué error de PHP. PHP borra los temporales al acabar. */
function pruebaSubida(): never
{
    $archivos = [];
    foreach ($_FILES as $campo => $archivo) {
        if (is_array($archivo) && !is_array($archivo['error'] ?? null)) {
            $archivos[] = ['campo' => (string) $campo, 'bytes' => (int) ($archivo['size'] ?? 0), 'error' => (int) ($archivo['error'] ?? -1)];
        }
    }
    json(['bytesPeticion' => (int) ($_SERVER['CONTENT_LENGTH'] ?? 0), 'archivos' => $archivos]);
}

/**
 * Deja archivos de prueba para que el navegador los pida:
 *  - en /imagenes/: un .jpg y varios .php "disfrazados" que, si se ejecutan, escriben una marca;
 *  - una carpeta con un .htaccess que lo deniega todo (¿se leen los .htaccess?);
 *  - una carpeta con un .htaccess con RewriteRule (¿funciona mod_rewrite?).
 *
 * @param array<string, mixed> $config
 */
function prepararArchivos(array $config): never
{
    borrarArchivosDePrueba($config);
    $marca = bin2hex(random_bytes(8));
    $res = ['marca' => $marca, 'imagenes' => [], 'denegar' => null, 'reescribir' => null, 'errores' => []];

    $carpeta = (string) $config['imagenes']['carpeta'];
    $url = (string) $config['imagenes']['url'];
    if (@is_dir($carpeta) && @is_writable($carpeta)) {
        // Si se ejecuta, escribe "EJECUTADO-<marca>"; si se sirve como texto, esa cadena no aparece junta
        $codigo = "<?php echo 'EJECU' . 'TADO-$marca';\n";
        foreach (EXTENSIONES_EJECUTABLES as $extension) {
            $nombre = PREFIJO . '.' . $extension;
            if (@file_put_contents("$carpeta/$nombre", $codigo) !== false) {
                $res['imagenes'][$extension] = $url . $nombre;
            }
        }
        if (function_exists('imagecreatetruecolor')) {
            $imagen = imagecreatetruecolor(8, 8);
            if (@imagejpeg($imagen, "$carpeta/" . PREFIJO . '.jpg')) {
                $res['imagenes']['jpg'] = $url . PREFIJO . '.jpg';
            }
        }
    } else {
        $res['errores'][] = "La carpeta de las fotos ($carpeta) no existe o PHP no puede escribir en ella";
    }

    $base = urlDeEstaCarpeta();
    $denegar = __DIR__ . '/' . PREFIJO . '-denegar';
    if ((@mkdir($denegar) || is_dir($denegar))
        && @file_put_contents("$denegar/.htaccess", "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n") !== false
        && @file_put_contents("$denegar/secreto.txt", "SECRETO-$marca") !== false) {
        $res['denegar'] = "$base/" . PREFIJO . '-denegar/secreto.txt';
    } else {
        $res['errores'][] = 'No se pudo crear la carpeta de prueba del .htaccess junto al script';
    }

    $reescribir = __DIR__ . '/' . PREFIJO . '-reescribir';
    if ((@mkdir($reescribir) || is_dir($reescribir))
        && @file_put_contents("$reescribir/.htaccess", "RewriteEngine On\nRewriteRule ^origen$ destino.txt [L]\n") !== false
        && @file_put_contents("$reescribir/destino.txt", "REESCRITO-$marca") !== false) {
        $res['reescribir'] = "$base/" . PREFIJO . '-reescribir/origen';
    } else {
        $res['errores'][] = 'No se pudo crear la carpeta de prueba de mod_rewrite junto al script';
    }

    json($res);
}

/** Borra SOLO los archivos que crea prepararArchivos(), por su nombre exacto. */
function borrarArchivosDePrueba(array $config): void
{
    $carpeta = (string) $config['imagenes']['carpeta'];
    foreach ([...EXTENSIONES_EJECUTABLES, 'jpg'] as $extension) {
        $archivo = "$carpeta/" . PREFIJO . '.' . $extension;
        if (is_file($archivo)) {
            @unlink($archivo);
        }
    }
    foreach (['-denegar' => 'secreto.txt', '-reescribir' => 'destino.txt'] as $sufijo => $archivo) {
        $dir = __DIR__ . '/' . PREFIJO . $sufijo;
        foreach (['.htaccess', $archivo] as $nombre) {
            if (is_file("$dir/$nombre")) {
                @unlink("$dir/$nombre");
            }
        }
        if (is_dir($dir)) {
            @rmdir($dir);
        }
    }
}

// ---------------------------------------------------------------------------------------------
// HTML
// ---------------------------------------------------------------------------------------------

function cabeceraHtml(string $nonce): void
{
    header('Content-Type: text/html; charset=utf-8');
    header("Content-Security-Policy: default-src 'none'; script-src 'nonce-$nonce'; style-src 'nonce-$nonce'; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
    ?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Comprobación del hosting</title>
<style nonce="<?= h($nonce) ?>">
  body { font: 15px/1.45 system-ui, sans-serif; margin: 2rem auto; max-width: 70rem; padding: 0 1rem; color: #1d1d1f; }
  h1 { font-size: 1.4rem; }
  table { border-collapse: collapse; width: 100%; }
  th, td { text-align: left; padding: .35rem .5rem; border-bottom: 1px solid #ddd; vertical-align: top; }
  td:nth-child(3) { font-weight: 600; white-space: nowrap; }
  tr.OK td:nth-child(3) { color: #1a7f37; }
  tr.AVISO td:nth-child(3) { color: #9a6700; }
  tr.FALLO td:nth-child(3) { color: #cf222e; }
  tr.INFO td:nth-child(3) { color: #57606a; }
  td:nth-child(4) { word-break: break-word; }
  .nota { background: #fff8c5; padding: .6rem .8rem; border-radius: 6px; }
  button, input { font: inherit; padding: .35rem .7rem; }
</style>
</head>
<body>
    <?php
}

function formulario(?string $mensaje): void
{
    $nonce = base64_encode(random_bytes(16));
    cabeceraHtml($nonce);
    ?>
<h1>Comprobación del hosting</h1>
<?php if ($mensaje !== null): ?><p class="nota"><?= h($mensaje) ?></p><?php endif; ?>
<form method="post" autocomplete="off">
  <label>Clave <input type="password" name="clave" required autofocus></label>
  <button type="submit">Comprobar</button>
</form>
</body>
</html>
    <?php
}

/** @param array<string, mixed> $config */
function pagina(array $config, string $clave, Informe $inf): void
{
    $nonce = base64_encode(random_bytes(16));
    cabeceraHtml($nonce);
    ?>
<h1>Comprobación del hosting</h1>
<p class="nota">Herramienta temporal. Al acabar, borrad del hosting <code>comprobar-hosting.php</code>,
<code>comprobar-hosting.config.php</code> y <code>comprobar-hosting-cron.log</code>.</p>
<p><span id="estado">Comprobando desde el navegador… (sube unos 40 MB de prueba)</span>
<button type="button" id="copiar">Copiar el informe</button></p>
<table>
  <thead><tr><th>Grupo</th><th>Comprobación</th><th>Estado</th><th>Detalle</th></tr></thead>
  <tbody id="filas">
<?php foreach ($inf->filas as [$grupo, $nombre, $estado, $detalle]): ?>
    <tr class="<?= h($estado) ?>"><td><?= h($grupo) ?></td><td><?= h($nombre) ?></td><td><?= h($estado) ?></td><td><?= h($detalle) ?></td></tr>
<?php endforeach; ?>
  </tbody>
</table>
<script nonce="<?= h($nonce) ?>">
'use strict';
const CLAVE = <?= js($clave) ?>;
const SCRIPT = <?= js((string) ($_SERVER['SCRIPT_NAME'] ?? '')) ?>;
const URLS_PRIVADAS = <?= js($config['urls_privadas']) ?>;
const API_PRUEBA = <?= js($config['api_prueba']) ?>;
const FOTO_MAXIMA = <?= FOTO_MAXIMA ?>;
const ERRORES_SUBIDA = {1: 'UPLOAD_ERR_INI_SIZE (upload_max_filesize)', 2: 'UPLOAD_ERR_FORM_SIZE', 3: 'UPLOAD_ERR_PARTIAL',
  4: 'UPLOAD_ERR_NO_FILE', 6: 'UPLOAD_ERR_NO_TMP_DIR (falta la carpeta temporal)', 7: 'UPLOAD_ERR_CANT_WRITE', 8: 'UPLOAD_ERR_EXTENSION'};
const filas = document.getElementById('filas');

function fila(grupo, nombre, estado, detalle) {
  const tr = document.createElement('tr');
  tr.className = estado;
  for (const texto of [grupo, nombre, estado, detalle || '']) {
    const td = document.createElement('td');
    td.textContent = texto;
    tr.appendChild(td);
  }
  filas.appendChild(tr);
}

function llamar(prueba, opciones = {}) {
  const cabeceras = Object.assign({'X-Clave': CLAVE}, opciones.headers || {});
  return fetch(SCRIPT + '?prueba=' + prueba, Object.assign({}, opciones, {headers: cabeceras, cache: 'no-store'}));
}

async function comoJson(respuesta) {
  try { return await respuesta.json(); } catch (e) { return null; }
}

async function pruebaMetodos() {
  for (const metodo of ['GET', 'POST', 'PUT', 'PATCH', 'DELETE']) {
    const nombre = metodo + ' con Authorization: Bearer';
    try {
      const opciones = {method: metodo, headers: {'Authorization': 'Bearer prueba-hosting'}};
      if (metodo === 'POST' || metodo === 'PUT' || metodo === 'PATCH') {
        opciones.headers['Content-Type'] = 'application/json';
        opciones.body = '{"prueba":true}';
      }
      const r = await llamar('eco', opciones);
      const d = await comoJson(r);
      if (r.status === 403 && d && d.error === 'clave') {
        fila('Peticiones', nombre, 'FALLO', 'La cabecera X-Clave no llega a PHP: el servidor quita cabeceras');
      } else if (!r.ok || !d) {
        fila('Peticiones', nombre, 'FALLO', 'HTTP ' + r.status + ': el servidor no deja pasar ' + metodo + ' a PHP');
      } else if (!d.authorization) {
        fila('Peticiones', nombre, 'FALLO', 'La cabecera Authorization no llega a PHP: ninguna ruta con sesión funcionaría');
      } else if (opciones.body && !d.cuerpo) {
        fila('Peticiones', nombre, 'FALLO', 'El cuerpo JSON no llega a PHP');
      } else {
        fila('Peticiones', nombre, 'OK', 'Llega en ' + d.donde);
      }
    } catch (e) {
      fila('Peticiones', nombre, 'FALLO', String(e));
    }
  }
}

async function subir(tamanos) {
  const datos = new FormData();
  tamanos.forEach((bytes, i) => datos.append('foto' + (i + 1), new Blob([new Uint8Array(bytes)], {type: 'image/jpeg'}), 'prueba' + (i + 1) + '.jpg'));
  const r = await llamar('subida', {method: 'POST', body: datos});
  return {r, d: await comoJson(r)};
}

async function pruebaSubidas() {
  const casi = FOTO_MAXIMA - 1024;
  const casos = [
    ['Una foto de casi 10 MB', [casi]],
    ['Dos fotos de casi 10 MB (una petición de ~20 MB)', [casi, casi]],
  ];
  for (const [nombre, tamanos] of casos) {
    try {
      const {r, d} = await subir(tamanos);
      if (!d) {
        fila('Subidas', nombre, 'FALLO', 'HTTP ' + r.status + ' sin JSON: el servidor web corta la petición antes de llegar a PHP (client_max_body_size / LimitRequestBody)');
      } else if (!Array.isArray(d.archivos)) {
        fila('Subidas', nombre, 'FALLO', 'HTTP ' + r.status + ' ' + JSON.stringify(d));
      } else if (d.archivos.length !== tamanos.length) {
        fila('Subidas', nombre, 'FALLO', 'Llegan ' + d.archivos.length + ' de ' + tamanos.length + ' archivos: la petición pasa de post_max_size');
      } else if (d.archivos.some(a => a.error !== 0)) {
        fila('Subidas', nombre, 'FALLO', d.archivos.map(a => ERRORES_SUBIDA[a.error] || ('error ' + a.error)).join(', '));
      } else {
        fila('Subidas', nombre, 'OK', d.archivos.map(a => (a.bytes / 1048576).toFixed(2) + ' MB').join(' + '));
      }
    } catch (e) {
      fila('Subidas', nombre, 'FALLO', String(e));
    }
  }
  const nombre = 'Una foto de 10,5 MB (el Java responde 413 ARCHIVO_DEMASIADO_GRANDE)';
  try {
    const {r, d} = await subir([FOTO_MAXIMA + 512 * 1024]);
    if (!d || !Array.isArray(d.archivos)) {
      fila('Subidas', nombre, 'AVISO', 'HTTP ' + r.status + ' sin JSON: el servidor web la corta antes de PHP y el front no recibirá el JSON del error');
    } else if (d.archivos.length === 1 && d.archivos[0].error === 1) {
      fila('Subidas', nombre, 'OK', 'PHP la marca como UPLOAD_ERR_INI_SIZE: la parte 7 responde con el error del Java');
    } else if (d.archivos.length === 1 && d.archivos[0].error === 0) {
      fila('Subidas', nombre, 'INFO', 'PHP la acepta (upload_max_filesize > 10 MB): la parte 7 tiene que comprobar el tamaño');
    } else {
      fila('Subidas', nombre, 'AVISO', JSON.stringify(d.archivos));
    }
  } catch (e) {
    fila('Subidas', nombre, 'FALLO', String(e));
  }
}

async function pedir(url) {
  const r = await fetch(url, {cache: 'no-store', redirect: 'manual'});
  const texto = r.type === 'opaqueredirect' ? '' : await r.text();
  return {r, texto};
}

async function pruebaArchivos() {
  const r = await llamar('preparar', {method: 'POST'});
  const d = await comoJson(r);
  if (!r.ok || !d) {
    fila('Archivos', 'Preparar los archivos de prueba', 'FALLO', 'HTTP ' + r.status);
    return;
  }
  try {
    for (const error of d.errores) {
      fila('Archivos', 'Preparar los archivos de prueba', 'AVISO', error);
    }
    for (const [extension, url] of Object.entries(d.imagenes)) {
      if (extension === 'jpg') {
        const resp = await fetch(url, {cache: 'no-store'});
        const tipo = resp.headers.get('Content-Type') || '';
        fila('/imagenes/', 'Una foto .jpg se ve', resp.ok && tipo.startsWith('image/jpeg') ? 'OK' : 'FALLO', 'HTTP ' + resp.status + ' · ' + tipo);
        continue;
      }
      const {r: resp, texto} = await pedir(url);
      const nombre = 'Un .' + extension + ' NO se ejecuta';
      if (texto.includes('EJECUTADO-' + d.marca)) {
        fila('/imagenes/', nombre, 'FALLO', '¡SE EJECUTA! Quien cuele un archivo así controla el hosting. Bloquearlo antes de abrir la subida');
      } else if (resp.status === 403 || resp.status === 404) {
        fila('/imagenes/', nombre, 'OK', 'HTTP ' + resp.status);
      } else {
        fila('/imagenes/', nombre, 'AVISO', 'HTTP ' + resp.status + ': no se ejecuta, pero se sirve. Mejor que dé 403');
      }
    }
    if (d.denegar) {
      const {r: resp, texto} = await pedir(d.denegar);
      if (resp.status === 403) {
        fila('Servidor', 'Se leen los .htaccess', 'OK', '"Require all denied" da 403');
      } else if (resp.status === 500) {
        fila('Servidor', 'Se leen los .htaccess', 'AVISO', 'HTTP 500: se leen, pero esa directiva no está permitida (AllowOverride)');
      } else if (texto.includes('SECRETO-' + d.marca)) {
        fila('Servidor', 'Se leen los .htaccess', 'FALLO', 'NO se leen (nginx sin Apache, o Apache con AllowOverride None): pedid al hosting las reglas de docs/nginx-ejemplo.conf');
      } else {
        fila('Servidor', 'Se leen los .htaccess', 'AVISO', 'HTTP ' + resp.status);
      }
    }
    if (d.reescribir) {
      const {r: resp, texto} = await pedir(d.reescribir);
      if (texto.includes('REESCRITO-' + d.marca)) {
        fila('Servidor', 'mod_rewrite funciona', 'OK', 'RewriteRule aplicada');
      } else if (resp.status === 500) {
        fila('Servidor', 'mod_rewrite funciona', 'FALLO', 'HTTP 500: RewriteEngine no permitido en .htaccess');
      } else {
        fila('Servidor', 'mod_rewrite funciona', 'FALLO', 'HTTP ' + resp.status + ': /api/* no llegaría a api/index.php');
      }
    }
  } finally {
    const limpio = await llamar('limpiar', {method: 'POST'});
    fila('Archivos', 'Borrar los archivos de prueba', limpio.ok ? 'OK' : 'AVISO', limpio.ok ? '' : 'Borradlos a mano: _prueba-hosting*');
  }
}

async function pruebaPrivadas() {
  for (const ruta of URLS_PRIVADAS) {
    const nombre = ruta + ' no se puede abrir';
    try {
      const {r, texto} = await pedir(ruta);
      const tipo = r.headers.get('Content-Type') || '';
      if (r.status === 403 || r.status === 404) {
        fila('Privado', nombre, 'OK', 'HTTP ' + r.status);
      } else if (r.type === 'opaqueredirect') {
        fila('Privado', nombre, 'AVISO', 'Redirige: comprobadlo a mano');
      } else if (r.ok && texto.trim() === '') {
        fila('Privado', nombre, 'AVISO', 'HTTP 200 vacío: se ejecuta y no enseña nada, pero mejor bloquearlo o sacarlo de la carpeta pública');
      } else if (r.ok && tipo.includes('text/html') && /<html/i.test(texto)) {
        fila('Privado', nombre, 'AVISO', 'HTTP 200 con una página HTML (¿la portada del front?): comprobadlo a mano');
      } else if (r.ok) {
        fila('Privado', nombre, 'FALLO', 'HTTP 200: se puede descargar (' + texto.length + ' caracteres)');
      } else {
        fila('Privado', nombre, 'AVISO', 'HTTP ' + r.status);
      }
    } catch (e) {
      fila('Privado', nombre, 'AVISO', String(e));
    }
  }
}

async function pruebaApi() {
  const casos = [
    [API_PRUEBA + ' responde JSON', API_PRUEBA, d => 'fase' in d],
    ['Una ruta que no existe da 404 NO_ENCONTRADO', '/api/no-existe-' + Date.now(), d => d.codigo === 'NO_ENCONTRADO'],
  ];
  for (const [nombre, url, bien] of casos) {
    try {
      const r = await fetch(url, {cache: 'no-store'});
      const tipo = r.headers.get('Content-Type') || '';
      const d = tipo.includes('json') ? await comoJson(r) : null;
      if (d && bien(d)) {
        fila('API', nombre, 'OK', 'HTTP ' + r.status);
      } else {
        fila('API', nombre, 'AVISO', 'HTTP ' + r.status + ' · ' + tipo + ' (normal si api/ todavía no está subida)');
      }
    } catch (e) {
      fila('API', nombre, 'AVISO', String(e));
    }
  }
}

function copiar() {
  const lineas = ['Comprobación del hosting · ' + new Date().toISOString()];
  for (const tr of filas.querySelectorAll('tr')) {
    const c = [...tr.children].map(td => td.textContent);
    lineas.push(c[2] + '\t' + c[0] + ' · ' + c[1] + (c[3] ? '\t' + c[3] : ''));
  }
  navigator.clipboard.writeText(lineas.join('\n')).then(
    () => { document.getElementById('estado').textContent = 'Informe copiado.'; },
    () => { document.getElementById('estado').textContent = 'No se pudo copiar: seleccionad la tabla a mano.'; });
}

document.getElementById('copiar').addEventListener('click', copiar);

(async () => {
  for (const prueba of [pruebaMetodos, pruebaArchivos, pruebaPrivadas, pruebaApi, pruebaSubidas]) {
    try { await prueba(); } catch (e) { fila('Navegador', prueba.name, 'FALLO', String(e)); }
  }
  const fallos = filas.querySelectorAll('tr.FALLO').length;
  const avisos = filas.querySelectorAll('tr.AVISO').length;
  document.getElementById('estado').textContent = 'Terminado: ' + fallos + ' fallos y ' + avisos + ' avisos.';
})();
</script>
</body>
</html>
    <?php
}

// ---------------------------------------------------------------------------------------------

if (PHP_SAPI === 'cli') {
    exit(modoCron($argv));
}
principal();
