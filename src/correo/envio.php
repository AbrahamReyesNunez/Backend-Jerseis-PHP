<?php
/**
 * Parte 6 · Cómo se envían los correos (traducción de correo/CorreoService.java).
 *
 * Diferencias con el Java (decididas en el reparto):
 *  - En PHP no hay segundo plano: cada correo suelto sale dentro de la misma petición.
 *  - No se espera al commit: QUIEN LLAMA envía el correo DESPUÉS de hacer commit() de sus cambios.
 *    Si la transacción falla, no se llama y no sale nada.
 *  - Los avisos a todos no salen de aquí: la parte 13 guarda los mensajes (plantillas.php) en
 *    correos_pendientes y los va mandando con enviarMensaje().
 *  - Sin servidor SMTP (correo.host vacío, en desarrollo) el correo se escribe en correo.archivo_local
 *    (o en el log de PHP si no hay archivo). El correo de prueba, en cambio, da 503.
 *
 * Ajustes de config.php que usa (ver docs/parte-06-correos.md):
 *   correo.host, correo.puerto, correo.usuario, correo.password, correo.remitente,
 *   correo.nombre_remitente, correo.archivo_local
 */

declare(strict_types=1);

use PHPMailer\PHPMailer\Exception as ExcepcionCorreo;
use PHPMailer\PHPMailer\PHPMailer;

if (!class_exists(PHPMailer::class) && is_file(dirname(__DIR__, 2) . '/vendor/autoload.php')) {
    require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
}

/** El logo de la cabecera, que va DENTRO de cada correo (imagen incrustada "cid:logo"). */
const CORREO_LOGO = __DIR__ . '/logo.png';

/** ¿Hay servidor de correo? Sin él, los correos solo se escriben (desarrollo). */
function correoConfigurado(): bool
{
    return trim((string) config('correo.host', '')) !== '';
}

/**
 * ¿Es obligatorio tener servidor de correo? Como app.correo.obligatorio del Java: en el hosting sí, porque
 * sin correo nadie podría activar su cuenta. Lo es con correo.obligatorio = true y, además, siempre que la
 * web vaya por https (el hosting), aunque alguien haya dejado el false del config.ejemplo.php.
 */
function correoObligatorio(): bool
{
    return (bool) config('correo.obligatorio', false)
        || str_starts_with((string) config('url_publica', ''), 'https://');
}

/**
 * Si el correo es obligatorio y falta el servidor, error. El Java no arrancaba; aquí lo llama
 * api/rutas/correo.php al cargar, así que toda la API responde 500 (con el motivo en el log) hasta que se
 * ponga correo.host en config.php. Así nadie abre la web sin correo sin darse cuenta.
 */
function exigirCorreoSiEsObligatorio(): void
{
    if (correoObligatorio() && !correoConfigurado()) {
        throw new RuntimeException('Falta correo.host en config.php: sin servidor de correo nadie puede activar '
            . 'su cuenta (correo.obligatorio, o la web va por https)');
    }
}

/**
 * Envía el mensaje ahora. Si el servidor de correo falla, LANZA la excepción: quien llama decide
 * (la parte 13 lo deja pendiente y lo reintenta en la siguiente vuelta del cron).
 * Sin servidor SMTP (solo en desarrollo), lo escribe en el archivo de correos y no falla. Si el correo es
 * obligatorio, lanza: el cron no da por enviado un aviso que solo se ha escrito en el log.
 */
function enviarMensaje(array $mensaje): void
{
    if (!correoConfigurado()) {
        exigirCorreoSiEsObligatorio();
        escribirCorreoLocal($mensaje);
        return;
    }
    prepararCorreo($mensaje)->send();
}

/**
 * Como enviarMensaje(), pero si falla solo lo apunta en el log: un correo que no sale no puede
 * romper lo que estaba haciendo el usuario (registrarse, el admin retirando un jersey...).
 * Es lo que hacía el Java con los correos en segundo plano. El usuario puede pedir otro.
 */
function enviarSinFallar(array $mensaje): void
{
    try {
        enviarMensaje($mensaje);
    } catch (Throwable $e) {
        error_log("No se pudo enviar el correo «{$mensaje['asunto']}» a {$mensaje['para']}: " . $e->getMessage());
    }
}

/**
 * El correo listo para mandar por SMTP. Va aparte de enviarMensaje() para poder mirarlo en las pruebas.
 * Lleva las dos versiones (texto plano y HTML: cada programa de correo enseña la que sabe) y el logo
 * incrustado, que se ve aunque el programa bloquee las imágenes de internet.
 */
