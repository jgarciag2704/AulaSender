<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\RequiereAutenticacion;
use App\Models\CampanaDestinatario;
use App\Services\Auditoria;
use App\Services\Auth;

final class HistorialController
{
    private const MAX_EXPORT = 100000;

    public function manejar(): void
    {
        RequiereAutenticacion::manejar();
        header('Cache-Control: no-store, private');

        $usuario = Auth::usuarioActual();
        $csrf = Auth::tokenCsrf();
        $error = null;

        $filtros = $this->leerFiltros($_GET, $error);

        if (($_GET['exportar'] ?? '') === 'csv') {
            $this->exportarCsv($filtros, (int) $usuario['id']);
            return;
        }

        $pagina = filter_var($_GET['pagina'] ?? 1, FILTER_VALIDATE_INT);
        if ($pagina === false || $pagina < 1) {
            $pagina = 1;
        }
        $porPagina = 25;
        $resultado = CampanaDestinatario::listarHistorial($filtros, $pagina, $porPagina);
        $paginas = max(1, (int) ceil($resultado['total'] / $porPagina));
        if ($pagina > $paginas) {
            $pagina = $paginas;
            $resultado = CampanaDestinatario::listarHistorial($filtros, $pagina, $porPagina);
        }

        $campanas = CampanaDestinatario::campanasParaFiltro();
        require dirname(__DIR__) . '/Views/historial/index.php';
    }

    /**
     * @param array<string, string|null> $error referencia al mensaje de error
     * @return array{campana_id:?int, estado:?string, desde:?string, hasta:?string, buscar:?string}
     */
    private function leerFiltros(array $get, ?string &$error): array
    {
        $filtros = [
            'campana_id' => null,
            'estado' => null,
            'desde' => null,
            'hasta' => null,
            'buscar' => null,
        ];

        $campanaId = filter_var($get['campana'] ?? null, FILTER_VALIDATE_INT);
        if ($campanaId !== false && $campanaId >= 1) {
            $filtros['campana_id'] = $campanaId;
        }

        $estado = (string) ($get['estado'] ?? '');
        if ($estado !== '' && !in_array($estado, CampanaDestinatario::ESTADOS, true) && $estado !== 'incierto') {
            $error = 'El filtro de estado no es válido.';
        } elseif ($estado !== '') {
            $filtros['estado'] = $estado;
        }

        foreach (['desde', 'hasta'] as $campo) {
            $valor = trim((string) ($get[$campo] ?? ''));
            if ($valor === '') {
                continue;
            }
            $fecha = \DateTime::createFromFormat('Y-m-d', $valor);
            if ($fecha === false || $fecha->format('Y-m-d') !== $valor) {
                $error = "La fecha del filtro {$campo} debe tener formato AAAA-MM-DD.";
                continue;
            }
            $filtros[$campo] = $valor;
        }
        if ($filtros['desde'] !== null && $filtros['hasta'] !== null && $filtros['desde'] > $filtros['hasta']) {
            $error = 'El rango de fechas es inválido (el inicio es posterior al fin).';
            $filtros['desde'] = $filtros['hasta'] = null;
        }

        $buscar = trim((string) ($get['buscar'] ?? ''));
        if ($buscar !== '') {
            $filtros['buscar'] = mb_substr($buscar, 0, 100);
        }

        return $filtros;
    }

    /** Exporta el historial filtrado como CSV (UTF-8 con BOM para Excel). */
    private function exportarCsv(array $filtros, int $usuarioId): void
    {
        Auditoria::registrar($usuarioId, 'historial_exportado', 'campana_destinatarios', null, [
            'filtros' => array_filter($filtros, static fn ($v): bool => $v !== null && $v !== ''),
        ]);
        // Flujo potencialmente grande (hasta 100 000 filas): no debe quedar
        // retenido en el buffer global de la peticion.
        \App\Services\ManejadorErrores::desactivarBuffer();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="historial-envios.csv"');
        $canal = fopen('php://output', 'wb');
        self::escribirCsv($canal, $filtros);
        fclose($canal);
        exit;
    }

    /**
     * Escribe el CSV del historial en un canal y devuelve el número de filas.
     * Separado del controlador para poder probarlo sin emitir cabeceras HTTP.
     *
     * @param resource $canal
     */
    public static function escribirCsv($canal, array $filtros): int
    {
        $resultado = CampanaDestinatario::listarHistorial($filtros, 1, self::MAX_EXPORT);
        fwrite($canal, "\u{FEFF}");
        fputcsv($canal, [
            'id', 'campana', 'contacto', 'telefono', 'estado', 'incierto',
            'intentos', 'ultimo_error', 'enviado_en', 'message_id',
        ]);
        foreach ($resultado['destinatarios'] as $destinatario) {
            fputcsv($canal, [
                $destinatario['id'],
                $destinatario['campana_nombre'],
                $destinatario['nombre_contacto'],
                $destinatario['telefono_normalizado'],
                $destinatario['estado'],
                (int) $destinatario['incierto'],
                (int) $destinatario['intentos'],
                $destinatario['ultimo_error'],
                $destinatario['enviado_en'],
                $destinatario['evolution_message_id'],
            ]);
        }

        return count($resultado['destinatarios']);
    }
}
