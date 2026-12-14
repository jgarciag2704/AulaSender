<?php

declare(strict_types=1);

/**
 * Prueba del sello de revision de campanas (Etapa 2).
 *
 * Motivo: Campana::preparar() hace DELETE + reinsersion de destinatarios mientras
 * la campana esta en 'en_revision'. Sin sello, una conversion aspirante->contacto
 * entre "preparar" y "autorizar" cambiaria la lista que un administrador ya vio.
 *
 * Corre solo contra una base AISLADA: crea campanas y contactos.
 */

require_once dirname(__DIR__) . '/config/bootstrap.php';

use App\Models\Campana;
use App\Models\CampanaDestinatario;
use App\Models\Contacto;
use App\Models\FuenteContacto;
use App\Models\Usuario;
use App\Services\Database;

function assertRevision(bool $condicion, string $mensaje): void
{
    if (!$condicion) {
        throw new RuntimeException($mensaje);
    }
}

function esperaRevision(callable $accion, string $debeContener = ''): Throwable
{
    try {
        $accion();
    } catch (Throwable $exception) {
        if ($debeContener !== '' && !str_contains($exception->getMessage(), $debeContener)) {
            throw new RuntimeException("Se buscaba «{$debeContener}» y se recibió «{$exception->getMessage()}».");
        }
        return $exception;
    }
    throw new RuntimeException('Se esperaba un rechazo y terminó bien.');
}

$pdo = Database::connection();

$esquema = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
$permitidos = array_map('trim', explode(',', (string) env('ASPIRANTES_TEST_DBS', 'aulasender_test')));
if (!in_array($esquema, $permitidos, true)) {
    fwrite(STDERR, "ABORTADO: el esquema '{$esquema}' no es de pruebas.\n");
    exit(1);
}
if ((int) $pdo->query(
    "SELECT COUNT(*) FROM information_schema.columns
     WHERE table_schema = DATABASE() AND table_name = 'campanas' AND column_name = 'revision_hash'"
)->fetchColumn() !== 1) {
    fwrite(STDERR, "ABORTADO: falta database/011_aspirantes_conversion.sql en '{$esquema}'.\n");
    exit(1);
}

$token = bin2hex(random_bytes(6));
$carrera = 'REV ' . $token;
$contactoIds = [];
$campanaIds = [];
$usuarioId = null;

