# AulaSender

Plataforma web independiente para administrar campañas institucionales por
WhatsApp, orientada al seguimiento de solicitudes de fichas escolares. El MVP
se limita a contactos, importaciones, campañas, envíos y auditoría; no es un
CRM escolar.

**Estado:** Fases 1-6 implementadas y probadas en Docker. Fase 5 verificada
también con un **envío real controlado** (2026-11-23) al propio número
vinculado: campaña autorizada → worker Docker → WhatsApp entregado y
`message_id` registrado. La modalidad externa de Evolution sigue sin probarse.
Consulta [ESTADO_PROYECTO.md](ESTADO_PROYECTO.md) para el alcance exacto de
las pruebas y lo que sigue pendiente.

## Alcance y arquitectura

- PHP 8.2, MVC propio, PDO y MySQL 8.
- Nginx sirve `public/`; PHP-FPM ejecuta la aplicación.
- MySQL no publica un puerto al host.
- `db_data` conserva la base de datos y `app_storage` conserva sesiones,
  archivos y logs.
- AulaSender usa su propia base MySQL persistente. Contactos e importaciones
  CSV/XLSX están implementados en Fase 2: los archivos solo cargan datos a esa
  base; no se necesita una base escolar externa.
- Evolution API cuenta con configuración integrada/externa, gestión de
  instancia y webhooks. Campañas (Fase 4), cola MySQL con worker de envíos
  (Fase 5) y dashboard e historial (Fase 6) están implementados.

Fuera de alcance: inscripciones, pagos, gestión académica, chatbot,
respuestas automáticas, IA conversacional y múltiples números simultáneos.

## Requisitos

- Docker Desktop con Docker Compose v2.
- Puerto `3005` disponible (o un `APP_PORT` distinto).

## Arranque

En PowerShell:

```powershell
Copy-Item .env.example .env
notepad .env
```

Define valores propios para `DB_PASSWORD` y `DB_ROOT_PASSWORD`; no dejes los
campos requeridos vacíos.

```powershell
docker compose up -d --build
docker compose ps
docker compose exec aulasender_app php bin/create_admin.php "Tu Nombre" admin@tuescuela.edu
```

El comando solicita la contraseña en la terminal. Después abre
`http://localhost:3005`. Para detener el stack sin borrar datos:

```powershell
docker compose down
```

Si no recuerdas la contraseña del administrador, restablécela sin escribirla
en el comando:

```powershell
docker compose exec aulasender_app php bin/reset_admin_password.php admin@tuescuela.edu
```

La entrada no muestra caracteres mientras escribes; pulsa Enter al terminar.

Prueba local de CSRF y vencimiento de sesión:

```powershell
php tests/auth_session_test.php
```

Prueba de integración de autenticación contra la base de datos inicializada:

```powershell
docker compose exec aulasender_app php tests/auth_integration_test.php
```

Pruebas de Fase 2 (normalización, contactos/exclusiones y CSV/XLSX):

```powershell
docker compose exec aulasender_app php tests/phone_normalizer_test.php
docker compose exec aulasender_app php tests/contactos_integration_test.php
docker compose exec aulasender_app php tests/importador_contactos_test.php
```

El Compose base levanta `aulasender_db`, `aulasender_app` (PHP-FPM) y
`aulasender_web` (Nginx). El worker de envíos se añade con
`--profile worker` (ver Fase 5); el scheduler programático aún no existe. La
Evolution integrada se agrega mediante el Compose de Fase 3 descrito abajo.

## Contactos e importaciones (Fase 2 verificada)

Abre `http://localhost:3005/contactos.php` para administrar contactos o
`/importaciones.php` para cargar archivos. Cada contacto admite **Editar**,
**Excluir** (dejar de enviarle, conservando el registro) y **Eliminar**
(borrarlo de la lista con confirmación; los envíos ya realizados en el
historial conservan su copia del nombre y teléfono). Formatos aceptados:
**CSV o XLSX**
con una fila de encabezados; máximo 10 MB, 10,000 filas y 50 columnas; usa la
primera hoja del libro y detecta el delimitador CSV (`,` `;` tabulación `|`).
Los teléfonos se normalizan a E.164 (espacios, paréntesis o guiones no
importan). Los duplicados se omiten salvo confirmación explícita de
conservarlos separados; las exclusiones persistentes se respetan y nunca se
fusionan ni eliminan contactos.

En `/importaciones.php` hay un botón **«Descargar archivo de ejemplo»**
(`/plantilla_importacion.php`, requiere sesión) que entrega
`plantilla_contactos.csv` con BOM UTF-8 y las columnas reconocidas:
`nombre`* y `telefono`* obligatorios; `matricula`, `carrera` y `periodo`
opcionales. También acepta alias comunes (celular, whatsapp, alumno, ciclo,
programa…) sin distinguir acentos ni mayúsculas; si la columna no se detecta
sola, se asigna a mano en el paso 2. El mismo archivo base vive en el
repositorio: [`ejemplos/importacion_contactos.csv`](ejemplos/importacion_contactos.csv).

La base de datos de la aplicación es MySQL y persiste en el volumen Docker
`db_data`. El CSV/XLSX es únicamente una fuente de carga hacia las tablas
internas de contactos e importaciones. No se requiere ni se configura una base
escolar externa; esa integración solo se añadirá si posteriormente existe esa
necesidad y se conocen sus datos técnicos.

