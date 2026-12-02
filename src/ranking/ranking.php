<?php
declare(strict_types=1);

namespace Ranking;

use PDO;

// Traducción de ranking/RankingService.java: calcular(), ganadorPopular() y enCabeza()

/**
 * Ranking del voto popular: suma de puntos de los votos válidos (no anulados) de cada jersey
 * APROBADO, también los que tienen 0 votos. Orden: más puntos; luego más votos de cada
 * puntuación, de la más alta a la más baja; y a igualdad, el jersey con id menor.
 */
function calcularRanking(PDO $bd): array
{
    // Votos válidos de cada jersey aprobado: [jerseyId => [puntos, puntos, ...]]
    $votosPorJersey = [];
    $votos = $bd->query("SELECT v.jersey_id, v.puntos
                         FROM votos v JOIN jerseys j ON j.id = v.jersey_id
                         WHERE v.anulado = FALSE AND j.estado = 'APROBADO'");
    foreach ($votos->fetchAll(PDO::FETCH_ASSOC) as $v) {
        $votosPorJersey[(int) $v['jersey_id']][] = (int) $v['puntos'];
    }

    // Partimos de TODOS los jerseys aprobados, para que salgan también los que tienen 0 votos
    $jerseys = $bd->query("SELECT j.id, j.imagen_nombre, j.imagen_trasera_nombre, u.nombre AS autor
                           FROM jerseys j JOIN usuarios u ON u.id = j.usuario_id
                           WHERE j.estado = 'APROBADO'");
    $filas = [];
    foreach ($jerseys->fetchAll(PDO::FETCH_ASSOC) as $j) {
        $puntos = $votosPorJersey[(int) $j['id']] ?? [];
        $desglose = [];
        for ($p = MAX_VOTOS; $p >= 1; $p--) {
            $desglose[$p] = count(array_filter($puntos, fn(int $x) => $x === $p));
        }
        $filas[] = [
            'jersey' => $j,
            'puntos' => array_sum($puntos),
            'numeroVotos' => count($puntos),
            'desglose' => $desglose,
        ];
    }

    usort($filas, function (array $a, array $b): int {
        if ($a['puntos'] !== $b['puntos']) {
            return $b['puntos'] <=> $a['puntos'];
        }
        for ($p = MAX_VOTOS; $p >= 1; $p--) {
            if ($a['desglose'][$p] !== $b['desglose'][$p]) {
                return $b['desglose'][$p] <=> $a['desglose'][$p];
            }
        }
        return (int) $a['jersey']['id'] <=> (int) $b['jersey']['id'];
    });

    $ranking = [];
    foreach ($filas as $i => $f) {
        // Objeto, no array: con claves 1..N json_encode sacaría una lista [n] en vez de {"1": n}
        $votosPorPuntuacion = new \stdClass();
        for ($p = 1; $p <= MAX_VOTOS; $p++) {
            $votosPorPuntuacion->{(string) $p} = $f['desglose'][$p];
        }
        $j = $f['jersey'];
        $ranking[] = [
            'posicion' => $i + 1,
            'jerseyId' => (int) $j['id'],
            'imagenUrl' => urlImagen($j['imagen_nombre']),
            'imagenTraseraUrl' => $j['imagen_trasera_nombre'] === null ? null : urlImagen($j['imagen_trasera_nombre']),
            'autor' => $j['autor'],
            'puntos' => $f['puntos'],
            'numeroVotos' => $f['numeroVotos'],
            'votosPorPuntuacion' => $votosPorPuntuacion,
        ];
    }
    return $ranking;
}

/**
 * Los jerseys que comparten el primer puesto (con al menos un voto).
 * [] = nadie tiene votos; uno = ganador claro; dos o más = empate que decide el jurado.
 * Para la parte 15.
 */
function enCabeza(PDO $bd): array
{
    $ranking = calcularRanking($bd);
    if ($ranking === [] || $ranking[0]['puntos'] === 0) {
        return [];
    }
    $maximo = $ranking[0]['puntos'];
    return array_values(array_filter($ranking, fn(array $p) => $p['puntos'] === $maximo));
}

/**
 * El ganador del voto popular (una posición del ranking), o null si nadie ha recibido ningún voto.
 * Si hay EMPATE en el primer puesto, es el que el admin haya marcado como POPULAR en
 * ganadores_categoria (y solo si está entre los empatados); mientras no lo marque, null.
 * Para la parte 15.
 */
function ganadorPopular(PDO $bd): ?array
{
    $primeros = enCabeza($bd);
    if (count($primeros) <= 1) {
        return $primeros[0] ?? null;
    }
    $consulta = $bd->prepare('SELECT jersey_id FROM ganadores_categoria WHERE categoria = :categoria');
    $consulta->execute(['categoria' => 'POPULAR']);
    $elegido = $consulta->fetchColumn();
    if ($elegido === false) {
        return null;
    }
    foreach ($primeros as $p) {
        if ($p['jerseyId'] === (int) $elegido) {
            return $p;
        }
    }
    return null;
}
