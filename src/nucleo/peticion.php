<?php
/*
 * Leer la petición: el cuerpo JSON, los parámetros de la URL y la cabecera de la sesión.
 */

declare(strict_types=1);

/**
 * El cuerpo de la petición, que tiene que ser un objeto JSON { ... }, como array asociativo
 * (los objetos de dentro también salen como arrays). Si no es JSON, está vacío o no es un
 * objeto (una lista, un número...): 400 JSON_INVALIDO, como el Java.
 *
 * Comprobar los TIPOS es cosa de cada ruta: en Java, {"activo": "hola"} donde va un booleano
 * también es 400 JSON_INVALIDO (jsonInvalido()).
 */
function cuerpoJson(): array
{
    if (EstadoNucleo::$cuerpoJson === null) {
        $texto = trim((string) file_get_contents('php://input'));
        if (!str_starts_with($texto, '{')) {
            jsonInvalido();
        }
        try {
            $datos = json_decode($texto, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            jsonInvalido();
        }
        if (!is_array($datos)) {
            jsonInvalido();
        }
        EstadoNucleo::$cuerpoJson = $datos;
    }
    return EstadoNucleo::$cuerpoJson;
}

/** Un parámetro de la consulta (?nombre=valor), o null si no viene (o viene como lista). */
function parametro(string $nombre): ?string
{
    $valor = $_GET[$nombre] ?? null;
    return is_string($valor) ? $valor : null;
}

/**
 * Un {id} de la URL convertido en número. Si no lo es (o no cabe en un long de Java):
 * 400 PARAMETRO_INVALIDO "El valor de 'id' no es válido", como el Java.
 *     ruta('GET', '/api/admin/jerseys/{id}', function (string $id): void { $id = idDeLaUrl($id); ... });
 */
function idDeLaUrl(string $valor, string $nombre = 'id'): int
{
    // Como Long.valueOf() del Java: signo opcional y solo cifras (los ceros de delante valen)
    if (preg_match('/^[+-]?\d+$/D', $valor) !== 1) {
        parametroInvalido($nombre);
    }
    $numero = filter_var(preg_replace('/^([+-]?)0+(?=\d)/', '$1', $valor), FILTER_VALIDATE_INT);
    if ($numero === false) {
        parametroInvalido($nombre); // no cabe en 64 bits
    }
    return $numero;
}

/**
 * La cabecera "Authorization", o null si no viene. Con Apache como CGI o FastCGI, PHP no la
 * recibe tal cual: api/.htaccess (o la regla de nginx) la pasa en otra variable.
 */
function cabeceraAutorizacion(): ?string
{
    foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $variable) {
        $valor = $_SERVER[$variable] ?? '';
        if (is_string($valor) && $valor !== '') {
            return $valor;
        }
    }
    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $nombre => $valor) {
            if (strcasecmp((string) $nombre, 'Authorization') === 0 && $valor !== '') {
                return (string) $valor;
            }
        }
    }
    return null;
}

/** GET, POST, PUT, PATCH, DELETE u OPTIONS */
function metodoDeLaPeticion(): string
{
    return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
}

/**
 * La ruta pedida, desde /api: "/api/votos/mios". Sin la consulta (?...) y sin lo que vaya
 * delante si la API no está en la raíz del dominio (https://x.es/backend/api/... → /api/...).
 */
function rutaDeLaPeticion(): string
{
    $ruta = explode('?', (string) ($_SERVER['REQUEST_URI'] ?? '/'), 2)[0];
    if ($ruta !== '/api' && !str_starts_with($ruta, '/api/')) {
        $posicion = strpos($ruta, '/api/');
        if ($posicion !== false) {
            $ruta = substr($ruta, $posicion);
        }
    }
    return $ruta === '' ? '/' : $ruta;
}