## Evolution API (Fase 3)

La integración se implementó para Evolution API 2.3.8. La pila integrada usa
PostgreSQL y Redis propios de Evolution, separados de MySQL de AulaSender, y
almacena sus datos en volúmenes persistentes. Los puertos de Evolution y sus
dependencias no se publican al host.

### Modalidad A: Evolution integrada en Docker

1. Genera secretos localmente; estos comandos solo imprimen valores y no
   modifican archivos. `APP_KEY` se genera desde el contenedor de la aplicación
   y se necesita tanto para el modo integrado como para el externo:

   ```powershell
   docker compose exec aulasender_app php bin/generate_app_key.php
   docker compose exec aulasender_app php bin/generate_evolution_secrets.php
   ```

2. Copia los valores generados a `.env` como `APP_KEY`,
   `EVOLUTION_AUTHENTICATION_API_KEY` y `EVOLUTION_POSTGRES_PASSWORD`.
   Conserva `.env` fuera del repositorio. Usa secretos nuevos y propios.
3. Levanta la modalidad integrada:

   ```powershell
   docker compose -f docker-compose.yml -f docker-compose.evolution.yml up -d --build
   ```

4. Entra al panel como administrador en
   `http://localhost:3005/evolution.php`, selecciona **Evolution integrada en
   Docker**, guarda el nombre de instancia y usa **Probar API** o **Crear
   instancia**.

El endpoint autenticado de listado de instancias respondió HTTP 200 durante
una prueba local de la pila 2.3.8. Después se vinculó la instancia `aulasender`;
Evolution confirmó el estado `open` y aceptó la configuración del webhook.
La modalidad externa aún no se ha probado con una instancia autorizada.

### Modalidad B: Evolution externa

Levanta solo el Compose base. En `http://localhost:3005/evolution.php`, como
administrador, selecciona **Evolution externa**, introduce la URL alcanzable
desde el contenedor `aulasender_app`, la API Key y el nombre de instancia, y
guarda. La URL debe ser HTTPS en producción. La API Key se cifra con `APP_KEY`,
no se muestra de nuevo ni se envía al navegador.

La opción `docker-compose.external-evolution.yml` no instala ni configura una
instancia externa; el modo externo se establece desde el panel.

Pruebas automatizadas de Fase 3:

```powershell
docker compose exec aulasender_app php tests/evolution_api_client_test.php
docker compose exec aulasender_app php tests/evolution_settings_integration_test.php
docker compose exec aulasender_app php tests/evolution_controller_integration_test.php
```

### Migración y límites

Los SQL de `database/` se ejecutan automáticamente solo al inicializar un
volumen MySQL vacío. Para una instalación existente, aplica
`database/004_fase3_evolution.sql` una vez antes de usar el panel:

```powershell
Get-Content .\database\004_fase3_evolution.sql | docker compose exec -T aulasender_db sh -lc 'mysql -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE"'
```

Los webhooks aceptados se autentican mediante un encabezado secreto y se
registran de forma idempotente. El panel gestiona conexión y QR. La gestión de
campañas (borrador, variables, destinatarios y autorización) se implementó en
la Fase 4; el envío de mensajes sigue sin existir y corresponderá al worker de
la Fase 5. No se ha probado una instancia externa.

## Campañas (Fase 4)

Entra como administrador u operador a `http://localhost:3005/campanas.php`.
El ciclo de una campaña es:

1. **Borrador:** nombre y mensaje con variables `{{nombre}}`,
   `{{matricula}}`, `{{carrera}}` y `{{periodo}}` (máximo 4000 caracteres).
   Se rechazan variables desconocidas o mal escritas.
2. **Preparar destinatarios:** aplica los filtros (nombre contiene, carrera
   exacta, periodo exacto, solo con matrícula), respeta las exclusiones,
   deduplica teléfonos iguales y materializa cada mensaje ya renderizado en
   `campana_destinatarios`. La campaña pasa a *en revisión* con sus conteos.
3. **Autorización explícita:** solo un administrador, con casilla de
   confirmación y nota opcional, puede dejar la campaña como *autorizada*.
   Cada acción queda registrada en auditoría.
   **Desde la Etapa 2 hay un paso previo obligatorio:** alguien debe pulsar
   «Confirmo que revisé estos N destinatarios» en la ficha de la campaña. Eso
   guarda `revision_hash`, huella de la **lista materializada** (conteo + teléfono
   + mensaje renderizado de cada fila), y `autorizar()` la exige. Motivo:
   `preparar()` hace `DELETE` + reinserción de los destinatarios mientras la
   campaña está en *en revisión*; sin el sello, la lista podía cambiar entre que
   alguien la miraba y que un administrador la autorizaba (se firmaba un número,
   no una lista). El botón de autorizar aparece bloqueado hasta confirmar la
   revisión, y si la lista cambia después el sello queda **obsoleto**.
   `preparar()` y `volverBorrador()` limpian el sello. El worker y `ColaEnvios` no
   intervinieron: `ColaEnvios::reclamar()` sigue sin conocer `contactos`.
