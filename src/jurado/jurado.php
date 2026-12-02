<?php
declare(strict_types=1);

/*
 * Decisiones del jurado. Traducido de premio/JuradoService.java y JuradoController.java.
 *
 * El jurado no tiene cuenta: se reúne en persona y el ADMIN marca en la web lo que decide.
 * Reglas (las mismas del Java):
 *  - Solo en la fase DECISION_JURADO (ver categorías se puede en cualquier fase).
 *  - El ganador del voto popular no sale como candidato ni se puede elegir: un jersey, un premio.
 *  - Un jersey que ya ha ganado una categoría no puede ganar otra.
 *  - Quien marca no puede elegir su propio jersey.
 *  - Se puede cambiar de opinión mientras dure la fase: marcar otro jersey o quitar el ganador.
 *  - POPULAR solo se marca si hay empate en el primer puesto, y solo con uno de los empatados.
 */

/** Un jersey en la pantalla del jurado (JerseyCandidatoResponse). */
function juradoCandidato(array $jersey, int $adminId, ?string $ganadorDe): array
{
    return [
        'id' => (int) $jersey['id'],
        'imagenUrl' => jdUrlImagen($jersey['imagen_nombre']),
        'imagenTraseraUrl' => jdUrlImagen($jersey['imagen_trasera_nombre']),
        'esPropio' => (int) $jersey['usuario_id'] === $adminId,
        'ganadorDe' => $ganadorDe,
    ];
}

/** CategoriaJuradoResponse */
function juradoRespuestaCategoria(string $categoria, ?array $ganador): array
{
    return [
        'categoria' => $categoria,
        'nombre' => JURADO_CATEGORIAS[$categoria]['nombre'],
        'descripcion' => JURADO_CATEGORIAS[$categoria]['descripcion'],
        'ganador' => $ganador,
    ];
}

/**
 * Los ganadores ya marcados (también POPULAR, si se desempató), con su jersey y autor.
 * Devuelve [categoria => fila del jersey].
 */
function juradoGanadoresPorCategoria(): array
{
    $filas = jdBd()->query(
        'SELECT g.categoria, j.id, j.usuario_id, j.imagen_nombre, j.imagen_trasera_nombre, u.nombre AS autor
         FROM ganadores_categoria g
         JOIN jerseys j ON j.id = g.jersey_id
         JOIN usuarios u ON u.id = j.usuario_id'
    )->fetchAll(PDO::FETCH_ASSOC);

    $porCategoria = [];
    foreach ($filas as $f) {
        $porCategoria[$f['categoria']] = $f;
    }
    return $porCategoria;
}

/** GET /api/jurado/categorias: las 3 categorías del jurado con su ganador (o null). Cualquier fase. */
function juradoCategorias(int $adminId): array
{
    $elegidos = juradoGanadoresPorCategoria();
    $respuesta = [];
    foreach (array_keys(JURADO_CATEGORIAS) as $c) {
        if (!juradoEsDelJurado($c)) {
            continue;
        }
        $ganador = isset($elegidos[$c]) ? juradoCandidato($elegidos[$c], $adminId, $c) : null;
        $respuesta[] = juradoRespuestaCategoria($c, $ganador);
    }
    return $respuesta;
}

/** GET /api/jurado/jerseys: todos los jerseys del concurso menos el ganador popular. */
function juradoCandidatos(int $adminId): array
{
    jdExigirFase('elegir ganadores', 'DECISION_JURADO');

    $popular = jdGanadorPopular();
    $idPopular = $popular === null ? null : (int) $popular['jerseyId'];

    $premiados = []; // jerseyId => categoría que ya ha ganado
    foreach (juradoGanadoresPorCategoria() as $categoria => $jersey) {
        $premiados[(int) $jersey['id']] = $categoria;
    }

    $jerseys = jdBd()->query(
        "SELECT id, usuario_id, imagen_nombre, imagen_trasera_nombre
         FROM jerseys
         WHERE estado = 'APROBADO'
         ORDER BY fecha_subida ASC, id ASC"
    )->fetchAll(PDO::FETCH_ASSOC);

    $respuesta = [];
    foreach ($jerseys as $j) {
        $id = (int) $j['id'];
        if ($id === $idPopular) {
            continue;
        }
        $respuesta[] = juradoCandidato($j, $adminId, $premiados[$id] ?? null);
    }
    return $respuesta;
}

/**
 * Lee {"jerseyId": 12} del cuerpo de la petición, con los mismos errores que el Java:
 *  - no es JSON, o no es un objeto              → 400 JSON_INVALIDO
 *  - falta jerseyId o es null (@NotNull)        → 400 DATOS_INVALIDOS con campos.jerseyId
 * Los campos de más se ignoran (como hace Spring).
 * PENDIENTE de confirmar con el líder: si jerseyId llega como texto ("12") o con decimales (12.5).
 * Ahora mismo se rechaza con JSON_INVALIDO.
 */
