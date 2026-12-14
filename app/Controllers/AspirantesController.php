<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\RequiereAutenticacion;
use App\Models\Aspirante;
use App\Models\AspiranteCarrera;
use App\Models\Carrera;
use App\Services\Auth;

/**
 * Listado de aspirantes con búsqueda, filtros e indicadores.
 */
final class AspirantesController
{
    public function manejar(): void
    {
        RequiereAutenticacion::manejar();
        header('Cache-Control: no-store, private');

        $usuario = Auth::usuarioActual();
        $csrf = Auth::tokenCsrf();

        $busqueda = trim((string) ($_GET['buscar'] ?? ''));
        if (mb_strlen($busqueda) > 100) {
            $busqueda = mb_substr($busqueda, 0, 100);
        }

        $estado = (string) ($_GET['estado'] ?? '');
        if ($estado !== '' && $estado !== 'pendientes_hoy' && !in_array($estado, Aspirante::ESTADOS, true)) {
            $estado = '';
        }

        $carreraId = filter_var($_GET['carrera'] ?? null, FILTER_VALIDATE_INT);
        if ($carreraId === false || $carreraId < 1) {
            $carreraId = null;
        }

        $pagina = filter_var($_GET['pagina'] ?? 1, FILTER_VALIDATE_INT);
        if ($pagina === false || $pagina < 1) {
            $pagina = 1;
        }

        $porPagina = 25;
        $resultado = Aspirante::listar($busqueda, $estado, $carreraId, $pagina, $porPagina);
        $paginas = max(1, (int) ceil($resultado['total'] / $porPagina));
        if ($pagina > $paginas) {
            $pagina = $paginas;
            $resultado = Aspirante::listar($busqueda, $estado, $carreraId, $pagina, $porPagina);
        }

        $carreras = Carrera::listar();
        // Una sola consulta para toda la página, no una por fila.
        $carrerasPorAspirante = AspiranteCarrera::mapaPorAspirantes(
            array_map(static fn (array $a): int => (int) $a['id'], $resultado['aspirantes'])
        );
        $resumen = Aspirante::resumen();
        $topCarreras = Aspirante::topCarreras();
        $mensajesFlash = [
            'creado' => 'Aspirante registrado.',
            'estado' => 'Estado actualizado y anotado en el historial.',
            'actividad' => 'Actividad registrada.',
            'autorizacion' => 'Autorización de WhatsApp actualizada.',
            'proxima' => 'Próxima acción actualizada.',
            'carreras' => 'Carreras de interés actualizadas.',
        ];
        $flash = null;
        foreach ($mensajesFlash as $parametro => $texto) {
            if (($_GET[$parametro] ?? '') === '1') {
                $flash = $texto;
            }
        }

        require dirname(__DIR__) . '/Views/aspirantes/index.php';
    }
}
