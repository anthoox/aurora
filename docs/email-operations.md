# Operación del correo de reservas

## Estado actual

Aurora registra las notificaciones de confirmación, reprogramación y cancelación
en `booking_email_deliveries` dentro de la transacción de la reserva. Cada
entrega tiene una clave `event_key` única, snapshot mínimo y estado propio.

`SendBookingEmailDelivery` procesa la entrega después del commit, bloquea la
fila con `lockForUpdate`, limita los intentos a tres y usa backoff de 60 y 300
segundos. Los errores se sanitizan y no contienen credenciales, cuerpos de
correo ni snapshots completos.

Si el encolado falla después del commit, la entrega permanece recuperable. El
comando `bookings:dispatch-pending-emails` permite reencolar entregas vencidas
con `--limit=100` y `--max-attempts=3`. Las entregas que alcanzan el límite no se
reencolan automáticamente y requieren revisión operativa.

## Desarrollo

El entorno local debe conservar:

```dotenv
MAIL_MAILER=log
QUEUE_CONNECTION=database
MAIL_TIMEOUT=10
```

El mailer `log` evita enviar correo externo. No se deben ejecutar workers de
producción ni comandos de recuperación contra entregas reales durante pruebas
locales sin aislar previamente la base de datos.

## Staging y producción

La estrategia inicial es SMTP gestionado. El proveedor concreto se elegirá
fuera del repositorio. Las variables mínimas son:

```dotenv
MAIL_MAILER=smtp
MAIL_SCHEME=smtps
MAIL_HOST=smtp.example.invalid
MAIL_PORT=465
MAIL_USERNAME=<secret-manager>
MAIL_PASSWORD=<secret-manager>
MAIL_TIMEOUT=10
MAIL_EHLO_DOMAIN=mail.example.com
MAIL_FROM_ADDRESS=reservas@example.com
MAIL_FROM_NAME="Aurora"
QUEUE_CONNECTION=database
DB_QUEUE_RETRY_AFTER=90
```

El ejemplo es ilustrativo y no contiene credenciales reales. En producción no
se debe usar `failover` hacia `log`: escribir un mensaje en un registro no
equivale a haberlo entregado y ocultaría un fallo del transporte.

El timeout SMTP de 10 segundos limita la espera de conexión/transporte. El
worker debe tener un timeout superior a ese valor y estrictamente inferior a
`DB_QUEUE_RETRY_AFTER` (90 segundos por defecto), para que la cola no vuelva a
entregar la misma fila mientras el primer worker sigue activo. El bloqueo de
`processing` y la recuperación a los 10 minutos son controles adicionales, no
una garantía de entrega exactamente una vez.

Un proveedor puede aceptar el mensaje y el worker puede fallar antes de
guardar `sent`. En ese caso una recuperación posterior podría producir un
duplicado; SMTP no ofrece confirmación de entrega final al destinatario. La
infraestructura actual limita este riesgo mediante idempotencia, bloqueo,
reintentos y snapshots mínimos, pero no promete ausencia absoluta de
duplicados.

## Dominio remitente

Antes de activar un proveedor se debe:

1. Verificar el dominio y la dirección remitente en el proveedor.
2. Publicar los registros SPF indicados por el proveedor.
3. Publicar la clave DKIM y confirmar su validación.
4. Configurar DMARC inicialmente en modo de observación (`p=none`) y avanzar
   gradualmente a una política de aplicación cuando los informes sean correctos.
5. Alinear `MAIL_EHLO_DOMAIN`, el dominio remitente y la política DMARC.

## Secretos y rotación

Las credenciales SMTP solo deben existir en el gestor de secretos o en variables
de entorno del entorno de ejecución. No deben aparecer en Git, `.env.example`,
logs, trazas de excepciones ni snapshots. La rotación consiste en crear la nueva
credencial, desplegarla, validar un envío de staging y revocar la anterior.

## Validación segura

La validación de esta fase debe usar `Mail::fake`, un transporte de prueba o
`MAIL_MAILER=log` en una base aislada. Debe comprobar confirmación,
reprogramación, cancelación, idempotencia, reintentos, concurrencia y fallos
sin enviar correo real ni ejecutar recuperación sobre entregas existentes.

