<?php
/*
 * Atender una petición de principio a fin. Lo llama api/index.php; nadie más.
 *
 *   1. Cabeceras de seguridad (parte 11) y CORS.
 *   2. Reglas de acceso de SeguridadConfig (comprobarAcceso()): 401 / 403 antes de nada.
 *   3. Tamaño de las subidas: 413 si una foto pasa de 10 MB o la petición de 21 MB.
 *   4. La ruta (router.php).
 *   5. Si algo falla: transacción deshecha y el JSON de error (errores.php).
 */

declare(strict_types=1);

/** spring.servlet.multipart.max-file-size=10MB y max-request-size=21MB del Java */
const TAMANO_MAXIMO_ARCHIVO = 10 * 1024 * 1024;
const TAMANO_MAXIMO_PETICION = 21 * 1024 * 1024;

function atenderPeticion(?array $archivosDeRutas = null): void
{
    $metodo = metodoDeLaPeticion();
    $ruta = rutaDeLaPeticion();

    // Lo que escriba alguien con echo o var_dump no puede romper el JSON: se guarda aparte
    $nivelBuffer = ob_get_level();
    ob_start();
    register_shutdown_function('responderSiPhpMuere', $nivelBuffer);

    $cabeceras = [];
    try {
        if (function_exists('aplicarCabecerasSeguridad')) {
            aplicarCabecerasSeguridad(); // parte 11
        }
        $cabeceras = cabecerasCors();

        if (esPreflightCors($metodo)) {
            responderPreflightCors($cabeceras);
        } else {
            comprobarAcceso($metodo, $ruta);
            comprobarTamanoDeLaSubida();
            cargarRutas($archivosDeRutas);
            despachar($metodo, $ruta);

            if (EstadoNucleo::$bd?->inTransaction()) {
                throw new LogicException('La ruta ha terminado con una transacción sin confirmar (falta commit())');
            }
        }
    } catch (Throwable $e) {
        deshacerTransaccionAbierta();
        [$estado, $cuerpo] = respuestaDeError($e, $metodo, $ruta);
        responderError($estado, $cuerpo);
    }

    enviarRespuesta($nivelBuffer, $cabeceras);
}

function deshacerTransaccionAbierta(): void
{
    try {
        if (EstadoNucleo::$bd?->inTransaction()) {
            EstadoNucleo::$bd->rollBack();
        }
    } catch (Throwable $e) {
        error_log('No se pudo deshacer la transacción: ' . $e->getMessage());
    }
}

function enviarRespuesta(int $nivelBuffer, array $cabecerasExtra): void
{
    $basura = '';
    while (ob_get_level() > $nivelBuffer) {
        $basura .= ob_get_clean();
    }
    if ($basura !== '') {
        error_log('[' . metodoDeLaPeticion() . ' ' . rutaDeLaPeticion() . '] Texto escrito fuera de responder() '
            . '(¿un echo o un var_dump?), no se envía: ' . mb_substr($basura, 0, 300));
    }

    $respuesta = EstadoNucleo::$respuesta ?? ['estado' => 200, 'cuerpo' => null, 'cabeceras' => []];
    EstadoNucleo::$respuestaEnviada = true;
    if (headers_sent()) {
        return;
    }
    http_response_code($respuesta['estado']);
    foreach ($cabecerasExtra + $respuesta['cabeceras'] as $nombre => $valor) {
        header("$nombre: $valor");
    }
    if ($respuesta['cuerpo'] !== null && $respuesta['estado'] !== 204) {
        echo $respuesta['cuerpo'];
    }
}

/** Si PHP muere de golpe (error fatal, sin memoria...), al menos sale el JSON de error 500. */
function responderSiPhpMuere(int $nivelBuffer): void
{
    $fallo = error_get_last();
    $fatales = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR;
    if (EstadoNucleo::$respuestaEnviada || $fallo === null || ($fallo['type'] & $fatales) === 0) {
        return;
    }
    error_log('[' . metodoDeLaPeticion() . ' ' . rutaDeLaPeticion() . '] Error fatal: '
        . $fallo['message'] . ' en ' . $fallo['file'] . ':' . $fallo['line']);
    EstadoNucleo::$respuesta = null;
    responderError(500, ['codigo' => 'ERROR_INTERNO', 'mensaje' => 'Ha ocurrido un error inesperado', 'campos' => null]);
    enviarRespuesta($nivelBuffer, []);
}

// ----- Tamaño de las subidas (MaxUploadSizeExceededException del Java → 413) -----

function comprobarTamanoDeLaSubida(): void
{
    $tipo = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    if (!str_starts_with($tipo, 'multipart/form-data')) {
        return;
    }
    $longitud = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    // Si pasa del post_max_size de PHP, PHP tira los archivos sin avisar: también es "demasiado grande"
    if ($longitud > TAMANO_MAXIMO_PETICION || $longitud > bytesDeIni((string) ini_get('post_max_size'))) {
        archivoDemasiadoGrande();
    }
    foreach ($_FILES as $archivo) {
        foreach ((array) $archivo['error'] as $codigo) {
            if ($codigo === UPLOAD_ERR_INI_SIZE || $codigo === UPLOAD_ERR_FORM_SIZE) {
                archivoDemasiadoGrande();
            }
        }
        foreach ((array) $archivo['size'] as $tamano) {
            if ($tamano > TAMANO_MAXIMO_ARCHIVO) {
                archivoDemasiadoGrande();
            }
        }
    }
}

/** "8M" → 8388608. "0" (sin límite) → el máximo. */
function bytesDeIni(string $valor): int
{
    $valor = trim($valor);
    if ($valor === '' || $valor === '0') {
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

// ----- CORS (la configuración de CORS de SeguridadConfig) -----
// En el hosting no hace falta: front y API están en el mismo dominio y config 'cors.origenes' va vacío.
// En vuestro ordenador deja que el front abierto con Live Server (otro puerto) llame a la API.

function origenPermitido(): ?string
{
    $origen = $_SERVER['HTTP_ORIGIN'] ?? null;
    $permitidos = array_filter((array) config('cors.origenes', []), fn ($o) => is_string($o) && $o !== '');
    return is_string($origen) && in_array($origen, $permitidos, true) ? $origen : null;
}

function cabecerasCors(): array
{
    $origen = origenPermitido();
    return $origen === null ? [] : ['Access-Control-Allow-Origin' => $origen, 'Vary' => 'Origin'];
}

function esPreflightCors(string $metodo): bool
{
    return $metodo === 'OPTIONS' && isset($_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD']);
}

/** La pregunta previa del navegador ("¿puedo llamarte desde este origen?"). Si no: 403, como Spring. */
function responderPreflightCors(array $cabeceras): void
{
    $metodoPedido = strtoupper((string) $_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD']);
    if ($cabeceras === [] || !in_array($metodoPedido, [...METODOS_DE_RUTA, 'OPTIONS'], true)) {
        EstadoNucleo::$respuesta = ['estado' => 403, 'cuerpo' => 'Invalid CORS request', 'cabeceras' => []];
        return;
    }
    EstadoNucleo::$respuesta = ['estado' => 200, 'cuerpo' => null, 'cabeceras' => [
        'Access-Control-Allow-Methods' => 'GET,POST,PUT,PATCH,DELETE,OPTIONS',
        'Access-Control-Allow-Headers' => 'Authorization,Content-Type',
        'Access-Control-Max-Age' => '1800',
    ]];
}
