<?php
/*
 * Casos de prueba de la base de datos (parte 2). Uso, con MySQL (o el MariaDB de XAMPP) encendido:
 *
 *     php pruebas/bd/casos.php
 *
 * Conexión a MySQL: variables BD_HOST, BD_PUERTO, BD_USUARIO y BD_PASSWORD (por defecto
 * 127.0.0.1, 3306, root y sin contraseña, como XAMPP).
 *
 * Crea la base de datos "jerseys_pruebas_bd" (la BORRA al empezar y al acabar) y una configuración
 * temporal (no toca vuestro config.php). Carga sql/esquema.sql con bd() de la parte 1 y prueba:
 *   1. las tablas y sus restricciones (cada caso en una transacción que se deshace al acabar),
 *   2. la conexión que abre bd() (UTC, READ COMMITTED, modo estricto),
 *   3. sql/crear-admin.php, normal y con --sql,
 *   4. que sql/datos-prueba.sql se carga y deja lo que promete.
 * Sale con código 0 si todo va bien y 1 si algún caso falla.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const BASE = 'jerseys_pruebas_bd';
const RAIZ = __DIR__ . '/../..';

// Códigos de error de MySQL (y de MariaDB cuando es distinto)
const REPETIDO = [1062];
const CHECK = [3819, 4025];
const CLAVE_AJENA_NO_EXISTE = [1452];
const CLAVE_AJENA_EN_USO = [1451];
const FALTA_VALOR = [1364];
const DEMASIADO_LARGO = [1406];
const COLUMNA_CALCULADA = [3105, 1906];
const ESPERA_BLOQUEO = [1205];

final class FalloPrueba extends Exception
{
}

// ----- Base de datos y configuración de prueba -----

$host = getenv('BD_HOST') ?: '127.0.0.1';
$puerto = getenv('BD_PUERTO') ?: '3306';
$usuarioBd = getenv('BD_USUARIO') ?: 'root';
$passwordBd = (string) getenv('BD_PASSWORD');

$servidor = new PDO("mysql:host=$host;port=$puerto;charset=utf8mb4", $usuarioBd, $passwordBd,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$servidor->exec('DROP DATABASE IF EXISTS ' . BASE);
$servidor->exec('CREATE DATABASE ' . BASE . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_bin');

$datosBd = [
    'dsn' => "mysql:host=$host;port=$puerto;dbname=" . BASE . ';charset=utf8mb4',
    'usuario' => $usuarioBd,
    'password' => $passwordBd,
];
$configConAdmin = escribirConfig([
    'bd' => $datosBd,
    'privacidad' => ['version_actual' => '2026-12'],
    'admin' => ['email' => 'Jefa.Admin+concurso@gmail.com', 'password' => 'clave-del-admin-1', 'nombre' => ''],
]);
$configSinAdmin = escribirConfig([
    'bd' => $datosBd,
    'privacidad' => ['version_actual' => '2026-12'],
    'admin' => ['email' => '', 'password' => '', 'nombre' => 'Administrador'],
]);
$configHostingConPrueba = escribirConfig([
    'bd' => $datosBd,
    'url_publica' => 'https://elhiloquenosune.es',
    'privacidad' => ['version_actual' => '2026-12'],
    'admin' => ['email' => 'admin@elhiloquenosune.es', 'password' => 'admin12345', 'nombre' => 'Administrador'],
]);
putenv('CONFIG_JERSEYS=' . $configConAdmin);

require_once RAIZ . '/src/nucleo/arranque.php';

$fallos = 0;
$total = 0;

try {
    ejecutarArchivoSql(bd(), RAIZ . '/sql/esquema.sql');
    echo 'Probando con ' . valor(bd(), 'SELECT VERSION()') . "\n";

    // =================================================================
    grupo('Estructura');

    caso('Las 8 tablas existen, en InnoDB y utf8mb4_bin', function (PDO $bd) {
        $tablas = ejecutar($bd, 'SELECT TABLE_NAME, ENGINE, TABLE_COLLATION FROM information_schema.TABLES
                                 WHERE TABLE_SCHEMA = DATABASE()')->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        foreach (['usuarios', 'tokens_verificacion', 'jerseys', 'votos', 'configuracion',
                     'ganadores_categoria', 'correos_pendientes', 'limites_peticiones'] as $tabla) {
            comprobar(isset($tablas[$tabla]), "falta la tabla $tabla");
            comprobar($tablas[$tabla]['ENGINE'] === 'InnoDB', "$tabla no es InnoDB");
            comprobar($tablas[$tabla]['TABLE_COLLATION'] === 'utf8mb4_bin', "$tabla no es utf8mb4_bin");
        }
        comprobar(count($tablas) === 8, 'hay ' . count($tablas) . ' tablas');
    });

    caso('Hay 9 claves ajenas', function (PDO $bd) {
        $n = (int) valor($bd, 'SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS
                              WHERE CONSTRAINT_SCHEMA = DATABASE()');
        comprobar($n === 9, "hay $n");
    });

    caso('configuracion: una sola fila (id 1) sin fechas; otra fila da error', function (PDO $bd) {
        $filas = ejecutar($bd, 'SELECT * FROM configuracion')->fetchAll();
        comprobar(count($filas) === 1 && $filas[0]['id'] === 1, 'no hay exactamente la fila 1');
        comprobar($filas[0]['inicio_subida'] === null && $filas[0]['publicacion_resultados'] === null,
            'las fechas no empiezan vacías');
        esperaError(CHECK, fn () => ejecutar($bd, 'INSERT INTO configuracion (id) VALUES (2)'));
    });

    // =================================================================
    grupo('La conexión que abre bd() (parte 1)');

    caso('Va en UTC: NOW() es la hora UTC', function (PDO $bd) {
        comprobar(valor($bd, 'SELECT @@session.time_zone') === '+00:00', 'time_zone no es +00:00');
        comprobar((int) valor($bd, 'SELECT TIMESTAMPDIFF(SECOND, NOW(), UTC_TIMESTAMP())') === 0, 'NOW() no es UTC');
        $diferencia = abs(strtotime((string) valor($bd, 'SELECT NOW()') . ' UTC') - time());
        comprobar($diferencia <= 5, "NOW() y la hora de PHP se llevan $diferencia s");
    });

    caso('Aislamiento READ COMMITTED', function (PDO $bd) {
        try {
            $nivel = valor($bd, 'SELECT @@transaction_isolation');   // MySQL
        } catch (PDOException) {
            $nivel = valor($bd, 'SELECT @@tx_isolation');            // MariaDB
        }
        comprobar($nivel === 'READ-COMMITTED', "es $nivel");
    });

    caso('Modo estricto: un nombre de 61 caracteres da error, no se recorta', function (PDO $bd) {
        esperaError(DEMASIADO_LARGO, fn () => nuevoUsuario($bd, ['nombre' => str_repeat('a', 61)]));
    }, 'Si falla: el servidor no tiene sql_mode estricto. Pedid a la parte 1 que bd() lo ponga.');

    caso('ñ, tildes y emoji se guardan y se leen igual', function (PDO $bd) {
        $nombre = 'Ñandú José 🎄';
        $id = nuevoUsuario($bd, ['nombre' => $nombre]);
        comprobar(valor($bd, 'SELECT nombre FROM usuarios WHERE id = ?', [$id]) === $nombre, 'el nombre cambió');
    });

    caso('Los enteros y los BOOLEAN llegan como int de PHP', function (PDO $bd) {
        $id = nuevoUsuario($bd);
        $fila = ejecutar($bd, 'SELECT id, version_sesion, activo FROM usuarios WHERE id = ?', [$id])->fetch();
        comprobar(is_int($fila['id']) && is_int($fila['version_sesion']) && is_int($fila['activo']),
            'llegan como ' . gettype($fila['activo']));
    });

    caso('FOR UPDATE: otra conexión espera a que acabe la transacción', function (PDO $bd) {
        $bd->query('SELECT id FROM configuracion WHERE id = 1 FOR UPDATE')->fetchAll();
        $otra = otraConexion();
        $otra->beginTransaction();
        try {
            esperaError(ESPERA_BLOQUEO, fn () => $otra->query('SELECT id FROM configuracion WHERE id = 1 FOR UPDATE'));
        } finally {
            $otra->rollBack();
        }
    });

    // =================================================================
    grupo('usuarios');

    caso('Por defecto: USUARIO, sin verificar, activo, versión 0, no mayor de 18, fecha en UTC', function (PDO $bd) {
        $id = nuevoUsuario($bd);
        $u = ejecutar($bd, 'SELECT * FROM usuarios WHERE id = ?', [$id])->fetch();
        comprobar($u['rol'] === 'USUARIO', 'rol ' . $u['rol']);
        comprobar($u['verificado'] === 0 && $u['activo'] === 1, 'verificado/activo');
        comprobar($u['version_sesion'] === 0 && $u['mayor_18_confirmado'] === 0, 'version_sesion/mayor_18_confirmado');
        comprobar($u['borrada_en'] === null && $u['google_sub'] === null, 'borrada_en/google_sub');
        $segundos = (int) valor($bd, 'SELECT ABS(TIMESTAMPDIFF(SECOND, fecha_registro, UTC_TIMESTAMP()))
                                       FROM usuarios WHERE id = ?', [$id]);
        comprobar($segundos <= 5, "fecha_registro no es la hora UTC (diferencia $segundos s)");
    });

    caso('Email repetido da error', function (PDO $bd) {
        $id = nuevoUsuario($bd);
        $email = valor($bd, 'SELECT email FROM usuarios WHERE id = ?', [$id]);
        esperaError(REPETIDO, fn () => nuevoUsuario($bd, ['email' => $email, 'email_normalizado' => 'otro-' . $email]));
    });

    caso('email_normalizado repetido da error', function (PDO $bd) {
        nuevoUsuario($bd, ['email' => 'Pepe.Garcia+a@gmail.com', 'email_normalizado' => 'pepegarcia@gmail.com']);
        esperaError(REPETIDO, fn () => nuevoUsuario($bd,
            ['email' => 'pepe.garcia+b@gmail.com', 'email_normalizado' => 'pepegarcia@gmail.com']));
    });

    caso('jose@, josé@ y Jose@ son emails distintos (como en PostgreSQL)', function (PDO $bd) {
        foreach (['jose@prueba.local', 'josé@prueba.local', 'Jose@prueba.local'] as $email) {
            nuevoUsuario($bd, ['email' => $email, 'email_normalizado' => $email]);
        }
        $n = (int) valor($bd, "SELECT COUNT(*) FROM usuarios WHERE email LIKE '%@prueba.local'");
        comprobar($n === 3, "hay $n");
    });

    caso('Rol JURADO da error (V13)', function (PDO $bd) {
        esperaError(CHECK, fn () => nuevoUsuario($bd, ['rol' => 'JURADO']));
    });

    caso('google_sub: varios NULL valen; repetido da error', function (PDO $bd) {
        nuevoUsuario($bd);
        nuevoUsuario($bd);
        nuevoUsuario($bd, ['google_sub' => '1234567890']);
        esperaError(REPETIDO, fn () => nuevoUsuario($bd, ['google_sub' => '1234567890']));
    });

    caso('Sin privacidad_aceptada_en da error (no se guarda una fecha a ceros)', function (PDO $bd) {
        esperaError(FALTA_VALOR, fn () => ejecutar($bd,
            "INSERT INTO usuarios (email, email_normalizado, nombre, password_hash, privacidad_version,
             consentimiento_en) VALUES ('sin@prueba.local', 'sin@prueba.local', 'Sin', 'x', '2026-12',
             '2026-12-01 10:00:00')"));
    });

    // =================================================================
    grupo('tokens_verificacion');

    caso('Tipo desconocido da error; token repetido da error; ABC y abc son distintos', function (PDO $bd) {
        $u = nuevoUsuario($bd);
        $insertar = fn (string $token, string $tipo) => ejecutar($bd,
            "INSERT INTO tokens_verificacion (usuario_id, token, tipo, expira) VALUES (?, ?, ?, '2026-12-31 00:00:00')",
            [$u, $token, $tipo]);
        esperaError(CHECK, fn () => $insertar('tok-1', 'OTRO'));
        $insertar('tok-ABC', 'VERIFICACION_EMAIL');
        $insertar('tok-abc', 'RECUPERAR_PASSWORD');
        esperaError(REPETIDO, fn () => $insertar('tok-ABC', 'VERIFICACION_EMAIL'));
        comprobar(valor($bd, "SELECT usado FROM tokens_verificacion WHERE token = 'tok-ABC'") === 0,
            'usado no empieza en 0');
    });

    caso('Al borrar el usuario se borran sus tokens (ON DELETE CASCADE)', function (PDO $bd) {
        $u = nuevoUsuario($bd);
        ejecutar($bd, "INSERT INTO tokens_verificacion (usuario_id, token, tipo, expira)
                       VALUES (?, 'tok-cascada', 'VERIFICACION_EMAIL', '2026-12-31 00:00:00')", [$u]);
        ejecutar($bd, 'DELETE FROM usuarios WHERE id = ?', [$u]);
        comprobar((int) valor($bd, 'SELECT COUNT(*) FROM tokens_verificacion WHERE usuario_id = ?', [$u]) === 0,
            'el token sigue ahí');
    });

    // =================================================================
    grupo('jerseys');

    caso('Estado por defecto APROBADO; PENDIENTE da error', function (PDO $bd) {
        $u = nuevoUsuario($bd);
        $j = nuevoJersey($bd, $u);
        comprobar(valor($bd, 'SELECT estado FROM jerseys WHERE id = ?', [$j]) === 'APROBADO', 'no es APROBADO');
        esperaError(CHECK, fn () => nuevoJersey($bd, $u, ['estado' => 'PENDIENTE']));
    });

    caso('Foto repetida da error; varios sin foto trasera valen; trasera repetida da error', function (PDO $bd) {
        $u = nuevoUsuario($bd);
        nuevoJersey($bd, $u, ['imagen_nombre' => 'delante.jpg']);
        esperaError(REPETIDO, fn () => nuevoJersey($bd, $u, ['imagen_nombre' => 'delante.jpg']));
        nuevoJersey($bd, $u);
        nuevoJersey($bd, $u, ['imagen_trasera_nombre' => 'detras.jpg']);
        esperaError(REPETIDO, fn () => nuevoJersey($bd, $u, ['imagen_trasera_nombre' => 'detras.jpg']));
    });

    caso('La BD deja varios jerseys del mismo usuario (el máximo, uno, lo pone la parte 7)', function (PDO $bd) {
        $u = nuevoUsuario($bd);
        for ($i = 0; $i < 4; $i++) {
            nuevoJersey($bd, $u);
        }
        comprobar((int) valor($bd, 'SELECT COUNT(*) FROM jerseys WHERE usuario_id = ?', [$u]) === 4, 'no hay 4');
    });

    caso('Usuario que no existe da error; borrar un usuario con jerseys da error', function (PDO $bd) {
        esperaError(CLAVE_AJENA_NO_EXISTE, fn () => nuevoJersey($bd, 999999999));
        $u = nuevoUsuario($bd);
        nuevoJersey($bd, $u);
        esperaError(CLAVE_AJENA_EN_USO, fn () => ejecutar($bd, 'DELETE FROM usuarios WHERE id = ?', [$u]));
    });

    // =================================================================
    grupo('votos');

    caso('Un voto de 2 puntos da error (V11: 1 punto)', function (PDO $bd) {
        $u = nuevoUsuario($bd);
        $j = nuevoJersey($bd, nuevoUsuario($bd));
        esperaError(CHECK, fn () => ejecutar($bd,
            'INSERT INTO votos (usuario_id, jersey_id, puntos) VALUES (?, ?, 2)', [$u, $j]));
    });

    caso('Un segundo voto válido del mismo usuario (a otro jersey) da error', function (PDO $bd) {
        $autor = nuevoUsuario($bd);
        $u = nuevoUsuario($bd);
        nuevoVoto($bd, $u, nuevoJersey($bd, $autor));
        esperaError(REPETIDO, fn () => nuevoVoto($bd, $u, nuevoJersey($bd, $autor)));
    });

    caso('Dos votos válidos del mismo usuario al mismo jersey dan error', function (PDO $bd) {
        $u = nuevoUsuario($bd);
        $j = nuevoJersey($bd, nuevoUsuario($bd));
        nuevoVoto($bd, $u, $j);
        esperaError(REPETIDO, fn () => nuevoVoto($bd, $u, $j));
    });

    caso('Con el voto anulado, votar a otro jersey vale', function (PDO $bd) {
        $autor = nuevoUsuario($bd);
        $u = nuevoUsuario($bd);
        $v = nuevoVoto($bd, $u, nuevoJersey($bd, $autor));
        ejecutar($bd, 'UPDATE votos SET anulado = TRUE WHERE id = ?', [$v]);
        nuevoVoto($bd, $u, nuevoJersey($bd, $autor));
        comprobar((int) valor($bd, 'SELECT COUNT(*) FROM votos WHERE usuario_id = ?', [$u]) === 2, 'no hay 2 votos');
    });

    caso('Con el voto anulado, la BD deja votar al MISMO jersey (lo frena la parte 12)', function (PDO $bd) {
        $u = nuevoUsuario($bd);
        $j = nuevoJersey($bd, nuevoUsuario($bd));
        nuevoVoto($bd, $u, $j, anulado: true);
        nuevoVoto($bd, $u, $j);
        comprobar((int) valor($bd, 'SELECT COUNT(*) FROM votos WHERE usuario_id = ?', [$u]) === 2, 'no hay 2 votos');
    });

    caso('Varios votos anulados del mismo usuario valen', function (PDO $bd) {
        $autor = nuevoUsuario($bd);
        $u = nuevoUsuario($bd);
        nuevoVoto($bd, $u, nuevoJersey($bd, $autor), anulado: true);
        nuevoVoto($bd, $u, nuevoJersey($bd, $autor), anulado: true);
        nuevoVoto($bd, $u, nuevoJersey($bd, $autor));
        comprobar((int) valor($bd, 'SELECT COUNT(*) FROM votos WHERE usuario_id = ?', [$u]) === 3, 'no hay 3 votos');
    });

    caso('Quitar la anulación a un voto viejo cuando ya hay otro válido da error', function (PDO $bd) {
        $autor = nuevoUsuario($bd);
        $u = nuevoUsuario($bd);
        $viejo = nuevoVoto($bd, $u, nuevoJersey($bd, $autor), anulado: true);
        nuevoVoto($bd, $u, nuevoJersey($bd, $autor));
        esperaError(REPETIDO, fn () => ejecutar($bd, 'UPDATE votos SET anulado = FALSE WHERE id = ?', [$viejo]));
    });

    caso('Nadie puede escribir en las columnas calculadas', function (PDO $bd) {
        $u = nuevoUsuario($bd);
        $j = nuevoJersey($bd, nuevoUsuario($bd));
        esperaError(COLUMNA_CALCULADA, fn () => ejecutar($bd,
            'INSERT INTO votos (usuario_id, jersey_id, puntos, jersey_valido) VALUES (?, ?, 1, ?)', [$u, $j, $j]));
    });

    caso('Doble clic: dos conexiones votan a la vez y solo entra un voto', function (PDO $bd) {
        // Los datos tienen que estar confirmados para que las dos conexiones los vean: se crean con
        // otra conexión (sin transacción) y se borran al final.
        $preparar = otraConexion();
        $autor = nuevoUsuario($preparar);
        $u = nuevoUsuario($preparar);
        $j1 = nuevoJersey($preparar, $autor);
        $j2 = nuevoJersey($preparar, $autor);
        $otra = otraConexion();
        try {
            nuevoVoto($bd, $u, $j1);                // primer clic, todavía sin COMMIT
            $otra->beginTransaction();
            // El segundo clic tiene que esperar al primero (aquí, 1 s y error de espera)...
            esperaError(ESPERA_BLOQUEO, fn () => nuevoVoto($otra, $u, $j2));
            $otra->rollBack();
            $bd->commit();                          // ...y cuando el primero acaba, el segundo choca
            esperaError(REPETIDO, fn () => nuevoVoto($otra, $u, $j2));
            $n = (int) valor($otra, 'SELECT COUNT(*) FROM votos WHERE usuario_id = ?', [$u]);
            comprobar($n === 1, "hay $n votos");
        } finally {
            // Primero se sueltan los bloqueos; si no, la limpieza se quedaría esperando
            if ($otra->inTransaction()) {
                $otra->rollBack();
            }
            if ($bd->inTransaction()) {
                $bd->rollBack();
            }
            ejecutar($preparar, 'DELETE FROM votos WHERE usuario_id = ?', [$u]);
            ejecutar($preparar, 'DELETE FROM jerseys WHERE usuario_id = ?', [$autor]);
            ejecutar($preparar, 'DELETE FROM usuarios WHERE id IN (?, ?)', [$u, $autor]);
            $bd->beginTransaction();                // caso() deshace una transacción abierta
        }
    });

    // =================================================================
    grupo('ganadores_categoria');

    caso('DIVERTIDO da error (V12); el mismo premio dos veces da error', function (PDO $bd) {
        $admin = nuevoUsuario($bd);
        $autor = nuevoUsuario($bd);
        $insertar = fn (string $categoria, int $jersey) => ejecutar($bd,
            "INSERT INTO ganadores_categoria (categoria, jersey_id, elegido_por, fecha)
             VALUES (?, ?, ?, '2026-12-13 12:00:00')", [$categoria, $jersey, $admin]);
        esperaError(CHECK, fn () => $insertar('DIVERTIDO', nuevoJersey($bd, $autor)));
        $insertar('NAVIDENO', nuevoJersey($bd, $autor));
        esperaError(REPETIDO, fn () => $insertar('NAVIDENO', nuevoJersey($bd, $autor)));
    });

    caso('Un jersey no puede ganar dos premios', function (PDO $bd) {
        $admin = nuevoUsuario($bd);
        $j = nuevoJersey($bd, nuevoUsuario($bd));
        $insertar = fn (string $categoria) => ejecutar($bd,
            "INSERT INTO ganadores_categoria (categoria, jersey_id, elegido_por, fecha)
             VALUES (?, ?, ?, '2026-12-13 12:00:00')", [$categoria, $j, $admin]);
        $insertar('POPULAR');
        esperaError(REPETIDO, fn () => $insertar('ORIGINAL'));
    });

    // =================================================================
    grupo('Tablas nuevas: correos_pendientes (parte 13) y limites_peticiones (parte 11)');

    caso('correos_pendientes: tipo desconocido da error; uno bueno entra pendiente', function (PDO $bd) {
        $u = nuevoUsuario($bd);
        $insertar = fn (string $tipo) => ejecutar($bd,
            "INSERT INTO correos_pendientes (tipo, usuario_id, para, asunto, texto, html)
             VALUES (?, ?, 'a@prueba.local', 'Asunto', 'Hola', '<p>Hola</p>')", [$tipo, $u]);
        esperaError(CHECK, fn () => $insertar('OTRO'));
        $insertar('VOTACION_ABIERTA');
        $fila = ejecutar($bd, 'SELECT intentos, enviado_en, reservado_hasta FROM correos_pendientes
                               WHERE usuario_id = ?', [$u])->fetch();
        comprobar($fila['intentos'] === 0 && $fila['enviado_en'] === null && $fila['reservado_hasta'] === null,
            'no empieza pendiente');
    });

    caso('limites_peticiones: la consulta de la parte 11 crea el cubo una sola vez', function (PDO $bd) {
        // La misma consulta que comprobarLimite() (src/seguridad/limitador.php)
        $crear = fn () => ejecutar($bd,
            'INSERT INTO limites_peticiones (accion, ip_hash, fichas, actualizado_ms) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE accion = accion', ['LOGIN', str_repeat('a', 64), 30, 1765000000000]);
        $crear();
        $crear();
        comprobar((int) valor($bd, 'SELECT COUNT(*) FROM limites_peticiones') === 1, 'hay más de un cubo');
        esperaError(REPETIDO, fn () => ejecutar($bd,
            'INSERT INTO limites_peticiones (accion, ip_hash, fichas, actualizado_ms) VALUES (?, ?, 29, 1)',
            ['LOGIN', str_repeat('a', 64)]));
    });

    // =================================================================
    grupo('sql/crear-admin.php');

    caso('Sin admin.email ni admin.password en config.php: no crea nada y lo dice', function (PDO $bd) use ($configSinAdmin) {
        [$codigo, , $errores] = ejecutarScript(['sql/crear-admin.php'], $configSinAdmin);
        comprobar($codigo === 1, "salió con $codigo");
        comprobar(str_contains($errores, 'admin.email'), "no avisa: $errores");
        comprobar((int) valor($bd, "SELECT COUNT(*) FROM usuarios WHERE rol = 'ADMIN'") === 0, 'creó un admin');
    });

    caso('En el hosting (https) no acepta admin12345: no crea nada y lo dice', function (PDO $bd) use ($configHostingConPrueba) {
        [$codigo, , $errores] = ejecutarScript(['sql/crear-admin.php'], $configHostingConPrueba);
        comprobar($codigo === 1 && str_contains($errores, '12 caracteres'), "salió con $codigo: $errores");
        [$codigo, , $errores] = ejecutarScript(['sql/crear-admin.php', '--sql'], $configHostingConPrueba);
        comprobar($codigo === 1, "--sql salió con $codigo: $errores");
        comprobar((int) valor($bd, "SELECT COUNT(*) FROM usuarios WHERE rol = 'ADMIN'") === 0, 'creó un admin');
    });

    caso('Crea el admin como AdminInicial.java', function (PDO $bd) use ($configConAdmin) {
        [$codigo, $salida, $errores] = ejecutarScript(['sql/crear-admin.php'], $configConAdmin);
        comprobar($codigo === 0, "salió con $codigo: $salida $errores");
        $admins = ejecutar($bd, "SELECT * FROM usuarios WHERE rol = 'ADMIN'")->fetchAll();
        comprobar(count($admins) === 1, 'hay ' . count($admins) . ' admins');
        $a = $admins[0];
        comprobar($a['email'] === 'Jefa.Admin+concurso@gmail.com', 'email ' . $a['email']);
        comprobar($a['email_normalizado'] === 'jefaadmin@gmail.com', 'email_normalizado ' . $a['email_normalizado']);
        comprobar($a['nombre'] === 'Administrador', 'nombre ' . $a['nombre']);
        comprobar($a['verificado'] === 1 && $a['activo'] === 1 && $a['mayor_18_confirmado'] === 1, 'casillas');
        comprobar($a['privacidad_version'] === '2026-12', 'privacidad_version ' . $a['privacidad_version']);
        comprobar(str_starts_with($a['password_hash'], '$2y$10$')
            && password_verify('clave-del-admin-1', $a['password_hash']), 'la contraseña no vale o no es bcrypt 10');
        $segundos = (int) valor($bd, 'SELECT ABS(TIMESTAMPDIFF(SECOND, fecha_registro, UTC_TIMESTAMP()))
                                       FROM usuarios WHERE id = ?', [$a['id']]);
        comprobar($segundos <= 10, "fecha_registro no es la hora UTC (diferencia $segundos s)");
    }, confirmar: true);

    caso('Otra vez: no crea un segundo admin', function (PDO $bd) use ($configConAdmin) {
        [$codigo, $salida] = ejecutarScript(['sql/crear-admin.php'], $configConAdmin);
        comprobar($codigo === 0 && str_contains($salida, 'Ya hay un ADMIN'), "salió con $codigo: $salida");
        comprobar((int) valor($bd, "SELECT COUNT(*) FROM usuarios WHERE rol = 'ADMIN'") === 1, 'hay más de uno');
    });

    caso('--sql: el INSERT crea el admin si no hay ninguno, y solo una vez', function (PDO $bd) use ($configConAdmin) {
        $bd->exec("DELETE FROM usuarios WHERE rol = 'ADMIN'");
        [$codigo, $sql] = ejecutarScript(['sql/crear-admin.php', '--sql'], $configConAdmin);
        comprobar($codigo === 0 && str_starts_with($sql, 'INSERT INTO usuarios'), "salió con $codigo: $sql");
        $sql = rtrim(trim($sql), ';');
        $bd->exec($sql);
        $bd->exec($sql);
        $admins = ejecutar($bd, "SELECT * FROM usuarios WHERE rol = 'ADMIN'")->fetchAll();
        comprobar(count($admins) === 1, 'hay ' . count($admins) . ' admins');
        comprobar($admins[0]['email_normalizado'] === 'jefaadmin@gmail.com'
            && password_verify('clave-del-admin-1', $admins[0]['password_hash']), 'el admin no es el de config.php');
    });

    // =================================================================
    grupo('sql/datos-prueba.sql');

    bd()->exec('DELETE FROM usuarios');
    ejecutarArchivoSql(bd(), RAIZ . '/sql/datos-prueba.sql');

    caso('Se carga: 16 usuarios, 6 jerseys y 12 votos', function (PDO $bd) {
        comprobar((int) valor($bd, 'SELECT COUNT(*) FROM usuarios') === 16, 'usuarios');
        comprobar((int) valor($bd, 'SELECT COUNT(*) FROM jerseys') === 6, 'jerseys');
        comprobar((int) valor($bd, 'SELECT COUNT(*) FROM votos') === 12, 'votos');
    });

    caso('Las contraseñas son admin12345 y prueba1234', function (PDO $bd) {
        comprobar(password_verify('admin12345', (string) valor($bd, 'SELECT password_hash FROM usuarios WHERE id = 1')),
            'la del admin');
        comprobar(password_verify('prueba1234', (string) valor($bd, 'SELECT password_hash FROM usuarios WHERE id = 2')),
            'la de Ana');
    });

    caso('Está en VOTACION', function (PDO $bd) {
        comprobar((int) valor($bd, 'SELECT COUNT(*) FROM configuracion
                                    WHERE inicio_votacion <= UTC_TIMESTAMP() AND UTC_TIMESTAMP() < fin_votacion') === 1,
            'la hora actual no está entre inicio_votacion y fin_votacion');
    });

    caso('Empate en cabeza: jerseys 3 y 4 con 4 votos válidos, jersey 1 con 3', function (PDO $bd) {
        $votos = ejecutar($bd, "SELECT j.id, COUNT(*) FROM votos v JOIN jerseys j ON j.id = v.jersey_id
                                WHERE v.anulado = FALSE AND j.estado = 'APROBADO'
                                GROUP BY j.id")->fetchAll(PDO::FETCH_KEY_PAIR);
        comprobar(($votos[3] ?? 0) === 4 && ($votos[4] ?? 0) === 4 && ($votos[1] ?? 0) === 3,
            json_encode($votos));
    });

    caso('Nadie se vota a sí mismo; nadie tiene dos jerseys activos; Fede, un voto anulado y ninguno válido', function (PDO $bd) {
        comprobar((int) valor($bd, 'SELECT COUNT(*) FROM votos v JOIN jerseys j ON j.id = v.jersey_id
                                    WHERE v.usuario_id = j.usuario_id') === 0, 'hay votos a jerseys propios');
        comprobar(valor($bd, "SELECT COUNT(*) FROM (SELECT usuario_id FROM jerseys WHERE estado = 'APROBADO'
                                GROUP BY usuario_id HAVING COUNT(*) > 1) AS x") === 0, 'alguien tiene dos jerseys');
        comprobar(ejecutar($bd, 'SELECT anulado FROM votos WHERE usuario_id = 7')->fetchAll(PDO::FETCH_COLUMN) === [1],
            'los votos de Fede no son uno anulado');
    });

    caso('Las 3 cuentas sospechosas: misma IP, registradas y votando en menos de 10 min, al mismo jersey', function (PDO $bd) {
        $g = ejecutar($bd, "SELECT COUNT(DISTINCT u.id) AS cuentas,
                                   TIMESTAMPDIFF(SECOND, MIN(u.fecha_registro), MAX(u.fecha_registro)) AS registros,
                                   TIMESTAMPDIFF(SECOND, MIN(v.fecha), MAX(v.fecha)) AS votos,
                                   COUNT(DISTINCT v.jersey_id) AS jerseys
                            FROM usuarios u JOIN votos v ON v.usuario_id = u.id AND v.ip_hash = u.ip_registro_hash
                            WHERE u.id IN (13, 14, 15)")->fetch();
        comprobar($g['cuentas'] === 3 && $g['registros'] < 600 && $g['votos'] < 600 && $g['jerseys'] === 1,
            json_encode($g));
    });
} finally {
    $servidor->exec('DROP DATABASE IF EXISTS ' . BASE);
    @unlink($configConAdmin);
    @unlink($configSinAdmin);
    @unlink($configHostingConPrueba);
}

echo "\n" . ($total - $fallos) . " de $total casos bien.\n";
exit($fallos === 0 ? 0 : 1);

// =====================================================================
// Ayudantes
// =====================================================================

function grupo(string $nombre): void
{
    echo "\n$nombre\n";
}

/**
 * Un caso: corre dentro de una transacción de bd() que se deshace al acabar, salvo con
 * $confirmar (para lo que hacen otros procesos, como crear-admin.php).
 */