try {
    $usuarioId = Usuario::crear('Admin revisión ' . $token, 'rev-' . $token . '@pruebas.invalid', bin2hex(random_bytes(12)), 'administrador');
    $fuente = FuenteContacto::idRegistroManual();

    $crearContacto = static function (string $nombre) use ($fuente, $usuarioId, $carrera, $token, &$contactoIds): int {
        $telefono = '+5255' . random_int(10000000, 99999999);
        $id = Contacto::crear([
            'nombre' => $nombre . ' ' . $token,
            'telefono_original' => $telefono,
            'telefono_normalizado' => $telefono,
            'matricula' => 'R-' . $token,
            'carrera' => $carrera,
            'periodo' => '2026',
        ], $fuente, $usuarioId);
        $contactoIds[] = $id;
        return $id;
    };

    $crearEnRevision = static function (string $nombre) use ($carrera, $token, $usuarioId, &$campanaIds): int {
        $id = Campana::crear(Campana::validarDatos([
            'nombre' => $nombre . ' ' . $token,
            'mensaje' => 'Hola {{nombre}}, tu ficha {{matricula}}.',
            'filtro_carrera' => $carrera,
        ]), $usuarioId);
        $campanaIds[] = $id;
        Campana::preparar($id);
        return $id;
    };

    $crearContacto('Alfa');
    $crearContacto('Beta');

    // ------------------------------------------------------------------
    // 1. preparar() no deja la campana autorizable sin revision
    // ------------------------------------------------------------------
    $campana = $crearEnRevision('Rev simple');
    assertRevision(Campana::estadoRevision($campana) === 'pendiente', 'Al preparar, la revision debe quedar pendiente.');
    $fila = Campana::buscarPorId($campana);
    assertRevision($fila['revision_hash'] === null, 'preparar() no debe sellar la revision por si solo.');

    esperaRevision(
        static fn () => Campana::autorizar($campana, $usuarioId, null, true),
        'Hay que confirmar la revisión de la lista'
    );
    assertRevision(Campana::buscarPorId($campana)['estado'] === 'en_revision', 'Sin revision no se autoriza.');

    // ------------------------------------------------------------------
    // 2. Confirmar revision habilita la autorizacion
    // ------------------------------------------------------------------
    $sello = Campana::registrarRevision($campana, $usuarioId);
    assertRevision(strlen($sello) === 64, 'El sello debe ser sha256.');
    assertRevision($sello === CampanaDestinatario::selloPoblacion($campana), 'El sello debe coincidir con la lista materializada.');
    assertRevision(Campana::estadoRevision($campana) === 'al_dia', 'Tras revisar debe estar al dia.');

    $fila = Campana::buscarPorId($campana);
    assertRevision((int) $fila['revision_usuario_id'] === $usuarioId, 'Debe guardarse quien reviso.');
    assertRevision(!empty($fila['revision_en']), 'Debe guardarse cuando se reviso.');

    Campana::autorizar($campana, $usuarioId, 'Visto bueno con revision', true);
    assertRevision(Campana::buscarPorId($campana)['estado'] === 'autorizada', 'Con revision si se puede autorizar.');

    // El sello se conserva como evidencia aunque la campana avance.
    assertRevision(Campana::buscarPorId($campana)['revision_hash'] === $sello, 'El sello debe conservarse tras autorizar.');

    // ------------------------------------------------------------------
    // 3. Re-preparar invalida la revision anterior
    // ------------------------------------------------------------------
    $campana2 = $crearEnRevision('Rev doble');
    $primerSello = Campana::registrarRevision($campana2, $usuarioId);
    assertRevision(Campana::estadoRevision($campana2) === 'al_dia', 'Primera revision ok.');

    $nuevo = $crearContacto('Gamma');
    $conteos = Campana::preparar($campana2);
    assertRevision($conteos['destinatarios'] === 3, 'La lista debe crecer al agregar un contacto y re-preparar.');
    assertRevision(Campana::estadoRevision($campana2) === 'pendiente', 'Re-preparar debe invalidar la revision previa.');
    assertRevision(Campana::buscarPorId($campana2)['revision_hash'] === null, 'El sello anterior debe borrarse.');
    esperaRevision(
        static fn () => Campana::autorizar($campana2, $usuarioId, null, true),
        'Hay que confirmar la revisión de la lista'
    );

    $segundoSello = Campana::registrarRevision($campana2, $usuarioId);
    assertRevision($segundoSello !== $primerSello, 'Una lista distinta produce un sello distinto.');
    Campana::autorizar($campana2, $usuarioId, null, true);
    assertRevision(Campana::buscarPorId($campana2)['estado'] === 'autorizada', 'Tras revisar de nuevo si autoriza.');

    // ------------------------------------------------------------------
    // 4. Sello obsoleto (lista alterada fuera de preparar)
    // ------------------------------------------------------------------
    $campana3 = $crearEnRevision('Rev obsoleta');
    Campana::registrarRevision($campana3, $usuarioId);
    assertRevision(Campana::estadoRevision($campana3) === 'al_dia', 'Tercera al dia.');
    // Simula una edicion directa de la lista materializada (la defensa en profundidad
    // que justifica comparar contenido y no solo el conteo).
    $pdo->prepare(
        'INSERT INTO campana_destinatarios
            (campana_id, contacto_id, telefono_normalizado, nombre_contacto, variables, mensaje_renderizado, estado)
         VALUES (?, NULL, ?, ?, ?, ?, ?)'
    )->execute([
        $campana3,
        '+5255' . random_int(10000000, 99999999),
        'Intrusa ' . $token,
        json_encode(['nombre' => 'Intrusa']),
        'Hola Intrusa, tu ficha .',
        'pendiente',
    ]);
    assertRevision(Campana::estadoRevision($campana3) === 'obsoleta', 'Una lista cambiada debe marcar la revision como obsoleta.');
    $ex = esperaRevision(
        static fn () => Campana::autorizar($campana3, $usuarioId, null, true),
        'La lista de destinatarios cambió desde que se revisó'
    );
    assertRevision($ex instanceof RuntimeException, 'El rechazo debe ser del dominio de negocio.');

    // ------------------------------------------------------------------
    // 5. Devolver a borrador tambien limpia
    // ------------------------------------------------------------------
    $campana4 = $crearEnRevision('Rev borrador');
    Campana::registrarRevision($campana4, $usuarioId);
    Campana::volverBorrador($campana4);
    assertRevision(Campana::buscarPorId($campana4)['revision_hash'] === null, 'volverBorrador limpia el sello.');

    // ------------------------------------------------------------------
    // 6. Compatibilidad: la firma antigua sigue funcionando
    //    (las suites de la Fase 4/5 llaman autorizar con 3 argumentos)
    // ------------------------------------------------------------------
    $campana5 = $crearEnRevision('Rev compat');
    Campana::autorizar($campana5, $usuarioId, 'sin sello');
    assertRevision(Campana::buscarPorId($campana5)['estado'] === 'autorizada', 'autorizar() sin exigir revision conserva su comportamiento.');

    // preparar() fuera de borrador/en_revision sigue bloqueado
    esperaRevision(static fn () => Campana::preparar($campana5), 'Solo se puede preparar una campaña en borrador o en revisión.');
} finally {
    foreach ($campanaIds as $id) {
        $pdo->prepare('DELETE FROM campanas WHERE id = ?')->execute([$id]);
    }
    foreach ($contactoIds as $id) {
        $pdo->prepare('DELETE FROM contactos WHERE id = ?')->execute([$id]);
    }
    if ($usuarioId !== null) {
        $pdo->prepare('DELETE FROM auditoria WHERE usuario_id = ?')->execute([$usuarioId]);
        $pdo->prepare('DELETE FROM usuarios WHERE id = ?')->execute([$usuarioId]);
    }
}

fwrite(STDOUT, "OK: revision obligatoria para autorizar, invalidez al re-preparar, sello obsoleto y compatibilidad hacia atras.\n");