La aceptación del transporte solo significa que el proveedor aceptó el mensaje;
rebotes, spam y entrega final requieren las métricas y eventos del proveedor.

## Fases posteriores

Esta preparación no activa workers persistentes ni scheduler. Las siguientes
fases deben definir, por separado:

1. Worker persistente y supervisor, con timeout menor que `retry_after`.
2. Recuperación programada de entregas vencidas.
3. Métricas y alertas sin datos personales ni cuerpos de correo.
4. Despliegue, rollback, rotación y comprobaciones posteriores.

## Workers persistentes (preparación)

La activación real depende del servidor de producción. El comando recomendado
para un único worker es:

```bash
php artisan queue:work database --queue=default --sleep=3 --tries=3 --timeout=60 --max-time=3600
```

- `database`: reutiliza la conexión configurada.
- `--queue=default`: procesa la cola usada por la aplicación.
- `--sleep=3`: espera tres segundos cuando no hay trabajo.
- `--tries=3`: valor operativo; el job declara `$tries = 3`, que prevalece para
  este job si el worker recibe otro valor.
- `--timeout=60`: el job no declara `$timeout`, por lo que aplica el timeout
  del worker; debe ser mayor que `MAIL_TIMEOUT` y menor que
  `DB_QUEUE_RETRY_AFTER=90`.
- `--max-time=3600`: reinicio ordenado periódico para limitar deriva de memoria.

El método `backoff()` del job (`[60, 300]`) prevalece sobre un backoff genérico
del worker. Una interrupción durante el envío puede dejar la entrega en
`processing`; cuando vence su ventana de 10 minutos, el comando de recuperación
puede reencolarla, con el límite de `--max-attempts`. Si el proveedor aceptó el
mensaje antes de la interrupción, podría producirse un duplicado; no existe una
garantía absoluta de exactamente una entrega.

### Supervisor (ejemplo no activado)

En un futuro servidor Linux, con rutas y usuario de ejemplo:

```ini
[program:aurora-worker]
command=/usr/bin/php /srv/aurora/artisan queue:work database --queue=default --sleep=3 --tries=3 --timeout=60 --max-time=3600
directory=/srv/aurora
user=aurora
numprocs=1
autostart=true
autorestart=true
stopwaitsecs=70
redirect_stderr=true
stdout_logfile=/var/log/aurora/worker.log
stopasgroup=true
killasgroup=true
```

La configuración anterior es solo una plantilla. No se instala ni activa
Supervisor en desarrollo.

### Inicio, parada y despliegue

El proceso se inicia mediante el supervisor del servidor. Para una parada
ordenada se detiene el programa y se espera a que termine el job actual. Tras
un despliegue, ejecutar:

```bash
php artisan queue:restart
```

Esto solicita a los workers que finalicen después del trabajo actual; el
supervisor los vuelve a iniciar con el código nuevo.

### Trabajos fallidos y entregas de correo

`failed_jobs` contiene trabajos que agotaron sus intentos a nivel de Laravel.
`booking_email_deliveries` es el registro funcional de cada notificación y sus
estados (`pending`, `processing`, `sent`, `failed`). No son equivalentes.

Comandos operativos posteriores, siempre revisando primero el alcance:

```bash
php artisan queue:failed
php artisan queue:retry <uuid>
php artisan queue:forget <uuid>
php artisan bookings:dispatch-pending-emails --limit=100 --max-attempts=3
```

`queue:retry` actúa sobre un job fallido; el comando de reservas actúa sobre
entregas funcionales vencidas. La recuperación no debe ejecutarse sin límite ni
sobre la base local de desarrollo con entregas existentes.

### Requisitos del servidor

Se necesitarán PHP CLI, extensiones PDO/MySQL y OpenSSL, acceso a la base de
datos, variables SMTP desde un gestor de secretos, permisos de escritura en
logs y un supervisor de procesos. Redis, Horizon y Supervisor no forman parte
de esta fase.

## Recuperación programada (preparación)

