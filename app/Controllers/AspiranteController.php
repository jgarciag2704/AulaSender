<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\RequiereAutenticacion;
use App\Models\Aspirante;
use App\Models\AspiranteActividad;
use App\Models\AspiranteCarrera;
use App\Models\Carrera;
use App\Services\AspiranteConversion;
use App\Services\AspiranteSeguimiento;
use App\Services\Auth;
use InvalidArgumentException;
use RuntimeException;

/**
 * Ficha del aspirante: datos, carreras, historial y acciones de seguimiento.
 */
final class AspiranteController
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
            $this->renderError('El identificador de aspirante no es válido.');
            return;
        }

        $aspirante = Aspirante::buscarPorId($id);
        if ($aspirante === null) {
            http_response_code(404);
            $this->renderError('No se encontró al aspirante solicitado.');
            return;
        }

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            $token = $_POST['_csrf'] ?? null;
            if (!is_string($token) || !Auth::validarCsrf($token)) {
                http_response_code(403);
                $error = 'La sesión expiró. Recarga la página e intenta de nuevo.';
            } else {
                try {
                    $destino = $this->procesarAccion(
                        (string) ($_POST['accion'] ?? ''),
                        $id,
                        (int) $usuario['id']
                    );
                    header('Location: ' . $destino);
                    exit;
                } catch (InvalidArgumentException | RuntimeException $exception) {
                    if (http_response_code() < 400 || http_response_code() >= 500) {
                        http_response_code(422);
                    }
                    $error = $exception->getMessage();
                }
            }
        }

        if ($error === null) {
            $flash = [
                'creado' => 'Aspirante registrado. Las campañas no lo incluyen: autorizar WhatsApp es un paso aparte.',
                'estado' => 'Estado actualizado y anotado en el historial.',
                'actividad' => 'Actividad registrada en el historial.',
                'autorizacion' => 'Autorización de WhatsApp actualizada.',
                'proxima' => 'Próxima acción actualizada.',
                'carreras' => 'Carreras de interés actualizadas.',
                'convertido' => 'Aspirante convertido. Ya existe un contacto con sus datos: '
                    . 'entra en las campañas de alumnos que se preparen de ahora en adelante.',
            ];
            foreach ($flash as $parametro => $texto) {
                if (($_GET[$parametro] ?? '') === '1') {
                    $mensaje = $texto;
                }
            }
        }

        // Se vuelve a leer: si hubo un cambio, la pantalla muestra el valor real.
        $aspirante = Aspirante::buscarPorId($id) ?? $aspirante;

        $carreras = AspiranteCarrera::porAspirante($id);
        $carrerasCatalogo = Carrera::listar();
        $actividades = AspiranteActividad::porAspirante($id);
        $duplicados = Aspirante::posiblesDuplicados(
            (string) $aspirante['marca_captura'],
            (string) $aspirante['telefono_normalizado'],
            $id
        );
        // Analisis sin efectos: la ficha debe explicar QUE va a pasar antes de
        // que el operador pulse (crear contacto nuevo vs. enlazar uno existente).
        $conversion = (new AspiranteConversion())->analizar($id);

        require dirname(__DIR__) . '/Views/aspirantes/detalle.php';
    }

    /** @return string URL de redirección (PRG) */
    private function procesarAccion(string $accion, int $id, int $usuarioId): string
    {
        $seguimiento = new AspiranteSeguimiento();

        switch ($accion) {
            case 'actividad':
                $seguimiento->registrarActividad(
                    $id,
                    (string) ($_POST['tipo'] ?? ''),
                    (string) ($_POST['detalle'] ?? ''),
                    $_POST['proxima_accion'] ?? null,
                    $usuarioId
                );
                return '/aspirante.php?id=' . $id . '&actividad=1';

            case 'cambiar_estado':
                $seguimiento->cambiarEstado(
                    $id,
                    (string) ($_POST['estado'] ?? ''),
                    (string) ($_POST['nota'] ?? ''),
                    $usuarioId
                );
                return '/aspirante.php?id=' . $id . '&estado=1';

            case 'autorizar':
                $seguimiento->cambiarAutorizacion(
                    $id,
                    'autorizado',
                    (string) ($_POST['medio'] ?? ''),
                    (string) ($_POST['nota'] ?? ''),
                    $usuarioId
                );
                return '/aspirante.php?id=' . $id . '&autorizacion=1';

            case 'revocar':
                $seguimiento->cambiarAutorizacion(
                    $id,
                    'revocada',
                    null,
                    (string) ($_POST['nota'] ?? ''),
                    $usuarioId
                );
                return '/aspirante.php?id=' . $id . '&autorizacion=1';

            case 'proxima_accion':
                $seguimiento->programarProximaAccion(
                    $id,
                    $_POST['proxima_accion'] ?? null,
                    $usuarioId
                );
                return '/aspirante.php?id=' . $id . '&proxima=1';

            case 'carreras':
                $seguimiento->reemplazarCarreras(
                    $id,
                    $_POST['carreras'] ?? [],
                    (string) ($_POST['nota'] ?? ''),
                    $usuarioId
                );
                return '/aspirante.php?id=' . $id . '&carreras=1';

            case 'convertir':
                // AspiranteConversion::convertir() ya deja la actividad en el
                // historial y su propia fila de auditoria (con contacto_id, modo y
                // telefono): no se duplica aqui a proposito.
                (new AspiranteConversion())->convertir(
                    $id,
                    $usuarioId,
                    (string) ($_POST['nota'] ?? '')
                );
                return '/aspirante.php?id=' . $id . '&convertido=1';
        }

        http_response_code(400);
        throw new InvalidArgumentException('La acción solicitada no es válida.');
    }

    private function renderError(string $error): void
    {
        $usuario = Auth::usuarioActual();
        $csrf = Auth::tokenCsrf();
        $aspirante = null;
        $carreras = [];
        $carrerasCatalogo = Carrera::listar();
        $actividades = [];
        $duplicados = [];
        $conversion = [
            'estado' => 'no_aplicable', 'contacto_id' => null, 'ocupante' => null,
            'candidatos' => [], 'excluido' => false, 'resuelto' => false,
        ];
        $mensaje = null;

        require dirname(__DIR__) . '/Views/aspirantes/detalle.php';
    }
}
