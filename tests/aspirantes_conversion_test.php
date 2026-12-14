<?php

declare(strict_types=1);

/**
 * Prueba de integracion de la Etapa 2: conversion de aspirante a contacto.
 *
 * Corre contra una base AISLADA y aborta si el esquema conectado no es de pruebas:
 * esta suite CREA y BORRA filas en `contactos`, y hacerlo sobre una base con datos
 * reales seria destructivo.
 */

require_once dirname(__DIR__) . '/config/bootstrap.php';

use App\Models\Aspirante;
use App\Models\AspiranteActividad;
use App\Models\AspiranteCarrera;
use App\Models\Carrera;
use App\Models\Contacto;
use App\Models\Exclusion;
use App\Models\FuenteContacto;
use App\Models\Usuario;
use App\Services\AspiranteConversion;
use App\Services\AspiranteRegistro;
use App\Services\AspiranteSeguimiento;
use App\Services\Database;

function assertConversion(bool $condicion, string $mensaje): void
{
    if (!$condicion) {
        throw new RuntimeException($mensaje);
    }
}

function esperaConversion(callable $accion, string $debeContener = ''): Throwable
{
    try {
        $accion();
    } catch (Throwable $exception) {
        if ($debeContener !== '' && !str_contains($exception->getMessage(), $debeContener)) {
            throw new RuntimeException("Mensaje esperado «{$debeContener}», recibido «{$exception->getMessage()}».");
        }
        return $exception;
    }
    throw new RuntimeException('Se esperaba un rechazo y la operación terminó bien.');
}

$pdo = Database::connection();

// --- Barrera de aislamiento -------------------------------------------------
$esquema = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
$permitidos = array_map('trim', explode(',', (string) env('ASPIRANTES_TEST_DBS', 'aulasender_test')));
if (!in_array($esquema, $permitidos, true)) {
    fwrite(STDERR, "ABORTADO: el esquema '{$esquema}' no está en la lista de bases de pruebas ("
        . implode(', ', $permitidos) . "). Esta suite crea y borra contactos.\n");
    exit(1);
}

// La migracion 011 debe estar aplicada; si no, fallo claro y no un error opaco.
if ((int) $pdo->query(
    "SELECT COUNT(*) FROM information_schema.columns
     WHERE table_schema = DATABASE() AND table_name = 'aspirantes' AND column_name = 'contacto_id'"
)->fetchColumn() !== 1) {
    fwrite(STDERR, "ABORTADO: falta database/011_aspirantes_conversion.sql en '{$esquema}'.\n");
    exit(1);
}

$token = bin2hex(random_bytes(6));
$registro = new AspiranteRegistro();
$seguimiento = new AspiranteSeguimiento();
$conversion = new AspiranteConversion();

$aspiranteIds = [];
$contactoIds = [];
$usuariosCreados = [];
$exclusionesCreadas = [];

