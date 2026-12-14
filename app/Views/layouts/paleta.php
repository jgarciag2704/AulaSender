<?php

declare(strict_types=1);

/**
 * Paleta semántica única del sistema. Regla de lectura de color:
 *  gris    = inactivo / pendiente de empezar
 *  ámbar   = espera una decisión humana (revisar, autorizar, corregir)
 *  azul    = aprobado / en cola (todo listo, nada enviado aún)
 *  índigo  = proceso automático en marcha (worker)
 *  verde   = terminó bien
 *  rojo    = terminó mal o se canceló
 * Incluir desde una vista: $paleta = require __DIR__ . '/paleta.php';
 */
return [
    'campanas' => [
        'borrador' => ['Borrador', 'bg-slate-100 text-slate-600'],
        'en_revision' => ['En revisión', 'bg-amber-100 text-amber-800'],
        'autorizada' => ['Autorizada · en cola', 'bg-sky-100 text-sky-800'],
        'en_envio' => ['En envío', 'bg-indigo-100 text-indigo-800'],
        'pausada' => ['Pausada', 'bg-orange-100 text-orange-800'],
        'completada' => ['Completada', 'bg-emerald-100 text-emerald-800'],
        'cancelada' => ['Cancelada', 'bg-red-100 text-red-700'],
    ],
    'destinos' => [
        'pendiente' => ['Pendiente', 'bg-slate-100 text-slate-600'],
        'en_proceso' => ['Enviando…', 'bg-indigo-100 text-indigo-800'],
        'enviado' => ['Enviado ✔', 'bg-emerald-100 text-emerald-800'],
        'fallido' => ['Fallido', 'bg-red-100 text-red-700'],
        'incierto' => ['Incierto · revisar', 'bg-amber-100 text-amber-800'],
        'omitido' => ['Omitido', 'bg-slate-100 text-slate-500'],
    ],
    'importaciones' => [
        'subida' => ['Pendiente de mapeo', 'bg-amber-100 text-amber-800'],
        'previsualizada' => ['Vista previa', 'bg-sky-100 text-sky-800'],
        'completada' => ['Completada', 'bg-emerald-100 text-emerald-800'],
        'fallida' => ['Fallida', 'bg-red-100 text-red-700'],
    ],
    'whatsapp' => [
        'open' => ['Conectado', 'bg-emerald-100 text-emerald-800'],
        'connecting' => ['Conectando', 'bg-amber-100 text-amber-800'],
        'close' => ['Desconectado', 'bg-slate-100 text-slate-600'],
        'error' => ['Error de conexión', 'bg-red-100 text-red-700'],
    ],
    // Seguimiento de aspirantes. Respeta la regla de lectura de arriba:
    // ámbar = espera una decisión humana (pendiente_seguimiento), verde = terminó
    // bien (inscrito). «no_interesado» va en gris y no en rojo porque una negativa
    // del aspirante es un resultado legítimo, no un fallo del proceso.
    'aspirantes' => [
        'nuevo' => ['Nuevo', 'bg-slate-100 text-slate-600'],
        'contactado' => ['Contactado', 'bg-sky-100 text-sky-800'],
        'interesado' => ['Interesado', 'bg-teal-100 text-teal-800'],
        'pendiente_seguimiento' => ['Pendiente de seguimiento', 'bg-amber-100 text-amber-800'],
        'inscrito' => ['Inscrito', 'bg-emerald-100 text-emerald-800'],
        'no_interesado' => ['No interesado', 'bg-slate-200 text-slate-600'],
    ],
    // El consentimiento de WhatsApp tiene su propio semáforo: no debe confundirse
    // con el estado comercial del aspirante.
    'aspirantes_autorizacion' => [
        'no_autorizado' => ['Sin autorización de WhatsApp', 'bg-slate-100 text-slate-600'],
        'autorizado' => ['Autorizado para WhatsApp', 'bg-emerald-100 text-emerald-800'],
        'revocada' => ['Autorización revocada', 'bg-red-100 text-red-700'],
    ],
];
