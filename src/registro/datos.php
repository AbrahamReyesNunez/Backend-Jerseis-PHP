<?php
declare(strict_types=1);

namespace Registro;

/*
 * Lee y valida el cuerpo JSON de las rutas, como hacen en el Java las anotaciones de
 * auth/dto/AuthDtos.java (RegistroRequest y ReenviarRequest) con @Valid.
 *
 * Igual que la parte 10:
 *   - Un campo con un tipo que no toca (un número en "email", un texto en "mayorDe18") → 400 JSON_INVALIDO.
 *   - Los mensajes sin texto propio en el Java son los de Hibernate Validator en español
 *     ("no debe estar vacío", "el tamaño debe estar entre 0 y 254"...).
 *   - Los largos se cuentan como Java (UTF-16).
 * Si un campo incumple dos reglas, el Java da una cualquiera; aquí, la primera de la lista.
 */

/** Decisión del equipo (parte 3): como mucho 32 caracteres. El Java permite 72. */
const MAX_PASSWORD = 32;
const MIN_PASSWORD = 8;

/** Valida el cuerpo de POST /api/auth/registro. Devuelve los datos ya comprobados. */
function leerRegistro(array $cuerpo): array
{
    // Primero los tipos (en el Java falla al leer el JSON, antes de validar nada)
    $email = texto($cuerpo, 'email');
    $nombre = texto($cuerpo, 'nombre');
    $password = texto($cuerpo, 'password');
    $aceptaPrivacidad = casilla($cuerpo, 'aceptaPrivacidad');
    $aceptaConsentimiento = casilla($cuerpo, 'aceptaConsentimiento');
    $mayorDe18 = casilla($cuerpo, 'mayorDe18');
    $captchaToken = texto($cuerpo, 'captchaToken');

    $campos = [];
    if (enBlanco($email)) {
        $campos['email'] = 'El email es obligatorio';
    } elseif (!esEmailValido($email)) {
        $campos['email'] = 'No es un email válido';
    } elseif (largoJava($email) > 254) {
        $campos['email'] = 'el tamaño debe estar entre 0 y 254';
    }

    if (enBlanco($nombre)) {
        $campos['nombre'] = 'El nombre es obligatorio';
    } elseif (largoJava($nombre) < 2 || largoJava($nombre) > 60) {
        $campos['nombre'] = 'El nombre debe tener entre 2 y 60 caracteres';
    }

    if (enBlanco($password)) {
        $campos['password'] = 'La contraseña es obligatoria';
    } elseif (largoJava($password) < MIN_PASSWORD || largoJava($password) > MAX_PASSWORD) {
        $campos['password'] = 'La contraseña debe tener entre ' . MIN_PASSWORD . ' y ' . MAX_PASSWORD . ' caracteres';
    }

    // El backend comprueba las casillas: no basta con que el front las exija
    if (!$aceptaPrivacidad) {
        $campos['aceptaPrivacidad'] = 'Debes aceptar la política de privacidad';
    }
    if (!$aceptaConsentimiento) {
        $campos['aceptaConsentimiento'] = 'Debes dar tu consentimiento';
    }
    if (!$mayorDe18) {
        $campos['mayorDe18'] = 'Debes tener 18 años o más para participar';
    }

    // No es obligatorio: si falta, lo dice verificarCaptcha() (parte 11), que en desarrollo puede estar apagado
    if ($captchaToken !== null && largoJava($captchaToken) > 2048) {
        $campos['captchaToken'] = 'el tamaño debe estar entre 0 y 2048';
    }

    if ($campos !== []) {
        datosInvalidos($campos);
    }
    return [
        'email' => $email,
        'nombre' => $nombre,
        'password' => $password,
        'captchaToken' => $captchaToken,
    ];
}

/** Valida el cuerpo de POST /api/auth/reenviar-verificacion y devuelve el email. */
function leerReenvio(array $cuerpo): string
{
    $email = texto($cuerpo, 'email');
    if (enBlanco($email)) {
        datosInvalidos(['email' => 'no debe estar vacío']);
    }
    if (!esEmailValido($email)) {
        datosInvalidos(['email' => 'debe ser una dirección de correo electrónico con formato correcto']);
    }
    return $email;
}

/** Un campo de texto: null si no viene o viene a null; JSON_INVALIDO si es de otro tipo. */
function texto(array $cuerpo, string $campo): ?string
{
    $valor = $cuerpo[$campo] ?? null;
    if ($valor !== null && !is_string($valor)) {
        jsonInvalido();
    }
    return $valor;
}

/** Una casilla (boolean de Java): si no viene o viene a null, vale false; JSON_INVALIDO si no es true/false. */
function casilla(array $cuerpo, string $campo): bool
{
    $valor = $cuerpo[$campo] ?? null;
    if ($valor === null) {
        return false;
    }
    if (!is_bool($valor)) {
        jsonInvalido();
    }
    return $valor;
}

/** @NotBlank de Java: null, vacío o solo espacios. */
function enBlanco(?string $valor): bool
{
    return $valor === null || recortar($valor) === '';
}

function datosInvalidos(array $campos): never
{
    error(400, 'DATOS_INVALIDOS', 'Revisa los datos enviados', $campos);
}

function jsonInvalido(): never
{
    error(400, 'JSON_INVALIDO', 'El cuerpo de la petición no es un JSON válido');
}