4. **Cancelación/eliminación:** una campaña puede cancelarse en cualquier
   momento; los destinos pendientes quedan `omitido` y los ya iniciados
   registran su resultado. Solo se eliminan borradores y canceladas.

**No se ha ejecutado ningún envío real.** `campana_destinatarios` funciona como
cola MySQL para el worker de la Fase 5 (estados `pendiente/en_proceso/enviado/
fallido/omitido` con contadores de intentos, bloqueo y sello de envío).

Para una instalación existente, aplica la migración aditiva una vez:

```powershell
Get-Content .\database\005_fase4_campanas.sql | docker compose exec -T aulasender_db sh -lc 'mysql -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE"'
```

Pruebas automatizadas de Fase 4:

```powershell
docker compose exec aulasender_app php tests/variables_mensaje_test.php
docker compose exec aulasender_app php tests/campanas_integration_test.php
```

## Worker de envíos (Fase 5)

La cola vive en `campana_destinatarios`. El worker (`workers/send_worker.php`)
solo procesa campañas **autorizadas**; reclama destinos con
`SELECT … FOR UPDATE OF d SKIP LOCKED` (MySQL 8), de modo que pueden correr
varios workers sin duplicar envíos. Por destino registra: intento, resultado
(`enviado` / `fallido` / `omitido`), identificador del mensaje devuelto por
Evolution, y marca `incierto` cuando el resultado no se pudo confirmar — esos
**nunca se reenvían automáticamente** para no duplicar mensajes; quedan a
revisión manual.

Reglas de seguridad implementadas:

- Ningún envío sin campaña en estado `autorizada` (autorización explícita de
  un administrador).
- El worker verifica que la instancia esté `open` antes de enviar (caché de 30 s).
- Ritmo de envío: `WORKER_SEND_DELAY_SECONDS` (≥5 s recomendado; respetar las
  políticas de WhatsApp, no reducir para evadir límites).
- Reintentos solo para rechazos explícitos de límite de tasa (HTTP 429).
- Cancelar/pausar una campaña en envío detiene nuevos reclamos; lo ya enviado
  no se retira.
- **Si cae la base, el worker se recupera solo.** `Database::reconectar()`
  descarta el handle PDO para que el siguiente ciclo abra uno nuevo. Sin esto, un
  reinicio de MySQL (mantenimiento, OOM, arranque del host) dejaba al worker en
  `--loop` como zombi: el singleton reutilizaba una conexión muerta y todos los
  intentos fallaban con `2006 MySQL server has gone away`, atascando las campañas
  autorizadas indefinidamente y sin más aviso que líneas de ERROR en el log. La
  cobertura incluye también la consulta de estado de la instancia, cuyo `catch`
  tragaba el error de base y hacía `continue` sin llegar nunca al manejador general.
  Está cubierto por `tests/worker_reconexion_test.php`, que mata la conexión del
  worker desde `SHOW PROCESSLIST` y exige que complete la campaña después: sin el
  fix, esa prueba falla (verificado por control negativo).
- **Tras actualizar el código del worker hay que reiniciarlo**
  (`docker compose restart aulasender_worker`): es un proceso largo que carga el
  script una sola vez.

Ejecución manual (una pasada sobre lo pendiente):

```powershell
docker compose exec aulasender_app php workers/send_worker.php
```

Worker permanente en Docker (no arranca por defecto; perfil `worker`):

```powershell
docker compose -f docker-compose.yml -f docker-compose.evolution.yml --profile worker up -d --build
docker compose logs -f aulasender_worker
```

Opciones CLI: `--loop`, `--lote=N`, `--campana=ID`, `--max-reintentos=N`,
`--abandono-segundos=N`, `--delay-segundos=N`, `--poll-ms=N` y
`--simular=ok|reintentable|permanente|incierto|crash` (prueba sin contactar
Evolution ni WhatsApp).

Para una instalación existente, aplica la migración de la cola una vez:

```powershell
Get-Content .\database\006_fase5_cola.sql | docker compose exec -T aulasender_db sh -lc 'mysql -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE"'
```

Pruebas automatizadas de Fase 5 (usan `--simular`; no envían mensajes
reales). **Detén antes el worker del perfil `worker`**: las suites crean
campañas autorizadas y un worker en marcha reclamaría esos destinos de prueba.

```powershell
docker compose --profile worker stop aulasender_worker
docker compose exec aulasender_app php tests/evolution_send_test.php
docker compose exec aulasender_app php tests/cola_envios_integration_test.php
docker compose exec aulasender_app php tests/worker_e2e_test.php
```

**Envío real verificado (2026-11-23):** prueba controlada autorizando una
campaña de un solo destino con el propio número vinculado; el worker lo envió,
Evolution confirmó (con `message_id` capturado) y el mensaje fue recibido en
el teléfono. Nota técnica: Evolution 2.3.8 (Baileys) devuelve el objeto crudo
de WhatsApp; el cliente acepta el id en `data.key.id`, `key.id` o en lista de
mensajes. Si un 2xx no confirma el id, el destino queda **incierto** y a
revisión manual — nunca se reenvía a ciegas (esta ruta se ejercitó en la
misma prueba antes de ajustar el parser).

## Dashboard e historial (Fase 6)

