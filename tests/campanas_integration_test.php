<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/config/bootstrap.php';

use App\Models\Campana;
use App\Models\CampanaDestinatario;
use App\Models\Contacto;
use App\Models\Exclusion;
use App\Models\FuenteContacto;
use App\Models\Usuario;
use App\Services\Database;

function assertCampana(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$pdo = Database::connection();
$token = bin2hex(random_bytes(6));
$carrera = 'Carrera ' . $token;
$contactoIds = [];
$telefonos = [];
$campanaId = null;
$usuarioId = null;

try {
    $usuario = Usuario::crear(
        'Prueba Fase 4 ' . $token,
        'fase4-' . $token . '@pruebas.local',
        bin2hex(random_bytes(16)),
        'administrador'
    );
    $usuarioId = $usuario;
    $fuente = FuenteContacto::idRegistroManual();

    // Dos contactos de la carrera destino: uno normal y otro sin matrícula.
    foreach ([['Alfa', true], ['Beta', false]] as [$apellido, $conMatricula]) {
        $telefono = '+5255' . random_int(10000000, 99999999);
        $telefonos[] = $telefono;
        $contactoIds[] = Contacto::crear([
            'nombre' => 'Alumno ' . $apellido . ' ' . $token,
            'telefono_original' => $telefono,
            'telefono_normalizado' => $telefono,
            'matricula' => $conMatricula ? 'M-' . $token : null,
            'carrera' => $carrera,
            'periodo' => '2026',
        ], $fuente, $usuarioId);
    }

    // Duplicado del teléfono de Alfa dentro de la misma carrera.
    $contactoIds[] = Contacto::crear([
        'nombre' => 'Duplicado ' . $token,
        'telefono_original' => $telefonos[0],
        'telefono_normalizado' => $telefonos[0],
        'matricula' => 'M-dup-' . $token,
        'carrera' => $carrera,
        'periodo' => '2026',
    ], $fuente, $usuarioId);

    // Excluido de la misma carrera y uno de otra carrera.
    $telefonoExcluido = '+5255' . random_int(10000000, 99999999);
    $telefonos[] = $telefonoExcluido;
    $contactoIds[] = Contacto::crear([
        'nombre' => 'Excluido ' . $token,
        'telefono_original' => $telefonoExcluido,
        'telefono_normalizado' => $telefonoExcluido,
        'matricula' => 'M-exc-' . $token,
        'carrera' => $carrera,
        'periodo' => '2026',
    ], $fuente, $usuarioId);
    Exclusion::excluir($telefonoExcluido, 'Prueba fase 4', $usuarioId);

    $telefonoOtra = '+5255' . random_int(10000000, 99999999);
    $telefonos[] = $telefonoOtra;
    $contactoIds[] = Contacto::crear([
        'nombre' => 'Otra carrera ' . $token,
        'telefono_original' => $telefonoOtra,
        'telefono_normalizado' => $telefonoOtra,
        'matricula' => 'M-otra-' . $token,
        'carrera' => 'Diferente ' . $token,
        'periodo' => '2026',
    ], $fuente, $usuarioId);

    $campanaId = Campana::crear(Campana::validarDatos([
        'nombre' => 'Campaña ' . $token,
        'mensaje' => 'Hola {{nombre}}, tu matrícula es {{matricula}}.',
        'filtro_carrera' => $carrera,
    ]), $usuarioId);
    assertCampana($campanaId > 0, 'Debe crear la campaña en borrador.');

    $campana = Campana::buscarPorId($campanaId);
    assertCampana($campana['estado'] === 'borrador', 'La campaña inicia en borrador.');
    assertCampana(
        json_decode((string) $campana['variables'], true) === ['nombre', 'matricula'],
        'Debe registrar las variables detectadas.'
    );

    // Plantilla con variable inexistente rechazada al crear.
    $rechazada = false;
    try {
        Campana::validarDatos(['nombre' => 'X ' . $token, 'mensaje' => 'Hola {{correo}}']);
    } catch (InvalidArgumentException $exception) {
        $rechazada = str_contains($exception->getMessage(), 'no es válida');
    }
    assertCampana($rechazada, 'Debe rechazar variables no permitidas.');

    // Preparar solo con matrícula: Alfa y Duplicado comparten teléfono (queda 1);
    // Beta no tiene matrícula; Excluido cuenta como excluido.
    Campana::actualizar($campanaId, Campana::validarDatos([
        'nombre' => 'Campaña ' . $token,
        'mensaje' => 'Hola {{nombre}}, tu matrícula es {{matricula}}.',
        'filtro_carrera' => $carrera,
        'solo_con_matricula' => '1',
    ]));
    $conteos = Campana::preparar($campanaId);
    assertCampana($conteos['destinatarios'] === 1, 'Debe quedar un solo teléfono (Alfa) tras deduplicar.');
    assertCampana($conteos['excluidos'] === 1, 'Debe contar el contacto excluido.');
    assertCampana($conteos['duplicados'] === 1, 'Debe omitir el teléfono duplicado.');

    $campana = Campana::buscarPorId($campanaId);
    assertCampana($campana['estado'] === 'en_revision', 'Preparar deja la campaña en revisión.');

    $destinatarios = CampanaDestinatario::listar($campanaId, 'todos', 1);
    assertCampana($destinatarios['total'] === 1, 'Debe materializar un destinatario tras filtrar y deduplicar.');
    $alfa = null;
    foreach ($destinatarios['destinatarios'] as $destinatario) {
        if ($destinatario['telefono_normalizado'] === $telefonos[0]) {
            $alfa = $destinatario;
        }
    }
    assertCampana($alfa !== null, 'Debe existir el destinatario con el teléfono de Alfa.');
    assertCampana($alfa['estado'] === 'pendiente', 'Los destinos inician pendientes.');
    assertCampana(
        str_contains($alfa['mensaje_renderizado'], 'Alumno Alfa')
            && str_contains($alfa['mensaje_renderizado'], 'M-' . $token),
        'El mensaje debe quedar renderizado con los datos del contacto.'
    );

    // No se puede editar una campaña fuera de borrador.
    $rechazado = false;
    try {
        Campana::actualizar($campanaId, Campana::validarDatos([
            'nombre' => 'Editada', 'mensaje' => 'Hola {{nombre}}',
        ]));
    } catch (RuntimeException $exception) {
        $rechazado = str_contains($exception->getMessage(), 'borrador');
    }
    assertCampana($rechazado, 'No se debe editar una campaña en revisión.');

    // Devolver a borrador limpia la selección.
    Campana::volverBorrador($campanaId);
    assertCampana(Campana::buscarPorId($campanaId)['estado'] === 'borrador', 'Debe volver a borrador.');
    assertCampana(
        CampanaDestinatario::listar($campanaId, 'todos', 1)['total'] === 0,
        'Volver a borrador descarta los destinatarios.'
    );

    // Preparar sin filtro de matrícula (Alfa + Beta; duplicado omitido).
    Campana::actualizar($campanaId, Campana::validarDatos([
        'nombre' => 'Campaña ' . $token,
        'mensaje' => 'Hola {{nombre}}, tu matrícula es {{matricula}}.',
        'filtro_carrera' => $carrera,
    ]));
    $conteos = Campana::preparar($campanaId);
    assertCampana($conteos['destinatarios'] === 2 && $conteos['excluidos'] === 1, 'Reconteo sin matrícula obligatoria.');
    $beta = null;
    foreach (CampanaDestinatario::listar($campanaId, 'todos', 1)['destinatarios'] as $destinatario) {
        if (str_contains($destinatario['nombre_contacto'], 'Beta')) {
            $beta = $destinatario;
        }
    }
    assertCampana(
        $beta !== null && str_contains($beta['mensaje_renderizado'], 'matrícula es .'),
        'Beta sin matrícula renderiza valor vacío.'
    );

    // Autorización explícita y bloqueo posterior.
    Campana::autorizar($campanaId, $usuarioId, 'Visto bueno de prueba');
    $campana = Campana::buscarPorId($campanaId);
    assertCampana($campana['estado'] === 'autorizada', 'La autorización cambia el estado.');
    assertCampana((int) $campana['autorizado_por'] === $usuarioId, 'Debe registrar al autorizador.');
    assertCampana($campana['nota_autorizacion'] === 'Visto bueno de prueba', 'Debe guardar la nota.');

    // Solo se autoriza desde en_revision.
    $rechazado = false;
    try {
        Campana::autorizar($campanaId, $usuarioId, null);
    } catch (RuntimeException $exception) {
        $rechazado = str_contains($exception->getMessage(), 'en revisión');
    }
    assertCampana($rechazado, 'No se debe autorizar dos veces.');

    // No se elimina una campaña autorizada; primero debe cancelarse.
    $rechazado = false;
    try {
        Campana::eliminar($campanaId);
    } catch (RuntimeException $exception) {
        $rechazado = str_contains($exception->getMessage(), 'canceladas');
    }
    assertCampana($rechazado, 'No se debe eliminar una campaña autorizada.');

    // Cancelación en cascada sobre pendientes.
    Campana::cancelar($campanaId);
    $conteos = CampanaDestinatario::conteos($campanaId);
    assertCampana(
        Campana::buscarPorId($campanaId)['estado'] === 'cancelada'
            && $conteos['pendiente'] === 0
            && $conteos['omitido'] === 2,
        'Cancelar marca omitidos los envíos pendientes.'
    );

    // No se elimina una campaña autorizada (verificar antes de cancelar de nuevo).
    Campana::eliminar($campanaId);
    assertCampana(Campana::buscarPorId($campanaId) === null, 'Se puede eliminar una campaña cancelada.');
    $campanaId = null;
} finally {
    if ($campanaId !== null) {
        $stmt = $pdo->prepare('DELETE FROM campanas WHERE id = :id');
        $stmt->execute(['id' => $campanaId]);
    }
    foreach ($telefonos as $telefono) {
        $stmt = $pdo->prepare('DELETE FROM exclusiones WHERE telefono_normalizado = :telefono');
        $stmt->execute(['telefono' => $telefono]);
    }
    foreach ($contactoIds as $contactoId) {
        $stmt = $pdo->prepare('DELETE FROM contactos WHERE id = :id');
        $stmt->execute(['id' => $contactoId]);
    }
    if ($usuarioId !== null) {
        $stmt = $pdo->prepare('DELETE FROM usuarios WHERE id = :id');
        $stmt->execute(['id' => $usuarioId]);
    }
}

fwrite(STDOUT, "OK: ciclo de campañas (borrador, preparación, variables, autorización, cancelación).\n");
