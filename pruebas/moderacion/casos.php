<?php
declare(strict_types=1);

/*
 * Casos de la parte 10. Uso, con MySQL o MariaDB en marcha (en XAMPP, usuario root sin contraseña):
 *
 *     php pruebas/moderacion/casos.php
 *
 * Crea la base de datos "jerseys_pruebas_parte10" (y la BORRA al empezar y al acabar), arranca
 * servidor.php y llama a las rutas por HTTP. Las tablas son las mínimas para estas rutas, sacadas
 * de las migraciones V1 a V13: las de verdad son las de sql/esquema.sql (parte 2).
 * Otra conexión: variables BD_HOST, BD_PUERTO, BD_USUARIO y BD_PASSWORD.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const BASE = 'jerseys_pruebas_parte10';
const PUERTO_WEB = 8099;
const ADMIN = 1;
const ANA = 2;

date_default_timezone_set('UTC');
$servidorBd = 'mysql:host=' . (getenv('BD_HOST') ?: '127.0.0.1') . ';port=' . (getenv('BD_PUERTO') ?: '3306') . ';charset=utf8mb4';
$usuarioBd = getenv('BD_USUARIO') ?: 'root';
$passwordBd = (string) getenv('BD_PASSWORD');
$bd = new PDO($servidorBd, $usuarioBd, $passwordBd, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

// ----- Preparar la base de datos, la carpeta y el servidor -----

$bd->exec('DROP DATABASE IF EXISTS ' . BASE);
$bd->exec('CREATE DATABASE ' . BASE . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$bd->exec('USE ' . BASE);
$bd->exec("CREATE TABLE usuarios (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(254) COLLATE utf8mb4_bin NOT NULL UNIQUE,
    nombre VARCHAR(60) NOT NULL,
    rol VARCHAR(20) NOT NULL DEFAULT 'USUARIO',
    verificado BOOLEAN NOT NULL DEFAULT TRUE,
    activo BOOLEAN NOT NULL DEFAULT TRUE,
    fecha_registro DATETIME NOT NULL,
    ip_registro_hash VARCHAR(64),
    borrada_en DATETIME
) ENGINE=InnoDB");
$bd->exec("CREATE TABLE jerseys (
    id BIGINT AUTO_INCREMENT PRIMARY KEY,
    usuario_id BIGINT NOT NULL,
    imagen_nombre VARCHAR(100) COLLATE utf8mb4_bin NOT NULL UNIQUE,
    imagen_trasera_nombre VARCHAR(100) COLLATE utf8mb4_bin UNIQUE,
    estado VARCHAR(20) NOT NULL DEFAULT 'APROBADO',
    motivo_eliminacion VARCHAR(500),
    eliminado_por BIGINT,
    fecha_subida DATETIME NOT NULL,
    fecha_eliminacion DATETIME,
    FOREIGN KEY (usuario_id) REFERENCES usuarios (id),
    FOREIGN KEY (eliminado_por) REFERENCES usuarios (id)
) ENGINE=InnoDB");
$bd->exec("INSERT INTO usuarios (id, email, nombre, rol, activo, fecha_registro, ip_registro_hash, borrada_en) VALUES
    (1, 'admin@test.local', 'Administrador', 'ADMIN', 1, '2026-12-01 08:00:00', NULL, NULL),
    (2, 'ana@test.com', 'Ana', 'USUARIO', 1, '2026-12-06 11:00:00', 'abc123', NULL),
    (3, 'pepe@test.com', 'José', 'USUARIO', 1, '2026-12-06 11:00:01', NULL, NULL),
    (4, 'borrada-4@cuenta-borrada.invalid', 'Cuenta borrada', 'USUARIO', 0, '2026-12-06 11:00:02', NULL, '2026-12-07 10:00:00'),
    (5, 'falla@test.com', 'Correo roto', 'USUARIO', 1, '2026-12-06 11:00:03', NULL, NULL)");

$carpeta = sys_get_temp_dir() . '/' . BASE . '_' . getmypid();
mkdir($carpeta);

$servidor = proc_open(
    [PHP_BINARY, ...(php_ini_loaded_file() ? ['-c', php_ini_loaded_file()] : []), '-S', '127.0.0.1:' . PUERTO_WEB, __DIR__ . '/servidor.php'],
    [1 => ['file', "$carpeta/servidor.log", 'a'], 2 => ['file', "$carpeta/servidor.log", 'a']],
    $tubos,
    null,
    ['PRUEBAS_DSN' => $servidorBd . ';dbname=' . BASE, 'PRUEBAS_USUARIO' => $usuarioBd,
        'PRUEBAS_PASSWORD' => $passwordBd, 'PRUEBAS_CARPETA' => $carpeta] + getenv()
);
register_shutdown_function(function () use ($bd, $servidor, $carpeta): void {
    proc_terminate($servidor);
    proc_close($servidor);
    $bd->exec('DROP DATABASE IF EXISTS ' . BASE);
    array_map('unlink', glob("$carpeta/*"));
    rmdir($carpeta);
});
for ($i = 0; !($conexion = @fsockopen('127.0.0.1', PUERTO_WEB)) && $i < 50; $i++) {
    usleep(100_000);
}
$conexion ? fclose($conexion) : exit("El servidor de pruebas no arranca\n");

// ----- Ayudantes -----

/** Devuelve [código HTTP, JSON]. $cuerpo: array (se convierte a JSON), texto tal cual o null. */
function pedir(string $metodo, string $ruta, ?int $como = ADMIN, array|string|null $cuerpo = null): array
{
    $cabeceras = ['Content-Type: application/json'];
    if ($como !== null) {
        $cabeceras[] = "Authorization: Bearer prueba-$como";
    }
    $respuesta = file_get_contents('http://127.0.0.1:' . PUERTO_WEB . $ruta, false, stream_context_create(['http' => [
        'method' => $metodo, 'header' => $cabeceras, 'ignore_errors' => true,
        'content' => is_array($cuerpo) ? json_encode((object) $cuerpo) : (string) $cuerpo,
    ]]));
    return [(int) explode(' ', $http_response_header[0])[1], json_decode($respuesta, true, 512, JSON_THROW_ON_ERROR)];
}

