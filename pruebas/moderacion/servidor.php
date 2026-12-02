<?php
declare(strict_types=1);

/*
 * SOLO PARA PRUEBAS. Sustituye lo que hacen otras partes (núcleo, fases, correo y fotos) para probar
 * las rutas de la parte 10 antes de que existan. Se borra cuando esté el núcleo de verdad.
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

function cuerpoJson(): array
{
    $cuerpo = json_decode(file_get_contents('php://input'));
    if (!$cuerpo instanceof stdClass) {
        error(400, 'JSON_INVALIDO', 'El cuerpo de la petición no es un JSON válido');
    }
    return (array) $cuerpo;
}

function exigirRol(string $rol): array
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
    if ($usuario['rol'] !== $rol) {
        error(403, 'SIN_PERMISO', 'No tienes permiso para hacer esto');
    }
    return $usuario;
}

// ----- Parte 2: base de datos -----

function bd(): PDO
{
    static $bd = null;
    return $bd ??= new PDO(getenv('PRUEBAS_DSN'), getenv('PRUEBAS_USUARIO'), (string) getenv('PRUEBAS_PASSWORD'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '+00:00'",
    ]);
}

// ----- Partes 6, 8 y 9: correo, fotos y fases. casos.php los prepara y los mira en esta carpeta -----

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

function enviarJerseyEliminado(string $email, string $nombre, string $motivo, bool $puedeResubir): void
{
    if (str_starts_with($email, 'falla')) {
        throw new RuntimeException('El servidor de correo no responde (prueba)');
    }
    file_put_contents(carpeta() . '/correos.txt', json_encode([$email, $nombre, $motivo, $puedeResubir]) . "\n", FILE_APPEND);
}

function borrarImagen(string $nombre): void
{
    if (!is_file(carpeta() . "/$nombre")) {
        throw new RuntimeException('No existe el archivo (prueba)');
    }
    unlink(carpeta() . "/$nombre");
}

function urlImagen(string $nombre): string
{
    return "/imagenes/$nombre";
}

// ----- Atender la petición -----

require __DIR__ . '/../../api/rutas/moderacion.php';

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
