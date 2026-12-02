<?php
/**
 * Parte 6 · Los textos de los correos (traducción de las plantillas de correo/CorreoService.java).
 *
 * Aquí solo se PREPARAN los correos, no se envían. Cada función devuelve un mensaje:
 *     ['para' => email, 'asunto' => ..., 'texto' => versión en texto plano, 'html' => versión HTML]
 * Los envía src/correo/envio.php. Los textos son los del Java, letra por letra: no se cambian aquí
 * sin cambiarlos también allí.
 *
 * Todo lo que viene del usuario (nombre, motivo, premio, autor, enlace) se escapa en el HTML con
 * escaparHtmlCorreo(): nadie puede meter HTML en un correo. En el texto plano va tal cual.
 */

declare(strict_types=1);

/**
 * Igual que HtmlUtils.htmlEscape de Spring: escapa < > & " ' y además usa las entidades de HTML 4
 * para las letras con tilde (ñ → &ntilde;). Hace lo mismo que htmlspecialchars() y algo más.
 */
function escaparHtmlCorreo(string $texto): string
{
    return htmlentities($texto, ENT_QUOTES | ENT_HTML401 | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * "13 de diciembre a las 12:00", en hora de España. Recibe la fecha en UTC: un DateTime o el texto
 * de la base de datos ("2026-12-13 11:00:00") o ISO ("2026-12-13T11:00:00Z").
 * Los meses van a mano para no depender de la extensión intl, que el hosting puede no tener.
 */
function fechaCorreo(DateTimeInterface|string $instante): string
{
    $meses = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre',
        'octubre', 'noviembre', 'diciembre'];
    $fecha = is_string($instante)
        ? new DateTimeImmutable($instante, new DateTimeZone('UTC'))
        : DateTimeImmutable::createFromInterface($instante);
    $fecha = $fecha->setTimezone(new DateTimeZone('Europe/Madrid'));
    return $fecha->format('j') . ' de ' . $meses[(int) $fecha->format('n') - 1] . ' a las ' . $fecha->format('H:i');
}

/**
 * Diseño común de los correos. Los estilos van "en línea" (style="...") porque muchos programas de
 * correo ignoran las hojas de estilo. El logo es la imagen incrustada "cid:logo" (ver envio.php).
 * $cuerpoHtml ya viene escapado; $notaFinal es siempre un texto fijo nuestro.
 */
function plantillaCorreo(string $titulo, string $cuerpoHtml, ?string $textoBoton, ?string $enlace,
                         ?string $notaFinal): string
{
    $boton = '';
    if ($enlace !== null) {
        $url = escaparHtmlCorreo($enlace);
        $texto = escaparHtmlCorreo((string) $textoBoton);
        $boton = <<<HTML
            <p style="text-align:center;margin:28px 0">
              <a href="{$url}" style="background:#b3122e;color:#ffffff;text-decoration:none;padding:12px 24px;border-radius:6px;font-weight:bold;display:inline-block">{$texto}</a>
            </p>
            <p style="font-size:13px;color:#666">Si el botón no funciona, copia este enlace en el navegador:<br>
              <a href="{$url}" style="color:#b3122e;word-break:break-all">{$url}</a></p>

            HTML;
    }
    $nota = $notaFinal === null ? '' : '<p style="font-size:13px;color:#666">' . $notaFinal . '</p>';
    $titulo = escaparHtmlCorreo($titulo);

    return <<<HTML
        <!DOCTYPE html>
        <html lang="es">
        <body style="margin:0;padding:0;background:#f4f1ec;font-family:Arial,Helvetica,sans-serif;color:#222">
          <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f1ec;padding:24px 0">
            <tr><td align="center">
              <table role="presentation" width="560" cellpadding="0" cellspacing="0"
                     style="max-width:560px;width:100%;background:#ffffff;border-radius:10px;overflow:hidden">
                <tr><td bgcolor="#ffffff" style="background:#ffffff;padding:20px 28px 16px;color:#0b4a26;font-size:20px;font-weight:bold">
                  <img src="cid:logo" width="504" alt="El hilo que nos une"
                       style="display:block;width:100%;max-width:504px;height:auto;border:0">
                </td></tr>
                <tr><td style="background:#b3122e;height:4px;line-height:4px;font-size:0">&nbsp;</td></tr>
                <tr><td style="padding:28px;font-size:15px;line-height:1.5">
                  <h1 style="font-size:22px;margin:0 0 16px">{$titulo}</h1>
                  {$cuerpoHtml}
                  {$boton}
                  {$nota}
                </td></tr>
                <tr><td style="padding:16px 28px;background:#faf8f5;font-size:12px;color:#888">
                  Concurso de jerséis navideños. Has recibido este correo porque tienes una cuenta en el concurso.
                </td></tr>
              </table>
            </td></tr>
          </table>
        </body>
        </html>

        HTML;
}

/** Un mensaje listo para envio.php. */
function mensajeCorreo(string $para, string $asunto, string $texto, string $html): array
{
    return ['para' => $para, 'asunto' => $asunto, 'texto' => $texto, 'html' => $html];
}

// ===================== Correos a una persona =====================

function mensajeVerificacion(string $para, string $nombre, string $enlace): array
{
    $texto = <<<TXT
        Hola {$nombre}:

        Para activar tu cuenta en el concurso de jerséis navideños «El hilo que nos une»,
        abre este enlace (caduca en 24 horas):

        {$enlace}

        ¡Gracias por apuntarte!

        Si no te has registrado tú, ignora este correo.

        TXT;
    return mensajeCorreo($para, 'Confirma tu cuenta · El hilo que nos une', $texto,
        plantillaCorreo('¡Ya casi estás!',
            '<p>Hola ' . escaparHtmlCorreo($nombre) . ':</p>'
            . '<p>Para activar tu cuenta en el concurso de jerséis navideños '
            . '<strong>«El hilo que nos une»</strong>, pulsa el botón '
            . '(el enlace caduca en 24 horas). ¡Gracias por apuntarte!</p>',
            'Activar mi cuenta', $enlace,
            'Si no te has registrado tú, ignora este correo.'));
}

function mensajeRecuperacionPassword(string $para, string $nombre, string $enlace): array
{
    $texto = <<<TXT
        Hola {$nombre}:

        Alguien (seguramente tú) ha pedido cambiar la contraseña de tu cuenta del concurso
        «El hilo que nos une». Para poner una nueva, abre este enlace (caduca en 1 hora):

        {$enlace}

        Si no lo has pedido tú, ignora este correo: tu contraseña sigue siendo la misma.

        TXT;
    return mensajeCorreo($para, 'Cambia tu contraseña · El hilo que nos une', $texto,
        plantillaCorreo('Cambia tu contraseña',
            '<p>Hola ' . escaparHtmlCorreo($nombre) . ':</p>'
            . '<p>Alguien (seguramente tú) ha pedido cambiar la contraseña de tu cuenta del '
            . 'concurso <strong>«El hilo que nos une»</strong>. Pulsa el botón para poner una '
            . 'nueva (el enlace caduca en 1 hora).</p>',
            'Poner una contraseña nueva', $enlace,
            'Si no lo has pedido tú, ignora este correo: tu contraseña sigue siendo la misma.'));
}

function mensajeJerseyEliminado(string $para, string $nombre, string $motivo, bool $puedeResubir): array
{
    $siguientePaso = $puedeResubir
        ? 'Todavía está abierto el plazo de subida, así que puedes subir otra foto.'
        : 'El plazo de subida ya ha terminado, así que no podrás subir otra foto.';
    $texto = <<<TXT
        Hola {$nombre}:

        Un administrador ha retirado la foto de tu jersey.
        Motivo: {$motivo}

        {$siguientePaso}

        TXT;
    return mensajeCorreo($para, 'Hemos retirado tu jersey del concurso · El hilo que nos une', $texto,
        plantillaCorreo('Hemos retirado tu jersey',
            '<p>Hola ' . escaparHtmlCorreo($nombre) . ':</p>'
            . '<p>Un administrador ha retirado la foto de tu jersey.</p>'
            . '<p><strong>Motivo:</strong> ' . escaparHtmlCorreo($motivo) . '</p>'
            . '<p>' . $siguientePaso . '</p>',
            null, null, null));
}

/** $puntos no sale en el texto: con un voto por persona siempre vale 1 (igual que en el Java). */
function mensajeVotoAnulado(string $para, string $nombre, int $puntos, string $motivo): array
{
    $texto = <<<TXT
        Hola {$nombre}:

        Tu voto ya no cuenta.
        Motivo: {$motivo}

        Mientras dure la votación, puedes volver a votar a otro jersey.

        TXT;
    return mensajeCorreo($para, 'Tu voto ya no cuenta · El hilo que nos une', $texto,
        plantillaCorreo('Tu voto ya no cuenta',
            '<p>Hola ' . escaparHtmlCorreo($nombre) . ':</p>'
            . '<p>Tu voto ya no cuenta.</p>'
            . '<p><strong>Motivo:</strong> ' . escaparHtmlCorreo($motivo) . '</p>'
            . '<p>Mientras dure la votación, <strong>puedes volver a votar a otro '
            . 'jersey</strong>.</p>',
            null, null, null));
}

function mensajePrueba(string $para): array
{
    return mensajeCorreo($para, 'Correo de prueba · El hilo que nos une',
        'Si lees esto, el correo del concurso está bien configurado.',
        plantillaCorreo('¡Funciona!', '<p>Si lees esto, el correo del concurso está bien configurado.</p>',
            null, null, null));
}

// ===================== Avisos a todos (los manda la parte 13) =====================
//
// $destinatarios: lista de ['email' => ..., 'nombre' => ...]. Devuelven un mensaje por persona,
// en el mismo orden. Con la lista vacía devuelven [] (el Java no manda nada).

function mensajesVotacionAbierta(array $destinatarios, DateTimeInterface|string $finVotacion, string $enlace): array
{
    $hasta = fechaCorreo($finVotacion);
    $mensajes = [];
    foreach ($destinatarios as $d) {
        $texto = <<<TXT
            Hola {$d['nombre']}:

            ¡Empieza la votación del concurso de jerséis navideños «El hilo que nos une»!
            Entra, mira los jerséis y vota a tu favorito: un voto por persona.
            Tienes hasta el {$hasta}.

            {$enlace}

            TXT;
        $mensajes[] = mensajeCorreo($d['email'], '¡Ya puedes votar! · El hilo que nos une', $texto,
            plantillaCorreo('¡Ya puedes votar!',
                '<p>Hola ' . escaparHtmlCorreo($d['nombre']) . ':</p>'
                . '<p>¡Empieza la votación del concurso de jerséis navideños '
                . '<strong>«El hilo que nos une»</strong>! Entra, mira los jerséis y vota a tu '
                . 'favorito: un voto por persona.</p>'
                . '<p>Tienes hasta el <strong>' . $hasta . '</strong>.</p>',
                'Ir a votar', $enlace, null));
    }
    return $mensajes;
}

function mensajesVotacionCerrada(array $destinatarios, DateTimeInterface|string $publicacion, string $enlace): array
{
    $cuando = fechaCorreo($publicacion);
    $mensajes = [];
    foreach ($destinatarios as $d) {
        $texto = <<<TXT
            Hola {$d['nombre']}:

            La votación del concurso «El hilo que nos une» ha terminado. ¡Gracias por participar!
            Ahora el jurado decide los premios de cada categoría.
            Los ganadores se publican el {$cuando}.

            {$enlace}

            TXT;
        $mensajes[] = mensajeCorreo($d['email'], 'Se ha cerrado la votación · El hilo que nos une', $texto,
            plantillaCorreo('Se ha cerrado la votación',
                '<p>Hola ' . escaparHtmlCorreo($d['nombre']) . ':</p>'
                . '<p>La votación del concurso <strong>«El hilo que nos une»</strong> ha terminado. '
                . '¡Gracias por participar!</p>'
                . '<p>Ahora el jurado decide los premios de cada categoría. Los ganadores se '
                . 'publican el <strong>' . $cuando . '</strong>.</p>',
                'Ir a la web', $enlace, null));
    }
    return $mensajes;
}

/**
 * Los ganadores.
 * $premios: lista de ['premio' => nombre del premio, 'autor' => nombre o null si quedó desierto].
 * $premioPorEmail: [email del ganador => nombre del premio]; a esos les llega además la enhorabuena.
 */
function mensajesResultados(array $destinatarios, array $premios, array $premioPorEmail, string $enlace): array
{
    $lista = '';
    $listaHtml = '<ul style="padding-left:20px">';
    foreach ($premios as $p) {
        $autor = $p['autor'] ?? 'Desierto';
        $lista .= "  - {$p['premio']}: {$autor}\n";
        $listaHtml .= '<li style="margin:6px 0"><strong>' . escaparHtmlCorreo($p['premio']) . ':</strong> '
            . escaparHtmlCorreo($autor) . '</li>';
    }
    $listaHtml .= '</ul>';

    $mensajes = [];
    foreach ($destinatarios as $d) {
        $premioGanado = $premioPorEmail[$d['email']] ?? null;
        $enhorabuena = $premioGanado === null ? ''
            : "¡Enhorabuena! Tu jersey ha ganado «{$premioGanado}».\n\n";
        $enhorabuenaHtml = $premioGanado === null ? ''
            : '<p style="font-size:17px"><strong>¡Enhorabuena! Tu jersey ha ganado «'
            . escaparHtmlCorreo($premioGanado) . '».</strong></p>';
        $asunto = $premioGanado === null ? '¡Ya tenemos ganadores! · El hilo que nos une'
            : "¡Has ganado «{$premioGanado}»! · El hilo que nos une";
        $texto = <<<TXT
            Hola {$d['nombre']}:

            {$enhorabuena}Ya están los ganadores del concurso de jerséis navideños «El hilo que nos une»:

            {$lista}
            ¡Gracias a todos por participar!

            {$enlace}

            TXT;
        $mensajes[] = mensajeCorreo($d['email'], $asunto, $texto,
            plantillaCorreo('¡Ya tenemos ganadores!',
                '<p>Hola ' . escaparHtmlCorreo($d['nombre']) . ':</p>' . $enhorabuenaHtml
                . '<p>Ya están los ganadores del concurso de jerséis navideños '
                . '<strong>«El hilo que nos une»</strong>:</p>' . $listaHtml
                . '<p>¡Gracias a todos por participar!</p>',
                'Ver los ganadores', $enlace, null));
    }
    return $mensajes;
}
