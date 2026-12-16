<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\RequiereAutenticacion;
use App\Models\Ajuste;
use App\Services\Auditoria;
use App\Services\Auth;
use App\Services\Marca;
use InvalidArgumentException;

final class AjustesController
{
    public function manejar(): void
    {
        RequiereAutenticacion::requiereAdministrador();
        header('Cache-Control: no-store, private');

        $usuario = Auth::usuarioActual();
        $csrf = Auth::tokenCsrf();
        $error = null;
        $mensaje = null;
        $acentoActual = Marca::acento();

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            if (!Auth::validarCsrf($_POST['_csrf'] ?? null)) {
                http_response_code(403);
                $error = 'La sesión expiró. Recarga la página e intenta de nuevo.';
            } else {
                try {
                    $accion = (string) ($_POST['accion'] ?? '');
                    if ($accion === 'restaurar') {
                        Ajuste::guardar(Marca::CLAVE, Marca::POR_DEFECTO, (int) $usuario['id']);
                        Auditoria::registrar((int) $usuario['id'], 'marca_restaurada', 'ajustes_app', null);
                        $mensaje = 'Color restaurado al tema por defecto.';
                    } else {
                        if ($accion !== 'guardar_color') {
                            http_response_code(400);
                            throw new InvalidArgumentException('La acción solicitada no es válida.');
                        }
                        $color = trim((string) ($_POST['color_acento'] ?? ''));
                        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
                            throw new InvalidArgumentException('Selecciona un color válido (hexadecimal de 6 dígitos, ej. #0b6b38).');
                        }
                        Ajuste::guardar(Marca::CLAVE, Marca::normalizar($color), (int) $usuario['id']);
                        Auditoria::registrar((int) $usuario['id'], 'marca_color_actualizada', 'ajustes_app', null, [
                            'color' => Marca::normalizar($color),
                        ]);
                        $acentoActual = Marca::normalizar($color);
                        $mensaje = 'Color de marca actualizado. Se aplica a todas las pantallas de esta instalación.';
                    }
                } catch (InvalidArgumentException $exception) {
                    http_response_code(422);
                    $error = $exception->getMessage();
                }
            }
        }

        require dirname(__DIR__) . '/Views/ajustes/index.php';
    }
}
