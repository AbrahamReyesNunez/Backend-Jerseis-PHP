<?php
declare(strict_types=1);

namespace Ranking;

use PDO;

/*
 * Traducción de admin/PanelSospechososService.java y admin/AnalizadorSospechosos.java.
 *
 * Busca SEÑALES de trampa en los registros y los votos. No acusa a nadie: el admin revisa
 * cada caso y decide (bloquear la cuenta, anular votos...).
 * En el instituto todos salen a Internet con la MISMA IP: que muchas cuentas compartan IP es
 * normal; lo raro es que además coincidan en tiempo o en sus votos.
 *
 * analizarSospechosos() solo hace cálculos con listas (no toca la BD), así se puede probar con
 * datos inventados: ver pruebas/ranking/sospechosos.php.
 */

/** Ventana de tiempo para detectar ráfagas: 10 minutos (en microsegundos). */
const VENTANA_MINUTOS = 10;
const VENTANA_MICROS = VENTANA_MINUTOS * 60 * 1_000_000;
/** Cuántas cuentas dentro de la ventana cuentan como ráfaga. */
const MIN_RAFAGA = 3;
/** Mínimo de cuentas que dan la máxima puntuación al mismo jersey... */
const MIN_MISMO_FAVORITO = 3;
/** ...y qué porcentaje de los votantes de esa IP tienen que ser. */
const PORCENTAJE_MISMO_FAVORITO = 60;
/** Con un voto por persona ninguna papeleta llega a 3 votos: esta señal no salta (igual que en el Java). */
const MIN_VOTOS_PAPELETA = 3;

