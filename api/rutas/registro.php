<?php
declare(strict_types=1);

/*
 * Parte 3 · Registro y verificación del email (de auth/AuthController.java, solo estas 3 rutas).
 * Las tres son públicas: no piden sesión.
 *
 * Funciones de otras partes que usa este módulo.
 * Con el nombre del documento de reparto o de su rama:
 *   Parte 1:  error(int $http, string $codigo, string $mensaje, ?array $campos = null): never
 *   Parte 11: comprobarLimite(string $accion): void           429 DEMASIADAS_PETICIONES
 *             verificarCaptcha(mixed $token): void            400 CAPTCHA_... o 503 CAPTCHA_NO_DISPONIBLE
 *             ipRealCliente(): string
 * Con un nombre propuesto (los mismos que la parte 10), que hay que ajustar cuando exista la versión buena:
 *   Parte 1:  ruta(string $metodo, string $ruta, callable $funcion)
 *             cuerpoJson(): array                400 JSON_INVALIDO si el cuerpo no es un objeto JSON
 *             responder(int $http, mixed $datos): void
 *             config(string $clave, mixed $porDefecto = null): mixed     usa 'url_publica'
 *             hashSeguro(?string $valor): ?string                         HMAC-SHA256 en hexadecimal
 *   Parte 2:  bd(): PDO                          con ERRMODE_EXCEPTION, utf8mb4 y UTC
 *   Parte 6:  enviarVerificacion(string $email, string $nombre, string $enlace): void
 */

require_once __DIR__ . '/../../src/registro/registro.php';

// Como en el Java, primero se lee y valida el cuerpo (un 400 no gasta intentos), después el límite y
// el CAPTCHA, y por último el registro, que es lo único que abre una transacción.

ruta('POST', '/api/auth/registro', function (): void {
    $datos = Registro\leerRegistro(cuerpoJson());
    comprobarLimite(LIMITE_REGISTRO);
    // Fuera de la transacción del registro: así no se queda abierta mientras contesta Cloudflare
    verificarCaptcha($datos['captchaToken']);
    Registro\registrar(bd(), $datos, ipRealCliente());
    responder(201, ['mensaje' => 'Cuenta creada. Revisa tu correo para activarla.']);
});

// Es el enlace del correo: un GET que abre el navegador y lo lleva a una página del front.
ruta('GET', '/api/auth/verificar', function (): void {
    $token = $_GET['token'] ?? null;
    if (!is_string($token)) {
        // Sin ?token= el Java no redirige: responde 500 (decidido: igual que el Java)
        error_log('GET /api/auth/verificar sin el parámetro token');
        error(500, 'ERROR_INTERNO', 'Ha ocurrido un error inesperado');
    }
    $destino = Registro\urlPublica() . '/verificacion.html?resultado=';
    $resultado = Registro\verificar(bd(), $token); // "ok", "caducado" o "invalido"
    http_response_code(302);
    header('Location: ' . $destino . $resultado);
});

ruta('POST', '/api/auth/reenviar-verificacion', function (): void {
    $email = Registro\leerReenvio(cuerpoJson());
    comprobarLimite(LIMITE_REENVIAR_VERIFICACION);
    Registro\reenviarVerificacion(bd(), $email);
    // Lo mismo exista o no la cuenta: no se revela qué emails están registrados
    responder(200, ['mensaje' => 'Si la cuenta existe y no está verificada, te hemos enviado otro correo.']);
});
