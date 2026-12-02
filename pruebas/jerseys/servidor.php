<?php
declare(strict_types=1);

/*
 * SOLO PARA PRUEBAS. Sustituye lo que hacen otras partes (núcleo, BD, fases y fotos) para probar
 * las rutas de la parte 7 antes de que existan. Se borra cuando esté el núcleo de verdad.
 * Aquí cualquiera es quien diga ser ("Bearer prueba-<id>"), así que se niega a funcionar en un
 * servidor que no sea el de desarrollo de PHP (php -S), que es el que usa casos.php.
 */
if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}

date_default_timezone_set('UTC');
mb_internal_encoding('UTF-8');

// ----- Parte 1: núcleo -----

$rutas = [];

function ruta(string $metodo, string $ruta, callable $funcion): void
{
    global $rutas;
    $rutas[] = [$metodo, '#^' . preg_replace('/\{\w+\}/', '([^/]+)', $ruta) . '$#D', $funcion];
}

function responder(int $http, mixed $datos): void
{
    http_response_code($http);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

function error(int $http, string $codigo, string $mensaje, ?array $campos = null): never
{
    responder($http, ['codigo' => $codigo, 'mensaje' => $mensaje, 'campos' => $campos]);
    exit;
}

function usuarioActual(): array
{
    $cabecera = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    $usuario = false;
    if (preg_match('/^Bearer prueba-(\d+)$/D', $cabecera, $partes)) {
        $consulta = bd()->prepare('SELECT id, rol FROM usuarios
                                   WHERE id = ? AND verificado = 1 AND activo = 1 AND borrada_en IS NULL');
        $consulta->execute([$partes[1]]);
        $usuario = $consulta->fetch(PDO::FETCH_ASSOC);
    }
    if ($usuario === false) {
        error(401, 'NO_AUTENTICADO', 'Tienes que iniciar sesión');
    }
    return $usuario;
}

// ----- Parte 2: base de datos -----

function bd(): PDO
{
    static $bd = null;
    if ($bd === null) {
        $bd = new PDO(getenv('PRUEBAS_DSN'), getenv('PRUEBAS_USUARIO'), (string) getenv('PRUEBAS_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '+00:00'",
        ]);
        $bd->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
    }
    return $bd;
}

// ----- Partes 8 y 9: fotos y fases. casos.php las prepara y las mira en esta carpeta -----

function carpeta(): string
{
    return getenv('PRUEBAS_CARPETA');
}

function exigirFase(string $accion, string ...$permitidas): string
{
    $actual = file_get_contents(carpeta() . '/fase.txt');
    if (!in_array($actual, $permitidas, true)) {
        error(403, 'FASE_INCORRECTA', "No se puede $accion en la fase actual ($actual)");
    }
    return $actual;
}

class FotoNoValida extends RuntimeException
{
    public function __construct(public readonly string $codigo, string $mensaje)
    {
        parent::__construct($mensaje);
    }
}

/** Versión mínima de ProcesadorImagenes: solo lo necesario para estos casos. La de verdad es de la parte 8. */
function procesarImagen(string $contenido): string
{
    $esJpg = str_starts_with($contenido, "\xFF\xD8\xFF");
    $esPng = str_starts_with($contenido, "\x89PNG");
    if (!$esJpg && !$esPng) {
        throw new FotoNoValida('FORMATO_NO_VALIDO', 'La foto debe ser JPG o PNG');
    }
    $medidas = @getimagesizefromstring($contenido);
    if ($medidas === false) {
        throw new FotoNoValida('FOTO_ILEGIBLE', 'No se ha podido leer la foto');
    }
    if (min($medidas[0], $medidas[1]) < 200) {
        throw new FotoNoValida('FOTO_DEMASIADO_PEQUENA', 'La foto debe medir al menos 200 px de lado');
    }
    // Para esperar a la otra subida en el caso de "dos a la vez"
    if (is_file(carpeta() . '/lento.txt')) {
        usleep(500_000);
    }
    $imagen = imagecreatefromstring($contenido);
    ob_start();
    imagejpeg($imagen, null, 85);
    return ob_get_clean();
}

function guardarImagen(string $nombre, string $contenido): void
{
    file_put_contents(carpeta() . "/imagenes/$nombre", $contenido);
}

function borrarImagen(string $nombre): void
{
    @unlink(carpeta() . "/imagenes/$nombre");
}

function urlImagen(string $nombre): string
{
    return "/imagenes/$nombre";
}

// ----- Atender la petición -----

require __DIR__ . '/../../api/rutas/jerseys.php';

$url = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
foreach ($rutas as [$metodo, $patron, $funcion]) {
    if ($metodo === $_SERVER['REQUEST_METHOD'] && preg_match($patron, $url, $trozos)) {
        try {
            $funcion(...array_slice($trozos, 1));
        } catch (Throwable $e) {
            error_log((string) $e);
            error(500, 'ERROR_INTERNO', 'Ha ocurrido un error inesperado');
        }
        exit;
    }
}
error(404, 'NO_ENCONTRADO', 'La ruta no existe');