$fallos = 0;
function caso(string $numero, string $que, mixed $esperado, mixed $obtenido): void
{
    global $fallos;
    $bien = $esperado === $obtenido;
    $fallos += $bien ? 0 : 1;
    echo $bien ? 'OK    ' : 'FALLA ', str_pad($numero, 4), $que, "\n";
    if (!$bien) {
        echo '      esperado: ', json_encode($esperado, JSON_UNESCAPED_UNICODE), "\n";
        echo '      obtenido: ', json_encode($obtenido, JSON_UNESCAPED_UNICODE), "\n";
    }
}

/** Comprueba el código HTTP, el "codigo" y el mensaje de un error. */
function casoError(string $numero, string $que, array $respuesta, int $http, string $codigo, string $mensaje, ?array $campos = null): void
{
    caso($numero, $que, [$http, ['codigo' => $codigo, 'mensaje' => $mensaje, 'campos' => $campos]], $respuesta);
}

function fase(string $fase): void
{
    global $carpeta;
    file_put_contents("$carpeta/fase.txt", $fase);
}

function correos(): array
{
    global $carpeta;
    $lineas = is_file("$carpeta/correos.txt") ? file("$carpeta/correos.txt") : [];
    return array_map(fn($linea) => json_decode($linea, true), $lineas);
}

function nuevoJersey(int $autor, bool $dosFotos = false, bool $conArchivos = true): int
{
    global $bd, $carpeta;
    static $n = 0;
    $n++;
    $fotos = ["delante$n.jpg", $dosFotos ? "detras$n.jpg" : null];
    foreach (array_filter($fotos) as $foto) {
        $conArchivos && file_put_contents("$carpeta/$foto", 'foto');
    }
    $bd->prepare('INSERT INTO jerseys (usuario_id, imagen_nombre, imagen_trasera_nombre, fecha_subida) VALUES (?, ?, ?, ?)')
        ->execute([$autor, ...$fotos, gmdate('Y-m-d H:i:s', strtotime('2026-12-06 12:00:00') + $n)]);
    return (int) $bd->lastInsertId();
}

