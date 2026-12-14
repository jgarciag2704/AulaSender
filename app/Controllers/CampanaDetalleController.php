<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\RequiereAutenticacion;
use App\Models\Campana;
use App\Models\CampanaDestinatario;
use App\Services\Auditoria;
use App\Services\Auth;
use InvalidArgumentException;
use RuntimeException;

final class CampanaDetalleController
{
    public function manejar(): void
    {
        RequiereAutenticacion::manejar();
        header('Cache-Control: no-store, private');

        $usuario = Auth::usuarioActual();
        $csrf = Auth::tokenCsrf();
        $error = null;
        $mensaje = null;

        $id = filter_var($_GET['id'] ?? $_POST['id'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id < 1) {
            http_response_code(400);
            $this->renderError('El identificador de campaña no es válido.');
            return;
        }

        $campana = Campana::buscarPorId($id);
        if ($campana === null) {
            http_response_code(404);
            $this->renderError('No se encontró la campaña solicitada.');
            return;
        }

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            if (!Auth::validarCsrf($_POST['_csrf'] ?? null)) {
                http_response_code(403);
                $error = 'La sesión expiró. Recarga la página e intenta de nuevo.';
            } else {
                try {
                    $accion = (string) ($_POST['accion'] ?? '');
                    $nuevoId = $this->procesarAccion($accion, $id, (int) $usuario['id']);
                    if ($nuevoId !== null) {
                        header('Location: ' . $nuevoId);
                        exit;
                    }
                } catch (InvalidArgumentException | RuntimeException $exception) {
                    if (http_response_code() < 400 || http_response_code() >= 500) {
                        http_response_code(422);
                    }
                    $error = $exception->getMessage();
                }
            }
        }

        if ($error === null && $mensaje === null) {
            $flash = [
                'creada' => 'Borrador creado ✔ Siguiente paso: aquí mismo pulsa «Preparar destinatarios y revisar →» para calcular la lista de contactos; después un administrador la autoriza.',
                'guardada' => 'Se guardaron los cambios del borrador.',
                'preparada' => 'Destinatarios preparados. Revisa la selección antes de autorizar.',
                'autorizada' => 'Campaña autorizada. Los destinos quedaron en la cola; el worker los enviará al estar en marcha.',
                'cancelada' => 'La campaña se canceló y sus envíos pendientes quedaron omitidos.',
                'borrador' => 'La campaña volvió a borrador y se descartó la selección anterior.',
                'pausada' => 'Campaña pausada: el worker no reclamará nuevos destinos.',
                'reanudada' => 'Campaña reanudada; volverá a la cola en el siguiente ciclo del worker.',
                'revisada' => 'Revisión confirmada. Un administrador ya puede autorizar el envío.',
            ];
            foreach ($flash as $parametro => $texto) {
                if (($_GET[$parametro] ?? '') === '1') {
                    $mensaje = $texto;
                }
            }
        }

        $campana = Campana::buscarPorId($id);
        if ($campana === null) {
            http_response_code(404);
            $this->renderError('No se encontró la campaña solicitada.');
            return;
        }

        $filtroEstado = (string) ($_GET['destinatarios'] ?? 'todos');
        $pagina = filter_var($_GET['pagina'] ?? 1, FILTER_VALIDATE_INT);
        if ($pagina === false || $pagina < 1) {
            $pagina = 1;
        }
        $resultado = CampanaDestinatario::listar($id, $filtroEstado, $pagina);
        $porPagina = 25;
        $paginas = max(1, (int) ceil($resultado['total'] / $porPagina));
        if ($pagina > $paginas) {
            $pagina = $paginas;
            $resultado = CampanaDestinatario::listar($id, $filtroEstado, $pagina);
        }

        $conteos = CampanaDestinatario::conteos($id);
        $muestra = CampanaDestinatario::muestra($id, 5);
        $esAdministrador = Auth::esAdministrador();
        // Solo relevante mientras la lista es revisable: evita un agregado inutil
        // en campanas ya autorizadas, en envio o cerradas.
        $estadoRevision = $campana['estado'] === 'en_revision'
            ? Campana::estadoRevision($id)
            : 'no_aplicable';

        require dirname(__DIR__) . '/Views/campanas/detalle.php';
    }

