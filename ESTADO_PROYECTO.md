# Estado del proyecto — AulaSender

Última actualización: 2026-11-23.

## Fase 1 — Auditoría inicial y fundamentos

**Estado: implementada y verificada en Docker.**

### Implementado

- PHP 8.2 con conexión PDO centralizada, consultas preparadas y errores de
  conexión registrados sin exponer detalles al usuario.
- Esquema MySQL inicial para usuarios y auditoría.
- Login y logout con Argon2id, CSRF, sesiones protegidas, vencimiento por
  inactividad configurable, roles administrador/operador y auditoría.
- CLI para crear el primer administrador; solicita la contraseña sin incluirla
  en argumentos ni mostrarla cuando se ejecuta en una terminal compatible.
- CLI para restablecer la contraseña de un administrador activo, solicitándola
  de forma oculta y sin exponerla en el comando.
- Dockerfile PHP-FPM, Nginx, MySQL 8 y volúmenes persistentes.
- Compose base con MySQL, PHP-FPM y Nginx. El healthcheck de MySQL espera a que
  la cuenta y la tabla inicial de AulaSender estén disponibles antes de iniciar
  la aplicación.
- Pruebas automatizadas de sesión/CSRF y de autenticación integrada con MySQL.
- La prueba de autenticación comprueba que la contraseña nueva funciona y la
  anterior deja de ser válida después de un restablecimiento.
- Vistas mínimas para login y panel provisional, sin métricas ficticias.
- README con alcance, arranque, estructura, fases y límites funcionales.

### Verificación realizada

- `docker compose up -d --build`: build y arranque correctos; MySQL quedó
  saludable y el login respondió.
- Inicialización del SQL y creación del administrador mediante el CLI.
- Login/logout HTTP: éxito con credenciales correctas; CSRF inválido rechazado;
  logout GET rechazado; login/logout registrados en auditoría.
- Reinicio de MySQL: el usuario creado permaneció en la base de datos.
- `php tests/auth_session_test.php` y
  `docker compose exec aulasender_app php tests/auth_integration_test.php`:
  aprobados.
- `php -l` en todos los archivos PHP: sin errores.
- Ambos archivos Compose resuelven los tres servicios base. La variante
  `external-evolution` todavía no conecta ni prueba una Evolution externa.
- Los recursos temporales de las pruebas se eliminaron. Después se creó el
  `.env` local (ignorado por Git) y se levantó el stack de desarrollo en
  `http://localhost:3005`; el login responde HTTP 200. El administrador inicial
  se administra mediante los comandos CLI documentados en el README.

## Fase 2 — Contactos e importaciones

**Estado: implementada y verificada para la base interna de AulaSender.**

La aplicación tiene su propia base MySQL persistente (`aulasender_db`/volumen
`db_data`). Los archivos CSV/XLSX son fuentes para cargar contactos a esa base;
no se necesita una base escolar externa para el flujo actual.

- CRUD de contactos con búsqueda, filtros, paginación y revisión explícita de
  coincidencias antes de conservar registros con teléfonos repetidos.
- Normalización E.164, incluyendo formatos mexicanos actuales y heredados.
- Exclusiones persistentes, visibles en contactos e importaciones.
- Carga, validación, mapeo de columnas, vista previa y confirmación de CSV/XLSX.
  Los archivos tienen límite de 10 MB y las hojas límite de 10,000 filas.
- Los duplicados se omiten por defecto; conservarlos separados exige
  confirmación. No se fusionan ni eliminan registros automáticamente.
- Esquema aditivo para contactos, fuentes, importaciones y exclusiones.
- Pruebas automatizadas de normalización, modelos/contactos y flujo CSV/XLSX.
- Verificación actual: lint de 32 archivos PHP y las tres pruebas de Fase 2
  aprobadas; las rutas login/contactos/importaciones respondieron HTTP 200/302
  (login disponible; las rutas privadas redirigen a autenticación).
- La migración del conteo de exclusiones se ejecutó dos veces sobre la base
  activa y fue inocua al repetirse.
- Fuera del alcance actual: conexión a una base escolar externa. No existe una
  fuente externa configurada y no se asume ni modifica ningún sistema escolar.

## Fase 3 — Evolution API

**Estado: integración integrada implementada y verificada con una instancia
WhatsApp vinculada y webhook aceptado. Modalidad externa no verificada.**

