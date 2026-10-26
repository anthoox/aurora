# D4.1: recepcion independiente de contactos

## Condicion de activacion y compatibilidad

NO activar en produccion hasta adaptar Aurora Connector. No se modifica el plugin
en esta subfase. El contrato antiguo no exigia Idempotency-Key y creaba/reutilizaba
Customer. Ahora exige un UUID persistente por envio logico y guarda exclusivamente
ContactMessage, sin Customer/Interaction/Booking. El reintento debe reutilizar el
UUID y el contenido; un envio nuevo debe usar otra clave. La cola de recuperacion
de Connector debe conservar esa clave, tambien despues de reinicios.

Se conserva la respuesta REAL antigua, con contact_message_id en la raiz, evitando
otra ruptura de formato: {"message":"Mensaje de contacto recibido correctamente",
"contact_message_id":123}. La estructura anidada del ejemplo de D4.1 no era la
respuesta implementada. No se devuelven IDs de Customer o Interaction.

POST /api/contact-messages requiere Content-Type application/json, X-Aurora-Token
exacto de Source activa e Idempotency-Key UUID. Accept JSON es recomendable pero
no obligatorio: las respuestas siempre son JSON. No admite parametros de consulta,
compresion, campos desconocidos ni IDs/estados internos. Credenciales invalidas
devuelven 401 (antes firstOrFail producia 404).

Nombre, email y mensaje siguen siendo obligatorios. Identidad maximo 255 caracteres
por campo; mensaje maximo 5000 (antes sin maximo funcional); custom_fields conserva
el contrato existente. Cuerpo real maximo 4 MiB; 120 intentos/minuto por IP y
60/minuto por Source. Coordinar tambien limites PHP/proxy y una cache persistente
compartida. Los limites internos de recuperacion del plugin no se implementan aqui.

Conservar este documento como requisito de activacion: no hay un modo antiguo sin
UUID habilitado silenciosamente ni se ha desplegado el cambio.


## Persistencia e idempotencia

ContactMessageReceiver usa integration_request_receipts de D2 con operation
contact-message y su clave unica por fuente/operacion/UUID. La migracion aditiva
D4.1 agrega contact_message_id como referencia logica nullable, sin FK en cascada.
No se utiliza interaction_id para un resultado de tipo contacto. D2 y D3 no se
modifican, ni se toca BookingScheduler o las API de reservas/leads.

Se persisten ContactMessage y recibo en la misma transaccion, revalidando Source
activa/credencial dentro de ella. No hay consulta, creacion o actualizacion de
Customer. customer_id e interaction_id son null, status nuevo. El observer de
notificacion existente sigue funcionando; el reintento no lo vuelve a disparar.
Sus errores de log ya no incluyen el mensaje de excepcion con posibles datos
personales. Un fallo revierte contacto, recibo y notificaciones transaccionales.

La respuesta original queda almacenada con SHA-256 del contenido validado y
canonizado. El orden de claves de objetos no importa; listas, tipos, valores y
espacios significativos si. Opcionales omitidos y null son equivalentes. Misma
clave y contenido distinto: 409. Claves diferentes permiten contactos distintos,
aunque coincida email. Source distinta u operacion D2 distinta tienen otro ambito.
Los recibos se mantienen indefinidamente; no hay purga ni reutilizacion tras
90 dias. Incluso si el contacto se convierte o elimina despues, se devuelve el
resultado logico original, sin recrear registros ni modificar la conversion.

## Validacion y aislamiento de rutas

StoreContactMessage conserva nombre/email/mensaje obligatorios y usa CustomFields
sin conversiones silenciosas de tipos. Se conserva la identidad enviada, incluido
el caso del email; solo se recortan espacios exteriores del email para validar y
mantener compatibilidad con C1/D3. Nombre, apellidos, telefono, mensaje y valores
personalizados conservan los espacios y vacios admitidos. Nada se copia a metadata.

La excepcion a TrimStrings/ConvertEmptyStringsToNull y el protocolo se limitan a
/api/contact-messages. Los callbacks globales pasan las otras rutas sin cambiar
su contrato. No se modifica BookingRequestProtocol ni su receptor. Contactos no
exige Accept JSON, aunque sus respuestas siempre son JSON. Codigos: 400 JSON
malformado, 401 credenciales, 409 conflicto, 413 cuerpo, 415 formato/compresion,
422 validacion y 429 frecuencia con Retry-After. Excepciones inesperadas devuelven
500 generico; no se registran tokens ni cuerpos ni mensajes privados.