function prepararCorreo(array $mensaje): PHPMailer
{
    $usuario = trim((string) config('correo.usuario', ''));
    $remitente = trim((string) config('correo.remitente', ''));
    // Sin remitente se usa la cuenta SMTP: Gmail y otros exigen que sea la misma
    $direccion = $remitente !== '' ? $remitente : $usuario;
    if ($direccion === '') {
        throw new RuntimeException('Falta la dirección del remitente: define correo.remitente o correo.usuario en config.php');
    }

    $correo = new PHPMailer(true); // true = si algo falla, lanza una excepción
    $correo->isSMTP();
    $correo->Host = trim((string) config('correo.host'));
    $correo->Port = (int) config('correo.puerto', 587);
    $correo->SMTPAuth = $usuario !== '';
    $correo->Username = $usuario;
    $correo->Password = (string) config('correo.password', '');
    $correo->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS; // obligatorio, como en el Java
    $correo->Timeout = 10;                                // segundos para conectar y para cada respuesta
    $correo->CharSet = PHPMailer::CHARSET_UTF8;
    $correo->Encoding = PHPMailer::ENCODING_QUOTED_PRINTABLE;

    $correo->setFrom($direccion, (string) config('correo.nombre_remitente', 'El hilo que nos une'));
    $correo->addAddress($mensaje['para']);
    $correo->Subject = $mensaje['asunto'];
    $correo->isHTML(true);
    $correo->Body = $mensaje['html'];
    $correo->AltBody = $mensaje['texto'];
    $correo->addEmbeddedImage(CORREO_LOGO, 'logo', 'logo.png', PHPMailer::ENCODING_BASE64, 'image/png');
    return $correo;
}

/** Sin servidor SMTP: el correo se escribe para poder copiar el enlace (solo en desarrollo). */
function escribirCorreoLocal(array $mensaje): void
{
    $bloque = "\n===== CORREO (no enviado: no hay SMTP configurado) =====\n"
        . "Para: {$mensaje['para']}\n"
        . "Asunto: {$mensaje['asunto']}\n"
        . "{$mensaje['texto']}\n"
        . "========================================================\n";
    $archivo = trim((string) config('correo.archivo_local', ''));
    if ($archivo === '' || file_put_contents($archivo, $bloque, FILE_APPEND | LOCK_EX) === false) {
        error_log($bloque);
    }
}

// ===================== Lo que usan las demás partes =====================
// Todas se llaman DESPUÉS del commit y nunca fallan: si el correo no sale, se apunta en el log.

/** Parte 3: registro y reenviar la verificación. */
function enviarVerificacion(string $email, string $nombre, string $enlace): void
{
    enviarSinFallar(mensajeVerificacion($email, $nombre, $enlace));
}

/** Parte 4: "he olvidado mi contraseña". */
function enviarRecuperacionPassword(string $email, string $nombre, string $enlace): void
{
    enviarSinFallar(mensajeRecuperacionPassword($email, $nombre, $enlace));
}

/** Parte 10: el admin retira un jersey. $puedeResubir = la fase es SUBIDA. */
function enviarJerseyEliminado(string $email, string $nombre, string $motivo, bool $puedeResubir): void
{
    enviarSinFallar(mensajeJerseyEliminado($email, $nombre, $motivo, $puedeResubir));
}

/** Partes 12 y 14: tu voto ya no cuenta (lo ha anulado el admin o se ha retirado el jersey). */
function enviarVotoAnulado(string $email, string $nombre, int $puntos, string $motivo): void
{
    enviarSinFallar(mensajeVotoAnulado($email, $nombre, $puntos, $motivo));
}

/**
 * El correo de prueba del admin. A diferencia del resto, se envía AHORA y, si falla, responde con
 * el error (503) en vez de solo apuntarlo.
 */
function enviarPrueba(string $destinatario): void
{
    if (!correoConfigurado()) {
        error(503, 'CORREO_NO_CONFIGURADO',
            'No hay servidor de correo configurado (MAIL_HOST): los correos solo se escriben en la consola');
    }
    try {
        prepararCorreo(mensajePrueba($destinatario))->send();
    } catch (ExcepcionCorreo $e) {
        // Solo los fallos del correo (como MailException en el Java); cualquier otro error es un 500
        error_log('Falló el correo de prueba: ' . $e->getMessage());
        error(503, 'CORREO_NO_ENVIADO', 'El servidor de correo ha rechazado el envío: ' . $e->getMessage());
    }
}

/** El email de quien ha iniciado sesión: el de exigirRol() o, si no lo trae, el de la base de datos. */
function emailDelUsuario(array $usuario): string
{
    if (isset($usuario['email']) && is_string($usuario['email'])) {
        return $usuario['email'];
    }
    $consulta = bd()->prepare('SELECT email FROM usuarios WHERE id = ?');
    $consulta->execute([$usuario['id']]);
    return (string) $consulta->fetchColumn();
}
