<?php
/*
 * Fechas. Regla del equipo: en la BD y en el JSON, SIEMPRE en UTC.
 * (Solo los textos de los correos se escriben con la hora de España: eso es de la parte 6.)
 */

declare(strict_types=1);

/** Ahora mismo, en UTC. */
function ahora(): DateTimeImmutable
{
    return new DateTimeImmutable('now', new DateTimeZone('UTC'));
}

/**
 * Una fecha de la BD (DATETIME en UTC, "2026-12-10 11:00:00") en el formato del JSON:
 * "2026-12-10T11:00:00Z". null → null.
 */
function fechaIso(?string $fechaUtc): ?string
{
    if ($fechaUtc === null) {
        return null;
    }
    return (new DateTimeImmutable($fechaUtc, new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
}

/** Una fecha para guardarla en la BD: "2026-12-10 11:00:00", pasada a UTC. */
function fechaBd(DateTimeInterface $fecha): string
{
    return DateTimeImmutable::createFromInterface($fecha)
        ->setTimezone(new DateTimeZone('UTC'))
        ->format('Y-m-d H:i:s');
}