- Cliente HTTP con autenticación `apikey`, validación de respuestas y sin
  reintentos automáticos; endpoints de conexión, instancia, QR, estado,
  reinicio, cierre de sesión y webhook basados en la documentación de Evolution
  API 2.3.8.
- La creación de instancia envía la integración requerida
  `WHATSAPP-BAILEYS`; un intento real identificó el 400 por omitir este campo,
  y la prueba del cliente ahora verifica el valor.
- La detección de instancias reconoce el formato v2.3.8 (`name` en el nivel
  superior) y el formato anidado anterior. Esto evita intentar recrear una
  instancia ya existente y permite solicitarle un QR nuevo.
- Configuración de modalidad integrada o externa desde el panel administrador.
  Las credenciales se cifran con `APP_KEY`; la API Key no se entrega a la vista.
- El modo integrado permite guardar sin URL ni API Key externas; prueba de
  integración del controlador aprobada con rollback de los datos de prueba.
- Compose integrado con Evolution API 2.3.8 fijada por digest y PostgreSQL,
  Redis y volúmenes propios; no se publican sus puertos.
- Nginx resuelve el servicio PHP-FPM mediante DNS interno de Docker para evitar
  errores 502 cuando la aplicación se reconstruye y cambia de IP.
- Endpoint webhook con token secreto en encabezado, límite de tamaño, tipos de
  evento acotados, retención y deduplicación idempotente.
- Pruebas automatizadas del cliente, cifrado, configuración, autenticación e
  idempotencia de webhook aprobadas.
- La pila integrada quedó levantada en Docker; PostgreSQL y Redis están
  saludables. La solicitud autenticada `GET /instance/fetchInstances`
  respondió HTTP 200. La instancia `aulasender` quedó en estado `open`, que
  confirma la conexión con WhatsApp.
- Evolution aceptó la configuración real del webhook con su esquema anidado
  `webhook`; se limitó a los eventos de conexión y QR.
- Tras los ajustes, las pruebas del cliente y del controlador pasan; PHP
  reconoce la instancia existente y consulta su estado sin recuperar ni
  registrar el QR.
- Al reconstruir PHP-FPM se observó un 502 por una IP de upstream de Nginx
  obsoleta; se corrigió la resolución dinámica y se verificó tras recrear PHP.
- Los secretos faltantes de Evolution se generaron en `.env`, que está
  excluido de Git; sus valores no se imprimieron ni se añadieron al repositorio.
- Se reemplazó una `APP_KEY` inválida por una Base64 válida de 32 bytes. No
  había credenciales Evolution guardadas que pudieran depender de la clave
  anterior.
- La modalidad externa requiere URL y credenciales autorizadas; no se probó
  contra una instancia real.
- No se ha implementado envío de campañas. No se declara funcional ningún
  envío de WhatsApp.

## Fase 4 — Campañas

**Estado: implementada y verificada en Docker (pruebas unitarias, de
integración y de flujo HTTP). Ningún mensaje de WhatsApp ha sido enviado.**

### Implementado

- Esquema aditivo `database/005_fase4_campanas.sql`: tablas `campanas` y
  `campana_destinatarios`; no altera las tablas de las fases anteriores.
- CRUD de campañas en `/campanas.php` y `/campana.php` con búsqueda, filtro
  por estado y paginación. Solo se editan borradores; solo se eliminan
  borradores o campañas canceladas.
- Plantillas con las variables `{{nombre}}`, `{{matricula}}`, `{{carrera}}` y
  `{{periodo}}` (máximo 4000 caracteres). Se rechazan variables desconocidas,
  espacios internos y marcadores vacíos; las variables sin dato se sustituyen
  con texto vacío y se valida que el mensaje final no quede vacío.
- Selección de destinatarios por filtros (nombre contiene, carrera exacta,
  periodo exacto, solo con matrícula). Al preparar la campaña se respetan las
  exclusiones activas, se deduplican teléfonos repetidos y se materializa el
  mensaje ya renderizado por destinatario, junto con los conteos de
  destinados/excluidos/duplicados.
- Ciclo de estados: `borrador → en_revision → autorizada → cancelada`
  (prever `en_envio`, `pausada` y `completada` para la Fase 5). Devolver a
  borrador descarta la selección; volver a preparar la reconstruye.
