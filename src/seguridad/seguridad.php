<?php
/**
 * Parte 11 · Seguridad. Un solo require para todo el módulo:
 *     require_once __DIR__ . '/../src/seguridad/seguridad.php';   // DESPUÉS de cargar src/nucleo/
 *
 * Funciones que da a las demás partes:
 *   comprobarLimite(LIMITE_...)   429 si una IP repite demasiado una acción  (limitador.php)
 *   verificarCaptcha($token)      CAPTCHA de Cloudflare Turnstile del registro (captcha.php)
 *   ipRealCliente()               IP del visitante, también detrás de Cloudflare (ip.php)
 *   aplicarCabecerasSeguridad()   cabeceras de seguridad de cada respuesta  (cabeceras.php)
 *   ocultarErroresPhp()           display_errors apagado                    (cabeceras.php)
 */

declare(strict_types=1);

require_once __DIR__ . '/provisional.php'; // se quita cuando el núcleo esté en main
require_once __DIR__ . '/ip.php';
require_once __DIR__ . '/limitador.php';
require_once __DIR__ . '/captcha.php';
require_once __DIR__ . '/cabeceras.php';