`http://localhost:3005/dashboard.php` muestra métricas leídas de la base:
contactos (totales, excluidos, recientes), importaciones de 30 días, campañas
por estado, mensajes enviados/fallidos/inciertos/pendientes con porcentaje de
éxito, serie diaria de actividad (14 días), campañas recientes con barra de
progreso y actividad de auditoría. El estado de la instancia de WhatsApp se
muestra solo al administrador.

`http://localhost:3005/historial.php` lista cada envío con filtros (campaña,
estado —incluido el pseudo-estado *incierto*—, rango de fechas de envío y
búsqueda por contacto/teléfono/campaña), paginación y **exportación CSV**
(UTF-8 con BOM, hasta 100 000 filas; la exportación queda auditada).

Para una instalación existente, aplica la migración de índices una vez:

```powershell
Get-Content .\database\007_fase6_dashboard.sql | docker compose exec -T aulasender_db sh -lc 'mysql -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE"'
```

Prueba automatizada de Fase 6:

```powershell
docker compose exec aulasender_app php tests/dashboard_historial_test.php
```

## Ajustes de marca y colores (solo administrador)

`http://localhost:3005/ajustes.php` permite personalizar el **color de marca**
de toda la instalación: 7 presets institucionales o selector libre con vista
previa en vivo, botón para restaurar el tema por defecto (gris pizarra) y
registro en auditoría. El color tiñe la pestaña activa de la navegación, los
botones principales y los pasos de las guías mediante variables CSS
(`app/Services/Marca.php`, tabla `ajustes_app` vía
`database/008_ajustes.sql` — aplícalo en instalaciones existentes con el mismo
mando de migración usado para 005/006/007).

La **paleta de estados es fija y semántica** (definida en
`app/Views/layouts/paleta.php`) para que signifique lo mismo en cualquier
pantalla: gris = inactivo, ámbar = espera una decisión humana, azul =
autorizado/en cola, índigo = worker en marcha, verde = terminó bien, rojo =
falló o se canceló.

**Aclaración de alcance:** el sistema **no es multitenant**. Un despliegue =
una escuela, una base, un número de WhatsApp. La personalización de color es
por instalación (la administra su propio administrador), no por tenant.

Prueba automatizada:

```powershell
docker compose exec aulasender_app php tests/marca_ajustes_test.php
```

## Aspirantes (Etapa 1)

Captación de personas interesadas en ingresar, digitalizando el formato en papel.
Vive **separada de los contactos** por una razón concreta: `Campana::preparar()`
selecciona `FROM contactos` y, sin filtros, la condición base es `1 = 1`; cualquier
fila añadida ahí entraría automáticamente en las campañas de alumnos.

Rutas (`http://localhost:3005`):

| Ruta | Para qué |
|---|---|
| `/aspirantes.php` | Listado con búsqueda (nombre, teléfono, escuela), filtros por estado y carrera, e indicadores |
| `/aspirante_nuevo.php` | Captura rápida para eventos: nombre, escuela de procedencia, teléfono y carreras de interés |
| `/aspirante.php?id=N` | Ficha: carreras, historial, cambio de estado, próxima acción y autorización de WhatsApp |

Detalles de comportamiento:

- **Campos:** solo los del formato (nombre*, escuela de procedencia, teléfono*,
  carreras de interés). Se registran además, automáticos, `creado_en` y `creado_por`.
  No hay correo, matrícula ni domicilio.
- **Catálogo:** `carreras` (13 filas sembradas en `database/009_aspirantes_carreras.sql`).
  El UNIQUE juega con la colación `utf8mb4_unicode_ci`, ya insensible a acentos y
  mayúsculas. Retirar una carrera en uso está bloqueado por `ON DELETE RESTRICT`.
- **Teléfonos:** se conservan el original y la forma E.164, con el
  `TelefonoNormalizer` existente. Un número inválido se rechaza antes de guardar.
- **Duplicados:** `marca_captura = sha256(nombre plegado + teléfono E.164)`. La
  coincidencia exacta **advierte y pide confirmación explícita**; compartir teléfono
  (familias, dos candidatos) **no bloquea** y deja constancia en el historial. El
  plegado es una tabla fija de acentos, no `iconv()`, porque en Windows produce
  `Dise~no` y en Linux `Diseno`: la huella tiene que coincidir entre máquinas.
- **Seguimiento:** `aspirante_actividades` es **append-only** (la aplicación nunca la
  actualiza ni borra). Los cambios de estado usan verificación optimista
  (`WHERE id = :id AND estado = :esperado`): si otra persona modificó la ficha
  mientras tanto, se pide recargar en lugar de pisar el cambio.
- **Próxima acción:** `proxima_accion_at` solo ordena el filtro «Pendientes de hoy».
  **No hay recordatorios ni scheduler**: el proyecto no lo tiene y esta etapa no lo
  agrega.
- **Consentimiento:** `autorizacion_whatsapp` arranca en `no_autorizado` y **solo**
  cambia con una acción explícita en la ficha, que guarda fecha, usuario y medio
  (verbal/escrito/sistema) y exige una nota de evidencia. Ningún estado comercial
  implica autorización, y en esta etapa ningún aspirante puede entrar en una campaña.
   **Falta la redacción aprobada del aviso de privacidad:** el módulo registra el
   hecho, quién, cuándo y con qué medio, pero eso no sustituye al aviso. Mientras la
   universidad no apruebe el texto, la autorización queda operativa pero sin valor
   formal, y esa es la condición que bloquea la Etapa 3.
