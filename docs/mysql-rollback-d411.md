# D4.1.1: aislamiento MySQL y rollback histórico

## Diagnóstico (2026-10-26)

Inicio: rama `dev`, HEAD `77e5d5f2db4105ec7c37f899e6fa197c93e67ed2`,
44 archivos tracked modificados y 39 archivos nuevos (contando archivos, no
directorios agrupados por Git). Se conservan los cambios previos A/B/C1/C2/D2/D3/D4.1.

Reproducción en `aurora_testing_20261026_110205_e7aae2c9fe5a`, creado vacío
mediante PDO sin seleccionar una base de aplicación. Antes de migrar y antes
del rollback: APP_ENV/config testing, conexión mysql y SELECT DATABASE()
verificados mediante MySqlIsolation. MySQL 8.4.3, FOREIGN_KEY_CHECKS de sesión = 1.

La migración `2026_05_06_221713_create_bookings_table.php:17` crea
`bookings.customer_id` y `bookings_customer_id_foreign`, que referencia
`customers.id` con ON DELETE CASCADE. InnoDB crea su índice de apoyo implícito.

La migración `2026_10_08_000000_add_availability_policy_to_bookings_table.php:20`
añade `bookings_active_duplicate_lookup_index` con columnas, por orden:
customer_id, service_id, booking_mode, status, requested_date, starts_at.
InnoDB sustituye el índice implícito redundante por este índice compuesto.
SHOW CREATE TABLE y SHOW INDEX confirman que ya no existe un índice independiente
de customer_id; el compuesto es el único índice con customer_id como prefijo.
La FK sigue existiendo. También los índices compuestos de source_id y service_id
sostienen sus respectivas FK y pueden plantear el mismo problema al revertirlos.

