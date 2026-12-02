<?php
declare(strict_types=1);

/*
 * SOLO PARA PRUEBAS (lo arranca casos.php). Un servidor de correo FALSO, como GreenMail en los tests
 * del Java: habla SMTP con STARTTLS y guarda cada correo que le llega en un archivo .eml para poder
 * mirarlo. No sale nada a internet.
 *
 *     php servidor-smtp.php <carpeta donde guardar> <certificado+clave PEM>
 *
 * Escribe en la salida el puerto en el que escucha. Para provocar fallos:
 *   - la contraseña "mala" no entra (535)
 *   - los destinatarios con "rechaza" en el email no existen (550)
 */

if (PHP_SAPI !== 'cli') {
    exit;
}

[, $carpeta, $certificado] = $argv;

$servidor = stream_socket_server('tcp://127.0.0.1:0', $codigo, $mensaje);
if ($servidor === false) {
    fwrite(STDERR, "No se puede abrir el servidor SMTP de pruebas: $mensaje\n");
    exit(1);
}
echo parse_url('tcp://' . stream_socket_get_name($servidor, false), PHP_URL_PORT), "\n";
fflush(STDOUT);

$recibidos = 0;
while (true) {
    $conexion = @stream_socket_accept($servidor, 60);
    if ($conexion !== false) {
        atender($conexion, $carpeta, $certificado, $recibidos);
        @fclose($conexion);
    }
}

function responder($conexion, string $linea): void
{
    fwrite($conexion, $linea . "\r\n");
}

function atender($conexion, string $carpeta, string $certificado, int &$recibidos): void
{
    stream_set_timeout($conexion, 15);
    responder($conexion, '220 smtp.prueba ESMTP');
    $cifrado = false;
    $remitente = '';
    $destinatarios = [];

    while (($linea = fgets($conexion)) !== false) {
        $linea = rtrim($linea, "\r\n");
        $orden = strtoupper($linea);

        if (str_starts_with($orden, 'EHLO') || str_starts_with($orden, 'HELO')) {
            // Antes de cifrar solo se ofrece STARTTLS; después, entrar con usuario y contraseña
            fwrite($conexion, "250-smtp.prueba\r\n" . ($cifrado ? "250-AUTH PLAIN\r\n" : "250-STARTTLS\r\n")
                . "250 8BITMIME\r\n");
        } elseif ($orden === 'STARTTLS') {
            responder($conexion, '220 Adelante');
            stream_context_set_option($conexion, 'ssl', 'local_cert', $certificado);
            stream_context_set_option($conexion, 'ssl', 'verify_peer', false);
            if (!@stream_socket_enable_crypto($conexion, true, STREAM_CRYPTO_METHOD_TLS_SERVER)) {
                return;
            }
            $cifrado = true;
        } elseif (str_starts_with($orden, 'AUTH PLAIN')) {
            $datos = trim(substr($linea, 10));
            if ($datos === '') {
                responder($conexion, '334 ');
                $datos = rtrim((string) fgets($conexion), "\r\n");
            }
            $partes = array_pad(explode("\0", (string) base64_decode($datos)), 3, '');
            responder($conexion, $partes[2] === 'mala'
                ? '535 5.7.8 Usuario o clave incorrectos'
                : '235 2.7.0 Dentro');
        } elseif (str_starts_with($orden, 'MAIL FROM:')) {
            $remitente = trim(substr($linea, 10));
            $destinatarios = [];
            responder($conexion, '250 OK');
        } elseif (str_starts_with($orden, 'RCPT TO:')) {
            $destino = trim(substr($linea, 8));
            if (str_contains($destino, 'rechaza')) {
                responder($conexion, '550 5.1.1 Ese buzon no existe');
            } else {
                $destinatarios[] = $destino;
                responder($conexion, '250 OK');
            }
        } elseif ($orden === 'DATA') {
            responder($conexion, '354 Adelante');
            $contenido = '';
            while (($trozo = fgets($conexion)) !== false && rtrim($trozo, "\r\n") !== '.') {
                $contenido .= str_starts_with($trozo, '..') ? substr($trozo, 1) : $trozo;
            }
            $recibidos++;
            file_put_contents(sprintf('%s/%03d.eml', $carpeta, $recibidos),
                "X-Sobre-De: $remitente\r\nX-Sobre-Para: " . implode(',', $destinatarios) . "\r\n" . $contenido);
            responder($conexion, '250 OK guardado');
        } elseif ($orden === 'RSET' || $orden === 'NOOP') {
            responder($conexion, '250 OK');
        } elseif ($orden === 'QUIT') {
            responder($conexion, '221 Adios');
            return;
        } else {
            responder($conexion, '502 No implementado');
        }
    }
}
