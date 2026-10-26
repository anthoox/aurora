# D3: conversion manual segura de contactos

## Recorrido

ContactMessageConverter.convert exige un User persistido explicito. No utiliza
auth() como fallback ni admite contexto de sistema. Se recarga el actor y se
autoriza con ContactMessagePolicy antes de escribir y despues de bloquear el
contacto. Admin/Manager necesitan contacts.convert; Operator y usuarios sin rol
no pueden convertir aunque reciban ese permiso directamente.

CrmPermissions incluye contacts.convert para Admin/Manager. RolesSeeder ya usa
este catalogo: no requiere cambios ni asigna roles a usuarios. El catalogo debe
inicializarse al activar D3, despues de aprobar el cambio; no se ha ejecutado
ningun seeder contra la base real. Sin permiso persistido, la conversion falla
cerrada. Crear un Customer nuevo sigue pasando por CustomerManager y exige
ademas customers.create de C2; reutilizar una ficha no exige crear otra.

ContactMessagePolicy conserva consulta con interactions.view y la gestion de
estados ordinarios de los roles que ya la tenian. Operator puede consultar y
gestionar estados ordinarios de contactos sin convertir; no puede convertir ni
modificar Customer. Los contactos convertidos, incluidos historicos, quedan de
solo lectura y no pueden eliminarse desde el panel. El servicio vuelve a revisar
la policy sobre el registro bloqueado. La accion Livewire tiene authorize y la
visibilidad no sustituye la autorizacion del servicio.

## Transaccion y relacion

La migracion nueva agrega contact_messages.interaction_id nullable, unico y FK
con restrictOnDelete. No inventa asociaciones para contactos historicos ni cambia
migraciones anteriores. El down elimina FK, indice unico y columna en ese orden
para ser compatible con MySQL y SQLite.

Se bloquea el servicio y se recarga/bloquea ContactMessage. Se comprueban tres
marcadores: interaction_id, converted_at y status convertido. Cualquiera impide
repetir conversion, aunque otro marcador sea historico o inconsistente. Dos
empleados compitiendo por el mismo contacto obtienen una conversion y un rechazo
controlado, nunca dos interacciones. No se infiere un resultado historico por
similitud de cliente/servicio/mensaje.

Se validan fuente y pivot activos, originales y servicio; se resuelve Customer;
se crea Interaction; se actualizan customer_id, interaction_id, status y
converted_at del contacto; se registra un evento converted con actor, IDs,
customer_id anterior y resolucion de fuente ausente. Todo, incluidas las
notificaciones de los observers existentes, queda en la misma transaccion.
Un fallo revierte los resultados parciales. Hay hasta tres intentos ante deadlock.

La FK restringe eliminar la Interaction enlazada; tambien puede impedir borrar
su Source/Customer por las cascadas historicas existentes. Es una proteccion
del vinculo y del historial. No se anaden cascadas ni borrados nuevos.

## Customer y originales

Se busca solo por LOWER(TRIM(email)), usando el mutex por hash de email de D2
sin cambiar su receptor ni endpoints. La PK del mutex y la unicidad del email
protegen creaciones concurrentes entre conversiones y solicitudes D2. Se usa
lectura actual bloqueada para resolver colisiones de unicidad con otros escritores.

Cero coincidencias: crear mediante CustomerManager. Una: reutilizar sin escribir
ningun dato maestro. Varias: error de validacion sin elegir. Telefono y antiguo
customer_id del contacto no son criterios de busqueda. customer_id del contacto
se alinea con la resolucion por email; el valor anterior queda registrado en el
evento. Las fichas anteriores o coincidentes por telefono no se sobrescriben.

Interaction recibe status nuevo y origin_type contact, ademas de cliente, fuente,
servicio y copias submitted_*, message y custom_fields. No recibe Booking ni
horario definitivo ni preferencias de reserva ficticias. No se llama al scheduler
ni a Google Calendar. La futura conversion manual a Booking sigue intacta.

