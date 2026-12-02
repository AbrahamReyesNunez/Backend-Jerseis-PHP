<?php
declare(strict_types=1);

namespace Fase;

use PDO;

// Traducción de JerseyService.listarParaVotar() (GET /api/jerseys, la galería)

/** Desde que empieza la votación hasta el final se pueden ver los jerseys (después, como galería). */
const FASES_GALERIA = ['VOTACION', 'DECISION_JURADO', 'ESPERA_RESULTADOS', 'RESULTADOS'];

/**
 * Los jerseys del concurso (solo los APROBADO), anónimos: número y fotos, nunca el autor.
 * Con sesión, esPropio marca los del usuario. Sin sesión ($usuarioId null), esPropio siempre es false.
 *
 * El orden se baraja con una semilla por usuario: cada persona ve siempre el mismo orden, pero distinto
 * al de los demás, para que ningún jersey salga beneficiado por aparecer siempre el primero.
 * Sin sesión, orden al azar en cada petición.
 */
function listarParaVotar(PDO $bd, ?int $usuarioId): array
{
    require_once __DIR__ . '/provisional.php'; // PROVISIONAL: urlImagen() hasta que esté la parte 8
    \exigirFase('ver los jerseys a votar', ...FASES_GALERIA);

    $consulta = $bd->prepare("SELECT id, usuario_id, imagen_nombre, imagen_trasera_nombre
                              FROM jerseys
                              WHERE estado = 'APROBADO'
                              ORDER BY fecha_subida ASC, id ASC");
    $consulta->execute();
    $lista = array_map(fn(array $j): array => [
        'id' => (int) $j['id'],
        'imagenUrl' => \urlImagen($j['imagen_nombre']),
        'imagenTraseraUrl' => $j['imagen_trasera_nombre'] === null ? null : \urlImagen($j['imagen_trasera_nombre']),
        'esPropio' => $usuarioId !== null && (int) $j['usuario_id'] === $usuarioId,
    ], $consulta->fetchAll(PDO::FETCH_ASSOC));

    return barajar($lista, new AzarJava($usuarioId ?? random_int(0, PHP_INT_MAX)));
}

/** Collections.shuffle(lista, azar) de Java, paso a paso: con la misma semilla, el mismo orden. */
function barajar(array $lista, AzarJava $azar): array
{
    $lista = array_values($lista);
    for ($i = count($lista); $i > 1; $i--) {
        $j = $azar->enteroMenorQue($i);
        [$lista[$i - 1], $lista[$j]] = [$lista[$j], $lista[$i - 1]];
    }
    return $lista;
}

/**
 * java.util.Random copiado bit a bit: con la misma semilla da los mismos números que el Java,
 * así que la galería sale en el mismo orden que daba el backend Java. Funciona en cualquier PHP 8.
 *
 * La semilla es un número de 48 bits. Al multiplicarla por 0x5DEECE66D se pasaría de 64 bits
 * (y PHP lo convertiría en float, perdiendo cifras), así que se multiplica por trozos de 24 bits.
 */
final class AzarJava
{
    private const MULTIPLICADOR = 0x5DEECE66D;
    private const MULTIPLICADOR_ALTO = 0x5DE;     // MULTIPLICADOR = 0x5DE * 2^24 + 0xECE66D
    private const MULTIPLICADOR_BAJO = 0xECE66D;
    private const SUMANDO = 0xB;
    private const MASCARA_24 = 0xFFFFFF;
    private const MASCARA_48 = 0xFFFFFFFFFFFF;

    private int $semilla;

    /** new Random(semilla) */
    public function __construct(int $semilla)
    {
        $this->semilla = ($semilla ^ self::MULTIPLICADOR) & self::MASCARA_48;
    }

    /** Random.nextInt(limite): un entero de 0 a limite - 1 (limite > 0). */
    public function enteroMenorQue(int $limite): int
    {
        $r = $this->siguiente31();
        $m = $limite - 1;
        if (($limite & $m) === 0) { // potencia de 2
            return ($limite * $r) >> 31;
        }
        // En Java, "u - r + m < 0" es un desbordamiento de int: aquí, pasarse de 2^31 - 1
        $u = $r;
        while ($u - ($r = $u % $limite) + $m > 0x7FFFFFFF) {
            $u = $this->siguiente31();
        }
        return $r;
    }

    /** Random.next(31): semilla = (semilla * MULTIPLICADOR + SUMANDO) mod 2^48, y sus 31 bits altos. */
    private function siguiente31(): int
    {
        $bajo = $this->semilla & self::MASCARA_24;
        $alto = $this->semilla >> 24;
        $medio = ($alto * self::MULTIPLICADOR_BAJO + $bajo * self::MULTIPLICADOR_ALTO) & self::MASCARA_24;
        $this->semilla = (($medio << 24) + $bajo * self::MULTIPLICADOR_BAJO + self::SUMANDO) & self::MASCARA_48;
        return $this->semilla >> 17;
    }
}
