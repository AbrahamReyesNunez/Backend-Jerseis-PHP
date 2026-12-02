<?php
/*
 * Lo que el núcleo recuerda mientras atiende UNA petición (en PHP cada petición empieza de cero).
 * Es interno del núcleo: desde vuestras partes usad las funciones (responder(), bd(), usuarioActual()...).
 */

declare(strict_types=1);

final class EstadoNucleo
{
    /** Las rutas registradas con ruta(): 'GET /api/votos/{}' => [...] */
    public static array $rutas = [];

    /** La respuesta que se enviará al terminar: ['estado' => int, 'cuerpo' => ?string, 'cabeceras' => array] */
    public static ?array $respuesta = null;

    /** La conexión con la BD, si alguien la ha pedido con bd() */
    public static ?PDO $bd = null;

    /** El cuerpo JSON ya leído, para no leerlo dos veces */
    public static ?array $cuerpoJson = null;

    /** Quién hace la petición (lo rellena usuarioActualOpcional() la primera vez que se pide) */
    public static bool $usuarioBuscado = false;
    public static ?array $usuario = null;

    /** Para no enviar dos respuestas (p. ej. si PHP muere después de enviar la primera) */
    public static bool $respuestaEnviada = false;
}
