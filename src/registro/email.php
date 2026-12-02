<?php
declare(strict_types=1);

namespace Registro;

/*
 * Todo lo que tiene que ver con el texto de un email:
 *   normalizarEmail()   usuario/NormalizadorEmail.java
 *   esCorreoTemporal()  auth/DetectorCorreoTemporal.java (lista en correos-temporales.txt)
 *   esEmailValido()     la anotación @Email del Java (Hibernate Validator)
 *
 * La parte 4 también los necesita (login, «olvidé mi contraseña» y Google):
 *     require_once __DIR__ . '/../registro/email.php';
 *     \Registro\normalizarEmail($email);  \Registro\esCorreoTemporal($email);
 */

const DOMINIOS_GMAIL = ['gmail.com', 'googlemail.com'];
const LISTA_CORREOS_TEMPORALES = __DIR__ . '/correos-temporales.txt';
const MAX_PARTE_LOCAL = 64;
const MAX_DOMINIO = 255;
const MAX_ETIQUETA_DOMINIO = 63;

/** String.trim() de Java: quita de los extremos los caracteres de código 0 a 32 (no los espacios Unicode). */
function recortar(string $texto): string
{
    return trim($texto, "\x00..\x20");
}

/** toLowerCase(Locale.ROOT) de Java. */
function minusculas(string $texto): string
{
    return mb_strtolower($texto, 'UTF-8');
}

/** Largo como String.length() de Java: cuenta en UTF-16, así que un emoji vale 2 (igual que la parte 10). */
function largoJava(string $texto): int
{
    return intdiv(strlen(mb_convert_encoding($texto, 'UTF-16LE', 'UTF-8')), 2);
}

/**
 * Forma "canónica" del email, para detectar cuentas duplicadas (todos llegan al mismo buzón):
 *   Pepe.Garcia+concurso@gmail.com  →  pepegarcia@gmail.com
 *   pepegarcia@googlemail.com       →  pepegarcia@gmail.com
 */
function normalizarEmail(string $email): string
{
    $limpio = minusculas(recortar($email));
    $arroba = strrpos($limpio, '@');
    if ($arroba === false || $arroba < 1) {
        return $limpio;
    }
    $local = substr($limpio, 0, $arroba);
    $dominio = substr($limpio, $arroba + 1);

    // Casi todos los proveedores ignoran lo que va tras un "+" (alias)
    $mas = strpos($local, '+');
    if ($mas !== false) {
        $local = substr($local, 0, $mas);
    }
    // Gmail además ignora los puntos
    if (in_array($dominio, DOMINIOS_GMAIL, true)) {
        $local = str_replace('.', '', $local);
        $dominio = 'gmail.com';
    }
    return $local . '@' . $dominio;
}

/**
 * ¿Es un correo de usar y tirar (mailinator, yopmail...)? También sus subdominios:
 * si "mailinator.com" está en la lista, "abc.mailinator.com" también es temporal.
 */
function esCorreoTemporal(string $email): bool
{
    $limpio = minusculas(recortar($email));
    $arroba = strrpos($limpio, '@');
    if ($arroba === false) {
        return false; // no es un email: ya lo rechaza la validación
    }
    $dominio = substr($limpio, $arroba + 1);
    $lista = dominiosTemporales();

    // a.b.mailinator.com → b.mailinator.com → mailinator.com
    while (str_contains($dominio, '.')) {
        if (isset($lista[$dominio])) {
            return true;
        }
        $dominio = substr($dominio, strpos($dominio, '.') + 1);
    }
    return false;
}

/** La lista de correos-temporales.txt (un dominio por línea; las que empiezan por # no cuentan). */
function dominiosTemporales(): array
{
    static $dominios = null;
    if ($dominios === null) {
        $lineas = @file(LISTA_CORREOS_TEMPORALES, FILE_IGNORE_NEW_LINES);
        if ($lineas === false) {
            // Como el Java, que no arranca: mejor un fallo claro que registrar sin esta protección
            throw new \RuntimeException('No se encuentra ' . LISTA_CORREOS_TEMPORALES);
        }
        $dominios = [];
        foreach ($lineas as $linea) {
            $linea = minusculas(recortar($linea));
            if ($linea !== '' && !str_starts_with($linea, '#')) {
                $dominios[$linea] = true;
            }
        }
    }
    return $dominios;
}

// ----- @Email de Hibernate Validator (AbstractEmailValidator y DomainNameUtil) -----
// La barra va como \/ porque los patrones se escriben entre barras: /.../

/** Un carácter de la parte de antes de la @. Como en Java, vale cualquier carácter no ASCII. */
const ATOMO_LOCAL = '[a-z0-9!#$%&\'*+\/=?^_`{|}~\x{80}-\x{10FFFF}-]';
/** Dentro de comillas ("ana pérez"@ejemplo.com) valen además espacios, @, comas... y \\ o \". */
const ATOMO_ENTRE_COMILLAS = '(?:[a-z0-9!#$%&\'*.(),<>\[\]:; @+\/=?^_`{|}~\x{80}-\x{10FFFF}-]|\\\\\\\\|\\\\")';
const PARTE_LOCAL = '(?:' . ATOMO_LOCAL . '+|"' . ATOMO_ENTRE_COMILLAS . '+")'
    . '(?:\.(?:' . ATOMO_LOCAL . '+|"' . ATOMO_ENTRE_COMILLAS . '+"))*';

