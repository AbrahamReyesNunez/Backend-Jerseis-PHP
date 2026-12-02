<?php
declare(strict_types=1);

/*
 * Parte 8 · Fotos y moderación.
 *
 * Traduce imagen/ProcesadorImagenes, AlmacenImagenes y AlmacenLocal del backend Java.
 * No hay detección automática de caras ni de contenido inapropiado: el equipo decidió
 * que el administrador revise las fotos manualmente.
 *
 * Funciones públicas usadas por las partes 7 y 10:
 *   procesarImagen(string $contenido): string
 *   guardarImagen(string $nombre, string $contenido): void
 *   borrarImagen(string $nombre): void
 *   urlImagen(string $nombre): string
 */

/** Error de validación que la parte 7 traduce al JSON del Java. */
final class FotoNoValida extends RuntimeException
{
    public function __construct(public readonly string $codigo, string $mensaje)
    {
        parent::__construct($mensaje);
    }
}

const IMAGEN_LADO_MAXIMO = 1600;
const IMAGEN_LADO_MINIMO = 200;
const IMAGEN_PIXELES_MAXIMOS = 50_000_000;
const IMAGEN_CALIDAD_JPEG = 85; // Thumbnailator.outputQuality(0.85) en el Java

/**
 * Comprueba y normaliza una imagen a JPEG.
 *
 * - Solo acepta JPEG y PNG reales (la extensión y el Content-Type no se usan).
 * - Conserva la orientación EXIF de las fotos de móvil.
 * - Rechaza más de 50 millones de píxeles o un lado menor de 200 px.
 * - Reduce el lado mayor a 1600 px, sin ampliar imágenes pequeñas.
 * - Compone el canal alfa sobre blanco y recodifica a JPEG (elimina EXIF/GPS y demás metadatos).
 *
 * @throws FotoNoValida Validación que debe convertirse en 400 por la parte 7.
 * @throws RuntimeException Si el servidor no tiene GD o falla una operación de disco/memoria.
 */
