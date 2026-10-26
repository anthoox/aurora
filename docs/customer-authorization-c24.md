# Customer: autorizacion manual y auditoria de integraciones (C2.4)

## Recorridos manuales protegidos

CustomerManager centraliza createManual, updateManual y la denegacion de
deleteManual. El actor User se pasa explicitamente desde la sesion del servidor;
no se obtiene de un campo del formulario ni se infiere de auth() cuando falta.
El actor se recarga y se comprueba CustomerPolicy con las capacidades ya existentes.

CreateCustomer y EditCustomer utilizan ese servicio. CustomerResource.editNotes
utiliza updateManual y comprueba tambien updateCustomer al mostrar/ejecutar la
accion. Operator puede leer las notas, pero no cambiarlas. El servicio vuelve a
autorizar al actualizar el registro bloqueado, incluso tras revocar el rol.

Campos manuales admitidos: first_name, last_name, email, phone e internal_notes.
Los campos desconocidos se rechazan, no se descartan. Los campos omitidos en una
actualizacion parcial permanecen iguales; null explicito permite vaciar los
opcionales. Email y nombre son obligatorios al crear. Email sigue siendo unico.
No hay escritura sobre reservas, interacciones, originales ni sus relaciones.

La accion Eliminar se retira de EditCustomer. CustomerPolicy/CrmPolicy deniegan
delete/deleteAny y el servicio nunca elimina. CustomersTable no tiene acciones
masivas de borrado y el Resource no declara una ruta de eliminacion. No se tocan
las restricciones de claves foraneas ni se ejecutan cascadas.

Los RelationManagers de la ficha gestionan interacciones/reservas: no contienen
formularios inline, Attach/Associate ni actualizacion de la identidad Customer.
Sus operaciones de Booking conservan el actor y el scheduler autorizado de C2.3.

## Integraciones: contrato preservado, no autorizacion de usuarios

Todas estas rutas autentican una Source activa mediante X-Aurora-Token. No son
endpoints internos de edicion del panel y no requieren un rol humano.

| Entrada | Identificacion | Escritura sobre Customer |
| --- | --- | --- |
| POST /api/v1/leads | email OR phone informado; primer resultado | Crea o actualiza first_name, last_name, phone y metadata. El email existente no cambia. |
| POST /api/contact-messages | firstOrCreate por email | Crea si falta; no actualiza al existente. Guarda identidad enviada en ContactMessage. |
| POST /api/bookings | email normalizado; equivalencias historicas LOWER(TRIM(email)) | Crea si falta; no actualiza al existente. Sigue creando Booking pendiente. |

Evidencia en LeadController.receive: token/fuente (lineas 20-23), validacion
(52-60), coincidencia (92-97), actualizacion (101-107) y creacion (109-115).
ContactMessageController.store: token (16-18), firstOrCreate (29-36).
BookingController.store valida el token y llama BookingScheduler.createRequest;
este reutiliza o crea Customer. Ninguno se ha modificado en C2.4.

### Riesgos pendientes de /api/v1/leads

- Coincidir por correo o telefono no acredita la identidad del remitente.
- El OR puede vincular un telefono compartido o datos de dos clientes distintos;
  no hay resolucion explicita del conflicto ni separacion de clientes por fuente.
- Un formulario con token valido puede sobrescribir nombre/apellidos/telefono.
- Apellidos, telefono o metadata ausentes pueden sobrescribir valores con null.
- Metadata se asigna desde la peticion; Customer no tiene un cast array declarado
  para ese atributo. Debe revisarse su serializacion en la futura integracion.
- Las validaciones antiguas no fijan los maximos 255 de identidad del resto de API.
- No se conserva en esa interaccion una copia de la identidad enviada y no hay
  transaccion conjunta para Customer + Interaction.

Por alcance, estos riesgos NO se corrigen ni se aplica CustomerManager a la API.
Las pruebas de caracterizacion verifican coincidencia por email y telefono y la
sobrescritura actual, incluidos nulls. Esto documenta compatibilidad, no recomienda
mantener esa politica para la futura recepcion WordPress.

### Trabajo futuro WordPress

Definir un contrato separado de solicitud: conservar ficha existente, identidad y
preferencias en Interaction, decidir normalizacion/colisiones y tratar reintentos.
Modificar /api/v1/leads requerira plan de compatibilidad propio. Los tokens de
fuente y los permisos humanos deben seguir siendo contextos separados.

## Verificacion

Las pruebas CustomerAuthorizationTest cubren roles, consulta, formularios, notas,
servicio directo, actor ausente, revocacion, payload manipulado, borrado denegado,
unicidad de email, ausencia de escrituras tras denegacion y relaciones intactas.
La integracion por token tiene pruebas de caracterizacion sin cambiar endpoints.

No se han ejecutado migraciones ni seeders sobre la base real. La validacion se
realiza con SQLite en memoria y un esquema MySQL nuevo con prefijo de pruebas.
CustomerAuthorizationTest supera 14 casos y 119 aserciones en ambos motores.
La suite completa supera 303 pruebas y 2004 aserciones en SQLite en memoria.
Usa RefreshDatabase para aislar cada caso con una transaccion. El intento inicial
con DatabaseMigrations ejecuto las aserciones, pero fallo en el rollback historico
de 2026_10_08_000000_add_availability_policy_to_bookings_table: MySQL impide quitar
bookings_active_duplicate_lookup_index porque lo necesita una clave foranea.
No se modifica esa migracion; su rollback requiere una revision independiente.
Las comprobaciones manuales en navegador quedan pendientes.
