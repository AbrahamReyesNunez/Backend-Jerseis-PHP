<?php
/*
 * Casos de prueba de la parte 8 (fotos). No necesitan base de datos:
 *
 *     php pruebas/imagenes/casos.php
 *
 * Fabrica las fotos con GD (JPG con EXIF y "GPS", PNG transparentes, archivos falsos...), usa una
 * configuración temporal y guarda en una carpeta temporal que borra al acabar.
 * Sale con 0 si todo va bien y con 1 si algún caso falla.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$carpeta = sys_get_temp_dir() . '/jerseys_pruebas_imagenes_' . getmypid();
mkdir($carpeta);
$config = $carpeta . '/config.php';
file_put_contents($config, '<?php return ' . var_export([
    'imagenes' => ['directorio' => $carpeta . '/imagenes', 'url_base' => '/fotos'],
], true) . ';');
putenv('CONFIG_JERSEYS=' . $config);

require_once __DIR__ . '/../../src/nucleo/arranque.php';
require_once __DIR__ . '/../../src/imagenes/imagenes.php';

$fallos = 0;
$total = 0;

function caso(string $nombre, callable $prueba): void
{
    global $fallos, $total;
    $total++;
    try {
        $prueba();
        echo "  OK     $nombre\n";
    } catch (Throwable $e) {
        $fallos++;
        echo "  FALLO  $nombre\n         " . get_class($e) . ': ' . $e->getMessage() . "\n";
    }
}

function comprobar(bool $condicion, string $mensaje): void
{
    if (!$condicion) {
        throw new RuntimeException($mensaje);
    }
}

/** procesarImagen() tiene que rechazar la foto con ese código (y ese mensaje, si se da). */
function rechaza(string $contenido, string $codigo, ?string $mensaje = null): void
{
    try {
        procesarImagen($contenido);
    } catch (FotoNoValida $e) {
        comprobar($e->codigo === $codigo, "código $e->codigo en vez de $codigo");
        comprobar($mensaje === null || $e->getMessage() === $mensaje, 'mensaje: ' . $e->getMessage());
        return;
    }
    throw new RuntimeException("la ha aceptado (se esperaba $codigo)");
}

/** Una imagen de colores: rojo arriba a la izquierda, azul abajo a la derecha, el resto verde. */
function imagenDeColores(int $ancho, int $alto): GdImage
{
    $img = imagecreatetruecolor($ancho, $alto);
    imagefilledrectangle($img, 0, 0, $ancho - 1, $alto - 1, imagecolorallocate($img, 0, 160, 0));
    imagefilledrectangle($img, 0, 0, intdiv($ancho, 4), intdiv($alto, 4), imagecolorallocate($img, 255, 0, 0));
    imagefilledrectangle($img, $ancho - 1 - intdiv($ancho, 4), $alto - 1 - intdiv($alto, 4), $ancho - 1, $alto - 1,
        imagecolorallocate($img, 0, 0, 255));
    return $img;
}

function jpeg(GdImage $img): string
{
    ob_start();
    imagejpeg($img, null, 90);
    return (string) ob_get_clean();
}

function png(GdImage $img): string
{
    ob_start();
    imagepng($img);
    return (string) ob_get_clean();
}

/**
 * Le pone a un JPEG un bloque EXIF (justo después de FF D8) con la orientación y un texto, como el
 * que deja un móvil con la ubicación.
 */
function conExif(string $jpeg, int $orientacion, string $texto, bool $bigEndian = false): string
{
    [$o16, $o32, $marca] = $bigEndian ? ['n', 'N', 'MM'] : ['v', 'V', 'II'];
    $texto .= "\0";
    $tiff = $marca . pack($o16, 42) . pack($o32, 8)
        . pack($o16, 2)
        // 0x010E ImageDescription (ASCII), el texto va después del directorio
        . pack($o16, 0x010E) . pack($o16, 2) . pack($o32, strlen($texto)) . pack($o32, 8 + 2 + 2 * 12 + 4)
        // 0x0112 Orientation (SHORT), el valor va en los 2 primeros bytes
        . pack($o16, 0x0112) . pack($o16, 3) . pack($o32, 1) . pack($o16, $orientacion) . "\0\0"
        . pack($o32, 0)
        . $texto;
    $app1 = "\xFF\xE1" . pack('n', 2 + 6 + strlen($tiff)) . "Exif\0\0" . $tiff;
    return substr($jpeg, 0, 2) . $app1 . substr($jpeg, 2);
}

