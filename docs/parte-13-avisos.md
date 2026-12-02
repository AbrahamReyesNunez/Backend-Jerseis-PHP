# Parte 13 · Avisos automáticos por correo (cron)

`cron/avisos.php` → `src/avisos/avisos.php`. Avisa a todas las cuentas verificadas, activas y sin borrar (menos el admin), como `AvisosService.java`:

| Cuando empieza | Aviso |
|---|---|
| `VOTACION` | «¡Ya puedes votar!» |
| `DECISION_JURADO` (o `ESPERA_RESULTADOS`) | «Se ha cerrado la votación» |
| `RESULTADOS` | «¡Ya tenemos ganadores!». A cada ganador, con su premio en el asunto. |

## Cómo funciona

1. En cada vuelta, con la fila de `configuracion` bloqueada, mira la fase. Si su aviso no está marcado (`aviso_*_enviado_en`), lo marca y guarda un correo ya escrito por participante en `correos_pendientes` (con las plantillas de la parte 6). Dos crons a la vez no lo preparan dos veces.
2. Manda los siguientes `avisos.por_vuelta` (10) pendientes: los reserva (`reservado_hasta`) para que otro cron a la vez no coja los mismos, los envía y pone `enviado_en`. Si uno falla, `intentos` + 1 y `ultimo_error`, y se reintenta en la vuelta siguiente (hasta 5 veces).
3. Si la fase cambia antes de mandarlos todos (el admin movió las fechas), los que quedan de esa fase se descartan: «¡Ya puedes votar!» nunca sale fuera de la votación. Si el admin retrasa una fecha, la parte 9 borra la marca del aviso y se volverá a preparar cuando llegue su fase.

Con el cron cada minuto salen unos 600 correos por hora, por debajo del límite del servidor de correo (720).

## En el hosting

Una tarea programada **cada minuto** (panel del hosting → cron):

```
php /ruta/al/backend/cron/avisos.php
```

Solo escribe algo cuando ha hecho algo (y sale con 1 si falla). `cron/` va fuera de la carpeta pública; desde el navegador responde 404.

Pruebas: los tres avisos, dos crons a la vez y los ganadores están en `pruebas/flujo/casos.php` (necesita MySQL).