El limite de 4 MiB admite el contrato actual de 50 campos personalizados de hasta
5000 caracteres, incluyendo Unicode escapado, como en D2. El limite efectivo puede
ser menor por PHP/proxy; debe coordinarse antes de activar. No se admiten campos
extra del formulario, metadata ni decisiones sobre IDs, estado o conversion.

## Pruebas exclusivamente MySQL

SQLite NO se ha utilizado en D4.1. phpunit.xml usa mysql y tests/TestCase verifica
el entorno testing, host/puerto, DB_URL vacia y nombre efectivo antes de que
RefreshDatabase o DatabaseMigrations puedan escribir. Un PHPUnit directo sin el
marcador del lanzador se rechaza antes de migrar; no se usa la base de desarrollo.

Comandos autorizados de testing:

```powershell
php tests/run-mysql.php --filter 'ContactMessageReceptionTest|ContactMessageCustomFieldsTest'
php tests/run-mysql.php
php tests/run-mysql.php --concurrency
```

El lanzador crea un esquema aurora_testing_fecha_hora_aleatorio NUEVO desde PDO
sin base seleccionada, verifica SELECT DATABASE() y VERSION(), y transmite ese
contexto a los procesos hijos. Imprime conexion efectiva sin credenciales. Cada
invocacion tiene esquema independiente. Los informes JUnit/log y concurrencia
quedan fuera del esquema, en el directorio temporal indicado por el lanzador.
Al terminar captura el codigo REAL de fallo y limpia solamente su esquema
verificado con migrate:fresh; comprueba cero filas de negocio y conserva informes.
No cambia resultados fallidos por exitosos al limpiar. No hay datos de prueba en
la base real. La cuenta MySQL local necesita permiso para crear esquemas de test.

El harness ejecuta nueve carreras con dos procesos y conexiones independientes:
misma clave, misma clave con contenido distinto y claves distintas (tres rondas).
Usa el kernel HTTP, sin servidor de red, y prohibe llamadas a Google con un mock.
Se comprueban contactos/recibos esperados y ausencia de Customer/Interaction/Booking.

Adaptaciones para MySQL, sin cambiar produccion para satisfacer las pruebas:
- Comparacion JSON que ignora solo orden de claves de objetos; conserva tipos y
  orden de listas estrictos. Se mantienen las comprobaciones de inmutabilidad.
- Expectativas TIME con segundos, como devuelve MySQL, sin truncar el valor.
- El caso de usuario ID 1 se crea expresamente: AUTO_INCREMENT de InnoDB no se
  revierte con las transacciones. Se sigue verificando que no recibe roles solo
  por tener ese ID.
- JSON sintacticamente invalido: MySQL rechaza escribirlo (3140); se verifica esa
  restriccion y el guard de visualizacion con un modelo PHP transitorio corrupto.
  JSON valido con estructura incorrecta sigue probandose en almacenamiento real.

## Defecto historico de rollback, fuera de alcance

La migracion 2026_10_08_000000_add_availability_policy_to_bookings_table, down,
intenta eliminar bookings_active_duplicate_lookup_index. SHOW CREATE TABLE en
MySQL 8.4 confirma que es el indice que soporta bookings_customer_id_foreign;
InnoDB impide retirarlo con error 1553. No se modifica esa migracion ni se agrega
un parche al esquema de produccion para disimular el problema.

Los tests DatabaseMigrations siguen ejecutando el rollback y registrando su error.
Despues de un teardown fallido se invalida RefreshDatabaseState para que el
siguiente test no herede un esquema parcialmente revertido. La excepcion original
se relanza siempre. Esto elimina contaminacion secundaria por slugs duplicados o
columnas ausentes, sin ocultar los fallos historicos de rollback. Calendar y otros
casos que requieren commits reales conservan DatabaseMigrations y su cobertura.

La suite completa no debe declararse superada mientras existan esos errores.
Resolverlos requiere una subfase independiente autorizada. No se usa SQLite
como alternativa. La integracion real WordPress/Google y el servidor HTTP por red
no se han probado; Connector permanece sin modificar.