function procesarImagen(string $contenido): string
{
    if ($contenido === '') {
        imagenLanzarError('FOTO_VACIA', 'No has enviado ninguna foto');
    }
    if (!function_exists('imagecreatefromstring') || !function_exists('getimagesizefromstring')) {
        throw new RuntimeException('La extensión GD es necesaria para procesar las fotografías');
    }

    // Mismo criterio inicial que esJpg()/esPng() en ProcesadorImagenes.java.
    $esJpeg = strlen($contenido) > 3 && substr($contenido, 0, 3) === "\xFF\xD8\xFF";
    $esPng = strlen($contenido) > 8 && substr($contenido, 0, 4) === "\x89PNG";
    if (!$esJpeg && !$esPng) {
        imagenLanzarError('FORMATO_NO_VALIDO', 'La foto debe ser JPG o PNG');
    }

    // getimagesizefromstring lee la cabecera sin descomprimir todos los píxeles,
    // como ImageReader.getWidth()/getHeight() en el Java.
    $datos = @getimagesizefromstring($contenido);
    if ($datos === false || !isset($datos[0], $datos[1], $datos[2])
        || !in_array($datos[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
        imagenLanzarError('FOTO_ILEGIBLE', 'No se ha podido leer la foto');
    }

    $ancho = (int) $datos[0];
    $alto = (int) $datos[1];
    if ($ancho <= 0 || $alto <= 0) {
        imagenLanzarError('FOTO_ILEGIBLE', 'No se ha podido leer la foto');
    }
    if ($ancho > intdiv(IMAGEN_PIXELES_MAXIMOS, $alto)) {
        imagenLanzarError('FOTO_DEMASIADO_GRANDE', 'La foto tiene demasiados píxeles');
    }
    if (min($ancho, $alto) < IMAGEN_LADO_MINIMO) {
        imagenLanzarError(
            'FOTO_DEMASIADO_PEQUENA',
            'La foto debe medir al menos ' . IMAGEN_LADO_MINIMO . ' px de lado'
        );
    }

    $origen = @imagecreatefromstring($contenido);
    if (!$origen instanceof GdImage) {
        imagenLanzarError('FOTO_ILEGIBLE', 'No se ha podido leer la foto');
    }

    $procesada = null;
    try {
        // Reducir primero limita la memoria que necesitan los giros EXIF. La escala
        // es la misma aunque la foto se rote después (el lado mayor no cambia).
        $escala = min(1.0, IMAGEN_LADO_MAXIMO / max($ancho, $alto));
        $anchoFinal = max(1, (int) round($ancho * $escala));
        $altoFinal = max(1, (int) round($alto * $escala));

        $procesada = imagecreatetruecolor($anchoFinal, $altoFinal);
        if (!$procesada instanceof GdImage) {
            throw new RuntimeException('No se pudo reservar memoria para procesar la foto');
        }

        // El JPEG no admite transparencia. El destino RGB, ya blanco y con blending,
        // compone los píxeles transparentes del PNG sobre un fondo blanco.
        imagealphablending($procesada, true);
        imagesavealpha($procesada, false);
        $blanco = imagecolorallocate($procesada, 255, 255, 255);
        imagefilledrectangle($procesada, 0, 0, $anchoFinal, $altoFinal, $blanco);
        if (!@imagecopyresampled(
            $procesada,
            $origen,
            0,
            0,
            0,
            0,
            $anchoFinal,
            $altoFinal,
            $ancho,
            $alto
        )) {
            throw new RuntimeException('No se pudo redimensionar la fotografía');
        }
        imagedestroy($origen);
        $origen = null;

        if ($esJpeg) {
            $procesada = imagenAplicarOrientacionExif($procesada, imagenOrientacionExif($contenido));
        }

        ob_start();
        $codificada = @imagejpeg($procesada, null, IMAGEN_CALIDAD_JPEG);
        $jpeg = ob_get_clean();
        if (!$codificada || !is_string($jpeg) || $jpeg === '') {
            throw new RuntimeException('No se pudo codificar la fotografía como JPEG');
        }

        return $jpeg;
    } finally {
        if ($origen instanceof GdImage) {
            imagedestroy($origen);
        }
        if ($procesada instanceof GdImage) {
            imagedestroy($procesada);
        }
    }
}

/** Guarda un JPEG ya procesado usando el nombre UUID que genera la parte 7. */
function guardarImagen(string $nombre, string $contenido): void
{
    imagenValidarNombre($nombre);
    if ($contenido === '' || substr($contenido, 0, 3) !== "\xFF\xD8\xFF") {
        throw new InvalidArgumentException('guardarImagen() solo acepta el JPEG devuelto por procesarImagen()');
    }

    $directorio = imagenDirectorio();
    if (!is_dir($directorio) && !@mkdir($directorio, 0755, true) && !is_dir($directorio)) {
        throw new RuntimeException('No se pudo crear la carpeta de imágenes');
    }
    if (!is_writable($directorio)) {
        throw new RuntimeException('La carpeta de imágenes no permite escribir');
    }

    $ruta = $directorio . DIRECTORY_SEPARATOR . $nombre;
    // Modo exclusivo: una colisión de UUID nunca sobrescribe una foto existente.
    $archivo = @fopen($ruta, 'xb');
    if ($archivo === false) {
        throw new RuntimeException('No se pudo crear el archivo de imagen');
    }

    $correcto = false;
    try {
        $total = strlen($contenido);
        $escrito = 0;
        while ($escrito < $total) {
            $cantidad = @fwrite($archivo, substr($contenido, $escrito));
            if ($cantidad === false || $cantidad === 0) {
                throw new RuntimeException('No se pudo escribir la fotografía completa');
            }
            $escrito += $cantidad;
        }
        if (!@fflush($archivo)) {
            throw new RuntimeException('No se pudo terminar de guardar la fotografía');
        }
        if (!@fclose($archivo)) {
            $archivo = null;
            throw new RuntimeException('No se pudo cerrar el archivo de imagen');
        }
        $archivo = null;
        $correcto = true;
    } finally {
        if (is_resource($archivo)) {
            @fclose($archivo);
        }
        if (!$correcto) {
            @unlink($ruta);
        }
    }
}

/** Borra una imagen. Si ya no existe, no falla (igual que Files.deleteIfExists() en Java). */
function borrarImagen(string $nombre): void
{
    $ruta = imagenRuta($nombre);
    if (!file_exists($ruta) && !is_link($ruta)) {
        return;
    }
    if (!@unlink($ruta)) {
        throw new RuntimeException('No se pudo borrar la fotografía');
    }
}

/** Devuelve la URL pública usada por imagenUrl e imagenTraseraUrl en la API. */
function urlImagen(string $nombre): string
{
    imagenValidarNombre($nombre);
    $base = (string) config('imagenes.url_base', '/imagenes/');
    if (preg_match('~^https?://~i', $base) === 1) {
        return rtrim($base, '/') . '/' . rawurlencode($nombre);
    }

    // En config.ejemplo.php, url_publica es http://localhost:8080 y url_base /imagenes/.
    $urlPublica = rtrim((string) config('url_publica', ''), '/');
    $rutaPublica = '/' . ltrim($base, '/');
    return $urlPublica . rtrim($rutaPublica, '/') . '/' . rawurlencode($nombre);
}

/** Construye la ruta desde el ajuste de config.php, nunca desde un dato de la petición. */
function imagenRuta(string $nombre): string
{
    imagenValidarNombre($nombre);
    return imagenDirectorio() . DIRECTORY_SEPARATOR . $nombre;
}

function imagenDirectorio(): string
{
    $directorio = config('imagenes.directorio');
    if (!is_string($directorio) || trim($directorio) === '') {
        throw new RuntimeException('Falta imagenes.directorio en config.php');
    }
    return rtrim($directorio, '/\\');
}

/** Los nombres los genera la parte 7 con UUID v4 en minúsculas y extensión .jpg. */
function imagenValidarNombre(string $nombre): void
{
    if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\.jpg\z/D', $nombre) !== 1) {
        throw new InvalidArgumentException('Nombre de imagen no válido');
    }
}

function imagenLanzarError(string $codigo, string $mensaje): never
{
    throw new FotoNoValida($codigo, $mensaje);
}

/** Lee la orientación EXIF JPEG sin depender de la extensión exif (no está en el hosting). */
function imagenOrientacionExif(string $jpeg): int
{
    $longitud = strlen($jpeg);
    if ($longitud < 4 || substr($jpeg, 0, 2) !== "\xFF\xD8") {
        return 1;
    }

    $offset = 2;
    while ($offset + 4 <= $longitud) {
        if (ord($jpeg[$offset]) !== 0xFF) {
            break;
        }
        while ($offset < $longitud && ord($jpeg[$offset]) === 0xFF) {
            $offset++;
        }
        if ($offset >= $longitud) {
            break;
        }

        $marcador = ord($jpeg[$offset++]);
        // El inicio de imagen y los marcadores de reinicio no tienen campo de longitud.
        if ($marcador === 0xD9 || $marcador === 0xDA) {
            break;
        }
        if ($marcador === 0x01 || ($marcador >= 0xD0 && $marcador <= 0xD7)) {
            continue;
        }

        $segmento = imagenLeerUint16($jpeg, $offset, false);
        if ($segmento === null || $segmento < 2 || $offset + $segmento > $longitud) {
            break;
        }

        $inicioDatos = $offset + 2;
        $longitudDatos = $segmento - 2;
        if ($marcador === 0xE1 && $longitudDatos >= 14
            && substr($jpeg, $inicioDatos, 6) === "Exif\0\0") {
            $orientacion = imagenLeerOrientacionTiff($jpeg, $inicioDatos + 6, $longitudDatos - 6);
            if ($orientacion !== null && $orientacion >= 1 && $orientacion <= 8) {
                return $orientacion;
            }
        }
        $offset += $segmento;
    }

    return 1;
}

/** @return int|null */
function imagenLeerOrientacionTiff(string $datos, int $inicio, int $longitud): ?int
{
    $fin = $inicio + $longitud;
    if ($longitud < 8 || $fin > strlen($datos)) {
        return null;
    }

    $orden = substr($datos, $inicio, 2);
    if ($orden !== 'II' && $orden !== 'MM') {
        return null;
    }
    $littleEndian = $orden === 'II';
    if (imagenLeerUint16($datos, $inicio + 2, $littleEndian) !== 42) {
        return null;
    }

    $desplazamientoIfd = imagenLeerUint32($datos, $inicio + 4, $littleEndian);
    if ($desplazamientoIfd === null) {
        return null;
    }
    $ifd = $inicio + $desplazamientoIfd;
    if ($ifd < $inicio || $ifd + 2 > $fin) {
        return null;
    }

    $cantidad = imagenLeerUint16($datos, $ifd, $littleEndian);
    if ($cantidad === null) {
        return null;
    }
    for ($i = 0; $i < $cantidad; $i++) {
        $entrada = $ifd + 2 + ($i * 12);
        if ($entrada + 12 > $fin) {
            return null;
        }
        $etiqueta = imagenLeerUint16($datos, $entrada, $littleEndian);
        if ($etiqueta !== 0x0112) {
            continue;
        }
        $tipo = imagenLeerUint16($datos, $entrada + 2, $littleEndian);
        $elementos = imagenLeerUint32($datos, $entrada + 4, $littleEndian);
        if ($tipo !== 3 || $elementos === null || $elementos < 1) {
            return null;
        }

        // Un SHORT (2 bytes) cabe en los cuatro bytes del campo value/offset.
        $valor = imagenLeerUint16($datos, $entrada + 8, $littleEndian);
        return $valor;
    }
    return null;
}

function imagenLeerUint16(string $datos, int $offset, bool $littleEndian): ?int
{
    if ($offset < 0 || $offset + 2 > strlen($datos)) {
        return null;
    }
    $desempaquetado = unpack($littleEndian ? 'vvalor' : 'nvalor', substr($datos, $offset, 2));
    return $desempaquetado === false ? null : (int) $desempaquetado['valor'];
}

function imagenLeerUint32(string $datos, int $offset, bool $littleEndian): ?int
{
    if ($offset < 0 || $offset + 4 > strlen($datos)) {
        return null;
    }
    $desempaquetado = unpack($littleEndian ? 'Vvalor' : 'Nvalor', substr($datos, $offset, 4));
    return $desempaquetado === false ? null : (int) $desempaquetado['valor'];
}

/** Aplica las ocho orientaciones EXIF sobre una imagen ya reducida. */
function imagenAplicarOrientacionExif(GdImage $imagen, int $orientacion): GdImage
{
    switch ($orientacion) {
        case 2:
            if (!imageflip($imagen, IMG_FLIP_HORIZONTAL)) {
                throw new RuntimeException('No se pudo orientar la fotografía');
            }
            return $imagen;
        case 3:
            return imagenGirar($imagen, 180);
        case 4:
            if (!imageflip($imagen, IMG_FLIP_VERTICAL)) {
                throw new RuntimeException('No se pudo orientar la fotografía');
            }
            return $imagen;
        case 5:
            if (!imageflip($imagen, IMG_FLIP_HORIZONTAL)) {
                throw new RuntimeException('No se pudo orientar la fotografía');
            }
            return imagenGirar($imagen, 90);
        case 6:
            return imagenGirar($imagen, 270); // 90° en sentido horario
        case 7:
            if (!imageflip($imagen, IMG_FLIP_VERTICAL)) {
                throw new RuntimeException('No se pudo orientar la fotografía');
            }
            return imagenGirar($imagen, 90);
        case 8:
            return imagenGirar($imagen, 90); // 90° en sentido antihorario
        default:
            return $imagen;
    }
}

function imagenGirar(GdImage $imagen, int $grados): GdImage
{
    $blanco = imagecolorallocate($imagen, 255, 255, 255);
    $girada = imagerotate($imagen, $grados, $blanco);
    if (!$girada instanceof GdImage) {
        throw new RuntimeException('No se pudo orientar la fotografía');
    }
    imagedestroy($imagen);
    imagealphablending($girada, true);
    imagesavealpha($girada, false);
    return $girada;
}
