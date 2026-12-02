<?php
declare(strict_types=1);

/*
 * Los 4 premios del concurso. Traducido de premio/Categoria.java.
 * El orden importa: es el del enum del Java, y es el orden en el que salen
 * en /api/jurado/categorias y en /api/resultados.
 */
const JURADO_CATEGORIAS = [
    'POPULAR' => [
        'nombre' => 'El favorito del público',
        'descripcion' => 'El mayor número de votos válidos recibidos en la web del concurso',
    ],
    'NAVIDENO' => [
        'nombre' => 'El más navideño',
        'descripcion' => 'Cómo representa la Navidad a través de sus motivos, colores y adornos',
    ],
    'ORIGINAL' => [
        'nombre' => 'El más creativo u original',
        'descripcion' => 'El ingenio de la idea y la forma de crear o personalizar la prenda',
    ],
    'EXTRAVAGANTE' => [
        'nombre' => 'El más extravagante',
        'descripcion' => 'Lo llamativo y atrevido del diseño y la combinación de sus elementos',
    ],
];

/** true para las tres categorías que decide el jurado (todas menos POPULAR). */
function juradoEsDelJurado(string $categoria): bool
{
    return $categoria !== 'POPULAR';
}

function juradoNombreCategoria(string $categoria): string
{
    return JURADO_CATEGORIAS[$categoria]['nombre'];
}

/**
 * Valida el {categoria} de la URL. En el Java lo hace Spring al convertir el texto al enum:
 * tiene que ser el nombre exacto (en mayúsculas); si no, 400 PARAMETRO_INVALIDO.
 * Spring quita los espacios de los lados antes de convertir, por eso el trim.
 */
function juradoCategoriaDeRuta(string $valor): string
{
    $valor = trim($valor);
    if (!array_key_exists($valor, JURADO_CATEGORIAS)) {
        jdError(400, 'PARAMETRO_INVALIDO', "El valor de 'categoria' no es válido");
    }
    return $valor;
}
