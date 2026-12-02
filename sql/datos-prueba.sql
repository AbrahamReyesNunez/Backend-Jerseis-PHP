-- =====================================================================
-- Datos de prueba. SOLO para XAMPP (vuestro ordenador). NUNCA en el hosting:
-- crea un ADMIN con una contraseña que conoce todo el equipo.
--
-- Se carga justo después de sql/esquema.sql, en la BD vacía. Para volver a empezar:
-- borrar la BD en phpMyAdmin, crearla otra vez y cargar los dos archivos.
--
-- Contraseñas:  admin@jerseys.local → admin12345   (las mismas que el perfil dev del Java)
--               todas las demás     → prueba1234
--
-- Fechas relativas a la hora de carga: el concurso queda en VOTACION (empezó hace 1 día
-- y acaba dentro de 2). Al final hay bloques comentados para pasar a otras fases.
--
-- Qué hay para probar cada parte:
--   3   Fede tiene un Gmail con puntos y +alias: registrarse con fedelopez@gmail.com da email repetido.
--   4   Gema no ha verificado el email; Hugo está desactivado; la cuenta 10 está borrada.
--   7   Bruno ya tiene 3 jerseys: el cuarto da error. Ana tiene 2 (el 1 con foto trasera).
--   10  El jersey 6 (Elena) está retirado por el admin.
--   12  A Fede le anularon el voto al jersey 5 y no ha vuelto a votar: al 5 no puede, a otro sí.
--       Ana ya ha votado (YA_HAS_VOTADO). Gema, Hugo y la cuenta borrada no han votado.
--   14  Votos válidos: jersey 3 → 4, jersey 4 → 4 (EMPATE en cabeza), jersey 1 → 3.
--       Las cuentas 13, 14 y 15 son sospechosas: misma IP, registradas en 6 minutos,
--       votan en 4 minutos y todas al mismo jersey (RAFAGA_REGISTROS, RAFAGA_VOTOS y MISMO_FAVORITO).
--   15  El empate de los jerseys 3 y 4 lo tiene que deshacer el jurado (POPULAR).
--
-- Las fotos (prueba-NN-*.jpg) no existen: para verlas en el front, copiad cualquier JPG a
-- imagenes/ con esos nombres.
-- =====================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';
-- UTC_TIMESTAMP() y no NOW(): phpMyAdmin no pasa por bd() y NOW() podría ir en hora de Madrid
SET @ahora = UTC_TIMESTAMP();

-- Hashes bcrypt (coste 10, como el Java)
SET @admin12345 = '$2y$10$5XqVe3fWDRXJ2ptzPnL/ieulays5Yk.PYGP.FiPuCX23f7vBEm45S';
SET @prueba1234 = '$2y$10$IJIvtgZ8wRWIN7HMMO0SmeA1J9v1RUsa5TAHxBevB4a9jPmGkkZuq';
-- Hash de una contraseña aleatoria que nadie conoce (el de las cuentas borradas)
SET @inservible = '$2y$10$pZUodt1JFz.eVLTzkbxH6.OoOuYLnmh7NNmH4isLTqUBUxobHe06u';

-- "Hashes de IP" inventados (en la app real salen de hashSeguro())
SET @ip_ana        = '68b6530d9870fefc404aa1125479a1c8670e18a441d5af9eac7be19b4868bc1c';
SET @ip_bruno      = '0fc6cd82a13d951aadc4ef5dff350f02824a863e0f020ca2739fdc344f5d19da';
SET @ip_carla      = '28b4a16b822478153338ebbe88725a40cf7b6935d1de53917104ef463f1a11f8';
SET @ip_dani       = 'cb59eb8f5176dd8f3a4aea4ea3ea4a8baf22b072e51b1518a01e05cef43be8a3';
SET @ip_elena      = 'f04fa8a9e70c7c355401cf56db95d6fb6983189e09b3a55575a6261135e49f2e';
SET @ip_fede       = '83ec030c0d7387d95ab07cd6f117515098b32be6af91a62c31895ceb2f20fb42';
SET @ip_gema       = 'd7ed68ceb77fc0e7a2e3ea0ecde9aab8ca1581eee45c75d45ed230048dd1acaf';
SET @ip_hugo       = '2fdea475da4c00212873a128bcce440585324b5c92dac76078c22b2b2b22f92f';
SET @ip_ivan       = 'bd07cb74c2366ff47aa741eab5c07f322f64c8a07be9cca354b3b75b767f66c9';
SET @ip_lola       = '7a122c83539acb00c96f1f67dd64e37af631b4a06f99c22ec624ec605b0a0923';
SET @ip_nora       = '250cdbecc2f8fb7f49c9c2db5f2b266fe94a2d7f910af7984026dd356bf6bc61';
SET @ip_residencia = '0139332a1b6648558aed88fb30da67bbf761f07bf09c2981539332a76f05be79';