function juradoLeerJerseyId(string $cuerpo): int
{
    try {
        $datos = json_decode($cuerpo, false, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    } catch (JsonException) {
        jdError(400, 'JSON_INVALIDO', 'El cuerpo de la petición no es un JSON válido');
    }
    if (!$datos instanceof stdClass) {
        jdError(400, 'JSON_INVALIDO', 'El cuerpo de la petición no es un JSON válido');
    }
    if (!property_exists($datos, 'jerseyId') || $datos->jerseyId === null) {
        jdError(400, 'DATOS_INVALIDOS', 'Revisa los datos enviados', ['jerseyId' => 'Indica el jersey']);
    }
    if (!is_int($datos->jerseyId)) {
        jdError(400, 'JSON_INVALIDO', 'El cuerpo de la petición no es un JSON válido');
    }
    return $datos->jerseyId;
}

/** PUT /api/jurado/ganadores/{categoria}: marca (o cambia) el ganador de una categoría. */
function juradoElegir(int $adminId, string $categoria, int $jerseyId): array
{
    jdExigirFase('elegir ganadores', 'DECISION_JURADO');
    $bd = jdBd();

    $st = $bd->prepare('SELECT id, usuario_id, imagen_nombre, imagen_trasera_nombre, estado FROM jerseys WHERE id = ?');
    $st->execute([$jerseyId]);
    $jersey = $st->fetch(PDO::FETCH_ASSOC);
    if ($jersey === false || $jersey['estado'] !== 'APROBADO') {
        jdError(400, 'JERSEY_NO_VALIDO', 'El jersey ' . $jerseyId . ' no está en el concurso');
    }
    if ((int) $jersey['usuario_id'] === $adminId) {
        jdError(400, 'JERSEY_PROPIO', 'No puedes elegir tu propio jersey. Que lo marque otro miembro del jurado');
    }

    if ($categoria === 'POPULAR') {
        juradoExigirEmpatadoEnCabeza($jerseyId);
    } else {
        $popular = jdGanadorPopular();
        if ($popular !== null && (int) $popular['jerseyId'] === $jerseyId) {
            jdError(409, 'YA_TIENE_PREMIO', 'Ese jersey ya ha ganado «' . juradoNombreCategoria('POPULAR')
                . '». Solo hay un premio por jersey');
        }
    }

    $st = $bd->prepare('SELECT categoria FROM ganadores_categoria WHERE jersey_id = ? AND categoria <> ?');
    $st->execute([$jerseyId, $categoria]);
    $otroPremio = $st->fetchColumn();
    if ($otroPremio !== false) {
        jdError(409, 'YA_TIENE_PREMIO', 'Ese jersey ya ha ganado «' . juradoNombreCategoria($otroPremio)
            . '». Solo hay un premio por jersey');
    }

    // Si ya había ganador en la categoría se sustituye; si no, se crea. Si dos peticiones llegan
    // a la vez, la tabla (una fila por categoría, UNIQUE en jersey_id) rechaza la segunda: 409.
    $ahora = jdAhoraUtc();
    try {
        $bd->beginTransaction();
        $st = $bd->prepare('SELECT categoria FROM ganadores_categoria WHERE categoria = ?');
        $st->execute([$categoria]);
        if ($st->fetchColumn() !== false) {
            $st = $bd->prepare('UPDATE ganadores_categoria SET jersey_id = ?, elegido_por = ?, fecha = ? WHERE categoria = ?');
            $st->execute([$jerseyId, $adminId, $ahora, $categoria]);
        } else {
            $st = $bd->prepare('INSERT INTO ganadores_categoria (categoria, jersey_id, elegido_por, fecha) VALUES (?, ?, ?, ?)');
            $st->execute([$categoria, $jerseyId, $adminId, $ahora]);
        }
        $bd->commit();
    } catch (PDOException $e) {
        if ($bd->inTransaction()) {
            $bd->rollBack();
        }
        if ($e->getCode() === '23000') {
            jdError(409, 'CONFLICTO', 'La operación choca con datos existentes');
        }
        throw $e;
    }

    return juradoRespuestaCategoria($categoria, juradoCandidato($jersey, $adminId, $categoria));
}

/** El premio popular solo lo decide el jurado si hay empate en cabeza, y entre los empatados. */
function juradoExigirEmpatadoEnCabeza(int $jerseyId): void
{
    $primeros = jdEnCabeza();
    if (count($primeros) < 2) {
        jdError(400, 'CATEGORIA_NO_VALIDA',
            'El premio popular lo decide la votación. El jurado solo lo elige si hay empate en el primer puesto');
    }
    foreach ($primeros as $p) {
        if ((int) $p['jerseyId'] === $jerseyId) {
            return;
        }
    }
    jdError(400, 'NO_ESTA_EMPATADO', 'Ese jersey no está empatado en el primer puesto del voto popular');
}

/** DELETE /api/jurado/ganadores/{categoria}: deja la categoría sin ganador (también POPULAR). */
function juradoQuitar(string $categoria): void
{
    jdExigirFase('cambiar los ganadores', 'DECISION_JURADO');
    $st = jdBd()->prepare('DELETE FROM ganadores_categoria WHERE categoria = ?');
    $st->execute([$categoria]);
}
