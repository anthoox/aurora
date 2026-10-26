# D2: solicitudes de reserva como Interaction

## Contrato HTTP

POST /api/booking-requests. Content-Type application/json (charset permitido),
Accept que incluya application/json con calidad positiva, X-Aurora-Token exacto
de una Source activa e Idempotency-Key UUID obligatorio. No admite compresion,
parametros de consulta ni campos desconocidos. No utiliza permisos humanos.

Campos planos:

| Campo | Regla |
| --- | --- |
| first_name | string obligatorio, maximo 255 caracteres |
| last_name, phone | strings opcionales y nullable, maximo 255 |
| email | email obligatorio, maximo 255, recorte de espacios exteriores |
| service_id | entero JSON positivo; servicio asociado y pivot activo |
| booking_mode | request_only, date_only, time_slots |
| requested_date | Y-m-d; obligatorio en date_only y time_slots |
| requested_time | H:i; obligatorio solo en time_slots |
| message | string opcional y nullable, maximo 5000 caracteres |
| custom_fields | contrato CustomFields existente; opcional y nullable |

request_only admite fecha y hora ausentes o null. date_only admite hora ausente
o null. Otros valores temporales en esas modalidades se rechazan, incluso "".
No se admiten customer_id, source_id, status, origin_type, notes, starts_at,
ends_at ni availability_policy. No se descartan campos desconocidos.

La actividad efectiva del servicio se define por service_source.is_active:
Service no dispone actualmente de una columna global is_active. Las modalidades
reutilizan Service.supportedBookingModes(); time_slots requiere duracion positiva
en el pivot. No requiere que la franja siga libre ni que este abierta al recibir
la preferencia: la disponibilidad definitiva se comprueba en la confirmacion manual.

Europe/Madrid es la zona contractual. Una fecha pasada se rechaza; date_only
admite hoy. time_slots debe representar un instante futuro unico. Se rechazan
tanto las horas inexistentes del salto de primavera como las ambiguas de otono.
El contrato no incluye offset UTC para distinguir las dos ocurrencias de otono.

Ejemplo:

```json
{
  "first_name": "Maria",
  "last_name": "Lopez",
  "email": "maria@example.test",
  "phone": "+34 600 333 444",
  "service_id": 12,
  "booking_mode": "time_slots",
  "requested_date": "2026-11-16",
  "requested_time": "10:15",
  "message": "Preferencia original",
  "custom_fields": [
    {"id":"personas","label":"Personas","type":"number","value":0},
    {"id":"acepta","label":"Acepta","type":"checkbox","value":false}
  ]
}
```

Primera aceptacion y reintento identico: HTTP 201.

```json
{"message":"Solicitud recibida","data":{"interaction_id":123,"status":"nuevo","booking_mode":"time_slots"}}
```

La respuesta no contiene identidad, Customer ID, recurrencia ni historial.
400 JSON malformado; 401 credenciales invalidas; 406 Accept incompatible;
409 clave reutilizada con otro contenido o identidad historica ambigua;
413 cuerpo excesivo; 415 tipo/compresion no admitidos; 422 validacion;
429 frecuencia excesiva con Retry-After. Errores inesperados son genericos y
los logs propios solo incluyen la clase de excepcion, sin mensaje/SQL/token.

## Identidad y originales

Se recorta solo el email exterior. La copia submitted_email mantiene las
mayusculas; Customer nuevo recibe el email en minusculas. Los otros originales,
message y custom_fields conservan espacios y cadenas vacias admitidas.
La excepcion a TrimStrings/ConvertEmptyStringsToNull solo afecta esta ruta.

Customer se busca por LOWER(TRIM(email)), nunca por telefono. Cero coincidencias:
crear; una: reutilizar sin escribir ni limpiar campos; varias: 409 sin elegir.
No se cambian clientes historicos. Un conflicto de unicidad debido a otra
escritura se resuelve mediante lectura actual bloqueada; si no hay exactamente
una coincidencia, devuelve 409 sin filtrar datos.

Interaction guarda status nuevo, origin_type booking, cliente/fuente/servicio,
modalidad y preferencias, submitted_*, message y custom_fields de C1. El endpoint
no utiliza BookingScheduler ni escribe Booking ni genera eventos Google.
La conversion y confirmacion manual, permisos, disponibilidad y Calendar previos
permanecen intactos. El observer existente puede generar notificacion de lead
en la misma transaccion; un reintento no vuelve a crear la Interaction.

## Idempotencia, transacciones y retencion

La migracion aditiva crea integration_request_receipts e
integration_customer_email_locks. No altera tablas previas.