Esto está documentado en el [manual de MySQL 8.4](https://dev.mysql.com/doc/refman/8.4/en/create-table-foreign-keys.html):
InnoDB puede retirar un índice automático cuando otro índice sirve para la FK.

El rollback revierte por orden inverso el último batch. En la reproducción se
revirtieron las migraciones de contacto/recibos/datos originales/custom_fields y
la siguiente sentencia falló con SQLSTATE HY000, código 1553:

```sql
alter table `bookings` drop index `bookings_active_duplicate_lookup_index`
```

Es la primera operación de `down()` (línea 37). No llega a eliminar el índice
de servicio ni availability_policy. La FK se eliminaría mucho después, al
eliminar bookings en la migración de creación. Ese orden no es reversible en
este esquema MySQL. No faltan tablas ni es un problema de datos o del scheduler.

## Por qué había 86 errores

El JUnit previo `aurora_testing_20261025_223731_cc3b41eea3cc/junit.xml` contiene:

| Clase | Errores de teardown |
| --- | ---: |
| BookingAuthorizationTest | 17 |
| Filament/BookingInfolistTest | 8 |
| Filament/PendingBookingManagementTest | 14 |
| InteractionOriginalDataTest | 24 |
| ManualBookingSafetyTest | 23 |
| Total | 86 |

Estas cinco clases utilizaban DatabaseMigrations. Laravel registra
`runDatabaseMigrations()` desde InteractsWithTestCaseLifecycle; prepara cada
prueba con migrate:fresh y registra migrate:rollback al destruir la aplicación
(`vendor/laravel/framework/src/Illuminate/Foundation/Testing/DatabaseMigrations.php`).
Los 86 errores eran ejecuciones repetidas de ese down() durante limpieza, no
86 fallos funcionales independientes. El try/catch previo de tests/TestCase.php
repropagaba el error y reiniciaba RefreshDatabaseState para evitar contaminación;
no corregía la causa y se ha retirado al sustituir el ciclo de limpieza.

RefreshDatabase, utilizado en las demás clases, ejecuta migrate:fresh al necesitar
el esquema y revierte una transacción de datos al terminar cada prueba; no ejecuta
down(). No se sustituyen todas las clases por RefreshDatabase: las de seguridad
manual necesitan commits reales y comprobar callbacks afterCommit.

phpunit.xml fuerza testing/mysql, anula DB_URL y tiene una base deliberadamente
inutilizable sin runner. tests/run-mysql.php crea un esquema aleatorio exclusivo,
verifica conexión efectiva, hereda sus variables a PHPUnit y, al acabar, ejecuta
migrate:fresh verificado y comprueba seis tablas vacías. Ninguno de esos pasos
del runner ejecuta migrate:rollback. Se mantiene esa preparación/limpieza.

## Corrección aplicada solo a testing

RebuildsMySqlDatabase conserva DatabaseMigrations internamente para que Laravel
registre su preparación, pero redefine runDatabaseMigrations. Mantiene hooks y
migrate:fresh antes de cada caso, sin envolverlo en una transacción. En teardown
verifica de nuevo el aislamiento, marca RefreshDatabaseState como no migrado y
ejecuta db:wipe sobre mysql con código de salida comprobado.

db:wipe usa la implementación estándar de Laravel: desactiva temporalmente las
FK **de esa sesión** para eliminar todas las tablas del esquema aislado y las
reactiva en finally. No cambia variables GLOBAL, no elimina índices de un esquema
en uso y no intenta que un down() incorrecto parezca válido. Es el mismo mecanismo
de eliminación de tablas que ya utiliza migrate:fresh. Las siguientes pruebas
recrean el esquema con todas las restricciones e índices originales.

MySqlDatabaseLifecycleTest añade dos ejecuciones con datos comprometidos para
comprobar comienzo vacío, nivel de transacción cero y afterCommit real. Una
tercera prueba comprueba error 1452 al insertar una reserva con cliente inexistente.

Los harness antiguos de Booking/D2/D3 verifican ahora testing, nombre exclusivo,
conexión mysql sin URL alternativa y SELECT DATABASE() antes de migrar y en cada
worker. D4.1 ya utilizaba MySqlIsolation. No se cambian escenarios ni contratos.

## Alcance y riesgo pendiente

No se modifican producción, BookingScheduler, disponibilidad, permisos C2,
Connector, endpoints ni migraciones históricas. No se ejecuta SQL sobre datos
reales. Se conservan los esquemas de testing y los informes temporales.

El rollback histórico de producción **sigue sin ser seguro**. Esta corrección
valida el ciclo de tests sin necesitar revertir DDL histórico; no certifica los
down() históricos. Su reparación necesitaría una autorización independiente:
crear índices explícitos de apoyo a las FK antes de retirar los compuestos,
revisando también las migraciones de service_id/source_id. No se aplica aquí.

## Reproducción de verificaciones

```powershell
php tests/run-mysql.php --filter 'Booking|InteractionOriginalData'
php tests/run-mysql.php --filter 'BookingRequestEndpointTest|ContactMessageConversionTest|ContactMessageReceptionTest|ContactMessageCustomFieldsTest|MySqlDatabaseLifecycleTest'
php tests/run-mysql.php
$env:APP_ENV = 'testing'
php tests/Concurrency/mysql-bookings.php
php tests/Concurrency/mysql-booking-requests.php
php tests/Concurrency/mysql-contact-conversions.php
php tests/run-mysql.php --concurrency
git diff --check
```

Pint se ejecuta sobre los PHP tocados en D4.1.1 para conservar el trabajo local
previo sin reformatear archivos ajenos a esta corrección.

## Resultados MySQL 8.4.3

| Ejecución | Resultado |
| --- | --- |
| Booking + datos originales | 206 pruebas, 1745 aserciones, OK |
| D2/D3/D4.1 + custom fields contactos + ciclo MySQL | 128 pruebas, 1111 aserciones, OK |
| Suite completa | 414 pruebas, 3086 aserciones, 0 errores/fallos/omitidas, salida 0 |
| Concurrencia Booking | 30/30 carreras correctas, salida 0 |
| Concurrencia D2 | 9/9 carreras correctas, salida 0 |
| Concurrencia D3 | 9/9 carreras correctas, salida 0 |
| Concurrencia D4.1 | 9/9 carreras correctas, salida 0 |
| Pint, 12 PHP de esta corrección | OK |
| git diff --check | OK |

Los dos subconjuntos, la suite completa y el runner de concurrencia D4.1 terminaron con cero filas
en las seis tablas comprobadas. Los harness Booking/D2/D3 conservan sus fixtures
en sus esquemas exclusivos para inspección, como establecía su comportamiento previo.

Informes bajo `%TEMP%`:

- Booking: `aurora_testing_20261026_110231_cd5d75bc7555`.
- D2/D3/D4.1 y ciclo: `aurora_testing_20261026_110415_0777c25a0aca`.
- Suite completa: `aurora_testing_20261026_110541_14cb014ac8d2` (6 min 37 s).
- Carreras Booking: `aurora_concurrency_test_20261026_110654_d11b50/report.json`.
- Carreras D2: `aurora_requests_test_20261026_110654_542499/report.json`.
- Carreras D3: `aurora_contacts_test_20261026_110654_a1b096/report.json`.
- Carreras D4.1: `aurora_testing_20261026_110654_e92e485f8df9/concurrency/report.json`.

Estado Git: dev y HEAD inicial conservados, sin commits ni staging; 44 archivos
tracked modificados y 42 nuevos (39 previos + trait + test de ciclo + este informe).

D4.1 queda validada en el alcance automatizado local MySQL solicitado, incluida
regresión completa y concurrencia. No certifica Connector real, Google real,
HTTP por red, despliegue ni reversibilidad de migraciones históricas.

Archivos de D4.1.1: tests/Concerns/RebuildsMySqlDatabase.php,
tests/Feature/MySqlDatabaseLifecycleTest.php, tests/TestCase.php,
tests/Support/MySqlIsolation.php; las cinco clases afectadas enumeradas arriba;
tests/Concurrency/mysql-bookings.php, mysql-booking-requests.php y
mysql-contact-conversions.php; tests/Concurrency/README.md y este informe.