$retirar = fn(int|string $id, array|string|null $cuerpo = ['motivo' => 'Foto borrosa'], ?int $como = ADMIN) =>
    pedir('POST', "/api/admin/jerseys/$id/eliminar", $como, $cuerpo);
$activo = fn(int|string $id, array|string|null $cuerpo) => pedir('PATCH', "/api/admin/usuarios/$id/activo", ADMIN, $cuerpo);
$ids = fn(array $respuesta) => array_column($respuesta[1], 'id');
$buscar = fn(string $texto) => $ids(pedir('GET', '/api/admin/usuarios?buscar=' . rawurlencode($texto)));

// ----- Permisos -----

fase('SUBIDA');
$jersey = nuevoJersey(ANA);
foreach ([['GET', '/api/admin/usuarios'], ['PATCH', '/api/admin/usuarios/abc/activo'], ['GET', '/api/admin/jerseys?estado=NOEXISTE'],
    ['POST', "/api/admin/jerseys/$jersey/eliminar"]] as [$metodo, $ruta]) {
    casoError('1', "$metodo $ruta sin token", pedir($metodo, $ruta, null), 401, 'NO_AUTENTICADO', 'Tienes que iniciar sesión');
    casoError('2', "$metodo $ruta con un usuario normal", pedir($metodo, $ruta, ANA), 403, 'SIN_PERMISO', 'No tienes permiso para hacer esto');
}

// ----- Usuarios -----

$usuarioAna = ['id' => 2, 'email' => 'ana@test.com', 'nombre' => 'Ana', 'rol' => 'USUARIO', 'verificado' => true, 'activo' => true,
    'fechaRegistro' => '2026-12-06T11:00:00Z', 'ipRegistroHash' => 'abc123', 'borradaEn' => null];
$todos = pedir('GET', '/api/admin/usuarios');
caso('3', 'Sin buscar: todos, recientes primero', [200, [5, 4, 3, 2, 1]], [$todos[0], $ids($todos)]);
caso('3', 'JSON exacto de un usuario', $usuarioAna, $todos[1][3]);
caso('4', 'buscar vacío', [5, 4, 3, 2, 1], $buscar(''));
caso('4', 'buscar solo espacios', [5, 4, 3, 2, 1], $buscar('   '));
caso('5', 'Parte del email en mayúsculas', [2], $buscar('ANA@TEST'));
caso('5', 'Parte del nombre, con espacios alrededor', [1], $buscar('  minISTra '));
caso('5', 'Mayúscula con tilde', [3], $buscar('JOSÉ'));
caso('6', '"jose" no encuentra "José"', [], $buscar('jose'));
caso('7', 'El email de una cuenta borrada no aparece', [], $buscar('gema@test.com'));
caso('8', 'La cuenta borrada sale en la lista', ['Cuenta borrada', '2026-12-07T10:00:00Z'], [$todos[1][1]['nombre'], $todos[1][1]['borradaEn']]);
caso('9', 'Inyección SQL en buscar', [], $buscar("' OR '1'='1"));
caso('9', 'Barra invertida en buscar', [], $buscar('\\'));
caso('9', 'UTF-8 roto en buscar', 200, pedir('GET', '/api/admin/usuarios?buscar=%FF')[0]);
caso('9', 'buscar[] como lista: se ignora', 200, pedir('GET', '/api/admin/usuarios?buscar[]=x')[0]);

// ----- Bloquear -----