El scheduler nativo registra `bookings:dispatch-pending-emails` cada cinco
minutos, con un máximo de 100 entregas y tres intentos acumulados. Usa
`withoutOverlapping(10)` para impedir ejecuciones simultáneas durante diez
minutos y `onOneServer()` para coordinar varios nodos mediante el cache
compartido.

El cache predeterminado es `database`; en producción debe ser persistente y
compartido por los nodos. No se debe usar `array` para este bloqueo. La tabla de
cache debe existir antes de activar el scheduler.

La tarea excluye estados `sent`, respeta `available_at`, no recupera un
`processing` activo y solo considera `processing` vencidos. La defensa del job
comprueba de nuevo el máximo acumulado dentro de la transacción, por lo que un
job duplicado ya encolado no puede iniciar otro envío tras tres intentos. Esto
evita duplicación de jobs efectiva; no garantiza que un proveedor que aceptó un
mensaje antes de una caída no pueda recibir un duplicado posterior.

La configuración está registrada, pero no activada. En un futuro cron de Linux
se ejecutará periódicamente:

```bash
* * * * * cd /srv/aurora && /usr/bin/php artisan schedule:run >> /var/log/aurora/scheduler.log 2>&1
```

Para consultar las tareas sin ejecutarlas:

```bash
php artisan schedule:list
```

Diagnóstico recomendado:

```bash
php artisan schedule:list
php artisan queue:failed
php artisan bookings:dispatch-pending-emails --limit=100 --max-attempts=3
```

El último comando solo debe ejecutarse con una base y entregas cuyo alcance
haya sido revisado. Un fallo del comando no revierte reservas: únicamente deja
entregas funcionales pendientes para una ejecución posterior. La activación
real requiere cron, cache persistente y permisos de ejecución en el servidor;
ninguno se habilita en desarrollo en esta fase.

## Diagnóstico operativo

El comando de solo lectura:

```bash
php artisan bookings:diagnose-emails
```

muestra únicamente recuentos de entregas por estado, entregas elegibles para
recuperación, `processing` vencidas, intentos agotados, antigüedad de la
entrega pendiente más antigua, trabajos pendientes en `jobs` y trabajos en
`failed_jobs`. No muestra destinatarios, snapshots, cuerpos ni credenciales.

La salida no demuestra que un worker o scheduler estén activos. Para comprobar
la operación real hay que consultar el proceso del supervisor, revisar sus logs,
usar `schedule:list` y verificar que los contadores cambian en una ventana
controlada.

## Despliegue y rollback

### Requisitos

El servidor necesita PHP CLI con PDO/MySQL y OpenSSL, acceso a la base de datos,
un gestor de secretos para SMTP, permisos de logs y un supervisor de procesos.
No se requiere Redis, Horizon ni un servicio externo adicional para esta
arquitectura.

### Secuencia de despliegue

1. Crear y verificar una copia de seguridad antes de cambios de esquema.
2. Configurar variables de entorno y secretos SMTP sin escribirlos en Git.
3. Ejecutar `php artisan migrate --force` solo con autorización y respaldo
   verificable.
4. Ejecutar `php artisan config:cache` y comprobar que la aplicación arranca.
5. Publicar el código y reiniciar workers con `php artisan queue:restart`.
6. Activar Supervisor y el cron de `schedule:run` únicamente en el servidor.
7. Ejecutar `php artisan schedule:list` y
   `php artisan bookings:diagnose-emails`.
8. Revisar logs del worker, `queue:failed` y las métricas de entregas sin
   exponer datos sensibles.

### Rollback

Ante un fallo de aplicación, detener el despliegue, conservar los trabajos
pendientes y volver al código anterior. Ejecutar `queue:restart` para que los
workers carguen la versión anterior. No revertir migraciones automáticamente:
primero comprobar compatibilidad y restaurar el backup solo mediante un
procedimiento aprobado.

Los trabajos pendientes pueden referenciar código nuevo; deben inspeccionarse
antes de reintentarlos. No usar `queue:retry` ni la recuperación masiva sin
confirmar qué versión del código y qué esquema están activos.
