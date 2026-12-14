<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\RequiereAutenticacion;
use App\Models\InstanciaWhatsapp;
use App\Services\Auditoria;
use App\Services\Auth;
use App\Services\EvolutionApiException;
use App\Services\EvolutionConfiguracion;
use App\Services\EvolutionConfiguracionException;
use InvalidArgumentException;

final class EvolutionController
{
    public function manejar(): void
    {
        RequiereAutenticacion::requiereAdministrador();
        header('Cache-Control: no-store, private');

        $usuario = Auth::usuarioActual();
        $csrf = Auth::tokenCsrf();
        $error = null;
        $mensaje = null;
        $qr = null;
        $configuracion = EvolutionConfiguracion::valoresPublicos();
        $valoresFormulario = $configuracion;
        $instancia = InstanciaWhatsapp::obtener();

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            if (!Auth::validarCsrf($_POST['_csrf'] ?? null)) {
                http_response_code(403);
                $error = 'La sesión expiró. Recarga la página e intenta de nuevo.';
            } else {
                try {
                    $accion = $this->campo('accion');
                    if ($accion === 'guardar') {
                        $modo = $this->campo('modo');
                        $urlApi = $this->campo('url_api', $modo === 'external');
                        $nombreInstancia = $this->campo('nombre_instancia');
                        $valoresFormulario = [
                            'modo' => $modo,
                            'url_api' => $urlApi,
                            'nombre_instancia' => $nombreInstancia,
                        ];
                        EvolutionConfiguracion::guardar(
                            $modo,
                            $urlApi,
                            $this->campo('api_key', false),
                            $nombreInstancia
                        );
                        Auditoria::registrar(
                            (int) $usuario['id'],
                            'evolution_configuracion_actualizada',
                            'instancias_whatsapp',
                            1,
                            ['modo' => $modo, 'nombre_instancia' => $nombreInstancia]
                        );
                        header('Location: /evolution.php?guardada=1');
                        exit;
                    }

                    if ($instancia === null) {
                        throw new InvalidArgumentException('Guarda primero la configuración de Evolution.');
                    }
                    $cliente = EvolutionConfiguracion::cliente();
                    $nombre = (string) $instancia['nombre_instancia'];

                    if ($accion === 'probar') {
                        $cliente->verificarConexion();
                        $mensaje = 'La API respondió correctamente y autenticó la solicitud.';
                    } elseif ($accion === 'crear_instancia') {
                        $existentes = $cliente->verificarConexion();
                        if ($cliente->instanciaExiste($nombre, $existentes)) {
                            $respuestaEstado = $cliente->obtenerEstado($nombre);
                            $estado = $respuestaEstado['instance']['state'];
                            InstanciaWhatsapp::actualizarEstado($estado);
                            if ($estado === 'open') {
                                $mensaje = 'La instancia ya existe y está conectada.';
                            } else {
                                $respuesta = $cliente->obtenerQr($nombre);
                                $qr = $this->extraerQr($respuesta);
                                $mensaje = 'La instancia ya existía; se solicitó un QR actualizado.';
                            }
                        } else {
                            $respuesta = $cliente->crearInstancia($nombre);
                            $qr = $this->extraerQr($respuesta['qrcode'] ?? null);
                            $mensaje = 'La solicitud de creación de instancia fue aceptada.';
                            InstanciaWhatsapp::actualizarEstado('connecting');
                            Auditoria::registrar(
                                (int) $usuario['id'],
                                'evolution_instancia_creada',
                                'instancias_whatsapp',
                                1
                            );
                        }
                    } elseif ($accion === 'solicitar_qr') {
                        $respuesta = $cliente->obtenerQr($nombre);
                        $qr = $this->extraerQr($respuesta);
                        if ($qr === null) {
                            throw new EvolutionApiException('Evolution no devolvió un QR vigente.');
                        }
                        $mensaje = 'QR solicitado a Evolution. Escanéalo mientras siga vigente.';
                    } elseif ($accion === 'consultar_estado') {
                        $respuesta = $cliente->obtenerEstado($nombre);
                        $estado = $respuesta['instance']['state'];
                        InstanciaWhatsapp::actualizarEstado($estado);
                        $mensaje = 'Estado consultado: ' . $this->etiquetaEstado($estado) . '.';
                    } elseif ($accion === 'cerrar_sesion') {
                        $cliente->cerrarSesion($nombre);
                        InstanciaWhatsapp::actualizarEstado('close', null, true);
                        Auditoria::registrar(
                            (int) $usuario['id'],
                            'evolution_sesion_cerrada',
                            'instancias_whatsapp',
                            1
                        );
                        $mensaje = 'Se solicitó a Evolution cerrar la sesión de WhatsApp.';
                    } elseif ($accion === 'reiniciar_instancia') {
                        $cliente->reiniciarInstancia($nombre);
                        InstanciaWhatsapp::actualizarEstado('connecting');
                        $mensaje = 'Se solicitó a Evolution reiniciar la instancia.';
                    } elseif ($accion === 'configurar_webhook') {
                        $cliente->configurarWebhook(
                            $nombre,
                            EvolutionConfiguracion::urlWebhook(),
                            EvolutionConfiguracion::webhookSecret()
                        );
                        $mensaje = 'Webhook de conexión configurado. Evolution enviará eventos de conexión y QR.';
                        Auditoria::registrar(
                            (int) $usuario['id'],
                            'evolution_webhook_configurado',
                            'instancias_whatsapp',
                            1
                        );
                    } else {
                        http_response_code(400);
                        throw new InvalidArgumentException('La acción de Evolution no es válida.');
                    }
                } catch (InvalidArgumentException $exception) {
                    http_response_code(422);
                    $error = $exception->getMessage();
                } catch (EvolutionApiException $exception) {
                    http_response_code(502);
                    $error = $exception->getMessage();
                } catch (EvolutionConfiguracionException $exception) {
                    http_response_code(422);
                    $error = $exception->getMessage();
                }
            }
        }

        $configuracion = EvolutionConfiguracion::valoresPublicos();
        if (($_GET['guardada'] ?? '') === '1') {
            $mensaje = 'Configuración guardada. La API Key nunca se muestra en esta pantalla.';
        }
        $estadoEtiqueta = $this->etiquetaEstado($configuracion['estado_conexion']);
        require dirname(__DIR__) . '/Views/evolution/index.php';
    }

    private function campo(string $nombre, bool $obligatorio = true): string
    {
        $valor = $_POST[$nombre] ?? '';
        if (!is_string($valor)) {
            throw new InvalidArgumentException('Los datos de configuración no son válidos.');
        }
        $valor = trim($valor);
        if ($obligatorio && $valor === '') {
            throw new InvalidArgumentException('Completa los campos obligatorios de configuración.');
        }

        return $valor;
    }

    private function extraerQr(mixed $respuesta): ?string
    {
        if (!is_array($respuesta)) {
            return null;
        }
        $base64 = $respuesta['base64'] ?? null;
        if (
            !is_string($base64)
            || strlen($base64) > 100000
            || !preg_match('#^data:image/(png|jpeg);base64,[A-Za-z0-9+/=]+$#', $base64)
        ) {
            return null;
        }

        return $base64;
    }

    private function etiquetaEstado(string $estado): string
    {
        return match ($estado) {
            'open' => 'Conectada',
            'connecting' => 'Conectando',
            'error' => 'Error de comunicación',
            default => 'Desconectada',
        };
    }
}
