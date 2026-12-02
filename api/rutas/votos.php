<?php
declare(strict_types=1);

/**
 * PARTE 12 · Rutas de votos y de borrar la cuenta (VotoController y CuentaController.borrar).
 * Todas piden sesión: usuarioActual() responde 401 si no la hay.
 *
 * POST /api/cuenta/borrar va aquí y no en api/rutas/cuenta.php para no pisar el archivo de la
 * parte 4 (cambiar-password).
 */

require_once __DIR__ . '/../../src/votos/votos.php';
require_once __DIR__ . '/../../src/votos/borrar-cuenta.php';

// Voto popular: {"votos":[{"jerseyId":12,"puntos":1}]} → 201 con la lista de votos guardados
ruta('POST', '/api/votos', function (): void {
    require_once __DIR__ . '/../../src/votos/provisional.php';
    $yo = usuarioActual();
    $items = votosValidarPeticion(leerJson());
    responder(votosVotar((int) $yo['id'], $items, datosCliente()), 201);
});

// {"puntos":[1]} si aún le queda voto; {"puntos":[]} si ya ha votado, es el admin o no es la votación
ruta('GET', '/api/votos/pendientes', function (): void {
    require_once __DIR__ . '/../../src/votos/provisional.php';
    $yo = usuarioActual();
    responder(['puntos' => votosPendientes((int) $yo['id'])]);
});

// Los votos que has dado tú, también los anulados (anulado = true: ya no cuenta)
ruta('GET', '/api/votos/mios', function (): void {
    require_once __DIR__ . '/../../src/votos/provisional.php';
    $yo = usuarioActual();
    responder(votosMisVotos((int) $yo['id']));
});

// Borrar la cuenta: {"password":"..."} → 200 {"mensaje": "..."}
ruta('POST', '/api/cuenta/borrar', function (): void {
    require_once __DIR__ . '/../../src/votos/provisional.php';
    $yo = usuarioActual();
    $datos = leerJson();
    $password = $datos['password'] ?? null;
    if (!is_string($password) && $password !== null && !is_scalar($password)) {
        error(400, 'JSON_INVALIDO', 'El cuerpo de la petición no es un JSON válido');
    }
    $password = $password === null ? null : (string) $password;
    if ($password === null || trim($password) === '') {
        error(400, 'DATOS_INVALIDOS', 'Revisa los datos enviados',
            ['password' => 'Escribe tu contraseña para confirmar']);
    }
    // Mismo límite que el login: también aquí se podrían probar contraseñas
    limitarPeticiones('LOGIN', datosCliente()['ip']);
    borrarCuenta((int) $yo['id'], $password);
    responder(['mensaje' => 'Tu cuenta y tus datos se han borrado. ¡Gracias por participar!']);
});

/**
 * Las validaciones de VotoDtos (VotarRequest y VotoItem). Como en el Java, se juntan todos los
 * campos con error y cada campo lleva solo su primer mensaje. Devuelve los items limpios.
 */
function votosValidarPeticion(array $datos): array
{
    $votos = $datos['votos'] ?? null;
    if ($votos !== null && (!is_array($votos) || !array_is_list($votos))) {
        error(400, 'JSON_INVALIDO', 'El cuerpo de la petición no es un JSON válido');
    }
    if ($votos === null || count($votos) === 0) {
        error(400, 'DATOS_INVALIDOS', 'Revisa los datos enviados', ['votos' => 'Debes enviar tus votos']);
    }

    $campos = [];
    $items = [];
    foreach ($votos as $i => $voto) {
        if (!is_array($voto) || array_is_list($voto) && count($voto) > 0) {
            error(400, 'JSON_INVALIDO', 'El cuerpo de la petición no es un JSON válido');
        }
        $jerseyId = votosEntero($voto['jerseyId'] ?? null);
        $puntos = votosEntero($voto['puntos'] ?? null);
        if ($jerseyId === null) {
            $campos["votos[$i].jerseyId"] ??= 'no debe ser nulo';
        }
        if ($puntos === null) {
            $campos["votos[$i].puntos"] ??= 'no debe ser nulo';
        } elseif ($puntos < 1) {
            $campos["votos[$i].puntos"] ??= 'debe ser mayor que o igual a 1';
        } elseif ($puntos > VOTOS_MAX) {
            $campos["votos[$i].puntos"] ??= 'debe ser menor que o igual a ' . VOTOS_MAX;
        }
        $items[] = ['jerseyId' => $jerseyId, 'puntos' => $puntos];
    }
    if ($campos) {
        error(400, 'DATOS_INVALIDOS', 'Revisa los datos enviados', $campos);
    }
    return $items;
}

/** Un número entero del JSON (como Jackson, acepta también "12"). null si no viene; JSON_INVALIDO si no es un número. */
function votosEntero(mixed $valor): ?int
{
    if ($valor === null) {
        return null;
    }
    if (is_int($valor)) {
        return $valor;
    }
    if (is_string($valor) && preg_match('/^-?\d{1,18}$/', $valor)) {
        return (int) $valor;
    }
    error(400, 'JSON_INVALIDO', 'El cuerpo de la petición no es un JSON válido');
}
