<?php
/*
 * CONFIGURACIÓN DEL BACKEND. Cópialo como config.php (en esta misma carpeta) y rellénalo.
 *
 *  - config.php NO va a Git (está en .gitignore) y NUNCA se pega en un chat, tampoco en el de Claude.
 *  - Los valores de aquí son para TU ORDENADOR (XAMPP). En el hosting, los de los comentarios
 *    "Hosting:" (docs/DESPLIEGUE.md, sección 5).
 *  - Se lee con config('clave.con.puntos'), por ejemplo config('correo.host').
 *
 * Claves al azar para jwt.secreto y hash.secreto (PowerShell), una distinta para cada una:
 *     $b = New-Object byte[] 36; [Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($b); [Convert]::ToBase64String($b)
 */

return [
    // Base de datos MySQL (las tablas las crea sql/esquema.sql, parte 2).
    // Hosting: el host y el nombre de la BD del panel (el host NO es localhost), con su usuario y contraseña.
    'bd' => [
        'dsn' => 'mysql:host=127.0.0.1;port=3306;dbname=jerseys;charset=utf8mb4',
        'usuario' => 'root',
        'password' => '',
    ],

    // Sesiones (JWT). Mínimo 32 caracteres. Si se cambia, todo el mundo tiene que volver a entrar.
    'jwt' => [
        'secreto' => '',
        'expiracion_horas' => 12,
    ],

    // Clave de hashSeguro() (IPs y tokens). Mínimo 32 caracteres, distinta de la del JWT.
    // Si se cambia, las IPs ya guardadas dejan de poder compararse con las nuevas.
    'hash' => [
        'secreto' => '',
    ],

    // Dirección de la web, sin "/" al final. Va en los enlaces de los correos (que abren /api/...).
    // En tu ordenador, la del backend (como el perfil dev del Java). Hosting: https://elhiloquenosune.es
    'url_publica' => 'http://localhost:8080',

    // Versión de la política de privacidad vigente. Se cambia si cambia el texto.
    'privacidad' => [
        'version_actual' => '2026-12',
    ],

    // Admin inicial (parte 2): solo se usa si todavía no existe ningún admin (sql/crear-admin.php).
    // Vacío a propósito: este archivo es público. En tu ordenador no hace falta (sql/datos-prueba.sql
    // ya trae admin@jerseys.local / admin12345). Hosting: el email y una contraseña larga y nueva
    // (12 caracteres o más); crear-admin.php se niega a usar admin12345 o una más corta.
    'admin' => [
        'email' => '',
        'password' => '',
        'nombre' => 'Administrador',
    ],

    // Correo (parte 6). Sin host, y con 'obligatorio' => false, los correos no se envían: se escriben
    // en un archivo (solo para desarrollo).
    // Hosting: mail.victoriafp.com, 587, el usuario y la contraseña de la cuenta, y 'obligatorio' => true.
    'correo' => [
        'host' => '',
        'puerto' => 587,
        'usuario' => '',
        'password' => '',
        'remitente' => '',            // vacío = el usuario
        'nombre_remitente' => 'El hilo que nos une',
        // true = sin host, la API no funciona (como el Java, que no arrancaba): así nadie abre la web sin
        // correo. Con url_publica en https (el hosting) ya es obligatorio aunque aquí ponga false.
        'obligatorio' => false,
        // Sin host (solo en tu ordenador): el archivo donde se escriben los correos, fuera de Git.
        // Vacío = el log de PHP.
        'archivo_local' => '',
    ],

    // Avisos a todos por correo (parte 13, cron/avisos.php cada minuto): correos por vuelta.
    // 10 por minuto = 600 por hora, por debajo del límite del servidor de correo (720).
    'avisos' => [
        'por_vuelta' => 10,
    ],

    // Orígenes que pueden llamar a la API desde OTRO dominio o puerto (CORS).
    // En tu ordenador, el del Live Server del front. Hosting: [] (front y API en el mismo dominio).
    'cors' => [
        'origenes' => ['http://localhost:5500', 'http://127.0.0.1:5500'],
    ],

    // Fotos (parte 8): la carpeta donde se guardan y la dirección desde la que se ven.
    // Hosting: la carpeta imagenes/ de la carpeta PÚBLICA y 'url_base' => '/imagenes/'.
    'imagenes' => [
        'directorio' => __DIR__ . '/imagenes',
        'url_base' => '/imagenes/',
    ],

    // Límite de peticiones por IP (parte 11): 'capacidad' peticiones cada 'periodo' segundos.
    // Los mismos que el Java. Si en el instituto todos comparten IP y se bloquea a gente, se suben.
    'limites' => [
        'login' => ['capacidad' => 30, 'periodo' => 60],
        'registro' => ['capacidad' => 30, 'periodo' => 600],
        'reenviar_verificacion' => ['capacidad' => 10, 'periodo' => 600],
        'recuperar_password' => ['capacidad' => 10, 'periodo' => 600],
    ],

    // CAPTCHA del registro (parte 11): la clave SECRETA de Cloudflare Turnstile.
    // En tu ordenador, apagado.
    // ¡¡OJO, HOSTING!! 'activado' => true y la clave secreta del widget (Cloudflare → Turnstile). Si se
    // deja en false, el front enseña el CAPTCHA pero el backend NO lo comprueba: cualquier script podría
    // crear cuentas sin parar.
    'captcha' => [
        'activado' => false,
        'secreto' => '',
    ],

    // «Continuar con Google» (parte 4): el ID de cliente de Google Cloud. No es secreto
    // (el front pone el mismo en main.js).
    'google' => [
        'client_id' => '859593160770-p0pfcnfdcrtg8mtmo0v559dk6ivsqmpm.apps.googleusercontent.com',
    ],
];