caso('10', 'Bloquear una cuenta: JSON exacto', [200, array_merge($usuarioAna, ['activo' => false])], $activo(ANA, ['activo' => false]));
caso('11', 'Su token deja de valer', 401, pedir('GET', '/api/admin/usuarios', ANA)[0]);
caso('14', 'Bloquear una ya bloqueada', [200, false], (fn($r) => [$r[0], $r[1]['activo']])($activo(ANA, ['activo' => false])));
caso('13', 'Desbloquearla: JSON exacto', [200, $usuarioAna], $activo(ANA, ['activo' => true]));
caso('13', 'Su token vuelve a valer (403 por rol, no 401)', 403, pedir('GET', '/api/admin/usuarios', ANA)[0]);
foreach ([true, false] as $valor) {
    casoError('15', 'Tu propia cuenta, activo=' . json_encode($valor), $activo(ADMIN, ['activo' => $valor]),
        400, 'NO_PUEDES_BLOQUEARTE', 'No puedes bloquear tu propia cuenta');
}
casoError('16', 'Usuario inexistente', $activo(999, ['activo' => false]), 404, 'USUARIO_NO_ENCONTRADO', 'No existe ese usuario');
casoError('17', 'Cuenta borrada', $activo(4, ['activo' => true]), 409, 'CUENTA_BORRADA', 'Esa cuenta la borró su dueño: ya no se puede cambiar');
caso('17', 'Y sigue inactiva', 0, (int) $bd->query('SELECT activo FROM usuarios WHERE id = 4')->fetchColumn());
foreach (['{}', '{"activo":null}'] as $cuerpo) {
    casoError('18', "Cuerpo $cuerpo", $activo(ANA, $cuerpo), 400, 'DATOS_INVALIDOS', 'Revisa los datos enviados', ['activo' => 'no debe ser nulo']);
}
foreach (['', '{"activo":', '[]', '{"activo":"quizá"}'] as $cuerpo) {
    casoError('19', "Cuerpo '$cuerpo'", $activo(ANA, $cuerpo), 400, 'JSON_INVALIDO', 'El cuerpo de la petición no es un JSON válido');
}
foreach (['abc', '1.5', '99999999999999999999'] as $id) {
    casoError('20', "Id $id", $activo($id, ['activo' => true]), 400, 'PARAMETRO_INVALIDO', "El valor de 'id' no es válido");
}

// ----- Listar jerseys -----

$dosFotos = nuevoJersey(3, dosFotos: true);
$eliminado = nuevoJersey(ANA, dosFotos: true);
$retirar($eliminado);
$lista = pedir('GET', '/api/admin/jerseys');
caso('21', 'Todos, recientes primero', [200, [$eliminado, $dosFotos, $jersey]], [$lista[0], $ids($lista)]);
caso('21', 'estado vacío = todos', [$eliminado, $dosFotos, $jersey], $ids(pedir('GET', '/api/admin/jerseys?estado=')));
caso('21', 'estado=APROBADO', [$dosFotos, $jersey], $ids(pedir('GET', '/api/admin/jerseys?estado=APROBADO')));
caso('21', 'estado=ELIMINADO', [$eliminado], $ids(pedir('GET', '/api/admin/jerseys?estado=ELIMINADO')));
casoError('22', 'estado=NOEXISTE', pedir('GET', '/api/admin/jerseys?estado=NOEXISTE'), 400, 'PARAMETRO_INVALIDO', "El valor de 'estado' no es válido");
casoError('23', 'estado=aprobado', pedir('GET', '/api/admin/jerseys?estado=aprobado'), 400, 'PARAMETRO_INVALIDO', "El valor de 'estado' no es válido");
caso('24', 'Con una foto: JSON exacto', ['id' => $jersey, 'imagenUrl' => '/imagenes/delante1.jpg', 'imagenTraseraUrl' => null,
    'estado' => 'APROBADO', 'usuarioId' => 2, 'usuarioNombre' => 'Ana', 'usuarioEmail' => 'ana@test.com',
    'fechaSubida' => '2026-12-06T12:00:01Z', 'motivoEliminacion' => null, 'fechaEliminacion' => null], $lista[1][2]);
caso('24', 'Con dos fotos', '/imagenes/detras2.jpg', $lista[1][1]['imagenTraseraUrl']);
caso('24', 'Eliminado: sin URL', [null, null], [$lista[1][0]['imagenUrl'], $lista[1][0]['imagenTraseraUrl']]);

// ----- Retirar -----