- Autorización explícita: requiere rol administrador, casilla de confirmación
  y guarda quién, cuándo y con qué nota. Todas las acciones se registran en
  auditoría.
- `campana_destinatarios` queda diseñada como cola MySQL para el worker de la
  Fase 5 (`pendiente/en_proceso/enviado/fallido/omitido`, contadores de
  intentos, sello de envío y último error). En esta fase ningún destinatario
  avanza de `pendiente`.
- Navegación actualizada (panel, contactos, importaciones, Evolution) y
  documentos del panel sin cifras inventadas.

### Verificación realizada

- `php -l` en todos los archivos PHP nuevos: sin errores.
- Migración 005 aplicada sobre la base activa del stack de desarrollo; las
  tablas quedaron disponibles.
- `tests/variables_mensaje_test.php`: extracción, validación y renderizado de
  plantillas, incluidos los rechazos (4001 caracteres, variables inexistentes,
  marcadores con espacios o vacíos).
- `tests/campanas_integration_test.php`: creación, filtros, deduplicación,
  exclusiones, renderizado por contacto, bloqueo de edición fuera de borrador,
  devolución a borrador, autorización, prohibición de eliminar campañas
  autorizadas, cancelación con omisión de pendientes y limpieza de datos de
  prueba.
- Flujo HTTP completo con sesión de administrador en `localhost:3005`:
  anónimo redirige a login; creación de campaña, preparación, autorización,
  cancelación y estados correctos en base de datos; variable inválida
  respondió 422; CSRF inválido respondió 403. Los datos de prueba se
  eliminaron al terminar.
- Regresión: las suites de las fases 1 a 3 volvieron a aprobarse.

## Fase 5 — Cola MySQL y worker de envíos

**Estado: implementada y verificada en Docker con envíos simulados y con un
envío REAL controlado al propio número vinculado (2026-11-23): entregado, con
`message_id` registrado.**

### Implementado

- Migración aditiva y reejecutable `database/006_fase5_cola.sql`: columnas de
  bloqueo (`bloqueado_por/en/hasta`), `evolution_message_id`, `incierto`,
  `delay_segundos` por campaña y sellos `iniciada_en/finalizada_en`; índice de
  reclamo. Verificada aplicada dos veces seguidas sin efectos colaterales.
- `EvolutionApiClient::enviarTexto()` para `POST /message/sendText/{instance}`
  con validación local de número (E.164) y longitud del mensaje; exige el
  identificador de mensaje confirmado.
- Clasificación de fallos en `GatewayEvolution`: 4xx (salvo 429) es
  permanente; 429 es reintentable; 5xx, errores de red, 2xx sin id o
  excepciones inesperadas se tratan como **inciertos** y nunca se reenvían a
  ciegas (evita duplicados).
- `ColaEnvios`: reclamo atómico con `FOR UPDATE OF d SKIP LOCKED` (probado con
  dos conexiones concurrentes: filas distintas, sin bloqueo), backoff
  exponencial para reintentos, recuperación de destinos abandonados
  (`en_proceso` con bloqueo caduco → `fallido` + `incierto`), cierre de
  campañas sin trabajo pendiente y barrido de campañas colgadas.
- `workers/send_worker.php` (CLI): verificación de instancia `open` con caché
  de 30 s, ritmo de envío configurable, modo `--loop` o pasada única,
  `--lote/--campana/--max-reintentos/--abandono-segundos` y `--simular` para
  pruebas sin contactar Evolution.
- Servicio `aulasender_worker` en Compose bajo perfil `worker` (no arranca por
  defecto). Puede escalarse a varios contenedores.
- Pausa/reanudación de campañas y panel de progreso (enviados, pendientes,
  fallidos, inciertos) en el detalle; nuevos estados `en_envio`, `pausada` y
  `completada` operativos. `WORKER_SEND_DELAY_SECONDS` agregado a `.env`.
- Auditoría `campana_completada` registrada por el worker (sin usuario).

### Verificación realizada

- Suite completa aprobada dentro del contenedor: `evolution_send_test.php`,
  `cola_envios_integration_test.php`, `worker_e2e_test.php` (simulación ok,
  corte con recuperación incierta, fallo permanente, agotamiento de reintentos
  con backoff y cierre de campañas) más las pruebas de las fases 1 a 4 sin
  regresión.
