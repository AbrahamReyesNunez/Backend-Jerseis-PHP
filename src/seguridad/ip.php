<?php
/**
 * La IP real del visitante (equivale a la parte de la IP de comun/DatosCliente.java).
 *
 * Si el dominio pasa por Cloudflare, REMOTE_ADDR es la IP de un servidor de Cloudflare y la
 * del visitante llega en la cabecera CF-Connecting-IP. Pero esa cabecera la puede poner
 * cualquiera: solo se le hace caso si la petición viene DE VERDAD de Cloudflare (REMOTE_ADDR
 * dentro de sus rangos). Es la misma idea que el Java, que solo se fía de X-Forwarded-For si
 * la petición llega desde una IP interna. Si no, alguien cambiaría de IP en cada intento y
 * se saltaría el límite de peticiones.
 */

declare(strict_types=1);

/**
 * Rangos de Cloudflare, de https://www.cloudflare.com/ips/ (cambian muy de vez en cuando;
 * si Cloudflare añade uno, se añade aquí).
 */
const RANGOS_CLOUDFLARE = [
    '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
    '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
    '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
    '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
    '2a06:98c0::/29', '2c0f:f248::/32',
];

/** IP del visitante, para el límite de peticiones y el hash de IP de los votos. */
function ipRealCliente(): string
{
    $remota = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $deCloudflare = trim((string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));

    if ($deCloudflare !== '' && ipEsDeCloudflare($remota)
            && filter_var($deCloudflare, FILTER_VALIDATE_IP) !== false) {
        return $deCloudflare;
    }
    return $remota;
}

function ipEsDeCloudflare(string $ip): bool
{
    foreach (RANGOS_CLOUDFLARE as $rango) {
        if (ipEnRango($ip, $rango)) {
            return true;
        }
    }
    return false;
}

/** ¿Está $ip dentro de $rango (CIDR, IPv4 o IPv6)? */
function ipEnRango(string $ip, string $rango): bool
{
    [$red, $bits] = explode('/', $rango, 2);
    $ipBin = @inet_pton($ip);
    $redBin = @inet_pton($red);
    if ($ipBin === false || $redBin === false || strlen($ipBin) !== strlen($redBin)) {
        return false; // IP no válida, o IPv4 contra un rango IPv6 (o al revés)
    }
    $bits = (int) $bits;
    $bytesEnteros = intdiv($bits, 8);
    if (substr($ipBin, 0, $bytesEnteros) !== substr($redBin, 0, $bytesEnteros)) {
        return false;
    }
    $resto = $bits % 8;
    if ($resto === 0) {
        return true;
    }
    $mascara = (0xFF << (8 - $resto)) & 0xFF;
    return (ord($ipBin[$bytesEnteros]) & $mascara) === (ord($redBin[$bytesEnteros]) & $mascara);
}
