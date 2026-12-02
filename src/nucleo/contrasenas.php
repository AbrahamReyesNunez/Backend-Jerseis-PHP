<?php
/*
 * Contraseñas (equivale al PasswordEncoder de SeguridadConfig.java).
 *
 * Nunca se guarda la contraseña: solo su hash bcrypt, un algoritmo lento a propósito para que
 * adivinar contraseñas por fuerza bruta sea caro.
 *
 *     $hash = hashPassword($password);                  // para guardar en usuarios.password_hash
 *     if (!password_verify($password, $hash)) { ... }   // para comprobarla (vale para cualquier coste)
 */

declare(strict_types=1);

/**
 * El hash bcrypt de una contraseña, con coste 10: el mismo que el BCryptPasswordEncoder del Java.
 * Hay que decirlo: PHP 8.4 usa 12 por defecto, que es 4 veces más lento en el hosting.
 * Usadla en todas las partes (admin inicial, registro, cambiar contraseña, borrar cuenta...),
 * así el coste está en un solo sitio.
 */
function hashPassword(string $password): string
{
    return password_hash($password, PASSWORD_BCRYPT, ['cost' => 10]);
}
