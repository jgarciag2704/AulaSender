<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\RequiereAutenticacion;
use App\Models\Campana;
use App\Models\CampanaDestinatario;
use App\Models\Contacto;
use App\Models\Importacion;
use App\Models\InstanciaWhatsapp;
use App\Services\Auditoria;
use App\Services\Auth;

final class DashboardController
{
    public function manejar(): void
    {
        RequiereAutenticacion::manejar();
        header('Cache-Control: no-store, private');

        $usuario = Auth::usuarioActual();
        $csrf = Auth::tokenCsrf();
        $esAdministrador = Auth::esAdministrador();

        // Todas las cifras provienen de la base; nada simulado.
        $contactos = Contacto::resumen();
        $importaciones = Importacion::resumen();
        $campanas = Campana::resumenEstados();
        $envios = CampanaDestinatario::metricasGlobales();
        $serie = CampanaDestinatario::actividadDiaria(14);
        $campanasRecientes = Campana::recientes(5);
        $actividad = Auditoria::recientes(10);
        $instancia = $esAdministrador ? InstanciaWhatsapp::obtener() : null;

        require dirname(__DIR__) . '/Views/dashboard/index.php';
    }
}
