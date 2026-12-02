<?php
declare(strict_types=1);

/*
 * Los ganadores de los 4 premios. Traducido de premio/ResultadosService.java.
 * Solo dice QUIÉN ha ganado, nunca los puntos ni los votos (eso solo lo ve el admin en /api/ranking).
 */

/** GET /api/resultados: para todo el mundo, pero solo en la fase RESULTADOS. */
function resultadosPublicos(): array
{
    jdExigirFase('ver los resultados', 'RESULTADOS');
    return resultadosCalcular();
}

/** GET /api/admin/resultados: lo mismo, sin mirar la fase, para revisarlos antes de publicarlos. */
function resultadosCalcular(): array
{
    $premios = [];

    $popular = jdGanadorPopular();
    $premios[] = resultadosPremio('POPULAR', $popular === null ? null : [
        'jerseyId' => (int) $popular['jerseyId'],
        'imagenUrl' => $popular['imagenUrl'],
        'imagenTraseraUrl' => $popular['imagenTraseraUrl'],
        'autor' => $popular['autor'],
    ]);

    $delJurado = juradoGanadoresPorCategoria();
    foreach (array_keys(JURADO_CATEGORIAS) as $c) {
        if (!juradoEsDelJurado($c)) {
            continue;
        }
        $j = $delJurado[$c] ?? null;
        $premios[] = resultadosPremio($c, $j === null ? null : [
            'jerseyId' => (int) $j['id'],
            'imagenUrl' => jdUrlImagen($j['imagen_nombre']),
            'imagenTraseraUrl' => jdUrlImagen($j['imagen_trasera_nombre']),
            'autor' => $j['autor'],
        ]);
    }

    return ['premios' => $premios];
}

/** PremioResponse. ganador = null si el premio quedó desierto. */
function resultadosPremio(string $categoria, ?array $ganador): array
{
    return [
        'categoria' => $categoria,
        'nombre' => JURADO_CATEGORIAS[$categoria]['nombre'],
        'descripcion' => JURADO_CATEGORIAS[$categoria]['descripcion'],
        'ganador' => $ganador,
    ];
}