function caso(string $nombre, callable $prueba, ?string $siFalla = null, bool $confirmar = false): void
{
    global $fallos, $total;
    $total++;
    $bd = bd();
    if (!$confirmar) {
        $bd->beginTransaction();
    }
    try {
        $prueba($bd);
        echo "  OK     $nombre\n";
    } catch (Throwable $e) {
        $fallos++;
        echo "  FALLO  $nombre\n         " . get_class($e) . ': ' . $e->getMessage() . "\n";
        if ($siFalla !== null) {
            echo "         $siFalla\n";
        }
    } finally {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
    }
}

function comprobar(bool $condicion, string $mensaje): void
{
    if (!$condicion) {
        throw new FalloPrueba($mensaje);
    }
}

/** Ejecuta $accion y exige que MySQL la rechace con uno de esos códigos de error. */
function esperaError(array $codigos, callable $accion): void
{
    try {
        $accion();
    } catch (PDOException $e) {
        $codigo = (int) ($e->errorInfo[1] ?? 0);
        comprobar(in_array($codigo, $codigos, true),
            'se esperaba el error ' . implode(' o ', $codigos) . ' y llegó ' . $codigo . ': ' . $e->getMessage());
        return;
    }
    throw new FalloPrueba('se esperaba el error ' . implode(' o ', $codigos) . ' y la BD lo aceptó');
}