- **Conversión a contacto (Etapa 2).** Solo desde el estado **Inscrito** y por
  acción manual: no hay conversión automática ni gancho por cambio de estado.
  Si el teléfono **ya está en `contactos`, se enlaza** ese contacto y no se crea
  un duplicado; si no existe, se crea un contacto con nombre y teléfono del
  aspirante y `matricula`, `carrera` y `periodo` **vacíos a propósito** (el
  aspirante tiene N carreras de interés, no una carrera cursada: rellenarlo
  metería datos falsos en las campañas de fichas). La relación es **1:1**
  (`contacto_id` nullable + `UNIQUE`, MySQL admite N NULL): si otro aspirante ya
  ocupa ese contacto, se **rechaza** el vínculo y se avisa a quién pertenece, en
  lugar de fallar con un error de clave duplicada. Convertir dos veces es
  inofensivo (CAS sobre `contacto_id IS NULL`). Borrar el contacto libera el
  vínculo sin borrar el expediente del aspirante.
  Consecuencia que hay que tener presente: al existir el contacto, esa persona
  **entra en el universo de las campañas de alumnos** (recordar que `preparar()`
  selecciona `FROM contactos`), por eso la conversión deja actividad y auditoría.

**Qué quedó intacto y qué no.** No se tocaron `contactos` (ni esquema ni código),
`campana_destinatarios`, `ColaEnvios`, `GatewayEvolution` ni `send_worker.php`.
`campanas` **sí** recibió columnas nuevas en la Etapa 2 (`revision_hash`,
`revision_usuario_id`, `revision_en`), todas `NULL` y aditivas: las campañas ya
existentes siguen comportándose igual hasta que alguien use la revisión.

Migraciones nuevas: `009_aspirantes_carreras.sql`,
`010_aspirantes_actividades.sql` y `011_aspirantes_conversion.sql`, aditivas y
reejecutables.

**Aplicarlas en una instalación existente.** `docker-entrypoint-initdb.d` solo actúa
con el volumen `db_data` vacío, así que en una base que ya existe hay que aplicarlas
a mano. **No uses el mando con `Get-Content ... | docker compose exec -T ...` que
aparece más arriba para 005/006/007/008**: en Windows PowerShell recodifica la
entrada y convierte los acentos en `?` (se comprueba con
`SELECT HEX(LEFT(nombre,6)) FROM carreras WHERE orden=1`; debe dar `44697365C3B16F`,
no `44697365 3F6F`). Copia el archivo al contenedor:

```powershell
docker compose cp database\009_aspirantes_carreras.sql aulasender_db:/tmp/009.sql
docker compose cp database\010_aspirantes_actividades.sql aulasender_db:/tmp/010.sql
docker compose cp database\011_aspirantes_conversion.sql aulasender_db:/tmp/011.sql
docker compose exec aulasender_db sh -lc 'for f in /tmp/009.sql /tmp/010.sql /tmp/011.sql; do mysql -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" --default-character-set=utf8mb4 "$MYSQL_DATABASE" < $f; done'
```

**Prueba automatizada.** `tests/aspirantes_integration_test.php` escribe y borra
filas, por lo que **se niega a correr contra la base de desarrollo**: aborta si el
esquema conectado no está en `ASPIRANTES_TEST_DBS` (por defecto `aulasender_test`).
Crea antes un esquema aislado dentro del mismo contenedor MySQL:

```powershell
docker compose exec aulasender_db sh -lc 'mysql -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" -e "CREATE DATABASE IF NOT EXISTS aulasender_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"'
docker compose cp database/. aulasender_db:/sql
docker compose exec aulasender_db sh -lc 'for f in /sql/*.sql; do mysql -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" --default-character-set=utf8mb4 aulasender_test < $f; done'
docker compose exec -e DB_DATABASE=aulasender_test aulasender_app php tests/aspirantes_integration_test.php
# Etapa 2: conversion y sello de revision (tambien requieren esquema aislado)
docker compose exec -e DB_DATABASE=aulasender_test aulasender_app php tests/aspirantes_conversion_test.php
docker compose exec -e DB_DATABASE=aulasender_test aulasender_app php tests/campana_revision_test.php
```

**Pendiente de etapas siguientes:** campañas dirigidas a aspirantes (bloqueadas hasta
aprobar la redacción del aviso de privacidad) y registro por NFC/QR con punto de
captación. La conversión a contacto ya está implementada en la Etapa 2.

## Seguridad aplicada (A4, A6, A7, A8)

Cuatro cierres sobre defectos encontrados en la auditoría. Cada uno tiene su
prueba y, donde era posible, **control negativo** (se verificó que la prueba falla
sin el arreglo).

**A4 — el worker sobrevive a la caída de MySQL.** `Database::reconectar()` descarta
el handle y el siguiente ciclo abre uno nuevo. Sin esto, un reinicio de MySQL dejaba
al worker zombi reintentando para siempre sobre una conexión muerta
(`2006 MySQL server has gone away`). Se cubren dos sitios: el lazo principal y la
consulta de estado de instancia, cuyo `catch` tragaba el error de base y hacía
`continue` sin llegar nunca al manejador general.
`tests/worker_reconexion_test.php` mata la conexión del worker desde
`SHOW PROCESSLIST` y exige que complete la campaña: sin el arreglo, falla.
**Al actualizar el worker hay que reiniciarlo** (`docker compose restart
aulasender_worker`): carga el script una sola vez.

