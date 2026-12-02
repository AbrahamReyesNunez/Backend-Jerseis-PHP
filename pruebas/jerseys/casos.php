<?php
declare(strict_types=1);

/*
 * Casos de la parte 7. Uso, con MySQL o MariaDB en marcha (en XAMPP, usuario root sin contraseña):
 *
 *     php pruebas/jerseys/casos.php
 *
 * Crea la base de datos "jerseys_pruebas_parte07" (y la BORRA al empezar y al acabar), arranca
 * servidor.php y llama a las rutas por HTTP. Las tablas son las mínimas para estas rutas, sacadas
 * de las migraciones V1 a V13: las de verdad son las de sql/esquema.sql (parte 2).
 * Otra conexión: variables BD_HOST, BD_PUERTO, BD_USUARIO y BD_PASSWORD.
 * Necesita las extensiones curl y gd.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const BASE = 'jerseys_pruebas_parte07';
const PUERTO_WEB = 8097;
const ADMIN = 1;
const ANA = 2;
const BETO = 3;
const CARLA = 4;
const DANI = 5;
const DESACTIVADO = 6;
const EVA = 7;
const FRAN = 8;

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
// Para el caso de "la BD falla después de guardar las fotos": mientras "romper" tenga una fila, el INSERT falla
$bd->exec('CREATE TABLE romper (x INT)');
$bd->exec("CREATE TRIGGER romper_alta BEFORE INSERT ON jerseys FOR EACH ROW
           BEGIN
               IF (SELECT COUNT(*) FROM romper) > 0 THEN
                   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'BD rota a propósito (prueba)';
               END IF;
           END");
$bd->exec("INSERT INTO usuarios (id, email, nombre, rol, activo) VALUES
    (1, 'admin@test.local', 'Administrador', 'ADMIN', 1),
    (2, 'ana@test.com', 'Ana', 'USUARIO', 1),
    (3, 'beto@test.com', 'Beto', 'USUARIO', 1),
    (4, 'carla@test.com', 'Carla', 'USUARIO', 1),
    (5, 'dani@test.com', 'Dani', 'USUARIO', 1),
    (6, 'desactivado@test.com', 'Desactivado', 'USUARIO', 0),
    (7, 'eva@test.com', 'Eva', 'USUARIO', 1),
    (8, 'fran@test.com', 'Fran', 'USUARIO', 1)");

$carpeta = sys_get_temp_dir() . '/' . BASE . '_' . getmypid();
mkdir("$carpeta/imagenes", 0777, true);

// Los límites que tiene que tener el hosting (ver "Comprobaciones del hosting" en el reparto)
$servidor = proc_open(
    [PHP_BINARY, ...(php_ini_loaded_file() ? ['-c', php_ini_loaded_file()] : []),
        '-d', 'upload_max_filesize=10M', '-d', 'post_max_size=21M', '-d', 'memory_limit=256M',
        '-S', '127.0.0.1:' . PUERTO_WEB, __DIR__ . '/servidor.php'],
    [1 => ['file', "$carpeta/servidor.log", 'a'], 2 => ['file', "$carpeta/servidor.log", 'a']],
    $tubos,
    null,
    ['PRUEBAS_DSN' => $servidorBd . ';dbname=' . BASE, 'PRUEBAS_USUARIO' => $usuarioBd,
        'PRUEBAS_PASSWORD' => $passwordBd, 'PRUEBAS_CARPETA' => $carpeta,
        'PHP_CLI_SERVER_WORKERS' => '4'] + getenv()
);
register_shutdown_function(function () use ($bd, $servidor, $carpeta): void {
    proc_terminate($servidor);
    proc_close($servidor);
    $bd->exec('DROP DATABASE IF EXISTS ' . BASE);
    array_map('unlink', glob("$carpeta/imagenes/*"));
    rmdir("$carpeta/imagenes");
    array_map('unlink', glob("$carpeta/*"));
    rmdir($carpeta);
});
for ($i = 0; !($conexion = @fsockopen('127.0.0.1', PUERTO_WEB)) && $i < 50; $i++) {
    usleep(100_000);
}
$conexion ? fclose($conexion) : exit("El servidor de pruebas no arranca\n");

// ----- Ayudantes -----

/** Una petición preparada (sin lanzar). $partes: [campo => [nombreArchivo, contenido]]. */
function peticion(string $metodo, string $ruta, ?int $como, ?array $partes = null, ?string $tipo = null, string $cuerpo = '')
{
    $cabeceras = [];
    if ($como !== null) {
        $cabeceras[] = "Authorization: Bearer prueba-$como";
    }
    if ($partes !== null) {
        // El cuerpo multipart se escribe a mano para poder mandar también un campo "sin archivo elegido"
        $limite = 'limite' . bin2hex(random_bytes(8));
        $cuerpo = '';
        foreach ($partes as $campo => [$nombre, $contenido]) {
            $cuerpo .= "--$limite\r\nContent-Disposition: form-data; name=\"$campo\"; filename=\"$nombre\"\r\n"
                . "Content-Type: application/octet-stream\r\n\r\n$contenido\r\n";
        }
        $cuerpo .= "--$limite--\r\n";
        $tipo = "multipart/form-data; boundary=$limite";
    }
    if ($tipo !== null) {
        $cabeceras[] = "Content-Type: $tipo";
    }
    $c = curl_init('http://127.0.0.1:' . PUERTO_WEB . $ruta);
    curl_setopt_array($c, [
        CURLOPT_CUSTOMREQUEST => $metodo,
        CURLOPT_HTTPHEADER => [...$cabeceras, 'Expect:'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
    ]);
    if ($metodo !== 'GET') {
        curl_setopt($c, CURLOPT_POSTFIELDS, $cuerpo);
    }
    return $c;
}

/** Devuelve [código HTTP, JSON]. */
function resultado($c): array
{
    $texto = curl_multi_getcontent($c) ?? '';
    return [curl_getinfo($c, CURLINFO_RESPONSE_CODE), json_decode($texto, true)];
}

function pedir(string $metodo, string $ruta, ?int $como, ?array $partes = null, ?string $tipo = null, string $cuerpo = ''): array
{
    $c = peticion($metodo, $ruta, $como, $partes, $tipo, $cuerpo);
    $texto = curl_exec($c);
    return [curl_getinfo($c, CURLINFO_RESPONSE_CODE), json_decode((string) $texto, true)];
}

function subir(?int $como, ?array $partes): array
{
    return pedir('POST', '/api/jerseys', $como, $partes);
}

function mios(?int $como): array
{
    return pedir('GET', '/api/jerseys/mios', $como);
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
function casoError(string $numero, string $que, array $respuesta, int $http, string $codigo, string $mensaje): void
{
    caso($numero, $que, [$http, ['codigo' => $codigo, 'mensaje' => $mensaje, 'campos' => null]], $respuesta);
}

function fase(string $fase): void
{
    global $carpeta;
    file_put_contents("$carpeta/fase.txt", $fase);
}

function archivosGuardados(): int
{
    global $carpeta;
    return count(glob("$carpeta/imagenes/*"));
}

/** Una imagen PNG con transparencia, como fotoPng() de FlujoCompletoTest (400x300). */
function png(int $ancho = 400, int $alto = 300): string
{
    $imagen = imagecreatetruecolor($ancho, $alto);
    imagesavealpha($imagen, true);
    imagefill($imagen, 0, 0, imagecolorallocatealpha($imagen, 0, 0, 0, 127));
    imagefilledrectangle($imagen, 50, 50, (int) ($ancho * 0.85), (int) ($alto * 0.8), imagecolorallocate($imagen, 255, 0, 0));
    ob_start();
    imagepng($imagen);
    return ob_get_clean();
}

function foto(): array
{
    return ['jersey.png', png()];
}

function sinClaves(array $jersey, string ...$claves): array
{
    return array_diff_key($jersey, array_flip($claves));
}

/** El valor del campo (también si es null), o 'falta' si no viene. */
function campo(?array $json, string $clave): mixed
{
    return is_array($json) && array_key_exists($clave, $json) ? $json[$clave] : 'falta';
}

function esIso(?string $fecha): bool
{
    return $fecha !== null && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D', $fecha) === 1;
}

$UUID = '#^/imagenes/[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\.jpg$#D';

// ===== "Mis jerseys" =====

fase('PREPARACION');
casoError('1', 'mis jerseys sin token: 401', mios(null), 401, 'NO_AUTENTICADO', 'Tienes que iniciar sesión');
casoError('1b', 'mis jerseys con una cuenta desactivada: 401', mios(DESACTIVADO), 401, 'NO_AUTENTICADO', 'Tienes que iniciar sesión');
caso('2', 'sin jerseys: lista vacía (no 404)', [200, ['maximo' => 1, 'activos' => 0, 'jerseys' => []]], mios(ANA));
caso('2b', 'el admin también puede pedirla', [200, ['maximo' => 1, 'activos' => 0, 'jerseys' => []]], mios(ADMIN));

// ===== Subir: errores antes de la fase =====

casoError('9', 'subir sin token: 401', subir(null, ['foto' => foto()]), 401, 'NO_AUTENTICADO', 'Tienes que iniciar sesión');
casoError('9b', 'subir con una cuenta desactivada: 401', subir(DESACTIVADO, ['foto' => foto()]), 401, 'NO_AUTENTICADO', 'Tienes que iniciar sesión');
fase('VOTACION');
$grande = "\x89PNG" . str_repeat('x', 10 * 1024 * 1024 + 1);
casoError('15', 'foto de más de 10 MB: 413 (antes que la fase, como en Spring)', subir(ANA, ['foto' => ['grande.png', $grande]]), 413, 'ARCHIVO_DEMASIADO_GRANDE', 'La foto no puede pasar de 10 MB');
casoError('15b', 'trasera de más de 10 MB: 413', subir(ANA, ['foto' => foto(), 'fotoTrasera' => ['grande.png', $grande]]), 413, 'ARCHIVO_DEMASIADO_GRANDE', 'La foto no puede pasar de 10 MB');
casoError('15c', 'petición de más de 21 MB: 413', subir(ANA, ['foto' => foto(), 'otro' => ['a.bin', str_repeat('x', 22 * 1024 * 1024)]]), 413, 'ARCHIVO_DEMASIADO_GRANDE', 'La foto no puede pasar de 10 MB');
casoError('14', 'sin el campo "foto": 400 (antes que la fase, como en Spring)', subir(ANA, ['fotoTrasera' => foto()]), 400, 'FALTA_ARCHIVO', "Falta el archivo 'foto'");
casoError('14b', 'sin cuerpo multipart: 500, como el Java', pedir('POST', '/api/jerseys', ANA, null, 'application/json', '{}'), 500, 'ERROR_INTERNO', 'Ha ocurrido un error inesperado');

// ===== Fuera de SUBIDA =====

foreach (['PREPARACION', 'ESPERA', 'VOTACION', 'DECISION_JURADO', 'ESPERA_RESULTADOS', 'RESULTADOS'] as $f) {
    fase($f);
    casoError('10', "en $f: 403", subir(ANA, ['foto' => foto()]), 403, 'FASE_INCORRECTA', "No se puede subir jerseys en la fase actual ($f)");
}
caso('10b', 'fuera de SUBIDA no se guarda nada', 0, archivosGuardados());

// ===== Subir en SUBIDA =====

fase('SUBIDA');
casoError('11', 'el admin no participa: 403', subir(ADMIN, ['foto' => foto()]), 403, 'ADMIN_NO_PARTICIPA', 'La cuenta de administración no participa en el concurso: no puede presentar jerseys');

[$http, $ana] = subir(ANA, ['foto' => foto(), 'fotoTrasera' => foto()]);
caso('4', 'Ana sube con las dos fotos: 201', [201, 'APROBADO', null, true, true, true],
    [$http, $ana['estado'] ?? null, campo($ana, 'motivoEliminacion'), preg_match($UUID, $ana['imagenUrl'] ?? '') === 1,
        preg_match($UUID, $ana['imagenTraseraUrl'] ?? '') === 1, esIso($ana['fechaSubida'] ?? null)]);
caso('4b', 'la respuesta trae solo los campos del Java, en su orden',
    ['id', 'imagenUrl', 'imagenTraseraUrl', 'estado', 'motivoEliminacion', 'fechaSubida'], array_keys($ana));
$guardada = $carpeta . '/imagenes/' . basename($ana['imagenUrl']);
caso('5', 'la foto se ha guardado como JPEG', [true, "\xFF\xD8\xFF"], [is_file($guardada), substr((string) @file_get_contents($guardada), 0, 3)]);
caso('4c', 'mis jerseys de Ana: el que acaba de subir', [200, ['maximo' => 1, 'activos' => 1, 'jerseys' => [$ana]]], mios(ANA));

[$http, $carla] = subir(CARLA, ['foto' => foto()]);
caso('6', 'Carla sube solo la de delante: 201 y trasera null', [201, null], [$http, campo($carla, 'imagenTraseraUrl')]);
caso('6b', 'mis jerseys de Carla: imagenTraseraUrl null', null, campo(mios(CARLA)[1]['jerseys'][0], 'imagenTraseraUrl'));

[$http, $dani] = subir(DANI, ['foto' => foto(), 'fotoTrasera' => ['', '']]);
caso('7', 'fotoTrasera sin archivo elegido: 201 con una sola foto', [201, null], [$http, campo($dani, 'imagenTraseraUrl')]);

$antes = archivosGuardados();
casoError('13', 'trasera falsa: 400 y el mensaje dice cuál', subir(BETO, ['foto' => foto(), 'fotoTrasera' => ['detras.png', 'no soy una imagen']]),
    400, 'FORMATO_NO_VALIDO', 'Foto de detrás: La foto debe ser JPG o PNG');
caso('13b', '... no se ha guardado nada', [$antes, 0], [archivosGuardados(), mios(BETO)[1]['activos']]);
casoError('12', 'un texto renombrado a .png: 400', subir(BETO, ['foto' => ['virus.png', 'no soy una imagen']]), 400, 'FORMATO_NO_VALIDO', 'La foto debe ser JPG o PNG');
casoError('16', 'foto de menos de 200 px: 400', subir(BETO, ['foto' => ['peque.png', png(150, 300)]]), 400, 'FOTO_DEMASIADO_PEQUENA', 'La foto debe medir al menos 200 px de lado');
casoError('16b', 'trasera de menos de 200 px: 400 con "Foto de detrás"', subir(BETO, ['foto' => foto(), 'fotoTrasera' => ['peque.png', png(300, 150)]]),
    400, 'FOTO_DEMASIADO_PEQUENA', 'Foto de detrás: La foto debe medir al menos 200 px de lado');
casoError('16c', '"foto" sin archivo elegido: 400', subir(BETO, ['foto' => ['', '']]), 400, 'FOTO_VACIA', 'No has enviado ninguna foto');
casoError('16d', '"foto" con un archivo de 0 bytes: 400', subir(BETO, ['foto' => ['vacia.png', '']]), 400, 'FOTO_VACIA', 'No has enviado ninguna foto');
caso('16e', 'ninguna de las fotos rechazadas se ha guardado', $antes, archivosGuardados());

// ===== Un jersey por persona =====

[$http, $beto1] = subir(BETO, ['foto' => foto()]);
caso('17a', 'Beto sube su jersey: 201', 201, $http);
$antes = archivosGuardados();
casoError('17', 'el segundo: 409', subir(BETO, ['foto' => foto()]), 409, 'LIMITE_DE_JERSEYS', 'Ya tienes un jersey en el concurso. Solo se permite uno por persona.');
caso('17b', '... y no deja fotos', $antes, archivosGuardados());

// El admin se lo retira (lo que hace la parte 10, directamente en la BD)
$bd->prepare("UPDATE jerseys SET estado = 'ELIMINADO', motivo_eliminacion = 'Foto borrosa', eliminado_por = 1,
              fecha_eliminacion = UTC_TIMESTAMP() WHERE id = ?")->execute([$beto1['id']]);
[$http, $beto2] = subir(BETO, ['foto' => foto()]);
caso('18', 'con el suyo eliminado, Beto puede subir otro: 201', 201, $http);
[$http, $lista] = mios(BETO);
$eliminado = ['id' => $beto1['id'], 'imagenUrl' => null, 'imagenTraseraUrl' => null, 'estado' => 'ELIMINADO',
    'motivoEliminacion' => 'Foto borrosa', 'fechaSubida' => $beto1['fechaSubida']];
caso('18b', 'mis jerseys: el nuevo primero y el eliminado con su motivo y sin URL',
    [200, ['maximo' => 1, 'activos' => 1, 'jerseys' => [$beto2, $eliminado]]], [$http, $lista]);

// ===== Dos subidas a la vez =====

file_put_contents("$carpeta/lento.txt", '');
$multi = curl_multi_init();
$a = peticion('POST', '/api/jerseys', EVA, ['foto' => foto()]);
$b = peticion('POST', '/api/jerseys', EVA, ['foto' => foto()]);
curl_multi_add_handle($multi, $a);
curl_multi_add_handle($multi, $b);
do {
    curl_multi_exec($multi, $activas);
    curl_multi_select($multi);
} while ($activas > 0);
unlink("$carpeta/lento.txt");
$estados = [resultado($a)[0], resultado($b)[0]];
sort($estados);
caso('19', 'dos subidas a la vez: una 201 y otra 409', [201, 409], $estados);
caso('19b', '... y queda un jersey activo', 1, mios(EVA)[1]['activos']);

// ===== La BD falla después de guardar las fotos =====

$antes = archivosGuardados();
$bd->exec('INSERT INTO romper VALUES (1)');
casoError('20', 'si falla la BD: 500', subir(FRAN, ['foto' => foto(), 'fotoTrasera' => foto()]), 500, 'ERROR_INTERNO', 'Ha ocurrido un error inesperado');
$bd->exec('DELETE FROM romper');
caso('20b', '... y se borran las dos fotos que ya se habían guardado', $antes, archivosGuardados());
caso('20c', '... y no queda ningún jersey', 0, mios(FRAN)[1]['activos']);

// ===== Fuera de SUBIDA, mis jerseys sigue funcionando =====

fase('VOTACION');
caso('3', 'mis jerseys en VOTACION: 200', [200, 1], [mios(ANA)[0], mios(ANA)[1]['activos']]);

echo $fallos === 0 ? "\nTodos los casos bien\n" : "\n$fallos casos fallan\n";
exit($fallos === 0 ? 0 : 1);