    /** Devuelve una URL de redirección cuando la acción cambió el estado. */
    private function procesarAccion(string $accion, int $id, int $usuarioId): ?string
    {
        $campana = Campana::buscarPorId($id);
        if ($campana === null) {
            throw new RuntimeException('No se encontró la campaña.');
        }

        switch ($accion) {
            case 'guardar':
                if ($campana['estado'] !== 'borrador') {
                    throw new RuntimeException('Solo se puede editar una campaña en borrador.');
                }
                $datos = Campana::validarDatos([
                    'nombre' => $_POST['nombre'] ?? '',
                    'mensaje' => $_POST['mensaje'] ?? '',
                    'filtro_nombre' => $_POST['filtro_nombre'] ?? '',
                    'filtro_carrera' => $_POST['filtro_carrera'] ?? '',
                    'filtro_periodo' => $_POST['filtro_periodo'] ?? '',
                    'solo_con_matricula' => ($_POST['solo_con_matricula'] ?? '') === '1',
                ]);
                Campana::actualizar($id, $datos);
                Auditoria::registrar($usuarioId, 'campana_actualizada', 'campanas', $id, [
                    'nombre' => $datos['nombre'],
                ]);
                return '/campana.php?id=' . $id . '&guardada=1';

            case 'preparar':
                if (isset($_POST['mensaje'])) {
                    // El botón de preparar envía el formulario de edición: se
                    // guarda primero para no preparar con una plantilla obsoleta.
                    if ($campana['estado'] !== 'borrador') {
                        throw new RuntimeException('Solo se puede editar una campaña en borrador.');
                    }
                    $datos = Campana::validarDatos($_POST);
                    Campana::actualizar($id, $datos);
                }
                $conteos = Campana::preparar($id);
                Auditoria::registrar($usuarioId, 'campana_destinatarios_preparados', 'campanas', $id, $conteos);
                return '/campana.php?id=' . $id . '&preparada=1';

            case 'volver_borrador':
                Campana::volverBorrador($id);
                Auditoria::registrar($usuarioId, 'campana_volvio_borrador', 'campanas', $id);
                return '/campana.php?id=' . $id . '&borrador=1';

            case 'revisar':
                $sello = Campana::registrarRevision($id, $usuarioId);
                Auditoria::registrar($usuarioId, 'campana_destinatarios_revisados', 'campanas', $id, [
                    'sello' => substr($sello, 0, 12),
                    'destinatarios' => (int) $campana['total_destinatarios'],
                ]);
                return '/campana.php?id=' . $id . '&revisada=1';

            case 'autorizar':
                if (!Auth::esAdministrador()) {
                    http_response_code(403);
                    throw new RuntimeException('Solo un administrador puede autorizar el envío de una campaña.');
                }
                if (($_POST['confirmar_autorizacion'] ?? '') !== '1') {
                    throw new RuntimeException(
                        'Debes confirmar explícitamente la autorización antes de dejar la campaña lista para envío.'
                    );
                }
                $nota = trim((string) ($_POST['nota_autorizacion'] ?? ''));
                if (mb_strlen($nota) > 255) {
                    throw new RuntimeException('La nota de autorización no debe exceder 255 caracteres.');
                }
                Campana::autorizar($id, $usuarioId, $nota === '' ? null : $nota, true);
                Auditoria::registrar($usuarioId, 'campana_autorizada', 'campanas', $id, [
                    'nombre' => $campana['nombre'],
                    'destinatarios' => (int) $campana['total_destinatarios'],
                ]);
                return '/campana.php?id=' . $id . '&autorizada=1';

            case 'cancelar':
                if (!Campana::cancelar($id)) {
                    throw new RuntimeException('La campaña no se puede cancelar en su estado actual.');
                }
                Auditoria::registrar($usuarioId, 'campana_cancelada', 'campanas', $id, [
                    'nombre' => $campana['nombre'],
                ]);
                return '/campana.php?id=' . $id . '&cancelada=1';

            case 'pausar':
                if (!Campana::pausar($id)) {
                    throw new RuntimeException('Solo se pueden pausar campañas autorizadas o en envío.');
                }
                Auditoria::registrar($usuarioId, 'campana_pausada', 'campanas', $id, [
                    'nombre' => $campana['nombre'],
                ]);
                return '/campana.php?id=' . $id . '&pausada=1';

            case 'reanudar':
                if (!Campana::reanudar($id)) {
                    throw new RuntimeException('Solo se pueden reanudar campañas pausadas.');
                }
                Auditoria::registrar($usuarioId, 'campana_reanudada', 'campanas', $id, [
                    'nombre' => $campana['nombre'],
                ]);
                return '/campana.php?id=' . $id . '&reanudada=1';

            case 'eliminar':
                Campana::eliminar($id);
                Auditoria::registrar($usuarioId, 'campana_eliminada', 'campanas', $id, [
                    'nombre' => $campana['nombre'], 'estado' => $campana['estado'],
                ]);
                return '/campanas.php?eliminada=1';
        }

        http_response_code(400);
        throw new InvalidArgumentException('La acción solicitada no es válida.');
    }

    private function renderError(string $error): void
    {
        $usuario = Auth::usuarioActual();
        $csrf = Auth::tokenCsrf();
        $campana = null;
        $mensaje = null;
        $resultado = ['destinatarios' => [], 'total' => 0];
        $conteos = array_fill_keys(CampanaDestinatario::ESTADOS, 0) + ['incierto' => 0];
        $muestra = [];
        $filtroEstado = 'todos';
        $pagina = 1;
        $paginas = 1;
        $esAdministrador = Auth::esAdministrador();
        $estadoRevision = 'no_aplicable';
        require dirname(__DIR__) . '/Views/campanas/detalle.php';
    }
}
