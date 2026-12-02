<?php
/*
 * Rutas de PRUEBA del núcleo. Usan direcciones de verdad (/api/fase, /api/admin/...) para probar las
 * reglas de acceso de SeguridadConfig, pero hacen cosas de prueba. Solo las carga servidor.php.
 */

declare(strict_types=1);

// Solo para las pruebas: desde el navegador (si se subiera al hosting) no hace nada
if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}

// Pública: responde con el usuario si hay sesión (o null)
ruta('GET', '/api/fase', function (): void {
    responder(200, ['fase' => 'PRUEBA', 'usuario' => usuarioActualOpcional()]);
});

// Con sesión (no está en ninguna lista: basta con haber entrado)
ruta('GET', '/api/votos/mios', function (): void {
    responder(200, usuarioActual());
});

// Solo admin
ruta('GET', '/api/admin/prueba', function (): void {
    responder(200, exigirRol('ADMIN'));
});
ruta('GET', '/api/ranking', function (): void {
    responder(200, ['ranking' => []]);
});

// Trozos de la URL
ruta('GET', '/api/admin/jerseys/{id}', function (string $id): void {
    responder(200, ['id' => idDeLaUrl($id)]);
});
ruta('GET', '/api/admin/jerseys/{id}/fotos/{nombre}', function (string $id, string $nombre): void {
    responder(200, ['id' => idDeLaUrl($id), 'nombre' => $nombre]);
});
// Más concreta que la de {id}: tiene que ganar
ruta('GET', '/api/admin/jerseys/todos', function (): void {
    responder(200, ['todos' => true]);
});

// Cuerpo JSON: lo devuelve tal cual
ruta('POST', '/api/auth/login', function (): void {
    responder(200, cuerpoJson());
});

// Errores
ruta('POST', '/api/auth/registro', function (): void {
    datosInvalidos(['email' => 'no es un email válido', 'nombre' => 'no debe estar vacío']);
});
ruta('GET', '/api/jerseys', function (): void {
    error(409, 'YA_HAS_VOTADO', 'Ya has votado. Los votos no se pueden cambiar.');
});
ruta('GET', '/api/resultados', function (): void {
    throw new RuntimeException('Detalle interno que el cliente no puede ver: contraseña=1234');
});
ruta('POST', '/api/auth/olvide-password', function (): void {
    $vacio = [];
    responder(200, ['valor' => $vacio['no-existe']]); // aviso de PHP → 500
});

// Respuestas especiales
ruta('POST', '/api/auth/reenviar-verificacion', function (): void {
    echo 'texto que no debe salir';
    responder(201, ['creado' => true, 'texto' => 'Navideño ñ €']);
});
ruta('PATCH', '/api/admin/usuarios/{id}/activo', function (string $id): void {
    sinContenido();
});
ruta('GET', '/api/auth/verificar', function (): void {
    redirigir(config('url_publica') . '/verificacion.html?resultado=ok');
});
ruta('GET', '/api/votos/sin-respuesta', function (): void {
    // termina sin responder: 200 sin cuerpo, como un método void del Java
});

// Base de datos
ruta('POST', '/api/auth/google', function (): void {
    $valor = cuerpoJson()['valor'] ?? '';
    bd()->prepare('INSERT INTO pruebas_unicas (valor) VALUES (?)')->execute([$valor]);
    responder(201, ['guardado' => $valor]);
});
ruta('POST', '/api/votos', function (): void {
    // pruebas_check solo admite números mayores que 0 (CHECK): -1 da el error 3819 de MySQL
    bd()->prepare('INSERT INTO pruebas_check (numero) VALUES (?)')->execute([cuerpoJson()['numero'] ?? 0]);
    responder(201, ['guardado' => true]);
});
ruta('POST', '/api/auth/restablecer-password', function (): void {
    // Guarda algo dentro de una transacción y luego falla: no debe quedar guardado
    enTransaccion(function (PDO $bd): void {
        $bd->prepare('INSERT INTO pruebas_unicas (valor) VALUES (?)')->execute(['deshecho-por-error']);
        error(400, 'ENLACE_NO_VALIDO', 'El enlace no es válido');
    });
});
ruta('POST', '/api/cuenta/cambiar-password', function (): void {
    // Abre una transacción y se olvida del commit: no debe quedar guardado, y es un 500
    bd()->beginTransaction();
    bd()->prepare('INSERT INTO pruebas_unicas (valor) VALUES (?)')->execute(['sin-commit']);
    responder(200, ['ok' => true]);
});

// Subidas
ruta('POST', '/api/jerseys', function (): void {
    if (!isset($_FILES['foto'])) {
        faltaArchivo('foto');
    }
    responder(201, ['tamano' => $_FILES['foto']['size']]);
});

// Datos del cliente y hash
ruta('GET', '/api/votos/cliente', function (): void {
    $cliente = datosCliente();
    responder(200, $cliente + ['ipHash' => hashSeguro($cliente['ip'])]);
});
