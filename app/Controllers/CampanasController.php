<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\RequiereAutenticacion;
use App\Models\Campana;
use App\Services\Auditoria;
use App\Services\Auth;
use InvalidArgumentException;
use RuntimeException;

final class CampanasController
{
    public function manejar(): void
    {
        RequiereAutenticacion::manejar();
        header('Cache-Control: no-store, private');

        $usuario = Auth::usuarioActual();
        $csrf = Auth::tokenCsrf();
        $error = null;
        $valores = $this->valoresVacios();

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            if (!Auth::validarCsrf($_POST['_csrf'] ?? null)) {
                http_response_code(403);
                $error = 'La sesión expiró. Recarga la página e intenta de nuevo.';
            } else {
                try {
                    $accion = (string) ($_POST['accion'] ?? '');
                    if ($accion === 'crear') {
                        $valores = [
                            'nombre' => trim((string) ($_POST['nombre'] ?? '')),
                            'mensaje' => trim((string) ($_POST['mensaje'] ?? '')),
                            'filtro_nombre' => trim((string) ($_POST['filtro_nombre'] ?? '')),
                            'filtro_carrera' => trim((string) ($_POST['filtro_carrera'] ?? '')),
                            'filtro_periodo' => trim((string) ($_POST['filtro_periodo'] ?? '')),
                            'solo_con_matricula' => ($_POST['solo_con_matricula'] ?? '') === '1',
                        ];
                        $datos = Campana::validarDatos($valores);
                        $id = Campana::crear($datos, (int) $usuario['id']);
                        Auditoria::registrar(
                            (int) $usuario['id'],
                            'campana_creada',
                            'campanas',
                            $id,
                            ['nombre' => $datos['nombre']]
                        );
                        header('Location: /campana.php?id=' . $id . '&creada=1');
                        exit;
                    }

                    if ($accion === 'eliminar') {
                        $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
                        if ($id === false || $id < 1) {
                            throw new InvalidArgumentException('El identificador de campaña no es válido.');
                        }
                        $campana = Campana::buscarPorId($id);
                        if ($campana === null) {
                            http_response_code(404);
                            throw new RuntimeException('No se encontró la campaña que intentas eliminar.');
                        }
                        Campana::eliminar($id);
                        Auditoria::registrar(
                            (int) $usuario['id'],
                            'campana_eliminada',
                            'campanas',
                            $id,
                            ['nombre' => $campana['nombre'], 'estado' => $campana['estado']]
                        );
                        header('Location: /campanas.php?eliminada=1');
                        exit;
                    }

                    http_response_code(400);
                    $error = 'La acción solicitada no es válida.';
                } catch (InvalidArgumentException | RuntimeException $exception) {
                    if (http_response_code() < 400 || http_response_code() >= 500) {
                        http_response_code(422);
                    }
                    $error = $exception->getMessage();
                }
            }
        }

        $busqueda = trim((string) ($_GET['buscar'] ?? ''));
        $filtro = (string) ($_GET['estado'] ?? 'todos');
        if (!in_array($filtro, array_merge(['todos'], Campana::ESTADOS_LISTA), true)) {
            $filtro = 'todos';
        }
        $pagina = filter_var($_GET['pagina'] ?? 1, FILTER_VALIDATE_INT);
        if ($pagina === false || $pagina < 1) {
            $pagina = 1;
        }

        $resultado = Campana::listar($busqueda, $filtro, $pagina);
        $porPagina = 25;
        $paginas = max(1, (int) ceil($resultado['total'] / $porPagina));
        if ($pagina > $paginas) {
            $pagina = $paginas;
            $resultado = Campana::listar($busqueda, $filtro, $pagina);
        }

        $mensajesFlash = [
            'eliminada' => 'La campaña se eliminó junto con sus destinatarios.',
            'cancelada' => 'La campaña se canceló y sus envíos pendientes quedaron omitidos.',
            'guardada' => 'Los cambios de la campaña se guardaron.',
            'preparada' => 'Destinatarios preparados. Revisa la selección antes de autorizar.',
            'autorizada' => 'Campaña autorizada. El envío iniciará cuando esté disponible el worker.',
        ];
        $flash = null;
        foreach ($mensajesFlash as $parametro => $texto) {
            if (($_GET[$parametro] ?? '') === '1') {
                $flash = $texto;
            }
        }

        require dirname(__DIR__) . '/Views/campanas/index.php';
    }

    private function valoresVacios(): array
    {
        return [
            'nombre' => '',
            'mensaje' => '',
            'filtro_nombre' => '',
            'filtro_carrera' => '',
            'filtro_periodo' => '',
            'solo_con_matricula' => false,
        ];
    }
}