## Resultados finales D4.1 (2026-10-25)

Todo ejecutado en MySQL 8.4.3, APP_ENV=testing, sobre esquemas nuevos verificados.
SQLite no se ha utilizado en esta subfase.

| Ejecucion | Resultado |
| --- | --- |
| Especificas recepcion + custom_fields | 46 pruebas, 379 aserciones, correctas |
| Subconjunto ampliado D2/D3/autorizacion/regresion | 178 pruebas, 1683 aserciones, correctas |
| Suite completa MySQL | 411 pruebas, 2982 aserciones, 86 errores, 0 fallos de asercion, 0 omitidas: NO superada |
| Concurrencia MySQL | 9 carreras correctas; dos procesos/conexiones por carrera |

Se inspecciono JUnit: los 86 errores finales son exclusivamente el error 1553 del
indice historico de bookings. Las 29 pruebas nuevas de recepcion y las 17 de
custom_fields no tienen errores en esa ejecucion completa. No se ocultan errores
ni se declaran superadas las pruebas afectadas por el teardown. La primera suite
mostro ademas contaminacion entre casos y expectativas de SQLite; se corrigieron
solo el aislamiento y las expectativas portables, manteniendo el rollback real.

La concurrencia comprueba tambien una sola notificacion por contacto, sin nuevas
notificaciones en reintentos. La limpieza final de cada ejecucion deja cero filas
en customers, contact_messages, interactions, bookings, notifications y recibos.
Los esquemas se conservan vacios para inspeccion; los informes no se eliminan.

Informes finales (directorio temporal de Windows):
- Especificas: aurora_testing_20261025_221916_1a66c780e7f5.
- Ampliadas: aurora_testing_20261025_222937_bb1f8becca82.
- Suite completa: aurora_testing_20261025_223731_cc3b41eea3cc.
- Concurrencia: aurora_testing_20261025_224220_7f9ef131d6fc/concurrency/report.json.

No se ha probado Connector real, una cuenta Google real ni HTTP por red. No se
ha modificado el plugin, el servicio D3, BookingScheduler ni los endpoints D2,
bookings y leads. No hay migraciones/seeders ejecutados contra la base real.

## Archivos de esta subfase

Produccion y esquema:
- app/Http/Controllers/Api/ContactMessageController.php
- app/Http/Middleware/ContactMessageProtocol.php (nuevo)
- app/Http/Requests/StoreContactMessage.php (nuevo)
- app/Services/ContactMessageReceiver.php (nuevo)
- app/Observers/ContactMessageObserver.php (log seguro)
- bootstrap/app.php (solo condiciones de la ruta de contactos)
- database/migrations/2026_10_28_000000_add_contact_message_id_to_integration_request_receipts_table.php (nueva)

Testing y documentacion:
- phpunit.xml y tests/TestCase.php
- tests/Support/MySqlIsolation.php y tests/run-mysql.php (nuevos)
- tests/Feature/Api/ContactMessageReceptionTest.php (nuevo)
- tests/Concurrency/mysql-contact-messages.php (nuevo)
- tests/Feature/Api/ContactMessageCustomFieldsTest.php
- tests/Feature/CustomerAuthorizationTest.php
- tests/Feature/Api/BookingCustomFieldsTest.php
- tests/Feature/Filament/BookingInfolistTest.php
- tests/Feature/InteractionOriginalDataTest.php
- tests/Feature/SourceOpeningHoursConfiguratorTest.php
- tests/Feature/CrmAuthorizationTest.php
- docs/contact-reception-d41.md (nuevo)

## Antes de produccion

1. Coordinar actualizacion de Connector: JSON, campos admitidos, UUID persistido
   por envio y reintentos, limites, tipos nativos y manejo 401/409/413/415/422/429.
2. Revisar y aplicar las migraciones pendientes C1/D2/D3/D4.1 y el catalogo de
   permisos D3 por un procedimiento aprobado. La nueva recepcion necesita las
   tablas de recibos y columnas de contacto de esas fases.
3. Resolver por separado el rollback historico y repetir la suite completa en
   MySQL: no hay una regresion global completamente aprobada aun.
4. Verificar cache compartida, limites PHP/proxy, tokens y prueba real Connector
   contra un entorno de staging. No se ha realizado ningun despliegue.
