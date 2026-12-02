<?php
declare(strict_types=1);

namespace Jerseys;

// Leer las fotos del formulario multipart, con los mismos errores que Spring da en el Java
// (spring.servlet.multipart.*, ManejadorErrores y @RequestPart de JerseyController).

const MAX_BYTES_FOTO = 10 * 1024 * 1024;      // spring.servlet.multipart.max-file-size=10MB
const MAX_BYTES_PETICION = 21 * 1024 * 1024;  // spring.servlet.multipart.max-request-size=21MB

/**
 * Lo que Spring comprueba ANTES de llegar al controlador: el tamaño (413) y que sea multipart.
 * Si no es multipart/form-data, el Java responde 500 ERROR_INTERNO (el error de "consumes" cae en el
 * manejador genérico de ManejadorErrores), y aquí se deja igual a propósito.
 */
function comprobarPeticionMultipart(): void
{
    $tipo = strtolower(trim((string) ($_SERVER['CONTENT_TYPE'] ?? '')));
    if (str_starts_with($tipo, 'multipart/')) {
        $longitud = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        // Si pasa de post_max_size, PHP descarta el cuerpo entero y $_FILES llega vacío
        if ($longitud > MAX_BYTES_PETICION || $longitud > bytesDeIni((string) ini_get('post_max_size'))) {
            demasiadoGrande();
        }
        foreach (['foto', 'fotoTrasera'] as $campo) {
            $archivo = $_FILES[$campo] ?? null;
            if (is_array($archivo) && !is_array($archivo['error'])) {
                if (in_array($archivo['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                    || $archivo['size'] > MAX_BYTES_FOTO) {
                    demasiadoGrande();
                }
            }
        }
    }
    if (!str_starts_with($tipo, 'multipart/form-data')) {
        throw new \RuntimeException("POST /api/jerseys sin multipart/form-data (Content-Type: $tipo)");
    }
}

/**
 * El contenido de un archivo del formulario.
 *  - null si el campo no viene (para "foto", el que llama da FALTA_ARCHIVO).
 *  - '' si viene sin archivo o vacío (en el Java, MultipartFile.isEmpty()).
 */
function leerArchivo(string $campo): ?string
{
    $archivo = $_FILES[$campo] ?? null;
    // "foto[]" llega a PHP como lista; para Spring es otro campo distinto de "foto"
    if (!is_array($archivo) || is_array($archivo['error'])) {
        return null;
    }
    if ($archivo['error'] === UPLOAD_ERR_NO_FILE) {
        return '';
    }
    if ($archivo['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($archivo['tmp_name'])) {
        throw new \RuntimeException("No se pudo recibir el archivo '$campo' (error {$archivo['error']})");
    }
    $contenido = file_get_contents($archivo['tmp_name']);
    if ($contenido === false) {
        throw new \RuntimeException("No se pudo leer el archivo '$campo'");
    }
    return $contenido;
}

function demasiadoGrande(): never
{
    error(413, 'ARCHIVO_DEMASIADO_GRANDE', 'La foto no puede pasar de 10 MB');
}

/** "21M" → 22020096. Valor vacío o 0 = sin límite. */
function bytesDeIni(string $valor): int
{
    $valor = trim($valor);
    if ($valor === '' || (int) $valor <= 0) {
        return PHP_INT_MAX;
    }
    $numero = (int) $valor;
    return match (strtoupper(substr($valor, -1))) {
        'G' => $numero * 1024 ** 3,
        'M' => $numero * 1024 ** 2,
        'K' => $numero * 1024,
        default => $numero,
    };
}