**A6 — límite de intentos de login** (`app/Services/LimiteIntentos.php`, tabla
`intentos_login` vía `database/012_intentos_login.sql`). Tres niveles:
correo+IP (5), correo (8), IP (40), sobre una ventana de 15 minutos; ajustables por
`.env`. El umbral por IP va deliberadamente alto: tras puertos publicados de Docker
o un proxy que no reescribe, **todos los usuarios comparten IP** (se comprobó:
`auditoria.ip` solo registra `172.21.0.1`), así que un límite agresivo permitiría a
un atacante cerrar el acceso de toda la escuela.
Decisión documentada: el bloqueo es **fall-closed** — si falta la migración 012,
nadie puede iniciar sesión. Es incómodo pero correcto; desactivar el control en
silencio es la forma habitual de no arreglarlo nunca. **Aplica 012 antes de
desplegar esta versión.**
En CLI el limitador se omite a propósito: las suites de integración llaman a
`Auth::intentarLogin()` directo y su contrato no debe cambiar.
`tests/login_limite_test.php` comprueba por HTTP que bloquea, que **no cede ni con
la clave correcta**, que alternar mayúsculas no evade el contador (la colación de
`usuarios.email` es insensible), que se autodegrada al pasar la ventana y que un
usuario no paga los fallos de otro.

**A7 — cabeceras de seguridad** (`app/Services/CabecerasSeguras.php`, aplicadas
desde `config/bootstrap.php`): `X-Content-Type-Options`, `X-Frame-Options`,
`Referrer-Policy`, `Permissions-Policy`, `Content-Security-Policy` y
`Strict-Transport-Security` **solo sobre HTTPS** (mandarlo por HTTP puede bloquear
el acceso si falla un certificado).
Deuda conocida y anotada: el CSP incluye `'unsafe-inline'` en `script-src` porque
las vistas usan `onclick`/`onsubmit` en línea desde la Fase 1. Con esa cláusula el
CSP no mitiga un XSS inyectado; sí bloquea orígenes ajenos, marcos, objetos,
`base-uri` y destinos de formulario externos. Quitarla exige migrar esos
manejadores a eventos con nonce.
`tests/cabeceras_seguridad_test.php` verifica cabeceras en las 9 pantallas y que la
página de error también las lleva; la coherencia del CSP con los recursos reales se
comprobó enumerando las vistas (un solo origen externo, cero `<base>/<object>/<iframe>`,
QR como `data:` y formularios sin action externa).
**Tailwind sigue viniendo del CDN**: se evaluó autohospedarlo (451 KB de compilador
JIT en el navegador: más lento en un teléfono, y Tailwind lo declara no apto para
producción) y reescribir el CSS a mano (318 clases distintas más variantes
responsivas: reimplementar un framework y regressionar 9 pantallas). La opción
correcta es generar CSS estático con `tailwindcss` en el build, lo que añade una
dependencia de desarrollo y un paso nuevo al despliegue: **pendiente de decidir**.

**A8 — manejador global de errores** (`app/Services/ManejadorErrores.php`, instalado
en `bootstrap.php` y en modo JSON para el webhook). Cubre `set_exception_handler`
más un shutdown para errores fatales. Al navegador no le llega nunca el detalle
(nombres de tabla, rutas, datos); muestra un aviso en español con un
**código corto de 8 caracteres** que se cruza con `storage/logs/php-error.log`.
Base de datos caída devuelve 503, no 500. La respuesta de error bufferiza y descarta
el HTML a medias. En CLI conserva detalle completo y **código de salida 255**, que es
lo que PHP hacía antes: si no, las suites darían OK sobre errores reales.
`tests/manejador_errores_test.php` lo verifica en CLI y en un servidor real.

## Despliegue en VPS

Dominio de producción: **`admisionesudl.garciacore.com`** — ya está escrito en
`deploy/nginx-vps.conf`, `.env.production.example` y los comandos de esta sección.

Esquema: un solo VPS con Docker Compose, código clonado en `/var/www/jose/AulaSender`
(junto a `/var/www/jose/reservia`), nginx público del VPS terminando TLS y haciendo
proxy al contenedor. No se despliegan imágenes: `git pull` + `docker compose up -d`.
El nombre de proyecto está fijado con `name: aulasender` en `docker-compose.yml`, de
modo que los volúmenes de la base **no dependen del nombre de la carpeta**: mover o
renombrar el directorio no deja el proyecto con una base vacía.

**Acceso a GitHub desde el servidor.** El clon se hace con un alias de `~/.ssh/config`
y una *deploy key* de solo lectura del repositorio (el servidor nunca empuja:
`deploy/deploy.sh` solo hace `git fetch` y `git pull --ff-only`). En este servidor el
alias debe apuntar a **`ssh.github.com` puerto 443**, no a `github.com:22`: el tráfico
saliente por 22 está bloqueado y el error resultante (`Connection timed out`) no menciona
puertos. Los demás proyectos de la máquina ya usan esa forma.