La identidad, mensaje, custom_fields, fecha de recepcion y source_id del contacto
se conservan. C1 valida los originales sin limpiar valores: cero, false,
decimales, Unicode, vacios admitidos y espacios significativos se mantienen.
No se introduce un nuevo limite de 5000 sobre mensajes historicos: se copia el
texto existente completo. Custom_fields malformado o fuera de contrato se rechaza,
no se convierte silenciosamente a null. Nombre y email son obligatorios; los
opcionales pueden ser null. Identidad incompleta/invalida requiere revision.

Un email original con espacios exteriores no cumple la validacion email de C1:
se rechaza, no se recorta silenciosamente ni se modifica el contacto. La
normalizacion de busqueda mantiene compatibilidad con Customers historicos con
mayusculas o espacios. Los telefonos de mas de 255 son rechazados por la propia
columna MySQL; SQLite permite probar tambien el rechazo en el servicio.

## Fuente historica ausente

Cuando source_id es null, el formulario exige resolved_source_id, elegido
expresamente por Admin/Manager entre fuentes activas. El servicio comprueba el
servicio activo de esa fuente. Interaction usa la fuente elegida, mientras el
ContactMessage conserva source_id null como procedencia original. El evento
registra la resolucion. Si source_id existe, resolved_source_id no puede usarse
para sustituirlo. Fuente inactiva, inexistente o servicio ajeno se rechazan.

## Panel y estados

La accion muestra unicamente servicio y, si falta, resolucion de fuente. No admite
status, notas ni identidad enviados en su payload. Informa de exito y redirige a
Interaction; errores de validacion permanecen visibles con notificacion y no
crean resultados parciales. Errores inesperados muestran texto generico.

El formulario de edicion solo ofrece nuevo, respondido y archivado. Editar y
marcar respondido pasan por updateStatus autorizado y bloqueado. Estado convertido
solo se registra al convertir; cambiar status por si solo no puede simularlo.
El modelo impide transiciones incoherentes y alterar los marcadores persistidos.
La accion de borrado ordinario usa deleteUnconverted: bloquea y reautoriza para
que un formulario obsoleto no borre un contacto convertido por otro empleado.
El borrado previo de contactos sin convertir se conserva, sin ampliar permisos.
Una escritura SQL directa sigue estando fuera de las garantias de autorizacion
de servicios/panel; no hay endpoints nuevos de edicion ni cambios en las API.

ViewContactMessage conserva los originales y muestra el enlace a la Interaction.
Un contacto historico marcado convertido sin interaction_id muestra esa ausencia;
no se habilita una nueva conversion ni se reconstruye su relacion automaticamente.

## Verificacion y activacion

Feature: tests/Feature/ContactMessageConversionTest.php, con SQLite en memoria y
MySQL aislado. RefreshDatabase destruye/recrea tablas del esquema de pruebas: no
seleccionar nunca la base real. Comprueba roles, Livewire manipulado, actor
ausente/revocado, permisos, originalidad, origen ausente, duplicados, errores,
atomicidad y las restricciones FK/unique reales.

Concurrencia: php tests/Concurrency/mysql-contact-conversions.php. Genera un
esquema aurora_contacts_test_* nuevo, sin seleccionar la base real, y conserva el
informe/esquema. Usa dos procesos/conexiones, actores Admin/Manager y barreras.
Tres rondas de cada caso: mismo contacto, dos contactos con el mismo email y
conversion frente al endpoint HTTP D2. Google esta simulado, sin llamadas permitidas.

Para activar se requieren migraciones C1, D2 (mutex) y D3, y permiso contacts.convert
persistido por el catalogo existente. Ninguna se ha aplicado en la base real.
Se conservan A/B/C1/C2/D2 y la recepcion HTTP antigua de contactos. D4 sigue
pendiente: POST /api/contact-messages todavia crea/reutiliza Customer como antes.

Resultados ejecutados (2026-10-25): suite completa SQLite en memoria, 382 pruebas
y 2718 aserciones; bateria especifica MySQL aislado, 32 pruebas y 314 aserciones;
nueve carreras MySQL correctas (tres por escenario). Se comprobo ademas down/up
de la migracion D3 en MySQL aislado; el rollback SQLite se ejecuta en las pruebas
previas que utilizan DatabaseMigrations. Pint y git diff --check correctos.
No se ha probado WordPress, Google real, transporte HTTP por red ni la suite
completa en MySQL. El harness de confirmaciones de reservas no se ha repetido.