- Renderizado de la vista de detalle verificado para estados autorizada,
  en_envio y pausada (incluye botón de pausa/reanudación y aviso de inciertos).
- Lint de todos los PHP de `app/`, `public/`, `tests/` y `workers/`: sin
  errores. Ambos archivos Compose resuelven servicios; el perfil `worker`
  aparece solo cuando se activa.
- Los datos de prueba se eliminaron de la base (campañas, destinos, contactos,
  usuarios y auditoría de prueba); no quedaron envíos pendientes.
- **Verificado con envío real (2026-11-23):** campaña de un destino con el
  propio número vinculado; el worker del perfil `worker` la reclamó, envió y
  registró el `message_id` devuelto por Evolution 2.3.8 (objeto Baileys
  crudo, id en `key.id`; el cliente ahora acepta también `data.key.id` y
  lista de mensajes). El destinatario confirmó la recepción.
- La primera prueba, antes de ajustar el parser de respuesta, dejó el destino
  como **incierto** sin reenviar (comportamiento de seguridad correcto); se
  resolvió manualmente con confirmación del destinatario y auditoría.
- En modo `--loop` el worker queda a la espera sin salirse; el log solo avisa
  en cambios de estado (sin spam).
- Precaución documentada: detener el worker antes de ejecutar las suites que
  crean campañas autorizadas (comparten la misma cola).
- **Aún sin verificar:** worker contra Evolution externa y scheduler de
  campañas programadas.

## Fase 6 — Dashboard e historial

**Estado: implementada y verificada en Docker. Sustituye el panel provisional
por métricas reales; conserva la advertencia de que el envío real sigue sin
haber sido verificado.**

### Implementado

- Migración aditiva y reejecutable `database/007_fase6_dashboard.sql`
  (índices `enviado_en` y `actualizado_en`); aplicada dos veces seguidas sin
  efectos colaterales.
- `DashboardController` + vista: contactos (total/disponibles/excluidos/
  recientes), importaciones de 30 días, campañas por estado, métricas globales
  de mensajes (enviados, fallidos, inciertos, pendientes, hoy, semana, % de
  éxito), serie diaria de 14 días (enviados vs. fallidos, sin huecos
  inventados), campañas recientes con barra de progreso y últimos 10 eventos
  de auditoría. El estado del número de WhatsApp solo es visible para
  administradores.
- `HistorialController` + vista `/historial.php`: listado paginado de cada
  destino con campaña, estado (incluido el pseudo-estado *incierto*),
  intentos, mensaje de error, sello de envío e id de Evolution; filtros por
  campaña, estado, rango de fechas y búsqueda; exportación CSV (UTF-8 con BOM,
  tope de 100 000 filas) auditada como `historial_exportado`.
- Navegación unificada (Panel, Contactos, Campañas, Historial y WhatsApp para
  administradores) en todas las pantallas.

### Verificación realizada

- `php -l` sin errores en `app/`, `public/`, `tests/` y `workers/`.
- `tests/dashboard_historial_test.php`: deltas reales de métricas globales y
  serie diaria, conteos por estado, campañas recientes con progreso, filtros
  del historial (campaña/estado/incierto/fechas/búsqueda), paginación,
  exportación CSV (BOM, cabecera y filas correctas), auditoría reciente y
  renderizado completo de dashboard e historial con sesión simulada.
- Flujo HTTP de extremo a extremo con sesión real: login, creación,
  preparación, autorización, ejecución del worker en modo simulado, aparición
  del envío en el historial, descarga del CSV (`text/csv`, una fila de datos)
  y cierre "completada" en el detalle. Datos de prueba eliminados después.
- Regresión: las 14 suites de pruebas de las fases 1 a 6 aprobaron.

## Mejoras de usabilidad (post-Fase 6, verificadas en local)

- **Ajustes de marca** (`/ajustes.php`, solo admin): paleta semántica única
  centralizada en `app/Views/layouts/paleta.php` (gris = inactivo, ámbar =
  espera decisión, azul = autorizado/en cola, índigo = worker en marcha,
  verde = terminó, rojo = falla/cancela), usada por las 7 pantallas. Color de
  marca configurable (7 presets + selector libre con vista previa en vivo y
  restaurable) que tiñe navegación, botones principales y pasos mediante
  variables CSS (`Marca::estilosCss()`). Tabla `ajustes_app` (migración 008,
  reejecutable). **No es multitenant**: la marca aplica a toda la instalación
  (una instancia = una escuela). Prueba `marca_ajustes_test.php` aprobada.