try {
    $usuarioId = Usuario::crear('Admin conversión ' . $token, 'conv-' . $token . '@pruebas.invalid', bin2hex(random_bytes(12)), 'administrador');
    $usuariosCreados[] = $usuarioId;

    $contactosAntes = (int) $pdo->query('SELECT COUNT(*) FROM contactos')->fetchColumn();
    $destinosAntes = (int) $pdo->query('SELECT COUNT(*) FROM campana_destinatarios')->fetchColumn();
    $campanasAntes = (int) $pdo->query('SELECT COUNT(*) FROM campanas')->fetchColumn();

    /** Crea un aspirante y lo deja en un estado dado. */
    $crear = function (string $nombre, string $telefonoOriginal, string $estado) use (
        $registro, $seguimiento, $usuarioId, $token, &$aspiranteIds
    ): int {
        $datos = $registro->preparar([
            'nombre' => $nombre,
            'telefono_original' => $telefonoOriginal,
            'escuela_procedencia' => 'Prepa ' . $token,
            'carreras' => [],
        ]);
        $id = $registro->registrar($datos, $registro->duplicados($datos), $usuarioId, false);
        $aspiranteIds[] = $id;
        if ($estado !== 'nuevo') {
            $seguimiento->cambiarEstado($id, $estado, 'Cambio de prueba ' . $token, $usuarioId);
        }
        return $id;
    };

    $telefonoA = '+5255' . random_int(10000000, 99999999);
    $telefonoB = '+5255' . random_int(10000000, 99999999);

    // ------------------------------------------------------------------
    // 1. Antes de inscribir no se puede convertir
    // ------------------------------------------------------------------
    $aspiranteId = $crear('Ana ' . $token, $telefonoA, 'interesado');
    esperaConversion(
        static fn () => $conversion->convertir($aspiranteId, $usuarioId, 'nota'),
        'Solo se puede convertir a contacto un aspirante con estado «Inscrito»'
    );
    assertConversion(
        (int) $pdo->query('SELECT COUNT(*) FROM contactos')->fetchColumn() === $contactosAntes,
        'Un rechazo no debe crear contactos.'
    );

    // ------------------------------------------------------------------
    // 2. Nota obligatoria
    // ------------------------------------------------------------------
    $seguimiento->cambiarEstado($aspiranteId, 'inscrito', 'Inscripción confirmada ' . $token, $usuarioId);
    esperaConversion(
        static fn () => $conversion->convertir($aspiranteId, $usuarioId, '   '),
        'Indique en la nota cómo se confirmó la inscripción'
    );

    // ------------------------------------------------------------------
    // 3. Conversion: crea el contacto y lo vincula
    // ------------------------------------------------------------------
    $plan = $conversion->analizar($aspiranteId);
    assertConversion($plan['estado'] === 'nuevo', 'Sin contactos previos debe proponer crear uno.');
    assertConversion($plan['resuelto'] === true, 'El caso simple debe venir resuelto.');

    $resultado = $conversion->convertir($aspiranteId, $usuarioId, 'Inscripción verificada ' . $token);
    $contactoIds[] = $resultado['contacto_id'];

    assertConversion($resultado['modo'] === 'creado', 'Debe reportar contacto creado.');
    assertConversion(
        (int) $pdo->query('SELECT COUNT(*) FROM contactos')->fetchColumn() === $contactosAntes + 1,
        'Debe crearse exactamente un contacto.'
    );

    $guardado = Aspirante::buscarPorId($aspiranteId);
    assertConversion((int) $guardado['contacto_id'] === $resultado['contacto_id'], 'Debe quedar vinculado.');
    assertConversion(!empty($guardado['convertido_en']), 'Debe sellarse cuándo se convirtió.');

    $contacto = Contacto::buscarPorId($resultado['contacto_id']);
    assertConversion($contacto !== null, 'El contacto debe existir.');
    assertConversion($contacto['nombre'] === 'Ana ' . $token, 'Copia el nombre del aspirante.');
    assertConversion(
        $contacto['telefono_original'] === $telefonoA,
        'Conserva el teléfono original del aspirante; recibió: ' . $contacto['telefono_original']
    );
    assertConversion($contacto['telefono_normalizado'] === $telefonoA, 'Misma forma E.164.');
    // Decision de diseno: no inventar matricula/carrera/periodo que el aspirante no tiene.
    assertConversion($contacto['matricula'] === null, 'matricula debe quedar NULL.');
    assertConversion($contacto['carrera'] === null, 'carrera debe quedar NULL (un aspirante tiene N intereses).');
    assertConversion($contacto['periodo'] === null, 'periodo debe quedar NULL.');

    $tipos = array_column(AspiranteActividad::porAspirante($aspiranteId), 'tipo');
    assertConversion(in_array('conversion_contacto', $tipos, true), 'Debe quedar en el historial.');
    $audit = $pdo->prepare("SELECT * FROM auditoria WHERE entidad='aspirantes' AND entidad_id=? AND accion='aspirante_convertido'");
    $audit->execute([$aspiranteId]);
    assertConversion($audit->fetch() !== false, 'La conversión debe quedar auditada.');

    // ------------------------------------------------------------------
    // 4. Idempotencia: convertir dos veces no duplica
    // ------------------------------------------------------------------
    esperaConversion(
        static fn () => $conversion->convertir($aspiranteId, $usuarioId, 'otra vez'),
        'ya está vinculado al contacto'
    );
    assertConversion(
        (int) $pdo->query('SELECT COUNT(*) FROM contactos')->fetchColumn() === $contactosAntes + 1,
        'La conversión repetida no puede crear un segundo contacto.'
    );
    assertConversion($conversion->analizar($aspiranteId)['estado'] === 'ya_convertido', 'Ya convertido debe reconocerse.');

    // ------------------------------------------------------------------
    // 5. Telefono que ya esta en Contactos (sin dueno) => se VINCULA, no se crea
    //    Caso real: el alumno ya estaba en la base escolar y despues se registro
    //    su aspirante al inscribirse.
    // ------------------------------------------------------------------
    $telefonoS = '+5255' . random_int(10000000, 99999999);
    $contactoSolo = Contacto::crear([
        'nombre' => 'Contacto preexistente ' . $token,
        'telefono_original' => $telefonoS,
        'telefono_normalizado' => $telefonoS,
        'matricula' => 'S-' . $token,
        'carrera' => null,
        'periodo' => '2026',
    ], FuenteContacto::idRegistroManual(), $usuarioId);
    $contactoIds[] = $contactoSolo;

    $aspiranteB = $crear('Bruno ' . $token, $telefonoS, 'inscrito');
    $planB = $conversion->analizar($aspiranteB);
    assertConversion($planB['estado'] === 'vincular', 'Debe proponer enlazar el contacto existente.');
    assertConversion(count($planB['candidatos']) === 1, 'Debe ver exactamente un candidato libre.');
    assertConversion($planB['ocupante'] === null, 'Ese contacto no tiene dueño todavía.');

    $contactosPrevios = (int) $pdo->query('SELECT COUNT(*) FROM contactos')->fetchColumn();
    $resultadoB = $conversion->convertir($aspiranteB, $usuarioId, 'Inscrito también ' . $token);
    assertConversion($resultadoB['modo'] === 'vinculado', 'Debe vincular, no crear.');
    assertConversion($resultadoB['contacto_id'] === $contactoSolo, 'Al contacto preexistente.');
    assertConversion(
        (int) $pdo->query('SELECT COUNT(*) FROM contactos')->fetchColumn() === $contactosPrevios,
        'No se creó un segundo contacto para la misma persona.'
    );
    // No se toca el expediente del contacto que ya existia.
    $contactoIntacto = Contacto::buscarPorId($contactoSolo);
    assertConversion(
        $contactoIntacto['matricula'] === 'S-' . $token && $contactoIntacto['periodo'] === '2026',
        'Vincular no debe sobrescribir matrícula ni periodo del contacto existente.'
    );

    // ------------------------------------------------------------------
    // 6. 1:1: un segundo aspirante NO puede tomar ese contacto
    // ------------------------------------------------------------------
    $aspiranteC = $crear('Carla ' . $token, $telefonoB, 'inscrito');
    $stmt = $pdo->prepare('UPDATE aspirantes SET contacto_id = ? WHERE id = ?');
    try {
        $stmt->execute([$resultado['contacto_id'], $aspiranteC]);
        throw new RuntimeException('El UNIQUE de contacto_id debía rechazar el segundo vínculo.');
    } catch (PDOException $exception) {
        assertConversion(str_contains($exception->getMessage(), 'Duplicate entry'), 'Debe ser un rechazo de unicidad.');
    }

    // Y por via de la aplicacion: el aviso debe nombrar al ocupante, no el contacto #0.
    $aspiranteD = $crear('Dani ' . $token, $telefonoA, 'inscrito');
    $planD = $conversion->analizar($aspiranteD);
    assertConversion($planD['ocupante'] !== null, 'Debe detectar que el contacto ya tiene dueño.');
    assertConversion($planD['resuelto'] === false, 'Con dueño ocupado no puede resolverse solo.');
    $ex = esperaConversion(static fn () => $conversion->convertir($aspiranteD, $usuarioId, 'intentona ' . $token));
    assertConversion(
        preg_match('/contacto #(\d+)/', $ex->getMessage(), $mm) === 1 && (int) $mm[1] === $resultado['contacto_id'],
        'El aviso debe citar el contacto real, no un id 0. Mensaje: ' . $ex->getMessage()
    );
    assertConversion(
        str_contains($ex->getMessage(), 'ya pertenece al aspirante #'),
        'Y debe decir a quién pertenece.'
    );

    // ------------------------------------------------------------------
    // 7. Exclusion: se advierte, no se bloquea
    // ------------------------------------------------------------------
    $telefonoE = '+5255' . random_int(10000000, 99999999);
    Exclusion::excluir($telefonoE, 'Prueba conversión ' . $token, $usuarioId);
    $exclusionesCreadas[] = $telefonoE;
    $aspiranteE = $crear('Elsa ' . $token, $telefonoE, 'inscrito');
    $planE = $conversion->analizar($aspiranteE);
    assertConversion($planE['excluido'] === true, 'Debe advertir que el teléfono está excluido.');
    $resultadoE = $conversion->convertir($aspiranteE, $usuarioId, 'Inscrita, aunque excluida ' . $token);
    $contactoIds[] = $resultadoE['contacto_id'];
    assertConversion($resultadoE['modo'] === 'creado', 'La exclusión no impide darlo de alta como contacto.');

    // ------------------------------------------------------------------
    // 8. Borrar el contacto libera el vinculo (SET NULL), no al aspirante
    // ------------------------------------------------------------------
    assertConversion(Contacto::eliminar($resultadoE['contacto_id']), 'Debe borrar el contacto de prueba.');
    $contactoIds = array_values(array_diff($contactoIds, [$resultadoE['contacto_id']]));
    $trasBorrar = Aspirante::buscarPorId($aspiranteE);
    assertConversion($trasBorrar !== null, 'El aspirante sobrevive al contacto.');
    assertConversion((int) $trasBorrar['contacto_id'] === 0 || $trasBorrar['contacto_id'] === null, 'El vínculo queda libre.');

    // ------------------------------------------------------------------
    // 9. La conversion no toca campanas ni la cola
    // ------------------------------------------------------------------
    assertConversion(
        (int) $pdo->query('SELECT COUNT(*) FROM campanas')->fetchColumn() === $campanasAntes,
        'No debe crearse ni alterarse ninguna campaña.'
    );
    assertConversion(
        (int) $pdo->query('SELECT COUNT(*) FROM campana_destinatarios')->fetchColumn() === $destinosAntes,
        'La cola de envíos debe quedar intacta.'
    );
    assertConversion(
        (int) $pdo->query(
            "SELECT COUNT(*) FROM information_schema.columns
             WHERE table_schema = DATABASE()
               AND table_name = 'campana_destinatarios'
               AND column_name = 'aspirante_id'"
        )->fetchColumn() === 0,
        'La Etapa 2 no debe haber agregado aspirante_id a la cola de envíos.'
    );

    // Resumen del aspirante debe contar convertidos
    // A (creado) y B (vinculado) cuentan; E liberó su vínculo al borrarse su
    // contacto, que es exactamente el comportamiento SET NULL probado arriba.
    assertConversion(Aspirante::resumen()['convertidos'] >= 2, 'El indicador de convertidos debe reflejar las conversiones vigentes.');
} finally {
    foreach (array_unique($aspiranteIds) as $id) {
        $pdo->prepare('DELETE FROM aspirantes WHERE id = ?')->execute([$id]);
    }
    foreach (array_unique($contactoIds) as $id) {
        $pdo->prepare('DELETE FROM contactos WHERE id = ?')->execute([$id]);
    }
    foreach ($exclusionesCreadas as $tel) {
        $pdo->prepare('DELETE FROM exclusiones WHERE telefono_normalizado = ?')->execute([$tel]);
    }
    foreach (array_unique($usuariosCreados) as $id) {
        $pdo->prepare('DELETE FROM auditoria WHERE usuario_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM usuarios WHERE id = ?')->execute([$id]);
    }
    if ($aspiranteIds !== []) {
        $pdo->exec(
            'DELETE FROM auditoria WHERE entidad = \'aspirantes\' AND entidad_id IN ('
            . implode(',', array_map('intval', array_unique($aspiranteIds))) . ')'
        );
    }
}

fwrite(STDOUT, "OK: conversión solo si inscrito, nota obligatoria, crear/vincular, 1:1, exclusiones y aislamiento de campañas.\n");
