# Referencias públicas: fase 1

Esta fase añade persistencia; no activa V2 ni cambia las respuestas V1, estados,
recibos históricos, etiquetas RES-ID o Aurora Connector. No rellena históricos.

Tablas: public_reference_prefixes (reserva histórica), public_reference_settings
(prefijo vigente por categoría) y public_references (registro inmutable).
Los prefijos iniciales son CON, SOL y RES. No hay interfaz de configuración aún.

HasPublicReference envuelve el guardado Eloquent de nuevos ContactMessage,
Interaction de origen booking y Booking en una transacción. Cubre create,
save, saveQuietly y las vías actuales API, Filament y BookingScheduler.
Los cambios de registros antiguos no generan referencias. Las escrituras masivas
insert/upsert/SQL no son vías de creación autorizadas de entidades referenciables:
no ejecutan el generador. Los importadores futuros deberán usar el guardado normal.

Los índices únicos de código y entidad y los triggers MySQL protegen la reserva,
incluso frente a modificaciones/borrados masivos del registro central. Los triggers
de inserción de entidades rechazan IDs que permanecen reservados tras eliminarse.
Los IDs tampoco pueden reasignarse mediante el guardado de modelos existentes.
No truncar tablas de entidades ni reiniciar sus AUTO_INCREMENT tras emitir códigos.
No borrar el registro central como operación de limpieza. Conserva identificadores,
no nombres, emails ni contenido personal.

## Comprobaciones aisladas

Desde la raíz CRM, con MySQL disponible:

    php tests/run-mysql.php --filter PublicReferencesTest
    php tests/run-mysql.php --filter 'ContactMessageReceptionTest|BookingRequestEndpointTest|ManualBookingSafetyTest|PendingBookingManagementTest'
    php tests/run-mysql.php --concurrency

El runner verifica testing y una base aleatoria exclusiva antes de migrar. Nunca
usar directamente PHPUnit con la base de desarrollo. El worker nuevo únicamente
se lanza desde la prueba y vuelve a verificar ese aislamiento; usa dos conexiones
independientes y fuerza el mismo primer candidato para comprobar la colisión.

## Preparación de una prueba manual de migración en desarrollo

Estos pasos son para el propietario y requieren autorización independiente; no se
han ejecutado sobre la base real durante el desarrollo de esta fase:

1. Preparar backup y copia de prueba de los datos. Verificar DB_HOST/DB_DATABASE
   efectivos sin publicar credenciales. Mantener Connector y CRM productivos intactos.
2. Revisar migrate:status y el SQL de la migración nueva mediante migrate --pretend
   con --path=database/migrations/2026_11_11_000000_create_public_references.php.
3. Confirmar MySQL y permisos CREATE/ALTER/TRIGGER; validar en la copia aislada.
4. Solo con autorización, ejecutar migrate para la migración pendiente.
5. Comprobar tres tablas, índices, FKs, triggers y las tres configuraciones iniciales.
   Los registros antiguos deben seguir sin referencia; no debe haber backfill.
6. Crear contacto y solicitudes request_only/date_only/time_slots; verificar CON/SOL
   en public_references y respuestas V1 exactas, sin crear Booking al recibir SOL.
7. Crear reserva manual y desde solicitud; comprobar RES independiente y SOL intacta.
   La etiqueta visual RES-ID anterior permanece sin cambios en esta fase.
8. Reintentar el mismo UUID; comprobar respuesta original y una sola referencia.
9. Eliminar una entidad de prueba; verificar reserva del código y rechazo al reutilizar
   su ID. No realizar estas pruebas sobre registros activos o de producción.

El down elimina la infraestructura y sus reservas: no usar rollback después de
emitir referencias que deban conservarse. Una reversión de código no debe eliminar
las tablas ni los recibos. La recuperación de DDL fallido debe revisarse antes de
reintentar: MySQL no hace atómica una migración con múltiples instrucciones DDL.

La referencia se consulta como relación publicReferenceRecord o atributo
public_reference; no se añade a appends ni a respuestas API durante esta fase.
No autoriza acceso público ni permite consultar estados sin permisos CRM.