SET @navegador = 'Mozilla/5.0 (datos de prueba)';

-- ---------------------------------------------------------------------
-- Usuarios
-- ---------------------------------------------------------------------
INSERT INTO usuarios (id, email, email_normalizado, nombre, password_hash, rol, verificado, activo,
                      fecha_registro, ip_registro_hash, privacidad_aceptada_en, privacidad_version,
                      consentimiento_en, mayor_18_confirmado, version_sesion, borrada_en)
VALUES
    (1, 'admin@jerseys.local', 'admin@jerseys.local', 'Administrador', @admin12345, 'ADMIN', TRUE, TRUE,
        @ahora - INTERVAL 10 DAY, NULL, @ahora - INTERVAL 10 DAY, '2026-12', @ahora - INTERVAL 10 DAY, TRUE, 0, NULL),
    (2, 'ana@prueba.local', 'ana@prueba.local', 'Ana', @prueba1234, 'USUARIO', TRUE, TRUE,
        @ahora - INTERVAL 9 DAY, @ip_ana, @ahora - INTERVAL 9 DAY, '2026-12', @ahora - INTERVAL 9 DAY, TRUE, 0, NULL),
    (3, 'bruno@prueba.local', 'bruno@prueba.local', 'Bruno', @prueba1234, 'USUARIO', TRUE, TRUE,
        @ahora - INTERVAL 9 DAY, @ip_bruno, @ahora - INTERVAL 9 DAY, '2026-12', @ahora - INTERVAL 9 DAY, TRUE, 0, NULL),
    (4, 'carla@prueba.local', 'carla@prueba.local', 'Carla', @prueba1234, 'USUARIO', TRUE, TRUE,
        @ahora - INTERVAL 8 DAY, @ip_carla, @ahora - INTERVAL 8 DAY, '2026-12', @ahora - INTERVAL 8 DAY, TRUE, 0, NULL),
    (5, 'dani@prueba.local', 'dani@prueba.local', 'Dani', @prueba1234, 'USUARIO', TRUE, TRUE,
        @ahora - INTERVAL 8 DAY, @ip_dani, @ahora - INTERVAL 8 DAY, '2026-12', @ahora - INTERVAL 8 DAY, TRUE, 0, NULL),
    (6, 'elena@prueba.local', 'elena@prueba.local', 'Elena', @prueba1234, 'USUARIO', TRUE, TRUE,
        @ahora - INTERVAL 7 DAY, @ip_elena, @ahora - INTERVAL 7 DAY, '2026-12', @ahora - INTERVAL 7 DAY, TRUE, 0, NULL),
    (7, 'Fede.Lopez+jersey@gmail.com', 'fedelopez@gmail.com', 'Fede', @prueba1234, 'USUARIO', TRUE, TRUE,
        @ahora - INTERVAL 7 DAY, @ip_fede, @ahora - INTERVAL 7 DAY, '2026-12', @ahora - INTERVAL 7 DAY, TRUE, 0, NULL),
    (8, 'gema@prueba.local', 'gema@prueba.local', 'Gema', @prueba1234, 'USUARIO', FALSE, TRUE,
        @ahora - INTERVAL 6 DAY, @ip_gema, @ahora - INTERVAL 6 DAY, '2026-12', @ahora - INTERVAL 6 DAY, TRUE, 0, NULL),
    (9, 'hugo@prueba.local', 'hugo@prueba.local', 'Hugo', @prueba1234, 'USUARIO', TRUE, FALSE,
        @ahora - INTERVAL 6 DAY, @ip_hugo, @ahora - INTERVAL 6 DAY, '2026-12', @ahora - INTERVAL 6 DAY, TRUE, 0, NULL),
    -- Cuenta borrada: como la deja Usuario.borrarDatosPersonales()
    (10, 'borrada-10@cuenta-borrada.invalid', 'borrada-10@cuenta-borrada.invalid', 'Cuenta borrada', @inservible,
        'USUARIO', FALSE, FALSE,
        @ahora - INTERVAL 6 DAY, NULL, @ahora - INTERVAL 6 DAY, '2026-12', @ahora - INTERVAL 6 DAY, TRUE, 1,
        @ahora - INTERVAL 2 DAY),
    (11, 'ivan@prueba.local', 'ivan@prueba.local', 'Iván', @prueba1234, 'USUARIO', TRUE, TRUE,
        @ahora - INTERVAL 5 DAY, @ip_ivan, @ahora - INTERVAL 5 DAY, '2026-12', @ahora - INTERVAL 5 DAY, TRUE, 0, NULL),
    (12, 'lola@prueba.local', 'lola@prueba.local', 'Lola', @prueba1234, 'USUARIO', TRUE, TRUE,
        @ahora - INTERVAL 5 DAY, @ip_lola, @ahora - INTERVAL 5 DAY, '2026-12', @ahora - INTERVAL 5 DAY, TRUE, 0, NULL),
    -- Sospechosas: misma IP y registradas en 6 minutos
    (13, 'residente1@prueba.local', 'residente1@prueba.local', 'Residente 1', @prueba1234, 'USUARIO', TRUE, TRUE,
        @ahora - INTERVAL 4 DAY, @ip_residencia,
        @ahora - INTERVAL 4 DAY, '2026-12', @ahora - INTERVAL 4 DAY, TRUE, 0, NULL),
    (14, 'residente2@prueba.local', 'residente2@prueba.local', 'Residente 2', @prueba1234, 'USUARIO', TRUE, TRUE,
        @ahora - INTERVAL 4 DAY + INTERVAL 3 MINUTE, @ip_residencia,
        @ahora - INTERVAL 4 DAY + INTERVAL 3 MINUTE, '2026-12', @ahora - INTERVAL 4 DAY + INTERVAL 3 MINUTE, TRUE, 0, NULL),
    (15, 'residente3@prueba.local', 'residente3@prueba.local', 'Residente 3', @prueba1234, 'USUARIO', TRUE, TRUE,
        @ahora - INTERVAL 4 DAY + INTERVAL 6 MINUTE, @ip_residencia,
        @ahora - INTERVAL 4 DAY + INTERVAL 6 MINUTE, '2026-12', @ahora - INTERVAL 4 DAY + INTERVAL 6 MINUTE, TRUE, 0, NULL),
    (16, 'nora@prueba.local', 'nora@prueba.local', 'Nora', @prueba1234, 'USUARIO', TRUE, TRUE,
        @ahora - INTERVAL 3 DAY, @ip_nora, @ahora - INTERVAL 3 DAY, '2026-12', @ahora - INTERVAL 3 DAY, TRUE, 0, NULL);