```
Host github-aulasender-readonly
    HostName ssh.github.com
    Port 443
    User git
    IdentityFile ~/.ssh/id_ed25519_aulasender
    IdentitiesOnly yes
```

`IdentitiesOnly yes` es obligatorio cuando hay varias llaves en `~/.ssh/`: sin él SSH
prueba de todas en todas, GitHub corta la sesión y el mensaje es
`Too many authentication failures`, que tampoco dice cuál era el problema.

```bash
git clone git@github-aulasender-readonly:jgarciag2704/AulaSender.git
```

El URL del clon lleva la cuenta (`jgarciag2704/`); sin ella GitHub responde
`repository not found` y parece un problema de permisos.

**Puertos y exposición.** En producción el contenedor web publica `127.0.0.1:3010:80`
mediante `APP_BIND=127.0.0.1` y `APP_PORT=3010` (3010 para no chocar con los puertos
de los otros proyectos del servidor). El bind loopback NO se pone en el override de
Compose porque las listas de `ports` se **acumulan** al fusionar archivos: el
`0.0.0.0` del base seguiría expuesto igual. MySQL, PostgreSQL y Redis no publican
puerto. Verificado con `docker compose config`: un solo `host_ip`.

**Comandos (en el servidor, desde la raíz del repo):**

```bash
# una sola vez
sh deploy/crear-env.sh --puerto=3010        # genera secretos con openssl, sin contenedor
sudo chgrp www-data .env && sudo chmod 640 .env

# despues de que el stack este arriba (deploy.sh)
docker compose -f docker-compose.yml -f docker-compose.evolution.yml \
  -f docker-compose.production.yml --profile worker \
  exec aulasender_app php bin/create_admin.php "Nombre" correo@institucion.mx

# cada deploy
sh deploy/deploy.sh                 # git pull -> migraciones -> up -d -> verificacion
sh deploy/deploy.sh --sin-build
sh deploy/deploy.sh --solo-estado
```

`deploy/deploy.sh` combina los tres archivos compose (base + evolution + production) y
activa `--profile worker`: en producción el worker **debe** correr, porque es lo único
que envía las campañas autorizadas. No se puede desactivar el profile con
`profiles: []` en el override: se comprobó con `docker compose config --services` y el
servicio seguía sin aparecer (campañas autorizadas que nunca se envían).

**Migraciones.** `deploy/migrar.sh` ejecuta `database/*.sql` en orden alfabético y
registra cuáles aplicó en una tabla `migraciones` (archivo, cuándo, cuántas veces).
Aprovecha el directorio que el contenedor de la base ya monta y **no** consolida un
`migrate_prod.sql` aparte: un archivo duplicado puede quedarse atrás y produce
exactamente la pantalla en blanco ya padecida (código nuevo contra esquema viejo).
Cada SQL es reejecutable, así que correr el script en cada deploy es seguro y no
borra datos.

**Requisito duro de esta versión:** `012_intentos_login.sql` debe aplicarse **antes**
de levantar el código nuevo. El límite de intentos falla cerrado: si la tabla no
existe, **nadie puede iniciar sesión**. Es deliberado —desactivar el control en
silencio es la forma habitual de no arreglarlo nunca—, pero hay que saberlo. Usando
`deploy/deploy.sh` no ocurre, porque migra antes de reiniciar.

**IP del cliente.** `DireccionCliente::resolver()` usa `X-Forwarded-For` **solo** si el
peer inmediato está en `TRUSTED_PROXY_CIDRS`; si no, ignora la cabecera (contrario y
cualquiera fingiría su origen). Sin configurarlo, la auditoría y el límite de login
verán siempre la misma IP. La plantilla de nginx ya envía `X-Real-IP` y
`X-Forwarded-For`. Hay prueba (`tests/direccion_cliente_test.php`) de la suplantación
y de los CIDR IPv4/IPv6.

**Nginx del VPS.** `deploy/nginx-vps.conf` ya viene con el dominio, el puerto 3010 y la
sintaxis de **nginx 1.24** (`listen 443 ssl http2;`, que es la de Ubuntu 24.04). La forma
`http2 on;` llegó en 1.25.1 y en 1.24 da *unknown directive*; y no conviene tener ambas a
la vez porque nginx reporta *duplicate "http2" directive*.

**Orden obligatorio con el certificado.** El archivo referencia
`/etc/letsencrypt/live/.../fullchain.pem`, y **`nginx -t` falla si ese archivo no existe**
(no es una advertencia: no carga). Por eso no se puede copiar primero y pedir el
certificado después. La secuencia es:

1. Un bloque temporal **solo de puerto 80** para el dominio.
2. `certbot certonly --nginx` para que escriba los certificados en disco.
3. Recién entonces copiar `deploy/nginx-vps.conf` completo, que ya encuentra las llaves.

Si se omite el paso 2, `nginx -t` responde
`cannot load certificate ... No such file or directory` y todo apunta a que el problema es
la config, cuando es que el certificado todavía no existe.

**Logs.** `docker-compose.production.yml` fija `max-size: 10m` y `max-file: 3`. Sin esto el
driver `json-file` de Docker no tiene tope y `/var/lib/docker/containers/` crece hasta
llenar el disco; el sintoma suele ser MySQL cayendo sin explicación.