/**
 * Un trozo del dominio: empieza y acaba sin guion. En Java es (X-*)*X+ repetido, que acepta
 * exactamente lo mismo pero puede tardar muchísimo con textos largos; esta forma no.
 */
const CARACTER_DOMINIO = '[a-z\x{80}-\x{10FFFF}0-9!#$%&\'*+\/=?^_`{|}~]';
const CARACTER_DOMINIO_O_GUION = '[a-z\x{80}-\x{10FFFF}0-9!#$%&\'*+\/=?^_`{|}~-]';
const ETIQUETA = CARACTER_DOMINIO . '(?:' . CARACTER_DOMINIO_O_GUION . '*' . CARACTER_DOMINIO . ')?';
const DOMINIO = ETIQUETA . '(?:\.' . ETIQUETA . ')*';
const DOMINIO_IP = '\[[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}\]';
const IPV6 = '(?:(?:[0-9a-f]{1,4}:){7}[0-9a-f]{1,4}|(?:[0-9a-f]{1,4}:){1,7}:|(?:[0-9a-f]{1,4}:){1,6}:[0-9a-f]{1,4}'
    . '|(?:[0-9a-f]{1,4}:){1,5}(?::[0-9a-f]{1,4}){1,2}|(?:[0-9a-f]{1,4}:){1,4}(?::[0-9a-f]{1,4}){1,3}'
    . '|(?:[0-9a-f]{1,4}:){1,3}(?::[0-9a-f]{1,4}){1,4}|(?:[0-9a-f]{1,4}:){1,2}(?::[0-9a-f]{1,4}){1,5}'
    . '|[0-9a-f]{1,4}:(?:(?::[0-9a-f]{1,4}){1,6})|:(?:(?::[0-9a-f]{1,4}){1,7}|:)'
    . '|fe80:(?::[0-9a-f]{0,4}){0,4}%[0-9a-z]{1,}'
    . '|::(?:ffff(?::0{1,4}){0,1}:){0,1}(?:(?:25[0-5]|(?:2[0-4]|1{0,1}[0-9]){0,1}[0-9])\.){3,3}(?:25[0-5]|(?:2[0-4]|1{0,1}[0-9]){0,1}[0-9])'
    . '|(?:[0-9a-f]{1,4}:){1,4}:(?:(?:25[0-5]|(?:2[0-4]|1{0,1}[0-9]){0,1}[0-9])\.){3,3}(?:25[0-5]|(?:2[0-4]|1{0,1}[0-9]){0,1}[0-9]))';

/**
 * La anotación @Email del Java. Ojo, no es lo mismo que filter_var(FILTER_VALIDATE_EMAIL):
 * acepta tildes ("josé@correo.es") y dominios sin punto ("ana@localhost"), como el Java.
 * Un texto vacío vale (de eso se encarga "obligatorio").
 */
function esEmailValido(string $email): bool
{
    if ($email === '') {
        return true;
    }
    // La @ puede ir dentro de comillas en la parte local: se parte por la última
    $arroba = strrpos($email, '@');
    if ($arroba === false) {
        return false;
    }
    $local = substr($email, 0, $arroba);
    $dominio = substr($email, $arroba + 1);

    if (largoJava($local) > MAX_PARTE_LOCAL || preg_match('/\A' . PARTE_LOCAL . '\z/iu', $local) !== 1) {
        return false;
    }
    if (str_ends_with($dominio, '.')) {
        return false;
    }
    if (preg_match('/\A(?:' . DOMINIO . '|' . DOMINIO_IP . '|\[IPv6:' . IPV6 . '\])\z/iu', $dominio) !== 1) {
        return false;
    }
    return dominioCabe($dominio);
}

/**
 * Lo que comprueba IDN.toASCII() en el Java: cada trozo del dominio, pasado a ASCII, tiene
 * como mucho 63 caracteres, y el dominio entero 255.
 */
function dominioCabe(string $dominio): bool
{
    $ascii = [];
    foreach (explode('.', $dominio) as $etiqueta) {
        if (preg_match('/[^\x00-\x7F]/', $etiqueta) === 1) {
            // Dominio con tildes o en otro alfabeto (ñandú.es): Punycode, si el hosting tiene intl
            if (!function_exists('idn_to_ascii')) {
                $ascii[] = $etiqueta;
                continue;
            }
            $etiqueta = idn_to_ascii($etiqueta, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if ($etiqueta === false) {
                return false;
            }
        }
        if (strlen($etiqueta) > MAX_ETIQUETA_DOMINIO) {
            return false;
        }
        $ascii[] = $etiqueta;
    }
    return strlen(implode('.', $ascii)) <= MAX_DOMINIO;
}