-- ---------------------------------------------------------------------
-- Jerseys (subidos durante la fase SUBIDA, que empezó hace 4 días)
-- ---------------------------------------------------------------------
INSERT INTO jerseys (id, usuario_id, imagen_nombre, imagen_trasera_nombre, estado,
                     motivo_eliminacion, eliminado_por, fecha_subida, fecha_eliminacion)
VALUES
    (1, 2, 'prueba-01-delante.jpg', 'prueba-01-detras.jpg', 'APROBADO', NULL, NULL, @ahora - INTERVAL 94 HOUR, NULL),
    (2, 2, 'prueba-02-delante.jpg', NULL, 'APROBADO', NULL, NULL, @ahora - INTERVAL 93 HOUR, NULL),
    (3, 3, 'prueba-03-delante.jpg', NULL, 'APROBADO', NULL, NULL, @ahora - INTERVAL 90 HOUR, NULL),
    (4, 4, 'prueba-04-delante.jpg', 'prueba-04-detras.jpg', 'APROBADO', NULL, NULL, @ahora - INTERVAL 80 HOUR, NULL),
    (5, 5, 'prueba-05-delante.jpg', NULL, 'APROBADO', NULL, NULL, @ahora - INTERVAL 70 HOUR, NULL),
    (6, 6, 'prueba-06-delante.jpg', NULL, 'ELIMINADO', 'La foto no muestra un jersey', 1,
        @ahora - INTERVAL 60 HOUR, @ahora - INTERVAL 50 HOUR),
    (7, 3, 'prueba-07-delante.jpg', NULL, 'APROBADO', NULL, NULL, @ahora - INTERVAL 40 HOUR, NULL),
    (8, 3, 'prueba-08-delante.jpg', NULL, 'APROBADO', NULL, NULL, @ahora - INTERVAL 30 HOUR, NULL);

