<?php
/*
 * Errores de la API (equivale a ApiException, ErrorRespuesta y ManejadorErrores del Java).
 *
 * El front SIEMPRE recibe el mismo formato, con el código HTTP y el "codigo" del Java:
 *     { "codigo": "YA_HAS_VOTADO", "mensaje": "Ya has votado...", "campos": null }
 * "campos" solo se rellena en los errores de validación: { "email": "no es un email válido" }.
 *
 * Uso, desde cualquier sitio (una ruta, una función, una consulta...):
 *     error(409, 'YA_HAS_VOTADO', 'Ya has votado. Los votos no se pueden cambiar.');
 * error() LANZA una excepción: el código que va detrás ya no se ejecuta, y atenderPeticion()
 * la convierte en la respuesta JSON. Si había una transacción abierta, se deshace sola.
 *
 * No atrapéis ErrorApi con try/catch. Si atrapáis Throwable o Exception para algo vuestro
 * (por ejemplo, un correo que falla), dejad pasar ErrorApi:  catch (ErrorApi $e) { throw $e; }
 */

declare(strict_types=1);

final class ErrorApi extends RuntimeException
{
    public function __construct(
        public readonly int $estado,
        public readonly string $codigo,
        string $mensaje,
        public readonly ?array $campos = null,
    ) {
        parent::__construct($mensaje);
    }
}

/** Termina la petición con este error. Mismo estado HTTP y mismo "codigo" que el Java. */
function error(int $estado, string $codigo, string $mensaje, ?array $campos = null): never
{
    throw new ErrorApi($estado, $codigo, $mensaje, $campos);
}

// ----- Los errores generales de ManejadorErrores.java, con su texto exacto -----

/** El cuerpo no es un JSON válido (o no es un objeto { ... }). */
function jsonInvalido(): never
{
    error(400, 'JSON_INVALIDO', 'El cuerpo de la petición no es un JSON válido');
}

/**
 * Falla la validación de algún campo (lo que en Java hacen @NotBlank, @Email, @Size...).
 * $campos: nombre del campo => mensaje. Como en el Java, un solo mensaje por campo:
 *     datosInvalidos(['email' => 'no es un email válido', 'nombre' => 'no debe estar vacío']);
 */
function datosInvalidos(array $campos): never
{
    error(400, 'DATOS_INVALIDOS', 'Revisa los datos enviados', $campos);
}

/** Un parámetro de la URL con un valor que no vale, p. ej. /api/admin/jerseys/abc */
function parametroInvalido(string $nombre): never
{
    error(400, 'PARAMETRO_INVALIDO', "El valor de '$nombre' no es válido");
}

/** Falta un archivo obligatorio en una subida (multipart). */
function faltaArchivo(string $nombre): never
{
    error(400, 'FALTA_ARCHIVO', "Falta el archivo '$nombre'");
}

/** Una foto de más de 10 MB, o una subida de más de 21 MB (lo comprueba atenderPeticion()). */
function archivoDemasiadoGrande(): never
{
    error(413, 'ARCHIVO_DEMASIADO_GRANDE', 'La foto no puede pasar de 10 MB');
}

/**
 * Convierte cualquier excepción en [estado HTTP, cuerpo del error]. Lo usa atenderPeticion().
 *  - ErrorApi                        → el estado y el código que se pidieron
 *  - la BD rechaza por una restricción (UNIQUE, clave ajena, CHECK) → 409 CONFLICTO
 *    (suele ser un doble clic: dos peticiones iguales a la vez)
 *  - cualquier otra                  → 500 ERROR_INTERNO, sin detalles para el cliente;
 *                                      el detalle completo va al log del servidor
 */
function respuestaDeError(Throwable $e, string $metodo, string $ruta): array
{
    if ($e instanceof ErrorApi) {
        return [$e->estado, ['codigo' => $e->codigo, 'mensaje' => $e->getMessage(), 'campos' => $e->campos]];
    }
    if (esViolacionDeRestriccion($e)) {
        error_log("[$metodo $ruta] Restricción de la BD violada: " . $e->getMessage());
        return [409, ['codigo' => 'CONFLICTO', 'mensaje' => 'La operación choca con datos existentes', 'campos' => null]];
    }
    error_log("[$metodo $ruta] Error inesperado: " . $e);
    return [500, ['codigo' => 'ERROR_INTERNO', 'mensaje' => 'Ha ocurrido un error inesperado', 'campos' => null]];
}

/**
 * ¿La BD ha rechazado la operación por una restricción? (la DataIntegrityViolationException del Java)
 *  - SQLSTATE 23000: UNIQUE, clave ajena o NOT NULL.
 *  - Error 3819 de MySQL: un CHECK incumplido. MySQL no le da el SQLSTATE 23000, sino HY000:
 *    por eso no basta con mirar el SQLSTATE.
 * Sirve para cualquier excepción (si no es de la BD, false). atenderPeticion() responde 409 CONFLICTO
 * él solo: solo hace falta llamarla para tratar el caso a mano.
 */
function esViolacionDeRestriccion(Throwable $e): bool
{
    if (!$e instanceof PDOException) {
        return false;
    }
    $info = $e->errorInfo ?? [];
    return ($info[0] ?? (string) $e->getCode()) === '23000' || ($info[1] ?? null) === 3819;
}
