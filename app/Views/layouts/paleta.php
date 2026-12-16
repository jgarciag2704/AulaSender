<?php

declare(strict_types=1);

/**
 * Paleta semántica única del sistema. Regla de lectura de color:
 *  gris    = inactivo / pendiente de empezar
 *  ámbar   = espera una decisión humana (revisar, autorizar, corregir)
 *  verde   = aprobado / en cola (todo listo, nada enviado aún)
 *  lima    = proceso automático en marcha (worker)
 *  verde UDL = terminó bien
 *  rojo    = terminó mal o se canceló
 *
 * Los tonos "bien / activo / en cola" usan la paleta institucional UDL
 * (#0B6B38 verde, #82D115 lima). Ámbar y rojo se conservan por semántica.
 */
return [
    'campanas' => [
        'borrador' => ['Borrador', 'bg-slate-100 text-slate-600'],
        'en_revision' => ['En revisión', 'bg-amber-100 text-amber-800'],
        'autorizada' => ['Autorizada · en cola', 'bg-[#eaf7ee] text-[#0b6b38]'],
        'en_envio' => ['En envío', 'bg-[#f3fbe8] text-[#3f7a0a]'],
        'pausada' => ['Pausada', 'bg-orange-100 text-orange-800'],
        'completada' => ['Completada', 'bg-[#0b6b38]/10 text-[#0b6b38]'],
        'cancelada' => ['Cancelada', 'bg-red-100 text-red-700'],
    ],
    'destinos' => [
        'pendiente' => ['Pendiente', 'bg-slate-100 text-slate-600'],
        'en_proceso' => ['Enviando…', 'bg-[#f3fbe8] text-[#3f7a0a]'],
        'enviado' => ['Enviado ✓', 'bg-[#0b6b38]/10 text-[#0b6b38]'],
        'fallido' => ['Fallido', 'bg-red-100 text-red-700'],
        'incierto' => ['Incierto · revisar', 'bg-amber-100 text-amber-800'],
        'omitido' => ['Omitido', 'bg-slate-100 text-slate-500'],
    ],
    'importaciones' => [
        'subida' => ['Pendiente de mapeo', 'bg-amber-100 text-amber-800'],
        'previsualizada' => ['Vista previa', 'bg-[#eaf7ee] text-[#0b6b38]'],
        'completada' => ['Completada', 'bg-[#0b6b38]/10 text-[#0b6b38]'],
        'fallida' => ['Fallida', 'bg-red-100 text-red-700'],
    ],
    'whatsapp' => [
        'open' => ['Conectado', 'bg-[#0b6b38]/10 text-[#0b6b38]'],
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
        'contactado' => ['Contactado', 'bg-[#eaf7ee] text-[#0b6b38]'],
        'interesado' => ['Interesado', 'bg-[#f3fbe8] text-[#3f7a0a]'],
        'pendiente_seguimiento' => ['Pendiente de seguimiento', 'bg-amber-100 text-amber-800'],
        'inscrito' => ['Inscrito', 'bg-[#0b6b38]/10 text-[#0b6b38]'],
        'no_interesado' => ['No interesado', 'bg-slate-200 text-slate-600'],
    ],
    // El consentimiento de WhatsApp tiene su propio semáforo: no debe confundirse
    // con el estado comercial del aspirante.
    'aspirantes_autorizacion' => [
        'no_autorizado' => ['Sin autorización de WhatsApp', 'bg-slate-100 text-slate-600'],
        'autorizado' => ['Autorizado para WhatsApp', 'bg-[#0b6b38]/10 text-[#0b6b38]'],
        'revocada' => ['Autorización revocada', 'bg-red-100 text-red-700'],
    ],
];