-- ---------------------------------------------------------------------
-- Votos (la votación empezó hace 1 día). Nunca a un jersey propio.
-- ---------------------------------------------------------------------
INSERT INTO votos (id, usuario_id, jersey_id, puntos, fecha, ip_hash, user_agent, anulado, anulado_por)
VALUES
    (1, 2, 3, 1, @ahora - INTERVAL 20 HOUR, @ip_ana, @navegador, FALSE, NULL),
    (2, 4, 3, 1, @ahora - INTERVAL 19 HOUR, @ip_carla, @navegador, FALSE, NULL),
    (3, 5, 3, 1, @ahora - INTERVAL 18 HOUR, @ip_dani, @navegador, FALSE, NULL),
    (4, 6, 3, 1, @ahora - INTERVAL 17 HOUR, @ip_elena, @navegador, FALSE, NULL),
    (5, 3, 4, 1, @ahora - INTERVAL 16 HOUR, @ip_bruno, @navegador, FALSE, NULL),
    -- Fede: el admin le anuló el voto al jersey 5 (todavía no ha vuelto a votar)
    (6, 7, 5, 1, @ahora - INTERVAL 15 HOUR, @ip_fede, @navegador, TRUE, 1),
    (7, 11, 4, 1, @ahora - INTERVAL 10 HOUR, @ip_ivan, @navegador, FALSE, NULL),
    (8, 12, 4, 1, @ahora - INTERVAL 9 HOUR, @ip_lola, @navegador, FALSE, NULL),
    (9, 16, 4, 1, @ahora - INTERVAL 8 HOUR, @ip_nora, @navegador, FALSE, NULL),
    -- Sospechosas: misma IP, en 4 minutos, todas al jersey 1
    (10, 13, 1, 1, @ahora - INTERVAL 3 HOUR, @ip_residencia, @navegador, FALSE, NULL),
    (11, 14, 1, 1, @ahora - INTERVAL 3 HOUR + INTERVAL 2 MINUTE, @ip_residencia, @navegador, FALSE, NULL),
    (12, 15, 1, 1, @ahora - INTERVAL 3 HOUR + INTERVAL 4 MINUTE, @ip_residencia, @navegador, FALSE, NULL);

