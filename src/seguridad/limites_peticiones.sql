-- PARA LA PARTE 2: tabla que necesita el límite de peticiones (src/seguridad/limitador.php).
-- Copiadla a sql/esquema.sql (o a sql/cambios/NNN_limites_peticiones.sql si el esquema ya
-- está en main) y borrad este archivo. Funciona igual en MySQL y en MariaDB (XAMPP).
--
-- Una fila = un "cubo de fichas" de una IP para una acción. No se guarda la IP, sino su
-- hashSeguro() (HMAC-SHA256 en hexadecimal: 64 caracteres).
-- actualizado_ms: milisegundos desde 1970 en UTC (hace falta más precisión que un DATETIME).

CREATE TABLE limites_peticiones (
    accion          VARCHAR(30) NOT NULL,
    ip_hash         CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    fichas          DOUBLE NOT NULL,
    actualizado_ms  BIGINT NOT NULL,
    PRIMARY KEY (accion, ip_hash),
    KEY idx_limites_peticiones_actualizado (actualizado_ms)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
