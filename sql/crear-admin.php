<?php
/*
 * Crea el primer administrador (parte 2), como config/AdminInicial.java.
 *
 * Si ya hay algún ADMIN, no hace nada. Si no, crea uno ya verificado con la sección 'admin'
 * de config.php (email, password y nombre) y privacidad.version_actual.
 *
 * El Java lo hace al arrancar; PHP no "arranca", así que se ejecuta una vez a mano,
 * después de cargar sql/esquema.sql:
 *
 *   php sql/crear-admin.php        Se conecta a la BD de config.php y lo crea (XAMPP).
 *   php sql/crear-admin.php --sql  No toca la BD: escribe el INSERT para pegarlo en la pestaña
 *                                  SQL de phpMyAdmin (el hosting: sql/ no se sube y la BD no
 *                                  acepta conexiones de fuera). Solo inserta si todavía no hay
 *                                  ningún ADMIN.
 *
 * OJO: la salida de --sql lleva el email del admin y el hash de su contraseña. Se pega en
 * phpMyAdmin y en ningún otro sitio (ni en un chat, ni en Git).
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/src/nucleo/arranque.php';

// normalizarEmail() es de la parte 3 (src/registro/email.php). Si todavía no está, la copia de abajo.
if (is_file(RAIZ_BACKEND . '/src/registro/email.php')) {
    require_once RAIZ_BACKEND . '/src/registro/email.php';
}
// hashPassword() es de la parte 1 (src/nucleo/contrasenas.php). Si todavía no está, la misma, aquí.
if (!function_exists('hashPassword')) {
    function hashPassword(string $password): string
    {
        return password_hash($password, PASSWORD_BCRYPT, ['cost' => 10]);
    }
}

$soloSql = in_array('--sql', $argv, true);
$email = (string) config('admin.email', '');
$password = (string) config('admin.password', '');
$nombre = (string) config('admin.nombre', '');
$versionPrivacidad = (string) config('privacidad.version_actual', '');

// Como el Java: lo primero, si ya hay un admin no se hace nada
if (!$soloSql && bd()->query("SELECT 1 FROM usuarios WHERE rol = 'ADMIN' LIMIT 1")->fetchColumn() !== false) {
    echo "Ya hay un ADMIN: no se crea otro.\n";
    exit(0);
}
if (trim($email) === '' || trim($password) === '') {
    fwrite(STDERR, "No hay ningún ADMIN y no se han definido admin.email / admin.password en config.php\n");
    exit(1);
}
// El repositorio es público: la contraseña de los datos de prueba (admin12345) la conoce cualquiera.
// En una web con https (el hosting), el admin necesita una contraseña propia de 12 caracteres o más.
if (str_starts_with((string) config('url_publica', ''), 'https://')
    && ($password === 'admin12345' || mb_strlen($password) < 12)) {
    fwrite(STDERR, "admin.password no vale para el hosting: pon una contraseña nueva de 12 caracteres o más\n");
    exit(1);
}
if (trim($versionPrivacidad) === '') {
    fwrite(STDERR, "Falta privacidad.version_actual en config.php\n");
    exit(1);
}

$valores = [
    'email' => $email,
    'email_normalizado' => function_exists('Registro\normalizarEmail')
        ? \Registro\normalizarEmail($email)
        : normalizarEmailProvisional($email),
    'nombre' => trim($nombre) === '' ? 'Administrador' : $nombre,
    'password_hash' => hashPassword($password),
    'privacidad_version' => $versionPrivacidad,
];

// Las columnas de new Usuario(...) + registrarConsentimiento() + setRol(ADMIN) + setVerificado(true)
$columnas = 'email, email_normalizado, nombre, password_hash, rol, verificado, activo, fecha_registro,'
    . ' privacidad_aceptada_en, privacidad_version, consentimiento_en, mayor_18_confirmado';
$datos = ":email, :email_normalizado, :nombre, :password_hash, 'ADMIN', TRUE, TRUE, UTC_TIMESTAMP(),"
    . ' UTC_TIMESTAMP(), :privacidad_version, UTC_TIMESTAMP(), TRUE';

if ($soloSql) {
    $sql = "INSERT INTO usuarios ($columnas)\nSELECT $datos\nFROM DUAL\n"
        . "WHERE NOT EXISTS (SELECT 1 FROM usuarios WHERE rol = 'ADMIN');\n";
    // strtr prueba primero las claves más largas: :email_normalizado no se confunde con :email
    $literales = [];
    foreach ($valores as $clave => $valor) {
        $literales[':' . $clave] = literalSql($valor);
    }
    echo strtr($sql, $literales);
    exit(0);
}

bd()->prepare("INSERT INTO usuarios ($columnas) VALUES ($datos)")->execute($valores);
echo "Creado el administrador inicial: $email\n";

/**
 * Copia de usuario/NormalizadorEmail.java, solo por si la parte 3 todavía no está en main.
 * Cuando esté, se usa \Registro\normalizarEmail() y esta no se llama.
 */
function normalizarEmailProvisional(string $email): string
{
    // trim() de Java: quita los caracteres de control y el espacio (hasta U+0020)
    $limpio = mb_strtolower(trim($email, "\x00..\x20"), 'UTF-8');
    $arroba = strrpos($limpio, '@');
    if ($arroba === false || $arroba < 1) {
        return $limpio;
    }
    $local = substr($limpio, 0, $arroba);
    $dominio = substr($limpio, $arroba + 1);

    // Casi todos los proveedores ignoran lo que va tras un "+" (alias)
    $mas = strpos($local, '+');
    if ($mas !== false) {
        $local = substr($local, 0, $mas);
    }
    // Gmail además ignora los puntos
    if (in_array($dominio, ['gmail.com', 'googlemail.com'], true)) {
        $local = str_replace('.', '', $local);
        $dominio = 'gmail.com';
    }
    return $local . '@' . $dominio;
}

/** Texto entre comillas simples para el INSERT de --sql (los datos vienen de config.php). */
function literalSql(string $valor): string
{
    return "'" . str_replace(['\\', "'"], ['\\\\', "''"], $valor) . "'";
}
