# Autorizacion CRM: C2.2 y C2.3

## Alcance y estado de seguridad

C2.2 prepara roles, permisos, policies y acceso al panel. C2.3 autoriza tambien
las operaciones manuales de BookingScheduler y las acciones de reservas/conversion.

Todos los puntos manuales reciben un actor User explicito; omitirlo produce una
denegacion incluso si hay una sesion Admin. El actor se recarga desde la base de
datos. La actualizacion compara los cambios efectivos sobre la reserva bloqueada
y vuelve a comprobar permisos antes de guardar. Filament toma el actor de la
sesion del servidor; no admite un actor ni contexto de sistema enviado en el payload.

Operator puede crear pendientes con o sin propuesta, tambien desde una interaccion.
No puede editar reservas existentes ni confirmar. Admin y Manager pueden confirmar,
reprogramar y cancelar respetando las validaciones del scheduler. Crear confirmada
requiere crear pendiente y confirmar; cambiar un horario al confirmar requiere
ademas reprogramar. Cambios de servicio/fuente/modo/politica son cambios de
planificacion y requieren tambien reprogramar.

Eliminar, reasignar Customer, cambiar la interaccion vinculada o la fecha original,
volver manualmente de confirmada a pendiente y marcar manualmente realizada no
estan autorizados. No se crean permisos nuevos para esas operaciones. Las fixtures
que antes reasignaban clientes o marcaban realizada preparan ahora sus datos de
forma explicita o utilizan la finalizacion automatica.

C2.4 centraliza las escrituras manuales de Customer y editNotes en CustomerManager.
El LeadController antiguo se conserva como integracion por token; sus riesgos
y el trabajo futuro se documentan en customer-authorization-c24.md.

No se ha activado autorizacion estricta global ni un before que permita todo a
Admin. Los observers conservan validaciones de negocio y operaciones de sistema.

## Catalogo (guard web)

| Permiso | Admin / Manager | Operator |
| --- | --- | --- |
| interactions.view | Si | Si |
| bookings.view | Si | Si |
| customers.view | Si | Si |
| bookings.create-pending | Si | Si |
| bookings.confirm | Si | No |
| bookings.reschedule | Si | No |
| bookings.cancel | Si | No |
| customers.update | Si | No |
| customers.create | Si | No |
| interactions.update | Si | No |

Los dos ultimos permisos son compatibilidad explicita: mantienen el alta actual
de Customer y la gestion de estado/notas de interacciones para Admin/Manager.
La creacion manual de interacciones estaba incompleta y permanece denegada.
Operator tiene reservas existentes en solo lectura a nivel de pagina estandar.
Eliminar, restaurar, replicar, reordenar y asociar/desasociar quedan denegados en
las policies de estos modelos, incluso para Admin. Cancelar no es eliminar.
Las policies no sustituyen fechas, conflictos ni transacciones del scheduler.

## Inicializacion segura

RolesSeeder crea el catalogo y los tres roles de forma idempotente. Solo reconcilia
sus permisos propios sobre estos roles; conserva permisos ajenos, otros roles y
todas las asignaciones usuario-rol. No modifica usuarios ni supone que ID 1 sea Admin.

DatabaseSeeder incluye RolesSeeder para instalaciones nuevas. El seeder general
incluye tambien catalogos comerciales; no usarlo para actualizar una instalacion
existente. Para inicializar solo autorizacion, el comando previsto es:

```powershell
php artisan db:seed --class=RolesSeeder
```

Este comando NO se ha ejecutado en la base real durante C2.2.

### Instalaciones existentes: antes de activar el nuevo acceso

1. Hacer copia de seguridad y revisar acceso CLI independiente del panel.
2. Inventariar usuarios y sus roles. Estas consultas Tinker son de solo lectura:

```php
use App\Models\User;
use App\Support\CrmPermissions;

User::doesntHave('roles')->get(['id', 'name', 'email']);
User::whereDoesntHave('roles', fn ($q) => $q->where('guard_name', 'web')
    ->whereIn('name', CrmPermissions::ROLES))->get(['id', 'name', 'email']);
User::with('roles:id,name,guard_name')->get(['id', 'name', 'email']);
```

3. Revisar tambien permisos directos y roles multiples: un usuario con Manager y
   Operator se considera Manager; no hay un rol primario automatico.
4. Inicializar el catalogo mediante RolesSeeder, sin cambiar roles de usuarios.
5. Para cada cuenta verificada, asignar el rol acordado mediante CLI o un Admin
   existente. Ejemplo ilustrativo, NO automatico:

```php
$user = User::where('email', 'cuenta-verificada@example.com')->sole();
$user->assignRole('admin'); // Solo si esa cuenta ha sido expresamente designada.
```

6. Verificar al menos un Admin conocido y los accesos Manager/Operator antes de
   activar el codigo. Los usuarios sin rol aprobado recibiran 403, incluso en local.

No usar syncRoles para inicializar usuarios existentes. assignRole conserva los
roles previos; cualquier retirada de un rol exige revision explicita.
Los formularios administrativos de usuarios existentes conservan su comportamiento
previo de sustitucion de rol cuando un Admin guarda deliberadamente esa cuenta.

### Instalaciones nuevas

Ejecutar la instalacion y seeders en el entorno nuevo, crear la primera cuenta y
asignar explicitamente Admin a esa cuenta identificada. No se crea ni promueve
una cuenta por numero de ID. Las instalaciones existentes no se modifican con este
procedimiento durante el desarrollo.

## Compatibilidad y trabajo pendiente

- C2.3 implementada: createManual, createFromInteraction, updateManual, confirm,
  scheduleAndConfirm y delete tienen autorizacion. Las acciones personalizadas y
  las opciones de estado reflejan las mismas capacidades; una llamada manipulada
  tambien debe ser denegada antes de escribir o emitir eventos.
- C2.4 implementada para escrituras manuales de Customer, incluidas notas. La API
  antigua no cambia; ver [auditoria y limites](customer-authorization-c24.md).
- API por token y procesos internos no deben interpretarse como usuarios anonimos
  con permiso universal ni romperse por falta de una sesion web.
- Las fixtures de regresion usan un Manager real con permisos inicializados. No se
  concede ningun permiso artificial a usuarios sin rol ni se eleva la factory general.

## Procesos internos e integracion

createRequest y createTimeSlotBooking mantienen la entrada de integracion con
Source, llamada por el controlador que valida el token. No aceptan el actor ni un
selector de contexto manual/sistema enviado por el visitante. No cambian endpoints.
completeIfFinished conserva una transicion cerrada: solo confirmadas cuyo fin ya
paso. El comando automatico la invoca sin permisos humanos. No se expone como una
accion web ni se utiliza como sustituto de updateManual. El observer de Calendar
conserva sus actualizaciones tecnicas despues del commit.

El harness MySQL crea permisos y un Manager solamente en su esquema aislado; los
workers reciben el identificador de esa fixture en su archivo interno de pruebas,
nunca desde el cuerpo de una peticion publica. Las carreras de confirmacion
utilizan ese actor explicito.
