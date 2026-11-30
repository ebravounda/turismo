<?php
/**
 * Envío de WhatsApp via Evolution API.
 * Envía mensajes formales al cliente y al admin.
 * Mensajes variados para reducir riesgo de ban.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/settings.php';

function enviarWhatsappReserva(array $r): bool {
    if (empty(EVOLUTION_API_URL) || empty(EVOLUTION_INSTANCE) || empty(EVOLUTION_API_KEY)) {
        return false;
    }

    $settings = getSettings();
    $punto    = $settings['punto_encuentro'] ?? 'Plaza de la Constitución, Málaga';
    $siteName = $settings['site_name']       ?? 'TukTuk Norris';

    $fechaFmt = !empty($r['fecha']) ? date('d/m/Y', strtotime($r['fecha'])) : '—';
    $horaFmt  = !empty($r['hora'])  ? substr($r['hora'], 0, 5) . ' h' : '—';
    $personas = (int)($r['personas'] ?? 1);
    $pagado   = !empty($r['pagado']);
    $montoStr = ($pagado && !empty($r['monto']) && $r['monto'] > 0)
        ? number_format((float)$r['monto'], 2, ',', '.') . ' €'
        : 'Pendiente de pago';

    // ── Mensaje al cliente ─────────────────────────────────────────
    $clienteOk = false;
    $telefono  = preg_replace('/\s+/', '', $r['telefono'] ?? '');
    if (!empty($telefono)) {
        // Normalizar al formato sin "+" para Evolution (solo dígitos)
        $telefono = ltrim($telefono, '+');
        $msgCliente = _ttn_msg_cliente($r['nombre'] ?? '', $r['tipo_tour'] ?? '', $fechaFmt, $horaFmt, $personas, $montoStr, $r['id'] ?? '', $punto, $siteName);
        $clienteOk = _ttn_evo_send($telefono, $msgCliente);
    }

    // ── Mensaje al admin ───────────────────────────────────────────
    $adminNumber = ltrim(preg_replace('/\s+/', '', EVOLUTION_ADMIN_NUMBER), '+');
    if (!empty($adminNumber)) {
        $msgAdmin = _ttn_msg_admin($r['nombre'] ?? '', $r['email'] ?? '', $r['telefono'] ?? '', $r['tipo_tour'] ?? '', $fechaFmt, $horaFmt, $personas, $montoStr, $r['id'] ?? '', $siteName);
        _ttn_evo_send($adminNumber, $msgAdmin);
    }

    return $clienteOk;
}

// ── Envío via Evolution API ────────────────────────────────────
function _ttn_evo_send(string $number, string $message): bool {
    $url     = EVOLUTION_API_URL . '/api/v1/send';
    $payload = json_encode([
        'instanceName' => EVOLUTION_INSTANCE,
        'number'       => $number,
        'type'         => 'text',
        'message'      => $message,
    ]);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . EVOLUTION_API_KEY,
            'Content-Type: application/json',
        ],
        CURLOPT_TIMEOUT => 15,
    ]);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode < 200 || $httpCode >= 300) {
        error_log("Evolution WhatsApp error {$httpCode} → $number: $response");
        return false;
    }
    return true;
}

// ── Mensaje al cliente (variado) ───────────────────────────────
function _ttn_msg_cliente(string $nombre, string $tour, string $fecha, string $hora, int $personas, string $monto, string $id, string $punto, string $siteName): string {
    // Array de plantillas formales variadas para evitar filtros de spam
    $plantillas = [
        "Estimado/a {nombre},\n\nNos complace confirmar su reserva con {site}.\n\n"
        . "Detalles de su experiencia:\n"
        . "• Tour: {tour}\n• Fecha: {fecha} a las {hora}\n• Personas: {personas}\n"
        . "• Importe: {monto}\n• Referencia: {id}\n\n"
        . "Punto de inicio del recorrido:\n{punto}\n\n"
        . "Recuerde que puede cancelar sin coste hasta 24 horas antes.\n"
        . "Estamos a su disposición para cualquier consulta.\n\n"
        . "Un cordial saludo,\n{site}",

        "Hola {nombre},\n\nGracias por elegir {site} para descubrir Málaga.\n"
        . "Su reserva ha sido registrada con éxito.\n\n"
        . "Resumen:\n"
        . "  Tour: {tour}\n  Día: {fecha} · Hora: {hora}\n  Viajeros: {personas}\n"
        . "  Total: {monto}\n  Ref.: {id}\n\n"
        . "Le esperamos en: {punto}\n\n"
        . "Política de cancelación: 100 % de reembolso con más de 24 h de antelación.\n\n"
        . "¡Que disfrute del tour!\n{site}",

        "Buenos días/tardes, {nombre}.\n\n"
        . "Le confirmamos que hemos recibido su solicitud de reserva.\n\n"
        . "Información de su tour:\n"
        . "  · Experiencia: {tour}\n  · Fecha y hora: {fecha} · {hora}\n"
        . "  · Número de personas: {personas}\n  · Importe total: {monto}\n"
        . "  · Código de reserva: {id}\n\n"
        . "Lugar de encuentro: {punto}\n\n"
        . "Para cualquier modificación o consulta, responda a este mensaje.\n"
        . "Gracias por confiar en {site}.",
    ];

    $tpl = $plantillas[crc32($id) % count($plantillas)];
    return str_replace(
        ['{nombre}','{tour}','{fecha}','{hora}','{personas}','{monto}','{id}','{punto}','{site}'],
        [$nombre,   $tour,   $fecha,   $hora,   $personas,   $monto,  $id,   $punto,  $siteName],
        $tpl
    );
}

// ── Mensaje al admin ───────────────────────────────────────────
function _ttn_msg_admin(string $nombre, string $email, string $telefono, string $tour, string $fecha, string $hora, int $personas, string $monto, string $id, string $siteName): string {
    $plantillas = [
        "Nueva reserva recibida en {site}.\n\n"
        . "Ref.: {id}\n"
        . "Cliente: {nombre}\n"
        . "Contacto: {email} · {telefono}\n"
        . "Tour: {tour}\n"
        . "Fecha: {fecha} a las {hora}\n"
        . "Personas: {personas}\n"
        . "Importe: {monto}\n\n"
        . "Revise el panel de administración para gestionar esta reserva.",

        "Alerta de nueva reserva — {site}\n\n"
        . "Código: {id}\n"
        . "Nombre: {nombre}\n"
        . "Email: {email}\n"
        . "Teléfono: {telefono}\n"
        . "Experiencia: {tour}\n"
        . "Programada para: {fecha} · {hora}\n"
        . "Viajeros: {personas} · Total: {monto}\n\n"
        . "Acceda al panel para confirmar.",

        "Recordatorio de gestión — {site}\n\n"
        . "Se ha registrado una nueva solicitud de reserva.\n\n"
        . "Datos principales:\n"
        . "  Ref.: {id}\n  Solicitante: {nombre}\n  Teléfono: {telefono}\n"
        . "  Tour: {tour}\n  Fecha/Hora: {fecha} · {hora}\n"
        . "  Personas: {personas} · Importe: {monto}\n\n"
        . "Por favor, revise el panel administrativo a la mayor brevedad.",
    ];

    $tpl = $plantillas[crc32($id . 'admin') % count($plantillas)];
    return str_replace(
        ['{nombre}','{email}','{telefono}','{tour}','{fecha}','{hora}','{personas}','{monto}','{id}','{site}'],
        [$nombre,   $email,   $telefono,   $tour,   $fecha,   $hora,   $personas,   $monto,  $id,  $siteName],
        $tpl
    );
}