El recibo tiene unicidad real (source_id, operation, idempotency_key), operation
booking-request, UUID en minusculas, SHA-256 del contenido validado, referencia
logica interaction_id y respuesta JSON original. No almacena el payload completo.
Se canoniza el orden de claves de objetos, manteniendo orden de listas y tipos.
Los opcionales ausentes y null son equivalentes; "", null y [] son distintos.

Insertar el recibo y bloquearlo serializa los reintentos antes de crear resultados.
Misma clave y contenido distinto: 409. Claves distintas: solicitudes independientes.
La respuesta original se conserva aunque la Interaction cambie o pase su fecha;
el reintento no vuelve a validar disponibilidad/modalidad/preferencia temporal.
Si la fuente ya no autentica, sigue recibiendo 401.

Los recibos se retienen INDEFINIDAMENTE, superando 90 dias. No hay tarea de purga.
No deben eliminarse claves antiguas para habilitar nuevas solicitudes. Cualquier
archivado futuro debe mantener la clave unica, el hash y el resultado/tombstone.
No hay FK en cascada: eliminar fuente o resultado no borra recibos ni habilita
reutilizacion de claves. Si el resultado fue eliminado por otra via, el replay
sigue devolviendo el resultado logico original, sin recrearlo.

El mutex de email usa SHA-256 del email normalizado como PK, sin identidad en claro.
Serializa creaciones entre servicios/fuentes diferentes. Permanece almacenado;
no debe purgarse mientras existan transacciones competidoras. La unicidad del
email de Customer sigue siendo la ultima defensa ante escritores antiguos.

Toda escritura ocurre en una transaccion con hasta tres intentos ante deadlock.
Se usa el orden de bloqueo servicio -> fuente del scheduler existente, despues
mutex de email y clientes. Fuente/credencial y pivot se revisan dentro de la
transaccion. Los permisos del panel y CustomerManager manual no se aplican aqui.

## Limites y coordinacion con Connector

- Cuerpo real maximo 4194304 bytes (4 MiB), leido con limite antes de decodificar.
  No confia solo en Content-Length. JSON con profundidad maxima 64.
- Se mantiene tambien ValidatePostSize: el limite efectivo es el menor del CRM,
  PHP y servidor/proxy. Antes de activar, coordinar post_max_size y limites HTTP.
- 120 intentos/minuto por IP y 60/minuto por Source, incluidos reintentos.
  La IP se resume mediante hash en la clave de cache; nunca se usa el token.
  Requiere cache compartida persistente para varios workers/nodos; array solo
  se utiliza en pruebas. No es una cuota contable estricta frente a rafagas.
- CustomFields mantiene 50 campos, id 100, label 255, texto/textarea/select 5000,
  email/tel 255; number JSON finito, checkbox booleano JSON. No hay nuevos tipos.
- Cero, false y decimales se conservan. Los numeros usan la precision de PHP/JSON,
  no precision decimal arbitraria. El orden de claves de un objeto puede cambiar
  en MySQL JSON; el orden de campos y los tipos no deben cambiar.
- La prueba de limite combina los 50 valores de 5000 emoji escapados y etiquetas
  maximas; cabe en 4 MiB. Los espacios de relleno cuentan como bytes del cuerpo.
- No se implementan los limites internos de recuperacion de Connector, 128 bytes
  de texto numerico ni 1.25 MiB POST decodificado. Deben coordinarse en el plugin.

## Verificacion

Feature: tests/Feature/Api/BookingRequestEndpointTest.php. Ejecutar en SQLite en
memoria o un esquema MySQL EXCLUSIVO de pruebas; RefreshDatabase destruye/recrea
tablas del esquema seleccionado. Nunca seleccionar la base real.

Concurrencia: php tests/Concurrency/mysql-booking-requests.php. Crea un esquema
aurora_requests_test_* nuevo desde una conexion sin base seleccionada, migra solo
ese esquema y conserva esquema/informe para inspeccion. No usa roles/seeders.
Dos procesos y conexiones reales ejecutan el kernel HTTP. Repite tres veces cada
carrera: misma clave, misma clave con contenido diferente y creacion simultanea
del mismo email desde fuentes/servicios distintos. No contacta Google.

No se modifica Connector, ContactMessage, su conversion, leads ni bookings API.
La migracion se entrega sin ejecutar contra la base real; el nuevo endpoint
requiere que se aplique junto con la migracion C1 antes de su activacion.

Resultados ejecutados en desarrollo (2026-10-25): suite completa SQLite en
memoria, 350 pruebas y 2404 aserciones; bateria especifica MySQL aislado,
47 pruebas y 400 aserciones; harness MySQL, nueve carreras correctas (tres por
escenario). Pint y git diff --check correctos. Google esta simulado; no se ha
probado WordPress, transporte de red ni una cuenta Google real. No se ha
ejecutado la suite completa ni el harness previo de confirmaciones sobre MySQL.