-- ---------------------------------------------------------------------
-- Fechas: fase VOTACION. El aviso «empieza la votación» se da por enviado (así el cron
-- no prepara correos para todas estas cuentas nada más cargar los datos).
-- ---------------------------------------------------------------------
UPDATE configuracion SET
    inicio_subida                 = @ahora - INTERVAL 4 DAY,
    fin_subida                    = @ahora - INTERVAL 1 DAY,
    inicio_votacion               = @ahora - INTERVAL 1 DAY,
    fin_votacion                  = @ahora + INTERVAL 2 DAY,
    fin_jurado                    = @ahora + INTERVAL 3 DAY,
    publicacion_resultados        = @ahora + INTERVAL 5 DAY,
    aviso_votacion_enviado_en     = @ahora - INTERVAL 1 DAY,
    aviso_fin_votacion_enviado_en = NULL,
    aviso_resultados_enviado_en   = NULL
WHERE id = 1;

-- =====================================================================
-- OTRAS FASES. Copiad un bloque en la pestaña SQL de phpMyAdmin y ejecutadlo.
-- (También se pueden cambiar las fechas desde PUT /api/admin/configuracion.)
-- =====================================================================

-- --- SUBIDA (empezó hace 1 hora; la votación, dentro de 3 días) ---
-- SET @ahora = UTC_TIMESTAMP();
-- UPDATE configuracion SET
--     inicio_subida = @ahora - INTERVAL 1 HOUR, fin_subida = @ahora + INTERVAL 3 DAY,
--     inicio_votacion = @ahora + INTERVAL 3 DAY, fin_votacion = @ahora + INTERVAL 6 DAY,
--     fin_jurado = @ahora + INTERVAL 7 DAY, publicacion_resultados = @ahora + INTERVAL 9 DAY,
--     aviso_votacion_enviado_en = NULL, aviso_fin_votacion_enviado_en = NULL, aviso_resultados_enviado_en = NULL
-- WHERE id = 1;

-- --- DECISION_JURADO (la votación acabó hace 1 hora; el jurado tiene hasta dentro de 1 día) ---
-- SET @ahora = UTC_TIMESTAMP();
-- UPDATE configuracion SET
--     inicio_subida = @ahora - INTERVAL 7 DAY, fin_subida = @ahora - INTERVAL 3 DAY,
--     inicio_votacion = @ahora - INTERVAL 3 DAY, fin_votacion = @ahora - INTERVAL 1 HOUR,
--     fin_jurado = @ahora + INTERVAL 1 DAY, publicacion_resultados = @ahora + INTERVAL 3 DAY,
--     aviso_votacion_enviado_en = @ahora - INTERVAL 3 DAY, aviso_fin_votacion_enviado_en = @ahora - INTERVAL 1 HOUR,
--     aviso_resultados_enviado_en = NULL
-- WHERE id = 1;

-- --- RESULTADOS (publicados hace 1 hora), con los 4 premios marcados ---
-- SET @ahora = UTC_TIMESTAMP();
-- UPDATE configuracion SET
--     inicio_subida = @ahora - INTERVAL 10 DAY, fin_subida = @ahora - INTERVAL 6 DAY,
--     inicio_votacion = @ahora - INTERVAL 6 DAY, fin_votacion = @ahora - INTERVAL 3 DAY,
--     fin_jurado = @ahora - INTERVAL 2 DAY, publicacion_resultados = @ahora - INTERVAL 1 HOUR,
--     aviso_votacion_enviado_en = @ahora - INTERVAL 6 DAY, aviso_fin_votacion_enviado_en = @ahora - INTERVAL 3 DAY,
--     aviso_resultados_enviado_en = @ahora - INTERVAL 1 HOUR
-- WHERE id = 1;
-- -- Empate en el popular (jerseys 3 y 4) deshecho por el jurado a favor del 3
-- INSERT INTO ganadores_categoria (categoria, jersey_id, elegido_por, fecha) VALUES
--     ('POPULAR', 3, 1, @ahora - INTERVAL 2 DAY - INTERVAL 3 HOUR),
--     ('NAVIDENO', 1, 1, @ahora - INTERVAL 2 DAY - INTERVAL 2 HOUR),
--     ('ORIGINAL', 4, 1, @ahora - INTERVAL 2 DAY - INTERVAL 2 HOUR),
--     ('EXTRAVAGANTE', 5, 1, @ahora - INTERVAL 2 DAY - INTERVAL 2 HOUR);
