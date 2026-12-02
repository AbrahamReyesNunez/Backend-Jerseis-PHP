<?php
declare(strict_types=1);

/*
 * Parte 6 · Correos: la ruta del correo de prueba (de AdminController.java, solo esta ruta).
 *
 * Funciones de otras partes que usa (nombres propuestos, iguales que en la parte 10):
 *   Parte 1:  ruta(), exigirRol(), responder(), error(), config()
 *   Parte 2:  bd()      solo si exigirRol() no devuelve el email
 */

require_once __DIR__ . '/../../src/correo/correo.php';

// Como el Java con app.correo.obligatorio: en el hosting, sin servidor de correo la API no funciona
// (500, y el motivo en el log) en vez de abrir la web sin que llegue ningún correo.
exigirCorreoSiEsObligatorio();

// Comprueba que el servidor de correo está bien configurado. Va al email del admin, o a ?para=otro@email.com.
// Si falla, responde 503 con el error del servidor de correo.
ruta('POST', '/api/admin/correo/prueba', function (): void {
    $admin = exigirRol('ADMIN');
    // Como @RequestParam de Spring: de la URL o de un formulario
    $para = $_GET['para'] ?? $_POST['para'] ?? null;
    $para = is_string($para) ? trim($para) : '';
    $destinatario = $para !== '' ? $para : emailDelUsuario($admin);

    enviarPrueba($destinatario);
    responder(200, ['mensaje' => "Correo de prueba enviado a $destinatario. Revisa la bandeja (y el spam)."]);
});