/** Color (r, g, b) del píxel. */
function color(GdImage $img, int $x, int $y): array
{
    $c = imagecolorat($img, $x, $y);
    return [($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF];
}

function esRojo(array $c): bool
{
    return $c[0] > 200 && $c[1] < 60 && $c[2] < 60;
}

function esBlanco(array $c): bool
{
    return $c[0] > 245 && $c[1] > 245 && $c[2] > 245;
}

try {
    echo "procesarImagen()\n";

    caso('Una foto de móvil (2000x1500, con EXIF y ubicación): JPEG de 1600x1200 sin EXIF ni ubicación', function () {
        $original = conExif(jpeg(imagenDeColores(2000, 1500)), 1, 'GPS 40.4168 N, 3.7038 W');
        $limpia = procesarImagen($original);
        comprobar(esJpg($limpia), 'no es JPEG');
        $tam = getimagesizefromstring($limpia);
        comprobar($tam[0] === 1600 && $tam[1] === 1200, "mide {$tam[0]}x{$tam[1]}");
        comprobar(!str_contains($limpia, 'Exif') && !str_contains($limpia, '40.4168'), 'conserva el EXIF');
    });

    caso('Una pequeña (800x600) no se agranda', function () {
        $tam = getimagesizefromstring(procesarImagen(jpeg(imagenDeColores(800, 600))));
        comprobar($tam[0] === 800 && $tam[1] === 600, "mide {$tam[0]}x{$tam[1]}");
    });

    caso('Una alta (1000x3000) se reduce por el alto: 533x1600', function () {
        $tam = getimagesizefromstring(procesarImagen(jpeg(imagenDeColores(1000, 3000))));
        comprobar($tam[0] === 533 && $tam[1] === 1600, "mide {$tam[0]}x{$tam[1]}");
    });

    caso('Orientación 6 (móvil en vertical): se gira 90° a la derecha', function () {
        $limpia = imagecreatefromstring(procesarImagen(conExif(jpeg(imagenDeColores(800, 400)), 6, 'x')));
        comprobar(imagesx($limpia) === 400 && imagesy($limpia) === 800, 'no ha cambiado ancho por alto');
        // El rojo (arriba a la izquierda) pasa a arriba a la derecha
        comprobar(esRojo(color($limpia, 390, 10)) && !esRojo(color($limpia, 10, 10)), 'mal girada');
    });

    caso('Orientación 8: se gira 90° a la izquierda', function () {
        $limpia = imagecreatefromstring(procesarImagen(conExif(jpeg(imagenDeColores(800, 400)), 8, 'x')));
        comprobar(imagesx($limpia) === 400 && imagesy($limpia) === 800, 'no ha cambiado ancho por alto');
        comprobar(esRojo(color($limpia, 10, 790)), 'mal girada'); // arriba-izquierda → abajo-izquierda
    });

    caso('Orientación 3: se da la vuelta (180°), también con EXIF big endian', function () {
        $limpia = imagecreatefromstring(procesarImagen(conExif(jpeg(imagenDeColores(800, 400)), 3, 'x', true)));
        comprobar(esRojo(color($limpia, 790, 390)) && !esRojo(color($limpia, 10, 10)), 'mal girada');
    });

    caso('Orientación 2: espejo', function () {
        $limpia = imagecreatefromstring(procesarImagen(conExif(jpeg(imagenDeColores(800, 400)), 2, 'x')));
        comprobar(imagesx($limpia) === 800 && esRojo(color($limpia, 790, 10)), 'no está en espejo');
    });

    caso('Un PNG transparente queda sobre fondo blanco', function () {
        $img = imagecreatetruecolor(400, 300);
        imagesavealpha($img, true);
        imagealphablending($img, false);
        imagefilledrectangle($img, 0, 0, 399, 299, imagecolorallocatealpha($img, 0, 0, 0, 127));
        imagefilledrectangle($img, 0, 0, 99, 99, imagecolorallocatealpha($img, 255, 0, 0, 0));
        $limpia = imagecreatefromstring(procesarImagen(png($img)));
        comprobar(esBlanco(color($limpia, 300, 200)), 'el fondo no es blanco: ' . implode(',', color($limpia, 300, 200)));
        comprobar(esRojo(color($limpia, 50, 50)), 'se ha perdido el dibujo');
    });

    caso('Un PNG con paleta y color transparente, también', function () {
        $img = imagecreate(300, 300);
        $transparente = imagecolorallocate($img, 0, 255, 0);
        imagecolortransparent($img, $transparente);
        imagefilledrectangle($img, 0, 0, 299, 299, $transparente);
        $limpia = imagecreatefromstring(procesarImagen(png($img)));
        comprobar(esBlanco(color($limpia, 150, 150)), 'el fondo no es blanco: ' . implode(',', color($limpia, 150, 150)));
    });

    caso('Un JPEG con un PHP escondido en un comentario: el PHP desaparece', function () {
        $original = jpeg(imagenDeColores(400, 400));
        $comentario = '<?php system($_GET["c"]); ?>';
        $conPhp = substr($original, 0, 2) . "\xFF\xFE" . pack('n', strlen($comentario) + 2) . $comentario
            . substr($original, 2);
        comprobar(str_contains($conPhp, '<?php'), 'la prueba no ha metido el PHP');
        comprobar(!str_contains(procesarImagen($conPhp), '<?php'), 'sigue ahí');
    });

    caso('Un .php renombrado a .jpg: FORMATO_NO_VALIDO', function () {
        rechaza("<?php echo 'hola'; ?>", 'FORMATO_NO_VALIDO', 'La foto debe ser JPG o PNG');
    });

    caso('Un GIF: FORMATO_NO_VALIDO', function () {
        ob_start();
        imagegif(imagenDeColores(300, 300));
        rechaza((string) ob_get_clean(), 'FORMATO_NO_VALIDO');
    });

    caso('Vacía: FOTO_VACIA', function () {
        rechaza('', 'FOTO_VACIA', 'No has enviado ninguna foto');
    });

    caso('Empieza como un JPEG pero está roto: FOTO_ILEGIBLE', function () {
        rechaza("\xFF\xD8\xFF" . str_repeat('basura', 100), 'FOTO_ILEGIBLE', 'No se ha podido leer la foto');
    });

    caso('Un JPEG cortado por la mitad: se lee lo que hay o FOTO_ILEGIBLE, nunca un 500', function () {
        $entero = jpeg(imagenDeColores(600, 600));
        try {
            procesarImagen(substr($entero, 0, intdiv(strlen($entero), 2)));
        } catch (FotoNoValida $e) {
            comprobar($e->codigo === 'FOTO_ILEGIBLE', "código $e->codigo");
        }
    });

    caso('150x300: FOTO_DEMASIADO_PEQUENA', function () {
        rechaza(jpeg(imagenDeColores(150, 300)), 'FOTO_DEMASIADO_PEQUENA', 'La foto debe medir al menos 200 px de lado');
    });

    caso('Un PNG que dice medir 10000x10000 (100 millones de píxeles): FOTO_DEMASIADO_GRANDE', function () {
        $png = png(imagenDeColores(300, 300));
        // Se cambia el ancho y el alto de la cabecera IHDR (y su CRC) sin tocar el resto
        $ihdr = 'IHDR' . pack('NN', 10000, 10000) . substr($png, 24, 5);
        $falso = substr($png, 0, 12) . $ihdr . pack('N', crc32($ihdr)) . substr($png, 33);
        rechaza($falso, 'FOTO_DEMASIADO_GRANDE', 'La foto tiene demasiados píxeles');
    });

    caso('Una que no cabría en memory_limit: FOTO_DEMASIADO_GRANDE (en vez de un error fatal)', function () {
        $antes = ini_get('memory_limit');
        ini_set('memory_limit', '128M');
        try {
            comprobar(!cabeEnMemoria(8000, 6000), '48 Mpx caben en 128 MB?');
            comprobar(cabeEnMemoria(4000, 3000), '12 Mpx no caben en 128 MB?');
        } finally {
            ini_set('memory_limit', $antes);
        }
    });

    echo "\nguardarImagen(), borrarImagen() y urlImagen()\n";

    caso('Guarda, se lee igual y se borra; borrar otra vez no falla', function () use ($carpeta) {
        $foto = procesarImagen(jpeg(imagenDeColores(300, 300)));
        guardarImagen('3f2c9a10-prueba.jpg', $foto);
        $ruta = $carpeta . '/imagenes/3f2c9a10-prueba.jpg';
        comprobar(is_file($ruta) && file_get_contents($ruta) === $foto, 'no se ha guardado bien');
        comprobar(glob($carpeta . '/imagenes/.*.tmp') === [], 'ha dejado temporales');
        borrarImagen('3f2c9a10-prueba.jpg');
        comprobar(!is_file($ruta), 'no se ha borrado');
        borrarImagen('3f2c9a10-prueba.jpg');
    });

    caso('Un nombre que intenta salir de la carpeta: se rechaza', function () {
        foreach (['../config.php', '..\\config.php', '/etc/passwd', '.htaccess', 'a/b.jpg', ''] as $nombre) {
            try {
                guardarImagen($nombre, 'x');
            } catch (InvalidArgumentException) {
                continue;
            }
            throw new RuntimeException("ha aceptado «{$nombre}»");
        }
        try {
            borrarImagen('../config.php');
            throw new RuntimeException('borrarImagen ha aceptado ../config.php');
        } catch (InvalidArgumentException) {
        }
    });

    caso('urlImagen(): imagenes.url_base + nombre, con la "/" aunque falte en config.php', function () {
        comprobar(urlImagen('abc.jpg') === '/fotos/abc.jpg', urlImagen('abc.jpg'));
    });
} finally {
    array_map('unlink', array_filter(glob($carpeta . '/imagenes/{,.}*', GLOB_BRACE) ?: [], 'is_file'));
    @rmdir($carpeta . '/imagenes');
    @unlink($config);
    @rmdir($carpeta);
}

echo "\n" . ($total - $fallos) . " de $total casos bien.\n";
exit($fallos === 0 ? 0 : 1);