$antes = count(correos());
$motivo = ' Foto <b>borrosa</b> ';
[$http, $json] = $retirar($dosFotos, ['motivo' => $motivo]);
caso('25', 'En SUBIDA: 200 y retirado', [200, 'ELIMINADO', $motivo, null], [$http, $json['estado'], $json['motivoEliminacion'], $json['imagenUrl']]);
caso('25', 'Fecha de eliminación: ahora, en UTC', true, abs(strtotime($json['fechaEliminacion']) - time()) < 10);
caso('25', 'Queda apuntado quién lo retiró', ADMIN, (int) $bd->query("SELECT eliminado_por FROM jerseys WHERE id = $dosFotos")->fetchColumn());
caso('25', 'Un correo: puede volver a subir', [['pepe@test.com', 'José', $motivo, true]], array_slice(correos(), $antes));
caso('30', 'Las dos fotos se han borrado', [false, false], [is_file("$carpeta/delante2.jpg"), is_file("$carpeta/detras2.jpg")]);
casoError('32', 'Retirarlo dos veces', $retirar($dosFotos), 409, 'YA_ELIMINADO', 'Ese jersey ya estaba eliminado');
caso('32', 'Sin segundo correo ni cambio de motivo', [$antes + 1, $motivo],
    [count(correos()), $bd->query("SELECT motivo_eliminacion FROM jerseys WHERE id = $dosFotos")->fetchColumn()]);

foreach (['PREPARACION', 'VOTACION', 'DECISION_JURADO', 'ESPERA_RESULTADOS', 'RESULTADOS'] as $fase) {
    fase($fase);
    casoError($fase === 'VOTACION' ? '28' : '29', "En $fase", $retirar($jersey), 403, 'FASE_INCORRECTA',
        "No se puede eliminar jerseys en la fase actual ($fase)");
}
casoError('37', 'Motivo vacío fuera de fase: antes el cuerpo', $retirar($jersey, ['motivo' => '']), 400, 'DATOS_INVALIDOS',
    'Revisa los datos enviados', ['motivo' => 'Indica el motivo']);

fase('ESPERA');
casoError('31', 'Jersey inexistente', $retirar(999), 404, 'JERSEY_NO_ENCONTRADO', 'No existe ese jersey');
casoError('20', 'Id abc al retirar', $retirar('abc'), 400, 'PARAMETRO_INVALIDO', "El valor de 'id' no es válido");
foreach (['{}', '{"motivo":null}', '{"motivo":""}', '{"motivo":" \n\t "}'] as $cuerpo) {
    casoError('33', "Cuerpo $cuerpo", $retirar($jersey, $cuerpo), 400, 'DATOS_INVALIDOS', 'Revisa los datos enviados', ['motivo' => 'Indica el motivo']);
}
casoError('19', 'JSON roto al retirar', $retirar($jersey, '{"motivo"'), 400, 'JSON_INVALIDO', 'El cuerpo de la petición no es un JSON válido');
casoError('34', 'Motivo de 501', $retirar($jersey, ['motivo' => str_repeat('ñ', 501)]), 400, 'DATOS_INVALIDOS',
    'Revisa los datos enviados', ['motivo' => 'el tamaño debe estar entre 0 y 500']);
caso('34', 'Nada de lo anterior lo ha retirado', 'APROBADO', $bd->query("SELECT estado FROM jerseys WHERE id = $jersey")->fetchColumn());
$antes = count(correos());
$largo = str_repeat('ñ', 500);
$respuesta = $retirar($jersey, ['motivo' => $largo]);
caso('34', 'Motivo de 500: 200 y entero', [200, $largo], [$respuesta[0], $respuesta[1]['motivoEliminacion'] ?? null]);
caso('27', 'En ESPERA: el correo dice que no puede volver a subir', [['ana@test.com', 'Ana', $largo, false]], array_slice(correos(), $antes));

$antes = count(correos());
$respuesta = $retirar(nuevoJersey(5));
caso('35', 'Falla el correo: 200 y retirado', [200, 'ELIMINADO'], [$respuesta[0], $respuesta[1]['estado'] ?? null]);
$respuesta = $retirar(nuevoJersey(ANA, dosFotos: true, conArchivos: false));
caso('35', 'Las fotos ya no existían: 200 y el correo sale', [200, $antes + 1], [$respuesta[0], count(correos())]);

echo $fallos === 0 ? "\nTodo bien\n" : "\n$fallos comprobaciones fallan\n";
exit($fallos === 0 ? 0 : 1);
