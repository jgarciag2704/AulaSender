<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\RequiereAutenticacion;
use App\Models\Carrera;
use App\Services\AspiranteRegistro;
use App\Services\Auth;
use InvalidArgumentException;

/**
 * Captura rápida de aspirantes (pantalla pensada para eventos y visitas:
 * pocos campos, una sola columna, el alta es el objetivo).
 */
final class AspiranteNuevoController
{
    public function manejar(): void
    {
        RequiereAutenticacion::manejar();
        header('Cache-Control: no-store, private');

        $usuario = Auth::usuarioActual();
        $csrf = Auth::tokenCsrf();
        $carreras = Carrera::listar();
        $error = null;
        $valores = [
            'nombre' => '',
            'escuela_procedencia' => '',
            'telefono_original' => '',
            'proxima_accion' => '',
            'carreras' => [],
        ];
        $duplicados = ['mismos' => [], 'mismo_telefono' => [], 'bloqueante' => false];

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            if (!$this->csrfValido()) {
                http_response_code(403);
                $error = 'La sesión expiró. Recarga la página e intenta de nuevo.';
            } else {
                $registro = new AspiranteRegistro();
                try {
                    $valores = [
                        'nombre' => trim((string) ($_POST['nombre'] ?? '')),
                        'escuela_procedencia' => trim((string) ($_POST['escuela_procedencia'] ?? '')),
                        'telefono_original' => trim((string) ($_POST['telefono_original'] ?? '')),
                        'proxima_accion' => trim((string) ($_POST['proxima_accion'] ?? '')),
                        'carreras' => $_POST['carreras'] ?? [],
                    ];
                    $datos = $registro->preparar($valores);
                    $duplicados = $registro->duplicados($datos);

                    if ($duplicados['bloqueante'] && ($_POST['confirmar_duplicado'] ?? '') !== '1') {
                        http_response_code(422);
                        $error = 'Parece que este aspirante ya está registrado con el mismo nombre y teléfono. '
                            . 'Revisa los registros y confirma si es otra persona.';
                    } else {
                        $nuevoId = $registro->registrar(
                            $datos,
                            $duplicados,
                            (int) $usuario['id'],
                            ($_POST['confirmar_duplicado'] ?? '') === '1'
                        );
                        // PRG: evita que un segundo toque guarde dos aspirantes iguales.
                        $destino = '/aspirante.php?id=' . $nuevoId . '&creado=1';
                        if (($_POST['otro_mismo'] ?? '') === '1') {
                            $destino = '/aspirante_nuevo.php?otro=1';
                        }
                        header('Location: ' . $destino);
                        exit;
                    }
                } catch (InvalidArgumentException $exception) {
                    http_response_code(422);
                    $error = $exception->getMessage();
                }
            }
        }

        $otro = ($_GET['otro'] ?? '') === '1';
        require dirname(__DIR__) . '/Views/aspirantes/nuevo.php';
    }

    /**
     * Auth::validarCsrf recibe ?string; si alguien manda _csrf[] el valor es un
     * arreglo y con strict_types PHP lanza un TypeError sin capturar (500).
     * Se filtra aquí sin cambiar el servicio compartido.
     */
    private function csrfValido(): bool
    {
        $token = $_POST['_csrf'] ?? null;

        return is_string($token) && Auth::validarCsrf($token);
    }
}