function ejecutar(PDO $bd, string $sql, array $parametros = []): PDOStatement
{
    $consulta = $bd->prepare($sql);
    $consulta->execute($parametros);
    return $consulta;
}

function valor(PDO $bd, string $sql, array $parametros = []): mixed
{
    return ejecutar($bd, $sql, $parametros)->fetchColumn();
}

/** Una segunda conexión, igual que bd(), que espera un bloqueo como mucho 1 segundo. */
function otraConexion(): PDO
{
    $pdo = new PDO((string) config('bd.dsn'), (string) config('bd.usuario'), (string) config('bd.password'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec("SET time_zone = '+00:00'");
    $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
    $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
    return $pdo;
}

/** Crea un usuario válido; $cambios sustituye columnas. Devuelve su id. */
function nuevoUsuario(PDO $bd, array $cambios = []): int
{
    $email = 'prueba-' . bin2hex(random_bytes(6)) . '@pruebas.local';
    $fila = array_merge([
        'email' => $email,
        'email_normalizado' => $email,
        'nombre' => 'Prueba',
        'password_hash' => '$2y$10$abcdefghijklmnopqrstuuJ4cTVBVQ2c3FCUzA6ArHpmJXc6y8Gy6',
        'privacidad_aceptada_en' => '2026-12-01 10:00:00',
        'privacidad_version' => '2026-12',
        'consentimiento_en' => '2026-12-01 10:00:00',
    ], $cambios);
    $columnas = implode(', ', array_keys($fila));
    $marcas = implode(', ', array_fill(0, count($fila), '?'));
    ejecutar($bd, "INSERT INTO usuarios ($columnas) VALUES ($marcas)", array_values($fila));
    return (int) $bd->lastInsertId();
}

function nuevoJersey(PDO $bd, int $usuarioId, array $cambios = []): int
{
    $fila = array_merge(['usuario_id' => $usuarioId, 'imagen_nombre' => bin2hex(random_bytes(16)) . '.jpg'], $cambios);
    $columnas = implode(', ', array_keys($fila));
    $marcas = implode(', ', array_fill(0, count($fila), '?'));
    ejecutar($bd, "INSERT INTO jerseys ($columnas) VALUES ($marcas)", array_values($fila));
    return (int) $bd->lastInsertId();
}

function nuevoVoto(PDO $bd, int $usuarioId, int $jerseyId, bool $anulado = false): int
{
    ejecutar($bd, 'INSERT INTO votos (usuario_id, jersey_id, puntos, anulado) VALUES (?, ?, 1, ?)',
        [$usuarioId, $jerseyId, $anulado ? 1 : 0]);
    return (int) $bd->lastInsertId();
}

/**
 * Ejecuta un archivo .sql sentencia a sentencia (como la pestaña Importar de phpMyAdmin).
 * Las líneas de comentario (--) se saltan; cada sentencia acaba en ";" al final de una línea.
 */
function ejecutarArchivoSql(PDO $bd, string $archivo): void
{
    $lineas = file($archivo);
    if ($lineas === false) {
        throw new RuntimeException("No se puede leer $archivo");
    }
    $lineas = array_filter($lineas, fn (string $l) => !str_starts_with(ltrim($l), '--'));
    foreach (preg_split('/;\s*$/m', implode('', $lineas)) as $sentencia) {
        if (trim($sentencia) !== '') {
            $bd->exec($sentencia);
        }
    }
}

/** Ejecuta un script del backend con otro config.php. Devuelve [código de salida, salida, errores]. */
function ejecutarScript(array $argumentos, string $archivoConfig): array
{
    $comando = [PHP_BINARY];
    if (php_ini_loaded_file() !== false) {
        $comando[] = '-c';
        $comando[] = php_ini_loaded_file();
    }
    $entorno = getenv();
    $entorno['CONFIG_JERSEYS'] = $archivoConfig;
    $proceso = proc_open(array_merge($comando, $argumentos), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $tuberias, realpath(RAIZ), $entorno);
    $salida = (string) stream_get_contents($tuberias[1]);
    $errores = (string) stream_get_contents($tuberias[2]);
    fclose($tuberias[1]);
    fclose($tuberias[2]);
    return [proc_close($proceso), $salida, $errores];
}

/** Escribe un config.php temporal y devuelve su ruta. */
function escribirConfig(array $ajustes): string
{
    $archivo = tempnam(sys_get_temp_dir(), 'jerseys-bd-');
    file_put_contents($archivo, '<?php return ' . var_export($ajustes, true) . ';');
    return $archivo;
}