**Verificación tras desplegar:**

**Nombres de servicio.** Son `aulasender_app`, `aulasender_db`, `aulasender_web`,
`aulasender_worker` —no `app` ni `db`. Un `docker compose exec app` no encuentra el
servicio, no imprime nada y sale con éxito aparente; en el paso de verificación de
`deploy.sh` eso se traducía en un despliegue «verificado» que nunca verificó nada.
Si copias comandos de otro proyecto, revisa esto primero.

**Por qué `deploy/crear-env.sh` y no los scripts de `bin/`.** `bin/generate_app_key.php`
y `bin/generate_evolution_secrets.php` se corren con `docker compose exec`, pero el
contenedor no arranca sin el `.env` que esos scripts sirven a rellenar: es circular.
`crear-env.sh` genera los secretos con `openssl` en el host, se niega a sobreescribir un
`.env` existente y verifica que `APP_KEY` decodifique a los 32 bytes exactos que exige
`SecretCipher`. Los scripts de `bin/` siguen sirviendo para rotar valores **después** de
que el stack esté arriba.

**Permisos del `.env`.** La imagen PHP-FPM oficial fija `clear_env = no` en su
`docker.conf`, así que `env_file:` de Compose sí inyecta las variables al proceso de PHP
y la aplicación funciona aunque no pueda leer el archivo. Aun así conviene el
`chgrp www-data`: `config/env.php` también intenta abrirlo, y si no puede cada petición
deja un aviso en `storage/logs/php-error.log`.

```bash
docker compose --profile worker -f docker-compose.yml -f docker-compose.evolution.yml \
  -f docker-compose.production.yml ps
docker compose --profile worker -f docker-compose.yml -f docker-compose.evolution.yml \
  -f docker-compose.production.yml logs --tail 30 aulasender_app
curl -sI https://admisionesudl.garciacore.com/login.php | grep -i content-security-policy   # debe salir
curl -s -o /dev/null -w "%{http_code}\n" https://admisionesudl.garciacore.com/.env          # debe dar 4xx
curl -s -o /dev/null -w "%{http_code}\n" https://admisionesudl.garciacore.com/webhook_evolution.php  # 403: no se expone
```

**Respaldos.** Nada automático: manuales, antes de cada cambio. El volumen `db_data`
**nunca** se borra (`docker compose down -v` lo destruye).

```bash
docker compose exec -T aulasender_db sh -c \
  'exec mysqldump -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" --single-transaction \
   --routines --triggers "$MYSQL_DATABASE"' > backup_$(date +%F).sql
```

Practicar la restauración: un respaldo que nadie restauró no es un respaldo. Y el dump
no incluye la sesión de WhatsApp —si se pierde el volumen `evolution_instances` hay
que volver a escanear el QR.

**Pendiente de decisión (no hecho a propósito).** Tailwind sigue viniendo del CDN.
Autohospedar ese archivo son 451 KB de compilador JIT en el navegador (más lento en
un teléfono y Tailwind lo declara no apto para producción); reescribir el CSS a mano
son 318 clases con variantes responsivas. La vía correcta es generar CSS estático con
`tailwindcss` en el build, lo que añade una dependencia de desarrollo y un paso de
compilación: requiere tu aprobacion.

## Fases de desarrollo

1. **Fundamentos:** Docker/PHP/Nginx/MySQL, PDO, autenticación y auditoría — verificada.
2. **Contactos e importaciones:** CRUD y carga CSV/XLSX a la base interna — verificada.
3. **Evolution API:** configuración, cliente, instancia, QR y webhooks — integración local y vinculación verificadas; modalidad externa pendiente.
4. **Campañas:** borradores, variables, destinatarios y autorización explícita — implementada y probada; sin envíos reales.
5. **Worker:** cola MySQL, bloqueos, estados, reintentos seguros y recuperación — implementado y probado con simulación; envío real pendiente de verificación autorizada.
6. **Dashboard e historial:** métricas reales, filtros y exportaciones — implementado y probado.
7. **Pruebas y despliegue:** integración, seguridad, persistencia y documentación operativa.
8. **Aspirantes (Etapa 1):** catálogo de carreras, captura, seguimiento y consentimiento — implementado y probado.
9. **Aspirantes (Etapa 2):** conversión 1:1 a contacto y sello de revisión de listas de destinatarios — implementado y probado. Campañas con aspirantes y NFC siguen pendientes.
10. **Seguridad y fiabilidad:** reconexión del worker, límite de intentos de login, cabeceras HTTP y manejador global de errores — implementado y probado con control negativo. Queda pendiente la decisión sobre Tailwind y el `proxy` de IP real al pasar a producción.

No se avanza a otra fase hasta verificar la actual. Se respetarán las
exclusiones de destinatarios y las políticas de WhatsApp; no se implementarán
mecanismos para evadir límites o controles antispam.

## Estructura

```text
app/          Modelos, servicios, middleware y (en fases futuras) controladores/vistas
bin/          Herramientas CLI
config/       Bootstrap, entorno y base de datos
database/     SQL versionado por fase
docker/       PHP-FPM, php.ini y Nginx
public/       Document root
storage/      Sesiones, logs y archivos persistentes
tests/        Pruebas
workers/      Worker CLI de envíos (send_worker.php)
```
