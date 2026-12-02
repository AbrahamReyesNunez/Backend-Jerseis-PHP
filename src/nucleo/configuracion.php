<?php
/*
 * Ajustes del backend (equivale a application.properties y AppProperties del Java).
 *
 * Están en config.php, en la carpeta del backend: una copia de config.ejemplo.php rellenada.
 * config.php NO va a Git y NUNCA se pega en un chat (lleva contraseñas y claves).
 *
 * Para las pruebas se puede usar otro archivo con la variable de entorno CONFIG_JERSEYS
 * (la ruta completa al archivo), sin tocar vuestro config.php.
 */

declare(strict_types=1);

/**
 * Lee un ajuste con puntos:  config('jwt.secreto'),  config('limites.login.capacidad', 30).
 * Si no existe, devuelve $porDefecto.
 */
function config(string $clave, mixed $porDefecto = null): mixed
{
    static $ajustes = null;
    if ($ajustes === null) {
        $archivo = getenv('CONFIG_JERSEYS') ?: RAIZ_BACKEND . '/config.php';
        if (!is_file($archivo)) {
            throw new RuntimeException("No existe $archivo: copia config.ejemplo.php como config.php y rellénalo");
        }
        $ajustes = require $archivo;
        if (!is_array($ajustes)) {
            throw new RuntimeException("$archivo tiene que devolver un array (return [ ... ];)");
        }
    }

    $valor = $ajustes;
    foreach (explode('.', $clave) as $parte) {
        if (!is_array($valor) || !array_key_exists($parte, $valor)) {
            return $porDefecto;
        }
        $valor = $valor[$parte];
    }
    return $valor;
}

/**
 * Una clave secreta de config.php (la del JWT o la del hash). Si es corta, el backend no
 * funciona: con menos de 32 caracteres se podría adivinar (como en el Java).
 */
function secretoDeConfig(string $clave): string
{
    $secreto = (string) config($clave, '');
    if (strlen($secreto) < 32) {
        throw new RuntimeException("$clave (config.php) tiene que tener al menos 32 caracteres");
    }
    return $secreto;
}