- **Navegación unificada**: barra compartida (`app/Views/layouts/nav.php`)
  idéntica en las 7 pantallas — Panel, Contactos, Importaciones, Campañas,
  Historial y WhatsApp (esta solo a administradores) — con la sección actual
  resaltada (`aria-current`).
- **Guía «¿Cómo funciona AulaSender? 4 pasos»** en el panel (subir contactos →
  escribir campaña → preparar/autorizar → envío automático), con aviso de
  vinculación pendiente cuando WhatsApp no está conectado.
- **Asistente de campaña en 5 pasos** en su detalle: semáforo de pasos,
  «Guardar borrador» y «Preparar destinatarios y revisar» como botones reales
  (sin trucos JS), banner de «qué se enviará y a cuántos», tarjeta de
  autorización destacada con instrucciones + copiar enlace para operadores,
  estados post-autorización con enlaces directos al historial. El listado de
  campañas indica en cada fila qué falta o qué está ocurriendo.
- **Conexión de WhatsApp rediseñada**: estado tipo semáforo con lenguaje llano,
  acción principal única según el caso, QR con guía paso a paso (vincular
  dispositivo, caducidad ~30 s, regeneratorio), configuración técnica plegada
  con tarjetas de modalidad, acciones avanzadas colapsadas y cada una con su
  explicación. El número vinculado se muestra formateado
  (`TelefonoNormalizer::paraMostrar()`, con pruebas).
- **Plantilla de importación descargable**: `/plantilla_importacion.php`
  (requiere sesión) entrega `plantilla_contactos.csv` con BOM UTF-8; el archivo
  base vive en `ejemplos/importacion_contactos.csv` y fue validado contra el
  importador real (5/5 filas listas, mapeo automático). Botón visible en la
  pantalla y tabla de columnas reconocidas.
- **Asistente de importación en 4 pasos**: indicador de progreso (subir →
  asignar columnas → revisar → terminar), resumen claro de «qué pasará si
  confirmas», casilla de duplicados que solo aparece si hay duplicados, botón
  de confirmación con el número exacto de contactos a agregar, ajuste de
  mapeo sobre una vista previa existente y pantalla final con acciones
  siguientes (ver contactos / crear campaña / importar otro).
- **Eliminar contactos**: acción con confirmación y auditoría
  (`contacto_eliminado`); el historial de campañas conserva su copia del
  destino (clave externa SET NULL). Se distingue en la interfaz Excluir
  (no enviar, conservar) de Eliminar (borrar de la lista). Prueba añadida a
  `contactos_integration_test.php`.
- Verificación: rutas con sesión real (login → eliminar → desaparece;
  importaciones renderiza asistente y plantilla; anónimo no descarga la
  plantilla → 302). Regresión de fases 1-6 aprobada. Datos de prueba sin
  residuos.

## Pendiente antes de producción

- Pruebas del worker en modalidad Evolution externa cuando se configure y se
  autorice.
- Scheduler de campañas programadas (si se confirma esa necesidad).
- Pruebas integrales, despliegue VPS, HTTPS, respaldos, recuperación y
  documentación operativa.
- El adaptador de base escolar externa no se requiere para el flujo acordado:
  CSV/XLSX alimentan la base interna. Solo se añadirá si se confirma esa
  necesidad y se proporcionan los parámetros autorizados del motor externo.

## Fases siguientes

- **Fase 2:** CRUD y flujo CSV/XLSX a la base interna implementados y probados.
- **Fase 3:** integración local implementada y verificada, incluyendo
  vinculación y webhook. Modalidad externa pendiente de validación autorizada.
- **Fase 4:** campañas implementadas y probadas (borrador, variables,
  selección, autorización); envíos reales habilitados solo con la Fase 5.
- **Fase 5:** cola y worker implementados; probados en simulación y con un
  envío real controlado entregado. Falta modalidad externa y scheduler.
- **Fase 6:** dashboard e historial implementados y probados con métricas
  reales de la base.
- **Fase 7:** pruebas integrales, seguridad, despliegue y documentación
  operativa.

Fuera de alcance: CRM escolar, pagos, inscripciones, gestión académica,
chatbot, respuestas automáticas, IA conversacional y múltiples números activos.