/** GET /api/admin/sospechosos: carga de la BD todas las cuentas y los votos válidos y los analiza. */
function panelSospechosos(PDO $bd): array
{
    $cuentas = array_map(fn(array $u) => [
        'id' => (int) $u['id'],
        'email' => $u['email'],
        'nombre' => $u['nombre'],
        'fechaRegistro' => $u['fecha_registro'],
        'verificado' => (bool) $u['verificado'],
        'activo' => (bool) $u['activo'],
        'ipRegistroHash' => $u['ip_registro_hash'],
    ], $bd->query('SELECT id, email, nombre, fecha_registro, verificado, activo, ip_registro_hash
                   FROM usuarios ORDER BY id')->fetchAll(PDO::FETCH_ASSOC));

    // Los votos ya anulados no cuentan: el admin ya se ocupó de ellos
    $votos = array_map(fn(array $v) => [
        'usuarioId' => (int) $v['usuario_id'],
        'jerseyId' => (int) $v['jersey_id'],
        'puntos' => (int) $v['puntos'],
        'fecha' => $v['fecha'],
        'ipHash' => $v['ip_hash'],
    ], $bd->query('SELECT v.usuario_id, v.jersey_id, v.puntos, v.fecha, v.ip_hash
                   FROM votos v
                   JOIN usuarios u ON u.id = v.usuario_id
                   JOIN jerseys j ON j.id = v.jersey_id
                   WHERE v.anulado = FALSE
                   ORDER BY v.fecha DESC, v.id DESC')->fetchAll(PDO::FETCH_ASSOC));

    return analizarSospechosos($cuentas, $votos);
}

/**
 * $cuentas: [['id', 'email', 'nombre', 'fechaRegistro', 'verificado', 'activo', 'ipRegistroHash'], ...]
 * $votos (solo los no anulados): [['usuarioId', 'jerseyId', 'puntos', 'fecha', 'ipHash'], ...]
 * Las fechas, como vienen de la BD (UTC).
 */
function analizarSospechosos(array $cuentas, array $votos): array
{
    $cuentaPorId = [];
    foreach ($cuentas as $c) {
        $cuentaPorId[$c['id']] = $c;
    }
    $votosPorUsuario = [];
    foreach ($votos as $v) {
        $votosPorUsuario[$v['usuarioId']][] = $v;
    }

    return [
        'grupos' => gruposPorIp($cuentas, $votos, $cuentaPorId, $votosPorUsuario),
        'papeletasIdenticas' => papeletasIdenticas($cuentaPorId, $votosPorUsuario),
    ];
}

// ===================== Grupos por IP =====================

function gruposPorIp(array $cuentas, array $votos, array $cuentaPorId, array $votosPorUsuario): array
{
    // Para cada IP: quién se registró desde ella y quién votó desde ella (y cuándo).
    // La clave lleva un prefijo para que PHP no convierta en número un hash que sea solo dígitos.
    $registrosPorIp = [];
    foreach ($cuentas as $c) {
        if ($c['ipRegistroHash'] !== null) {
            $registrosPorIp['ip:' . $c['ipRegistroHash']][] = $c;
        }
    }
    $votosPorIp = [];
    foreach ($votos as $v) {
        if ($v['ipHash'] !== null) {
            $votosPorIp['ip:' . $v['ipHash']][$v['usuarioId']][] = $v;
        }
    }

    $ips = array_unique(array_merge(array_keys($registrosPorIp), array_keys($votosPorIp)));
    sort($ips, SORT_STRING);

    $grupos = [];
    foreach ($ips as $clave) {
        $registrados = $registrosPorIp[$clave] ?? [];
        $votantes = $votosPorIp[$clave] ?? [];

        $idsDelGrupo = array_keys($votantes);
        foreach ($registrados as $c) {
            $idsDelGrupo[] = $c['id'];
        }
        $idsDelGrupo = array_unique($idsDelGrupo);
        sort($idsDelGrupo, SORT_NUMERIC);
        if (count($idsDelGrupo) < 2) {
            continue; // una sola cuenta por IP: nada que comparar
        }

        $senales = [];
        $explicaciones = [];

        $rafagaRegistros = maximoEnVentana(array_map(fn(array $c) => $c['fechaRegistro'], $registrados));
        if ($rafagaRegistros >= MIN_RAFAGA) {
            $senales[] = 'RAFAGA_REGISTROS';
            $explicaciones[] = $rafagaRegistros . ' cuentas registradas desde esta IP en menos de '
                . VENTANA_MINUTOS . ' minutos';
        }

        // Cada usuario vota todo de golpe: nos quedamos con el momento de su primer voto
        $momentosDeVoto = array_map(fn(array $vs) => primeraFecha($vs), array_values($votantes));
        $rafagaVotos = maximoEnVentana($momentosDeVoto);
        if ($rafagaVotos >= MIN_RAFAGA) {
            $senales[] = 'RAFAGA_VOTOS';
            $explicaciones[] = $rafagaVotos . ' cuentas votaron desde esta IP en menos de '
                . VENTANA_MINUTOS . ' minutos';
        }

        $favorito = mismoFavorito($votantes);
        if ($favorito !== null) {
            $senales[] = 'MISMO_FAVORITO';
            $explicaciones[] = $favorito;
        }

        if ($senales !== []) {
            $resumen = [];
            foreach ($idsDelGrupo as $id) {
                if (isset($cuentaPorId[$id])) {
                    $resumen[] = resumenCuenta($cuentaPorId[$id], $votosPorUsuario);
                }
            }
            $grupos[] = [
                'ipHash' => substr($clave, 3),
                'numCuentas' => count($resumen),
                'senales' => $senales,
                'explicaciones' => $explicaciones,
                'cuentas' => $resumen,
            ];
        }
    }

    // Primero los que tienen más señales; a igualdad, los que tienen más cuentas (usort es estable)
    usort($grupos, fn(array $a, array $b) => [count($b['senales']), $b['numCuentas']]
        <=> [count($a['senales']), $a['numCuentas']]);
    return $grupos;
}

/** ¿Muchas de las cuentas que votaron desde esta IP dieron la máxima puntuación al mismo jersey? */
function mismoFavorito(array $votantes): ?string
{
    $porJersey = [];
    foreach ($votantes as $votosDeUno) {
        foreach ($votosDeUno as $v) {
            if ($v['puntos'] === MAX_VOTOS) {
                $porJersey[$v['jerseyId']] = ($porJersey[$v['jerseyId']] ?? 0) + 1;
            }
        }
    }
    if ($porJersey === []) {
        return null;
    }
    ksort($porJersey); // a igualdad de votos, el jersey con id menor
    $maximo = max($porJersey);
    $jersey = array_search($maximo, $porJersey, true);
    $numVotantes = count($votantes);
    if ($maximo < MIN_MISMO_FAVORITO || $maximo * 100 < PORCENTAJE_MISMO_FAVORITO * $numVotantes) {
        return null;
    }
    return "$maximo de las $numVotantes cuentas que votaron desde esta IP eligieron el jersey #$jersey";
}

/** El mayor número de instantes que caben a la vez dentro de la VENTANA ("ventana deslizante"). */
function maximoEnVentana(array $fechas): int
{
    $instantes = array_map(micros(...), $fechas);
    sort($instantes, SORT_NUMERIC);
    $maximo = 0;
    $inicio = 0;
    for ($fin = 0; $fin < count($instantes); $fin++) {
        while ($instantes[$fin] - $instantes[$inicio] > VENTANA_MICROS) {
            $inicio++;
        }
        $maximo = max($maximo, $fin - $inicio + 1);
    }
    return $maximo;
}

// ===================== Papeletas idénticas =====================

function papeletasIdenticas(array $cuentaPorId, array $votosPorUsuario): array
{
    // Clave = la papeleta escrita como texto, p. ej. "12:3,3:2,7:1" → cuentas que la han usado
    $usuarios = array_keys($votosPorUsuario);
    sort($usuarios, SORT_NUMERIC);
    $cuentasPorPapeleta = [];
    foreach ($usuarios as $usuarioId) {
        if (count($votosPorUsuario[$usuarioId]) >= MIN_VOTOS_PAPELETA) {
            $clave = implode(',', array_map(
                fn(array $v) => $v['jerseyId'] . ':' . $v['puntos'],
                papeleta($votosPorUsuario[$usuarioId])
            ));
            $cuentasPorPapeleta['p:' . $clave][] = $usuarioId;
        }
    }

    $resultado = [];
    foreach ($cuentasPorPapeleta as $ids) {
        if (count($ids) < 2) {
            continue;
        }
        $cuentas = [];
        foreach ($ids as $id) {
            if (isset($cuentaPorId[$id])) {
                $cuentas[] = resumenCuenta($cuentaPorId[$id], $votosPorUsuario);
            }
        }
        $resultado[] = ['papeleta' => papeleta($votosPorUsuario[$ids[0]]), 'cuentas' => $cuentas];
    }
    usort($resultado, fn(array $a, array $b) => count($b['cuentas']) <=> count($a['cuentas']));
    return $resultado;
}

/** Los votos de una papeleta como [{jerseyId, puntos}], de más a menos puntos. */
function papeleta(array $votos): array
{
    usort($votos, fn(array $a, array $b) => $b['puntos'] <=> $a['puntos']);
    return array_map(fn(array $v) => ['jerseyId' => $v['jerseyId'], 'puntos' => $v['puntos']], $votos);
}

// ===================== Ayudantes =====================

/** fechaVoto es null si la cuenta todavía no ha votado. */
function resumenCuenta(array $c, array $votosPorUsuario): array
{
    $votos = $votosPorUsuario[$c['id']] ?? [];
    return [
        'id' => $c['id'],
        'email' => $c['email'],
        'nombre' => $c['nombre'],
        'fechaRegistro' => fechaIso($c['fechaRegistro']),
        'verificado' => $c['verificado'],
        'activo' => $c['activo'],
        'fechaVoto' => $votos === [] ? null : fechaIso(primeraFecha($votos)),
    ];
}

/** La fecha más antigua de una lista de votos (tal cual viene de la BD). */
function primeraFecha(array $votos): string
{
    $primera = null;
    foreach ($votos as $v) {
        if ($primera === null || micros($v['fecha']) < micros($primera)) {
            $primera = $v['fecha'];
        }
    }
    return $primera;
}

/** Fecha en UTC → microsegundos desde 1970, para comparar sin perder precisión. */
function micros(string $fecha): int
{
    $d = new \DateTimeImmutable($fecha, new \DateTimeZone('UTC'));
    return (int) $d->format('U') * 1_000_000 + (int) $d->format('u');
}
