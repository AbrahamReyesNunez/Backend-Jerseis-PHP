<?php
/*
 * Datos del visitante para el antifraude (equivale a DatosCliente y HashSeguro del Java).
 */

declare(strict_types=1);

/** Como en el Java (DatosCliente.MAX_USER_AGENT): votos.user_agent es VARCHAR(300). */
const MAX_USER_AGENT = 300;

/**
 * La IP y el navegador de quien hace la petición:  ['ip' => '1.2.3.4', 'userAgent' => 'Mozilla/5.0 ...']
 * El navegador se corta a 300 caracteres. Cualquiera de los dos puede ser null.
 *
 * La IP la da la parte 11 (ipRealCliente(), que entiende Cloudflare) cuando está cargada;
 * si no, la de la conexión (REMOTE_ADDR).
 */
function datosCliente(): array
{
    $ip = function_exists('ipRealCliente') ? ipRealCliente() : ($_SERVER['REMOTE_ADDR'] ?? null);
    $agente = $_SERVER['HTTP_USER_AGENT'] ?? null;
    if (is_string($agente)) {
        $agente = mb_substr(mb_scrub($agente, 'UTF-8'), 0, MAX_USER_AGENT);
    }
    return [
        'ip' => is_string($ip) && $ip !== '' ? $ip : null,
        'userAgent' => is_string($agente) ? $agente : null,
    ];
}

/**
 * HMAC-SHA256 en hexadecimal (64 caracteres) con la clave hash.secreto de config.php.
 * Para guardar IPs y tokens sin guardar el dato real. null → null.
 *
 * ¿Por qué no un SHA-256 normal? Solo hay unos 4.000 millones de IPv4: un ordenador calcula
 * el hash de todas en poco tiempo y "deshace" el hash. Con HMAC, sin la clave no se puede.
 */
function hashSeguro(?string $valor): ?string
{
    if ($valor === null) {
        return null;
    }
    return hash_hmac('sha256', $valor, secretoDeConfig('hash.secreto'));
}
