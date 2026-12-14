<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\RequiereAutenticacion;
use App\Models\Contacto;
use App\Models\Exclusion;
use App\Models\FuenteContacto;
use App\Services\Auditoria;
use App\Services\Auth;
use App\Services\TelefonoNormalizer;
use InvalidArgumentException;

final class ContactosController
{
    public function manejar(): void
    {
        RequiereAutenticacion::manejar();
        $usuario = Auth::usuarioActual();
        $error = null;
        $coincidencias = [];
        $idEdicion = null;
        $valores = $this->valoresVacios();

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!Auth::validarCsrf($_POST['_csrf'] ?? null)) {
                http_response_code(403);
                $error = 'La sesión expiró. Recarga la página e intenta de nuevo.';
            } else {
                $accion = (string) ($_POST['accion'] ?? '');
                if ($accion === 'guardar') {
                    $valores = $this->leerValores($_POST);
                    try {
                        $idEdicion = $this->leerId($_POST['id'] ?? null);
                        $datos = $this->validarValores($valores);
                        $coincidencias = Contacto::buscarCoincidenciasPorTelefono(
                            $datos['telefono_normalizado'],
                            $idEdicion
                        );

                        if ($coincidencias !== [] && ($_POST['confirmar_coincidencia'] ?? '') !== '1') {
                            $error = 'El teléfono coincide con otro contacto. Revisa las coincidencias antes de continuar.';
                            http_response_code(422);
                        } else {
                            if ($idEdicion === null) {
                                $idEdicion = Contacto::crear(
                                    $datos,
                                    FuenteContacto::idRegistroManual(),
                                    (int) $usuario['id']
                                );
                                Auditoria::registrar(
                                    (int) $usuario['id'],
                                    'contacto_creado',
                                    'contactos',
                                    $idEdicion
                                );
                            } else {
                                if (Contacto::buscarPorId($idEdicion) === null) {
                                    http_response_code(404);
                                    $error = 'No se encontró el contacto que intentas editar.';
                                } else {
                                    Contacto::actualizar($idEdicion, $datos);
                                    Auditoria::registrar(
                                        (int) $usuario['id'],
                                        'contacto_actualizado',
                                        'contactos',
                                        $idEdicion
                                    );
                                }
                            }

                            if ($error === null) {
                                header('Location: /contactos.php?guardado=1');
                                exit;
                            }
                        }
                    } catch (InvalidArgumentException $exception) {
                        $error = $exception->getMessage();
                        http_response_code(422);
                    }
                } elseif ($accion === 'excluir' || $accion === 'reactivar' || $accion === 'eliminar') {
                    $id = $this->leerId($_POST['id'] ?? null);
                    if ($id === null || ($contacto = Contacto::buscarPorId($id)) === null) {
                        http_response_code(404);
                        $error = 'No se encontró el contacto.';
                    } elseif ($accion === 'eliminar') {
                        Contacto::eliminar($id);
                        Auditoria::registrar(
                            (int) $usuario['id'],
                            'contacto_eliminado',
                            'contactos',
                            $id,
                            [
                                'nombre' => $contacto['nombre'],
                                'telefono' => $contacto['telefono_normalizado'],
                            ]
                        );
                        header('Location: /contactos.php?eliminado=1');
                        exit;
                    } elseif ($accion === 'excluir') {
                        $motivo = trim((string) ($_POST['motivo'] ?? ''));
                        Exclusion::excluir(
                            $contacto['telefono_normalizado'],
                            $motivo === '' ? null : mb_substr($motivo, 0, 255),
                            (int) $usuario['id']
                        );
                        Auditoria::registrar(
                            (int) $usuario['id'],
                            'contacto_excluido',
                            'contactos',
                            $id
                        );
                        header('Location: /contactos.php?guardado=1');
                        exit;
                    } else {
                        Exclusion::reactivar($contacto['telefono_normalizado']);
                        Auditoria::registrar(
                            (int) $usuario['id'],
                            'contacto_reactivado',
                            'contactos',
                            $id
                        );
                        header('Location: /contactos.php?guardado=1');
                        exit;
                    }
                } else {
                    http_response_code(400);
                    $error = 'La acción solicitada no es válida.';
                }
            }
        } elseif (isset($_GET['editar'])) {
            $idEdicion = $this->leerId($_GET['editar']);
            $contacto = $idEdicion === null ? null : Contacto::buscarPorId($idEdicion);
            if ($contacto === null) {
                http_response_code(404);
                $error = 'No se encontró el contacto que intentas editar.';
                $idEdicion = null;
            } else {
                $valores = [
                    'nombre' => $contacto['nombre'],
                    'telefono_original' => $contacto['telefono_original'],
                    'matricula' => $contacto['matricula'] ?? '',
                    'carrera' => $contacto['carrera'] ?? '',
                    'periodo' => $contacto['periodo'] ?? '',
                ];
            }
        }

        $busqueda = trim((string) ($_GET['buscar'] ?? ''));
        $filtro = (string) ($_GET['estado'] ?? 'todos');
        if (!in_array($filtro, ['todos', 'disponibles', 'excluidos'], true)) {
            http_response_code(400);
            $error = 'El filtro solicitado no es válido.';
            $filtro = 'todos';
        }

        $pagina = filter_var($_GET['pagina'] ?? 1, FILTER_VALIDATE_INT);
        if ($pagina === false || $pagina < 1) {
            http_response_code(400);
            $error = 'El número de página no es válido.';
            $pagina = 1;
        }

        $resultado = Contacto::listar($busqueda, $filtro, $pagina);
        $porPagina = 25;
        $paginas = max(1, (int) ceil($resultado['total'] / $porPagina));
        if ($pagina > $paginas) {
            $pagina = $paginas;
            $resultado = Contacto::listar($busqueda, $filtro, $pagina);
        }

        $csrf = Auth::tokenCsrf();
        $guardado = ($_GET['guardado'] ?? '') === '1';
        $eliminado = ($_GET['eliminado'] ?? '') === '1';
        require dirname(__DIR__) . '/Views/contactos/index.php';
    }

    private function leerValores(array $entrada): array
    {
        return [
            'nombre' => trim((string) ($entrada['nombre'] ?? '')),
            'telefono_original' => trim((string) ($entrada['telefono_original'] ?? '')),
            'matricula' => trim((string) ($entrada['matricula'] ?? '')),
            'carrera' => trim((string) ($entrada['carrera'] ?? '')),
            'periodo' => trim((string) ($entrada['periodo'] ?? '')),
        ];
    }

    private function validarValores(array $valores): array
    {
        if ($valores['nombre'] === '' || mb_strlen($valores['nombre']) > 150) {
            throw new InvalidArgumentException('El nombre es obligatorio y no debe exceder 150 caracteres.');
        }
        if ($valores['telefono_original'] === '' || mb_strlen($valores['telefono_original']) > 64) {
            throw new InvalidArgumentException('El teléfono es obligatorio y no debe exceder 64 caracteres.');
        }

        foreach (['matricula' => 100, 'carrera' => 150, 'periodo' => 100] as $campo => $limite) {
            if (mb_strlen($valores[$campo]) > $limite) {
                throw new InvalidArgumentException("El campo {$campo} excede {$limite} caracteres.");
            }
        }

        $normalizer = new TelefonoNormalizer();
        return [
            'nombre' => $valores['nombre'],
            'telefono_original' => $valores['telefono_original'],
            'telefono_normalizado' => $normalizer->normalizar($valores['telefono_original']),
            'matricula' => $valores['matricula'] === '' ? null : $valores['matricula'],
            'carrera' => $valores['carrera'] === '' ? null : $valores['carrera'],
            'periodo' => $valores['periodo'] === '' ? null : $valores['periodo'],
        ];
    }

    private function leerId(mixed $valor): ?int
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        $id = filter_var($valor, FILTER_VALIDATE_INT);
        if ($id === false || $id < 1) {
            throw new InvalidArgumentException('El identificador de contacto no es válido.');
        }

        return $id;
    }

    private function valoresVacios(): array
    {
        return [
            'nombre' => '',
            'telefono_original' => '',
            'matricula' => '',
            'carrera' => '',
            'periodo' => '',
        ];
    }
}
