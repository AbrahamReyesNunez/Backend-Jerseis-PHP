-- =====================================================================
-- Esquema de la base de datos del concurso «El hilo que nos une» (backend PHP).
--
-- Es el resultado de las migraciones V1 a V13 del backend Java (PostgreSQL),
-- traducido a MySQL 8.4 (el hosting) y MariaDB 10.4+ (XAMPP). Las 6 tablas
-- del Java quedan igual, más dos tablas nuevas que el Java no necesitaba:
--   correos_pendientes  → cola de avisos masivos (parte 13)
--   limites_peticiones  → límite de peticiones por IP (parte 11)
--
-- Se carga UNA vez, en una base de datos VACÍA. Los cambios posteriores van en
-- sql/cambios/NNN_descripcion.sql (no se toca este archivo una vez cargado en el hosting).
--
-- Diferencias con PostgreSQL que hay que tener en cuenta:
--   - Todo el texto usa utf8mb4_bin: compara byte a byte, como PostgreSQL. Con una
--     collation "_ci", MySQL daría 'jose@' = 'josé@' = 'JOSE@' (cuentas duplicadas).
--     Además, utf8mb4_0900_ai_ci (la de MySQL 8) no existe en MariaDB.
--   - TIMESTAMPTZ → DATETIME guardado SIEMPRE en UTC (bd() de la parte 1 pone time_zone = '+00:00').
--     Al guardar, fechaBd(); al devolver JSON, fechaIso().
--   - BOOLEAN es TINYINT(1): se lee como 0/1. Al devolver JSON hay que convertirlo con (bool).
--   - Las claves ajenas van con FOREIGN KEY aparte (MySQL ignora REFERENCES en la columna).
--   - MySQL no tiene índices únicos parciales (WHERE ...): ver la tabla votos.
--   - ENGINE=InnoDB en todas: MyISAM ignora claves ajenas, transacciones y FOR UPDATE.
-- =====================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- ---------------------------------------------------------------------
-- Usuarios
-- La fila de una cuenta borrada NO se borra: se le quitan los datos personales
-- (ver Usuario.borrarDatosPersonales) porque hay votos y jerseys que apuntan a ella.
-- ---------------------------------------------------------------------
CREATE TABLE usuarios (
    id                      BIGINT       NOT NULL AUTO_INCREMENT,
    email                   VARCHAR(254) NOT NULL,
    -- Email "limpio" (minúsculas, sin +alias, sin puntos en Gmail) para evitar cuentas duplicadas
    email_normalizado       VARCHAR(254) NOT NULL,
    nombre                  VARCHAR(60)  NOT NULL,
    -- Nunca se guarda la contraseña, solo su hash bcrypt
    password_hash           VARCHAR(100) NOT NULL,
    rol                     VARCHAR(20)  NOT NULL DEFAULT 'USUARIO',
    verificado              BOOLEAN      NOT NULL DEFAULT FALSE,
    activo                  BOOLEAN      NOT NULL DEFAULT TRUE,
    fecha_registro          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ip_registro_hash        VARCHAR(64)  NULL,
    -- Prueba del consentimiento (protección de datos)
    privacidad_aceptada_en  DATETIME     NOT NULL,
    privacidad_version      VARCHAR(20)  NOT NULL,
    consentimiento_en       DATETIME     NOT NULL,
    mayor_18_confirmado     BOOLEAN      NOT NULL DEFAULT FALSE,
    -- Va dentro de cada JWT ("ses"). Al cambiar la contraseña sube en 1: se cierran las sesiones
    version_sesion          INT          NOT NULL DEFAULT 0,
    -- Cuándo borró el usuario su cuenta (NULL = no está borrada)
    borrada_en              DATETIME     NULL,
    -- Id de la cuenta de Google ("sub" del ID token). NULL = no enlazada con Google
    google_sub              VARCHAR(255) NULL,

    CONSTRAINT pk_usuarios PRIMARY KEY (id),
    CONSTRAINT un_usuarios_email UNIQUE (email),
    CONSTRAINT un_usuarios_email_normalizado UNIQUE (email_normalizado),
    CONSTRAINT un_usuarios_google_sub UNIQUE (google_sub),
    -- Hubo PROFESOR (quitado en V6) y JURADO (quitado en V13)
    CONSTRAINT chk_usuarios_rol CHECK (rol IN ('USUARIO', 'ADMIN'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- ---------------------------------------------------------------------
-- Tokens de un solo uso que se mandan por correo.
-- De los RECUPERAR_PASSWORD NO se guarda el token, sino su HMAC (ver V7).
-- ---------------------------------------------------------------------
CREATE TABLE tokens_verificacion (
    id          BIGINT      NOT NULL AUTO_INCREMENT,
    usuario_id  BIGINT      NOT NULL,
    token       VARCHAR(64) NOT NULL,
    tipo        VARCHAR(30) NOT NULL,
    expira      DATETIME    NOT NULL,
    usado       BOOLEAN     NOT NULL DEFAULT FALSE,

    CONSTRAINT pk_tokens_verificacion PRIMARY KEY (id),
    CONSTRAINT un_tokens_verificacion_token UNIQUE (token),
    CONSTRAINT chk_tokens_verificacion_tipo CHECK (tipo IN ('VERIFICACION_EMAIL', 'RECUPERAR_PASSWORD')),
    CONSTRAINT fk_tokens_verificacion_usuario FOREIGN KEY (usuario_id)
        REFERENCES usuarios (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- ---------------------------------------------------------------------
-- Jerseys
-- El máximo de jerseys activos por usuario (uno, MAX_JERSEYS_POR_USUARIO del Java) NO está aquí
-- (una restricción no puede contar filas): lo comprueba la parte 7 con la fila del usuario
-- bloqueada (FOR UPDATE).
-- ---------------------------------------------------------------------
CREATE TABLE jerseys (
    id                     BIGINT       NOT NULL AUTO_INCREMENT,
    usuario_id             BIGINT       NOT NULL,
    -- Foto de DELANTE (obligatoria). Nombre aleatorio, nunca el nombre original
    imagen_nombre          VARCHAR(100) NOT NULL,
    -- Foto de DETRÁS (opcional)
    imagen_trasera_nombre  VARCHAR(100) NULL,
    estado                 VARCHAR(20)  NOT NULL DEFAULT 'APROBADO',
    motivo_eliminacion     VARCHAR(500) NULL,
    eliminado_por          BIGINT       NULL,
    fecha_subida           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    fecha_eliminacion      DATETIME     NULL,

    CONSTRAINT pk_jerseys PRIMARY KEY (id),
    CONSTRAINT un_jerseys_imagen_nombre UNIQUE (imagen_nombre),
    CONSTRAINT un_jerseys_imagen_trasera_nombre UNIQUE (imagen_trasera_nombre),
    CONSTRAINT chk_jerseys_estado CHECK (estado IN ('APROBADO', 'ELIMINADO')),
    CONSTRAINT fk_jerseys_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios (id),
    CONSTRAINT fk_jerseys_eliminado_por FOREIGN KEY (eliminado_por) REFERENCES usuarios (id),
    INDEX idx_jerseys_usuario (usuario_id),
    INDEX idx_jerseys_estado (estado)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- ---------------------------------------------------------------------
-- Votos: un voto por persona (V11), de 1 punto.
--
-- En PostgreSQL (V9) las reglas "un voto válido por persona" y "no dos votos válidos
-- al mismo jersey" son índices únicos PARCIALES (WHERE anulado = FALSE): los votos
-- anulados no cuentan. MySQL no los tiene, así que se hace con dos columnas calculadas
-- que valen NULL cuando el voto está anulado. Un índice UNIQUE deja repetir NULL,
-- así que los anulados no chocan entre sí ni con el voto nuevo.
--
-- OJO: jersey_valido y puntos_validos los calcula MySQL. Un INSERT o UPDATE que les
-- dé valor da error: no se nombran nunca al escribir.
--
-- Estos índices son la ÚNICA defensa contra el doble clic en "Votar" (el Java no bloquea
-- la fila): el segundo INSERT falla con el error 1062 → 409 CONFLICTO.
-- ---------------------------------------------------------------------
CREATE TABLE votos (
    id              BIGINT       NOT NULL AUTO_INCREMENT,
    usuario_id      BIGINT       NOT NULL,
    jersey_id       BIGINT       NOT NULL,
    puntos          INT          NOT NULL,
    fecha           DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ip_hash         VARCHAR(64)  NULL,
    user_agent      VARCHAR(300) NULL,
    anulado         BOOLEAN      NOT NULL DEFAULT FALSE,
    anulado_por     BIGINT       NULL,
    jersey_valido   BIGINT       GENERATED ALWAYS AS (IF(anulado, NULL, jersey_id)) STORED,
    puntos_validos  INT          GENERATED ALWAYS AS (IF(anulado, NULL, puntos)) STORED,

    CONSTRAINT pk_votos PRIMARY KEY (id),
    -- Cada voto vale 1 punto (antes 3-2-1, ver V2 y V11)
    CONSTRAINT chk_votos_puntos CHECK (puntos = 1),
    -- Un usuario no puede tener dos votos válidos al mismo jersey...
    CONSTRAINT un_voto_jersey UNIQUE (usuario_id, jersey_valido),
    -- ...ni dos votos válidos con la misma puntuación (= un solo voto válido por persona)
    CONSTRAINT un_voto_puntos UNIQUE (usuario_id, puntos_validos),
    CONSTRAINT fk_votos_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios (id),
    CONSTRAINT fk_votos_jersey FOREIGN KEY (jersey_id) REFERENCES jerseys (id),
    CONSTRAINT fk_votos_anulado_por FOREIGN KEY (anulado_por) REFERENCES usuarios (id),
    INDEX idx_votos_jersey (jersey_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- ---------------------------------------------------------------------
-- Configuración del concurso: UNA sola fila (id = 1) con las fechas de las fases.
-- La decisión del jurado empieza justo al acabar la votación (fin_votacion).
-- ---------------------------------------------------------------------
CREATE TABLE configuracion (
    id                              INT      NOT NULL,
    inicio_subida                   DATETIME NULL,
    fin_subida                      DATETIME NULL,
    inicio_votacion                 DATETIME NULL,
    fin_votacion                    DATETIME NULL,
    fin_jurado                      DATETIME NULL,
    publicacion_resultados          DATETIME NULL,
    -- Cuándo se preparó cada aviso a todos (NULL = todavía no). Ver parte 13
    aviso_votacion_enviado_en       DATETIME NULL,
    aviso_fin_votacion_enviado_en   DATETIME NULL,
    aviso_resultados_enviado_en     DATETIME NULL,

    CONSTRAINT pk_configuracion PRIMARY KEY (id),
    CONSTRAINT chk_configuracion_id CHECK (id = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

INSERT INTO configuracion (id) VALUES (1);

-- ---------------------------------------------------------------------
-- Ganador de cada premio. Lo decide el jurado en persona y lo marca el ADMIN (V13).
--   PRIMARY KEY (categoria) → como mucho un ganador por premio.
--   UNIQUE (jersey_id)      → un jersey no puede ganar dos premios.
-- POPULAR solo tiene fila si hubo empate en cabeza (V11); si no, sale del ranking.
-- ---------------------------------------------------------------------
CREATE TABLE ganadores_categoria (
    categoria    VARCHAR(20) NOT NULL,
    jersey_id    BIGINT      NOT NULL,
    -- Quién lo marcó (el admin) y cuándo
    elegido_por  BIGINT      NOT NULL,
    fecha        DATETIME    NOT NULL,

    CONSTRAINT pk_ganadores_categoria PRIMARY KEY (categoria),
    CONSTRAINT un_ganadores_categoria_jersey UNIQUE (jersey_id),
    CONSTRAINT chk_ganadores_categoria_categoria
        CHECK (categoria IN ('POPULAR', 'NAVIDENO', 'ORIGINAL', 'EXTRAVAGANTE')),
    CONSTRAINT fk_ganadores_categoria_jersey FOREIGN KEY (jersey_id) REFERENCES jerseys (id),
    CONSTRAINT fk_ganadores_categoria_elegido_por FOREIGN KEY (elegido_por) REFERENCES usuarios (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- ---------------------------------------------------------------------
-- NUEVA (no existe en el Java). Cola de los avisos a todos los participantes (parte 13).
--
-- PHP corta los scripts largos, así que el cron no manda 600 correos de una vez:
--   1. Cuando empieza una fase, guarda aquí un mensaje YA PREPARADO por cada participante
--      (los que devuelven mensajesVotacionAbierta(), mensajesVotacionCerrada() y
--      mensajesResultados() de la parte 6) y marca el aviso en configuracion. Todo en la
--      misma transacción, con la fila de configuracion bloqueada (FOR UPDATE).
--   2. En cada vuelta, reserva unos 10 pendientes (reservado_hasta), los manda con
--      enviarMensaje() y pone enviado_en. Si uno falla: intentos + 1 y ultimo_error, y se
--      reintenta en otra vuelta.
-- para, asunto, texto y html son las claves del mensaje de la parte 6 (mensajeCorreo()).
-- reservado_hasta sirve para que dos crons a la vez no manden el mismo correo
-- (el MariaDB 10.4 de XAMPP no tiene SELECT ... FOR UPDATE SKIP LOCKED).
-- ---------------------------------------------------------------------
CREATE TABLE correos_pendientes (
    id               BIGINT       NOT NULL AUTO_INCREMENT,
    tipo             VARCHAR(30)  NOT NULL,
    usuario_id       BIGINT       NOT NULL,
    para             VARCHAR(254) NOT NULL,
    asunto           VARCHAR(200) NOT NULL,
    texto            MEDIUMTEXT   NOT NULL,
    html             MEDIUMTEXT   NOT NULL,
    creado_en        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    intentos         INT          NOT NULL DEFAULT 0,
    reservado_hasta  DATETIME     NULL,
    enviado_en       DATETIME     NULL,
    ultimo_error     VARCHAR(500) NULL,

    CONSTRAINT pk_correos_pendientes PRIMARY KEY (id),
    CONSTRAINT chk_correos_pendientes_tipo
        CHECK (tipo IN ('VOTACION_ABIERTA', 'VOTACION_CERRADA', 'RESULTADOS')),
    CONSTRAINT fk_correos_pendientes_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios (id),
    -- Para buscar rápido los que quedan por mandar, en orden
    INDEX idx_correos_pendientes_cola (enviado_en, reservado_hasta, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

-- ---------------------------------------------------------------------
-- NUEVA (no existe en el Java, que lo guardaba en memoria). Límite de peticiones por IP
-- (parte 11, src/seguridad/limitador.php). Es la tabla de src/seguridad/limites_peticiones.sql
-- de la parte 11, tal cual.
--
-- Una fila = un "cubo de fichas" de una IP para una acción. No se guarda la IP, sino su
-- hashSeguro() (HMAC-SHA256 en hexadecimal: 64 caracteres).
-- actualizado_ms: milisegundos desde 1970 en UTC (hace falta más precisión que un DATETIME).
-- ---------------------------------------------------------------------
CREATE TABLE limites_peticiones (
    accion          VARCHAR(30) NOT NULL,
    ip_hash         CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    fichas          DOUBLE NOT NULL,
    actualizado_ms  BIGINT NOT NULL,
    PRIMARY KEY (accion, ip_hash),
    KEY idx_limites_peticiones_actualizado (actualizado_ms)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
