<?php

declare(strict_types=1);

/**
 * Prueba de integración del módulo de aspirantes (Etapa 1).
 *
 * Corre contra una base AISLADA. Niega ejecutarse si el esquema conectado no es
 * de pruebas: el módulo escribe y borra filas, y las pruebas históricas del
 * proyecto limpian con DELETE sobre teléfonos, lo que en una base compartida
 * puede borrar datos reales.
 *
 *   docker compose exec aulasender_app php tests/aspirantes_integration_test.php
 */

require_once dirname(__DIR__) . '/config/bootstrap.php';

use App\Models\Aspirante;
use App\Models\AspiranteActividad;
use App\Models\AspiranteCarrera;
use App\Models\Carrera;
use App\Models\Usuario;
use App\Services\AspiranteRegistro;
use App\Services\AspiranteSeguimiento;
use App\Services\Database;
use App\Services\MarcaCaptura;

function assertAspirante(bool $condicion, string $mensaje): void
{
    if (!$condicion) {
        throw new RuntimeException($mensaje);
    }
}

/** Captura la excepción para comprobar rechazos. */
function esperaExcepcionAspirante(callable $accion, string $debeContener = ''): Throwable
{
    try {
        $accion();
    } catch (Throwable $exception) {
        if ($debeContener !== '' && !str_contains($exception->getMessage(), $debeContener)) {
            throw new RuntimeException(
                "El mensaje de error esperado no apareció. Se buscó: {$debeContener}. Se recibió: "
                . $exception->getMessage()
            );
        }
        return $exception;
    }
    throw new RuntimeException('Se esperaba un rechazo y la operación terminó bien.');
}

$pdo = Database::connection();

// --- Barrera de aislamiento: nunca contra una base real -------------------
$esquema = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
$permitidos = array_map('trim', explode(',', (string) env('ASPIRANTES_TEST_DBS', 'aulasender_test')));
if (!in_array($esquema, $permitidos, true)) {
    fwrite(STDERR, "ABORTADO: la conexión apunta al esquema '{$esquema}', que no está en la lista de bases de pruebas ("
        . implode(', ', $permitidos) . ").\n"
        . "Configura DB_DATABASE/DB_HOST hacia una base aislada antes de ejecutar esta prueba.\n");
    exit(1);
}

$token = bin2hex(random_bytes(6));
$telefono = '+5255' . random_int(10000000, 99999999);
$telefonoVecino = '+5255' . random_int(10000000, 99999999);
$registro = new AspiranteRegistro();
$seguimiento = new AspiranteSeguimiento();

$aspiranteIds = [];
$usuariosCreados = [];
// Se mide por DELTA, no por conteos absolutos: la base de pruebas puede tener
// filas de otras ejecuciones y una aserción absoluta la volvería frágil.
$aspirantesAntes = (int) $pdo->query('SELECT COUNT(*) FROM aspirantes')->fetchColumn();
$invariantesAntes = [
    'contactos' => (int) $pdo->query('SELECT COUNT(*) FROM contactos')->fetchColumn(),
    'campanas' => (int) $pdo->query('SELECT COUNT(*) FROM campanas')->fetchColumn(),
    'destinatarios' => (int) $pdo->query('SELECT COUNT(*) FROM campana_destinatarios')->fetchColumn(),
    'exclusiones' => (int) $pdo->query('SELECT COUNT(*) FROM exclusiones')->fetchColumn(),
    'fuentes' => (int) $pdo->query('SELECT COUNT(*) FROM fuentes_contactos')->fetchColumn(),
];

try {
    // Usuario propio: la prueba no debe depender de que exista un administrador
    // semilla (dependencia que hace frágil a otras suites del proyecto).
    $usuarioId = Usuario::crear(
        'Admin de prueba ' . $token,
        'aspirantes-' . $token . '@pruebas.invalid',
        bin2hex(random_bytes(16)),
        'administrador'
    );
    $usuariosCreados[] = $usuarioId;

    // ------------------------------------------------------------------
    // 1. Catálogo de carreras
    // ------------------------------------------------------------------
    $carreras = Carrera::listar();
    assertAspirante(count($carreras) === 13, 'El catálogo debe traer las 13 carreras sembradas, recibí ' . count($carreras));
    $nombres = array_column($carreras, 'nombre');
    foreach (['Diseño Gráfico', 'Psicólogo General', 'Ingeniería Industrial Administrativa', 'Contaduría'] as $esperado) {
        assertAspirante(in_array($esperado, $nombres, true), "Falta la carrera literal '{$esperado}'.");
    }
    assertAspirante($carreras[0]['nombre'] === 'Diseño Gráfico', 'El orden del catálogo debe respetar la siembra.');
    // La colación utf8mb4_unicode_ci hace el UNIQUE insensible a acentos y mayúsculas.
    // ids tomados del propio catálogo: los numéricos no son estables (el borrado
    // y la resiembra avanzada el AUTO_INCREMENT).
    $tresPrimeras = array_slice($carreras, 0, 3);
    $idsTres = array_map(static fn (array $c): int => (int) $c['id'], $tresPrimeras);
    assertAspirante(
        count(Carrera::idsValidosActivos($idsTres)) === 3,
        'idsValidosActivos debe devolver las carreras pedidas.'
    );
    $ordenRecibido = Carrera::idsValidosActivos(array_reverse($idsTres));
    assertAspirante($ordenRecibido === $idsTres, 'Debe devolver las carreras en orden de catálogo, no de llegada.');
    assertAspirante(Carrera::idsValidosActivos([999999]) === [], 'Un id inexistente no debe validarse.');
    assertAspirante(Carrera::idsValidosActivos([]) === [], 'Una selección vacía no debe consultar nada.');

    // ------------------------------------------------------------------
    // 2. Alta válida con carreras
    // ------------------------------------------------------------------
    $carreraComputacion = null;
    $carreraDerecho = null;
    foreach ($carreras as $carrera) {
        if ($carrera['nombre'] === 'Ingeniería en Computación') {
            $carreraComputacion = (int) $carrera['id'];
        }
        if ($carrera['nombre'] === 'Derecho') {
            $carreraDerecho = (int) $carrera['id'];
        }
    }
    assertAspirante($carreraComputacion !== null && $carreraDerecho !== null, 'Debe encontrar las carreras a usar.');

    $datos = $registro->preparar([
        'nombre' => '  Ana ' . $token . '  ',
        'telefono_original' => '(55) 1234-5678',
        'escuela_procedencia' => 'Preparatoria Oficial ' . $token,
        'carreras' => [(string) $carreraComputacion, (string) $carreraDerecho, (string) $carreraComputacion],
        'proxima_accion' => '2030-03-05',
    ]);
    $aspiranteIds[] = $id = $registro->registrar($datos, $registro->duplicados($datos), $usuarioId, false);

    $guardado = Aspirante::buscarPorId($id);
    assertAspirante($guardado !== null, 'El aspirante debe quedar registrado.');
    assertAspirante($guardado['nombre'] === 'Ana ' . $token, 'El nombre se guarda recortado.');
    assertAspirante($guardado['telefono_original'] === '(55) 1234-5678', 'Debe conservarse el teléfono tal como se dictó.');
    assertAspirante($guardado['telefono_normalizado'] === '+525512345678', 'Debe guardarse la forma E.164.');
    assertAspirante((int) $guardado['creado_por'] === $usuarioId, 'Debe guardarse qué usuario registró la captura.');
    assertAspirante(!empty($guardado['creado_en']), 'Debe guardarse la fecha de registro.');
    assertAspirante($guardado['estado'] === 'nuevo', 'El estado inicial debe ser nuevo.');
    assertAspirante(
        $guardado['autorizacion_whatsapp'] === 'no_autorizado',
        'El alta NUNCA puede autorizar WhatsApp por sí sola.'
    );
    assertAspirante($guardado['autorizacion_fecha'] === null, 'Sin autorización no debe haber fecha.');
    assertAspirante($guardado['proxima_accion_at'] === '2030-03-05 09:00:00', 'La próxima acción debe quedar a las 09:00.');

    $carrerasAspirante = AspiranteCarrera::porAspirante($id);
    assertAspirante(
        count($carrerasAspirante) === 2,
        'La carrera repetida en el formulario no debe duplicarse; hubo ' . count($carrerasAspirante)
    );
    assertAspirante(
        $carrerasAspirante[0]['nombre'] === 'Derecho' && $carrerasAspirante[1]['nombre'] === 'Ingeniería en Computación',
        'Las carreras deben listarse en orden de catálogo, no de llegada.'
    );

    $historial = AspiranteActividad::porAspirante($id);
    assertAspirante(count($historial) === 1, 'El alta debe dejar exactamente una actividad inicial.');
    assertAspirante($historial[0]['tipo'] === 'alta', 'La actividad inicial debe ser el alta.');
    assertAspirante(
        str_contains((string) $historial[0]['detalle'], 'Derecho'),
        'El alta debe listar las carreras marcadas.'
    );
    $audit = $pdo->prepare(
        "SELECT * FROM auditoria WHERE entidad = 'aspirantes' AND entidad_id = :id AND accion = 'aspirante_registrado' LIMIT 1"
    );
    $audit->execute(['id' => $id]);
    assertAspirante($audit->fetch() !== false, 'El alta debe quedar en auditoría.');

    // ------------------------------------------------------------------
    // 3. Altas inválidas: nada a medias
    // ------------------------------------------------------------------
    esperaExcepcionAspirante(
        static fn () => $registro->preparar(['nombre' => '   ', 'telefono_original' => '5512345678']),
        'nombre del aspirante es obligatorio'
    );
    esperaExcepcionAspirante(
        static fn () => $registro->preparar(['nombre' => 'Sin teléfono', 'telefono_original' => '12345']),
        'teléfono'
    );
    esperaExcepcionAspirante(
        static fn () => $registro->preparar(['nombre' => 'X', 'telefono_original' => '5512345678', 'carreras' => ['no-es-un-id']]),
        'selección de carreras no es válida'
    );
    esperaExcepcionAspirante(
        static fn () => $registro->preparar(['nombre' => 'X', 'telefono_original' => '5512345678', 'carreras' => [999999]]),
        'ya no está disponible'
    );
    $totalTrasRechazos = (int) $pdo->query('SELECT COUNT(*) FROM aspirantes')->fetchColumn();
    assertAspirante(
        $totalTrasRechazos === $aspirantesAntes + 1,
        'Los rechazos no deben dejar aspirantes parciales (antes=' . $aspirantesAntes
        . ', ahora=' . $totalTrasRechazos . ', solo debía sumarse el alta válida).'
    );

    // ------------------------------------------------------------------
    // 4. Duplicados
    // ------------------------------------------------------------------
    // 4a. Misma huella: bloquea sin confirmación.
    $mismo = $registro->preparar([
        'nombre' => 'ana ' . $token,
        'telefono_original' => '5512345678',
        'escuela_procedencia' => 'Preparatoria Oficial ' . $token,
        'carreras' => [],
    ]);
    $duplicadosMismo = $registro->duplicados($mismo);
    assertAspirante($duplicadosMismo['bloqueante'], 'Mismo nombre+teléfono debe marcar duplicado bloqueante.');
    assertAspirante(
        isset($duplicadosMismo['mismos'][0]['id']) && (int) $duplicadosMismo['mismos'][0]['id'] === $id,
        'Debe señalar el aspirante coincidente.'
    );
    esperaExcepcionAspirante(
        static fn () => $registro->registrar($mismo, $duplicadosMismo, $usuarioId, false),
        'mismo nombre y teléfono'
    );
    // ...y permite continuar con constancia.
    $aspiranteIds[] = $duplicadoConfirmado = $registro->registrar($mismo, $duplicadosMismo, $usuarioId, true);
    $historialDuplicado = AspiranteActividad::porAspirante($duplicadoConfirmado);
    assertAspirante(
        str_contains((string) $historialDuplicado[0]['detalle'], 'Posible duplicado'),
        'El alta duplicada debe dejar constancia en el historial.'
    );
    assertAspirante(
        str_contains((string) $historialDuplicado[0]['detalle'], '#' . $id),
        'La constancia debe referenciar al aspirante original.'
    );

    // 4b. Mismo teléfono, otro nombre: NO bloquea (familias, dos candidatos).
    $hermano = $registro->preparar([
        'nombre' => 'Luis ' . $token,
        'telefono_original' => '55 1234 5678',
        'carreras' => [],
    ]);
    $duplicadosHermano = $registro->duplicados($hermano);
    assertAspirante(!$duplicadosHermano['bloqueante'], 'Compartir teléfono no debe bloquear el registro.');
    assertAspirante(count($duplicadosHermano['mismo_telefono']) >= 2, 'Debe informar quién comparte el número.');
    $aspiranteIds[] = $hermanoId = $registro->registrar($hermano, $duplicadosHermano, $usuarioId, false);
    assertAspirante(
        str_contains((string) AspiranteActividad::porAspirante($hermanoId)[0]['detalle'], 'Comparte teléfono'),
        'Debe quedar anotado que comparte teléfono.'
    );

    // 4c. Otro teléfono: sin coincidencias.
    $otro = $registro->preparar([
        'nombre' => 'Ana ' . $token,
        'telefono_original' => $telefonoVecino,
        'carreras' => [],
    ]);
    assertAspirante(!$registro->duplicados($otro)['bloqueante'], 'Un teléfono distinto no es duplicado.');

    // ------------------------------------------------------------------
    // 5. Unicidad real en la base de datos
    // ------------------------------------------------------------------
    esperaExcepcionAspirante(static function () use ($pdo, $id, $carreraComputacion): void {
        $stmt = $pdo->prepare('INSERT INTO aspirante_carreras (aspirante_id, carrera_id) VALUES (?, ?)');
        $stmt->execute([$id, $carreraComputacion]);
    }, 'Duplicate entry');

    // La huella es nombre+telefono: una escuela escrita distinto NO debe ocultar
    // el duplicado (era el defecto de incluir la escuela en la marca).
    $otraGrafia = $registro->preparar([
        'nombre' => 'ANA ' . $token,
        'telefono_original' => '+52 55 1234 5678',
        'escuela_procedencia' => 'COLEGIO DE CIENCIAS 3',
        'carreras' => [],
    ]);
    assertAspirante(
        $otraGrafia['marca_captura'] === $datos['marca_captura'],
        'Misma persona con otra grafía de escuela debe producir la misma huella.'
    );
    assertAspirante($registro->duplicados($otraGrafia)['bloqueante'], 'Y por tanto debe advertirse como duplicado.');

    $marca = MarcaCaptura::generar('Ana ' . $token, '+525512345678');
    assertAspirante($marca === $datos['marca_captura'], 'La marca se compone solo de nombre y teléfono.');
    $porMarca = Aspirante::posiblesDuplicados($marca, $telefono);
    assertAspirante(is_array($porMarca), 'La búsqueda por huella debe responder un arreglo.');

    // FK RESTRICT: retirar una carrera usada no puede borrar el interés.
    esperaExcepcionAspirante(
        static fn () => $pdo->exec('DELETE FROM carreras WHERE id = ' . $carreraComputacion),
        'foreign key'
    );

    // ------------------------------------------------------------------
    // 6. Cambio de estado
    // ------------------------------------------------------------------
    $seguimiento->cambiarEstado($id, 'contactado', 'Llamada de cortesía ' . $token, $usuarioId);
    assertAspirante(Aspirante::buscarPorId($id)['estado'] === 'contactado', 'El estado debe cambiar.');
    $actividades = AspiranteActividad::porAspirante($id);
    assertAspirante(
        $actividades[0]['tipo'] === 'cambio_estado'
            && $actividades[0]['valor_anterior'] === 'nuevo'
            && $actividades[0]['valor_nuevo'] === 'contactado',
        'El cambio de estado debe quedar en la línea temporal con su valor previo.'
    );
    esperaExcepcionAspirante(
        static fn () => $seguimiento->cambiarEstado($id, 'contactado', 'repetido', $usuarioId),
        'ya está en ese estado'
    );
    esperaExcepcionAspirante(
        static fn () => $seguimiento->cambiarEstado($id, 'inventado', 'nota', $usuarioId),
        'estado seleccionado no es válido'
    );
    // CAS: el modelo rechaza si el estado ya no es el que se veía en pantalla.
    assertAspirante(
        !Aspirante::cambiarEstado($id, 'nuevo', 'interesado'),
        'El cambio optimista debe rechazar un estado obsoleto.'
    );
    assertAspirante(
        Aspirante::cambiarEstado($id, 'contactado', 'interesado'),
        'El cambio optimista debe aceptar el estado vigente.'
    );
    $pdo->prepare('UPDATE aspirantes SET estado = ? WHERE id = ?')->execute(['interesado', $id]);
    esperaExcepcionAspirante(
        static fn () => $seguimiento->cambiarEstado($id, 'no_interesado', '', $usuarioId),
        'Indica el motivo'
    );
    $seguimiento->cambiarEstado($id, 'no_interesado', 'No desea continuar por costos ' . $token, $usuarioId);
    assertAspirante(Aspirante::buscarPorId($id)['estado'] === 'no_interesado', 'Un estado terminal sí requiere nota.');

    // ------------------------------------------------------------------
    // 7. Autorización de WhatsApp
    // ------------------------------------------------------------------
    esperaExcepcionAspirante(
        static fn () => $seguimiento->cambiarAutorizacion($id, 'autorizado', '', 'firma', $usuarioId),
        'cómo se obtuvo la autorización'
    );
    esperaExcepcionAspirante(
        static fn () => $seguimiento->cambiarAutorizacion($id, 'autorizado', 'escrito', '', $usuarioId),
        'Describe la evidencia'
    );
    $seguimiento->cambiarAutorizacion($id, 'autorizado', 'escrito', 'Firmó el formato del estand ' . $token, $usuarioId);
    $autorizado = Aspirante::buscarPorId($id);
    assertAspirante($autorizado['autorizacion_whatsapp'] === 'autorizado', 'La autorización debe quedar.');
    assertAspirante(!empty($autorizado['autorizacion_fecha']), 'Debe guardarse cuándo se autorizó.');
    assertAspirante((int) $autorizado['autorizacion_usuario_id'] === $usuarioId, 'Debe guardarse quién autorizó.');
    assertAspirante($autorizado['autorizacion_medio'] === 'escrito', 'Debe guardarse el medio de evidencia.');
    assertAspirante(
        $autorizado['estado'] === 'no_interesado',
        'Autorizar no puede cambiar el estado comercial (son independientes).'
    );
    esperaExcepcionAspirante(
        static fn () => $seguimiento->cambiarAutorizacion($id, 'autorizado', 'verbal', 'otra vez', $usuarioId),
        'ya está registrada con ese valor'
    );
    $seguimiento->cambiarAutorizacion($id, 'revocada', null, 'Pidió no recibir mensajes ' . $token, $usuarioId);
    $revocado = Aspirante::buscarPorId($id);
    assertAspirante($revocado['autorizacion_whatsapp'] === 'revocada', 'La revocación debe quedar.');
    $tipos = array_column(AspiranteActividad::porAspirante($id), 'tipo');
    assertAspirante(
        in_array('autorizacion_otorgada', $tipos, true) && in_array('autorizacion_revocada', $tipos, true),
        'Autorizar y revocar deben dejar actividad cada uno.'
    );
    esperaExcepcionAspirante(
        static fn () => $seguimiento->cambiarAutorizacion($id, 'no_autorizado', null, 'x', $usuarioId),
        'usa «Revocar»'
    );

    // ------------------------------------------------------------------
    // 8. Próxima acción y actividades manuales
    // ------------------------------------------------------------------
    $seguimiento->programarProximaAccion($id, '2030-06-01T14:30', $usuarioId);
    assertAspirante(
        Aspirante::buscarPorId($id)['proxima_accion_at'] === '2030-06-01 14:30:00',
        'Debe aceptar la hora del navegador (datetime-local).'
    );
    esperaExcepcionAspirante(
        static fn () => $seguimiento->programarProximaAccion($id, 'no-sé', $usuarioId),
        'AAAA-MM-DD'
    );
    $seguimiento->programarProximaAccion($id, '', $usuarioId);
    assertAspirante(Aspirante::buscarPorId($id)['proxima_accion_at'] === null, 'Debe poder cancelarse la próxima acción.');

    $seguimiento->registrarActividad($id, 'llamada', 'No contestó ' . $token, '2030-07-01', $usuarioId);
    $trasLlamada = Aspirante::buscarPorId($id);
    assertAspirante($trasLlamada['proxima_accion_at'] === '2030-07-01 09:00:00', 'La actividad puede reprogramar la próxima acción.');
    $tipos = array_column(AspiranteActividad::porAspirante($id), 'tipo');
    assertAspirante(in_array('llamada', $tipos, true), 'La llamada debe quedar en el historial.');
    esperaExcepcionAspirante(
        static fn () => $seguimiento->registrarActividad($id, 'alta', 'no procede', null, $usuarioId),
        'tipo de actividad no está disponible'
    );
    esperaExcepcionAspirante(
        static fn () => $seguimiento->registrarActividad($id, 'nota', '   ', null, $usuarioId),
        'Describe brevemente'
    );

    // ------------------------------------------------------------------
    // 9. Listado, búsqueda, filtros e indicadores
    // ------------------------------------------------------------------
    $porBusqueda = Aspirante::listar($token, '', null, 1);
    assertAspirante($porBusqueda['total'] >= 3, 'La búsqueda debe encontrar los aspirantes de esta prueba.');
    $porTelefono = Aspirante::listar('12345678', '', null, 1);
    assertAspirante($porTelefono['total'] >= 1, 'Debe poder buscarse por teléfono.');
    $porCarrera = Aspirante::listar($token, '', $carreraComputacion, 1);
    assertAspirante($porCarrera['total'] === 1, 'El filtro por carrera debe aislar al aspirante que la marcó.');
    $porEstado = Aspirante::listar($token, 'no_interesado', null, 1);
    assertAspirante($porEstado['total'] === 1, 'El filtro por estado debe funcionar.');
    $porEstadoFalso = Aspirante::listar($token, 'no_existe', null, 1);
    assertAspirante($porEstadoFalso['total'] >= 3, 'Un estado inválido debe tratarse como «todos».');
    $paginaVacia = Aspirante::listar($token, '', null, 99, 25);
    assertAspirante($paginaVacia['aspirantes'] === [], 'Una página fuera de rango no debe inventar filas.');
    $gemelos = Aspirante::listar($token, '', null, 1);
    $tieneGemelo = array_filter($gemelos['aspirantes'], static fn (array $a): bool => (int) $a['tiene_gemelo'] === 1);
    assertAspirante($tieneGemelo !== [], 'El listado debe señalar los posibles duplicados.');

    $resumen = Aspirante::resumen();
    assertAspirante($resumen['total'] >= $aspirantesAntes + 3, 'El indicador de totales debe contar los aspirantes de la prueba.');
    assertAspirante($resumen['no_interesados'] >= 1, 'Debe contabilizar el aspirante cerrado como no interesado.');
    // Comparación relativa: la base de pruebas puede contener otros aspirantes.
    $inscritosPrueba = 0;
    foreach ($aspiranteIds as $aspiranteId) {
        if ((Aspirante::buscarPorId((int) $aspiranteId)['estado'] ?? '') === 'inscrito') {
            $inscritosPrueba++;
        }
    }
    assertAspirante($inscritosPrueba === 0, 'Ningún aspirante de esta prueba debió quedar inscrito.');
    $top = Aspirante::topCarreras(3650, 5);
    assertAspirante($top !== [], 'El conteo de carreras más marcadas debe devolver filas.');

    // «Hoy» se toma del reloj de la base de datos, no del de PHP: bootstrap fija
    // America/Mexico_City y MySQL puede ir en UTC, lo que cerca de medianoche
    // volvería frágil esta aserción.
    $hoySql = (string) $pdo->query('SELECT CURRENT_DATE')->fetchColumn();
    $seguimiento->programarProximaAccion($hermanoId, $hoySql . 'T08:00', $usuarioId);
    $pdo->prepare('UPDATE aspirantes SET estado = ? WHERE id = ?')->execute(['pendiente_seguimiento', $hermanoId]);
    $deHoy = Aspirante::listar('', 'pendientes_hoy', null, 1);
    assertAspirante(
        in_array($hermanoId, array_map(static fn (array $a): int => (int) $a['id'], $deHoy['aspirantes']), true),
        'El filtro «pendientes de hoy» debe incluir el aspirante vencido.'
    );
    assertAspirante(Aspirante::resumen()['pendientes_hoy'] >= 1, 'El indicador de pendientes debe contar el vencido.');

    // ------------------------------------------------------------------
    // 10. El módulo no toca a los contactos ni a las campañas
    // ------------------------------------------------------------------
    $invariantesDespues = [
        'contactos' => (int) $pdo->query('SELECT COUNT(*) FROM contactos')->fetchColumn(),
        'campanas' => (int) $pdo->query('SELECT COUNT(*) FROM campanas')->fetchColumn(),
        'destinatarios' => (int) $pdo->query('SELECT COUNT(*) FROM campana_destinatarios')->fetchColumn(),
        'exclusiones' => (int) $pdo->query('SELECT COUNT(*) FROM exclusiones')->fetchColumn(),
        'fuentes' => (int) $pdo->query('SELECT COUNT(*) FROM fuentes_contactos')->fetchColumn(),
    ];
    assertAspirante(
        $invariantesAntes === $invariantesDespues,
        'El módulo de aspirantes no debe escribir en contactos, campañas, destinatarios, exclusiones ni fuentes. '
        . json_encode([$invariantesAntes, $invariantesDespues])
    );
    // En la Etapa 1 no debe existir NINGUNA acoplación del módulo con la cola de
    // envíos: ni columna aspirante_id en campana_destinatarios, ni filas que la
    // usen. Si mañana se agrega (Etapa 3), esta aserción debe actualizarse a
    // propósito, no borrarse.
    $columnaAspirante = (int) $pdo->query(
        "SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE()
           AND table_name = 'campana_destinatarios'
           AND column_name = 'aspirante_id'"
    )->fetchColumn();
    assertAspirante($columnaAspirante === 0, 'La Etapa 1 no debe tocar campana_destinatarios.');
    $columnaAudiencia = (int) $pdo->query(
        "SELECT COUNT(*) FROM information_schema.columns
         WHERE table_schema = DATABASE()
           AND table_name = 'campanas'
           AND column_name = 'audiencia'"
    )->fetchColumn();
    assertAspirante($columnaAudiencia === 0, 'La Etapa 1 no debe añadir audiencias a campañas.');
} finally {
    // Borrado por PRIMARY KEY capturado durante la prueba (nunca por teléfono,
    // que es el defecto que tienen las suites anteriores del proyecto).
    foreach (array_unique($aspiranteIds) as $aspiranteId) {
        $stmt = $pdo->prepare('DELETE FROM aspirantes WHERE id = :id');
        $stmt->execute(['id' => $aspiranteId]);
    }
    // Los usuarios de prueba y su auditoria tambien se retiran.
    foreach (array_unique($usuariosCreados) as $usuarioCreado) {
        $stmt = $pdo->prepare('DELETE FROM auditoria WHERE usuario_id = :uid');
        $stmt->execute(['uid' => $usuarioCreado]);
        $stmt = $pdo->prepare('DELETE FROM usuarios WHERE id = :id');
        $stmt->execute(['id' => $usuarioCreado]);
    }
    if ($aspiranteIds !== []) {
        $stmt = $pdo->prepare(
            'DELETE FROM auditoria WHERE entidad = ' . $pdo->quote('aspirantes')
            . ' AND entidad_id IN (' . implode(',', array_map('intval', $aspiranteIds)) . ')'
        );
        $stmt->execute();
    }
    $residuo = (int) $pdo->query('SELECT COUNT(*) FROM aspirantes')->fetchColumn();
    if ($residuo !== $aspirantesAntes) {
        fwrite(STDERR, "AVISO: la prueba dejó " . ($residuo - $aspirantesAntes) . " aspirantes sin limpiar.\n");
    }
}

fwrite(STDOUT, "OK: catálogo, alta, validaciones, duplicados, estados, autorización, historial y aislamiento de contactos.\n");
