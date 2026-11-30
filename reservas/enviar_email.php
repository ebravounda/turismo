<?php
/**
 * Envío de emails de confirmación de reserva via Resend API.
 * Adjunta el PDF de confirmación tanto al cliente como al admin.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/pdf_generator.php';

function enviarEmailReserva(array $r): bool {
    if (empty(RESEND_API_KEY)) return false;

    $settings  = getSettings();
    $siteName  = $settings['site_name']     ?? 'TukTuk Norris';
    $sitePhone = $settings['telefono']       ?? '+34 951 234 567';
    $punto     = $settings['punto_encuentro'] ?? 'Plaza de la Constitución, Málaga';
    $fromEmail = RESEND_FROM_EMAIL;
    $adminEmail = ADMIN_EMAIL;

    $fechaFmt    = !empty($r['fecha']) ? date('d/m/Y', strtotime($r['fecha'])) : '—';
    $horaFmt     = !empty($r['hora'])  ? substr($r['hora'], 0, 5) . ' h' : '—';
    $personas    = (int)($r['personas'] ?? 1);
    $pagado      = !empty($r['pagado']);
    $montoStr    = ($pagado && !empty($r['monto']) && $r['monto'] > 0)
        ? number_format((float)$r['monto'], 2, ',', '.') . ' €'
        : 'A pagar el día del tour';
    $necesidades = !empty($r['necesidades']) ? $r['necesidades'] : '';

    // Generate PDF
    $pdf     = (new ReservaPDF())->generate($r);
    $pdfB64  = base64_encode($pdf);
    $pdfName = 'reserva-' . preg_replace('/[^A-Za-z0-9\-]/', '', $r['id'] ?? 'tuktuk') . '.pdf';

    // ── Email al cliente ───────────────────────────────────────────
    $clientHtml = _ttn_email_html_cliente($r, $siteName, $sitePhone, $punto, $fechaFmt, $horaFmt, $personas, $montoStr, $necesidades);
    $okClient   = _ttn_resend_send(
        to:          [['email' => $r['email'], 'name' => $r['nombre']]],
        from:        "$siteName <$fromEmail>",
        subject:     "✅ Reserva confirmada · {$r['tipo_tour']} · {$fechaFmt}",
        html:        $clientHtml,
        pdfB64:      $pdfB64,
        pdfName:     $pdfName
    );

    // ── Email al admin ─────────────────────────────────────────────
    if (!empty($adminEmail)) {
        $adminHtml = _ttn_email_html_admin($r, $siteName, $fechaFmt, $horaFmt, $personas, $montoStr, $necesidades);
        _ttn_resend_send(
            to:          [['email' => $adminEmail, 'name' => "$siteName Admin"]],
            from:        "$siteName <$fromEmail>",
            subject:     "🛺 Nueva reserva #{$r['id']} · {$r['nombre']} · {$fechaFmt}",
            html:        $adminHtml,
            pdfB64:      $pdfB64,
            pdfName:     $pdfName
        );
    }

    return $okClient;
}

// ── Resend API call ────────────────────────────────────────────
function _ttn_resend_send(array $to, string $from, string $subject, string $html, string $pdfB64, string $pdfName): bool {
    $payload = [
        'from'        => $from,
        'to'          => array_map(fn($r) => $r['email'], $to),
        'subject'     => $subject,
        'html'        => $html,
        'attachments' => [[
            'filename' => $pdfName,
            'content'  => $pdfB64,
        ]],
    ];

    $ch = curl_init('https://api.resend.com/emails');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . RESEND_API_KEY,
            'Content-Type: application/json',
        ],
        CURLOPT_TIMEOUT => 20,
    ]);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode < 200 || $httpCode >= 300) {
        error_log("Resend error {$httpCode}: $response");
        return false;
    }
    return true;
}

// ── HTML email cliente ─────────────────────────────────────────
function _ttn_email_html_cliente(array $r, string $siteName, string $sitePhone, string $punto, string $fechaFmt, string $horaFmt, int $personas, string $montoStr, string $necesidades = ''): string {
    $nombre    = htmlspecialchars($r['nombre']    ?? '', ENT_QUOTES);
    $tour      = htmlspecialchars($r['tipo_tour'] ?? '', ENT_QUOTES);
    $id        = htmlspecialchars($r['id']        ?? '', ENT_QUOTES);
    $puntoHtml = nl2br(htmlspecialchars($punto, ENT_QUOTES));
    $necRow    = $necesidades
        ? "<tr><td style=\"color:#888;font-size:13px;\">Necesidades</td><td style=\"color:#e74c3c;font-weight:700;\">⚠️ " . htmlspecialchars($necesidades, ENT_QUOTES) . "</td></tr>"
        : '';
    return <<<HTML
<!DOCTYPE html>
<html lang="es">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>
<body style="margin:0;padding:0;background:#f5f5f5;font-family:Arial,Helvetica,sans-serif;">
  <table width="100%" cellpadding="0" cellspacing="0" style="background:#f5f5f5;padding:30px 0;">
    <tr><td align="center">
      <table width="600" cellpadding="0" cellspacing="0" style="background:#ffffff;border-radius:8px;overflow:hidden;max-width:600px;">
        <!-- Header -->
        <tr><td style="background:#f0a500;padding:28px 32px;">
          <h1 style="margin:0;color:#fff;font-size:24px;font-weight:700;">🛺 {$siteName}</h1>
          <p style="margin:6px 0 0;color:#fff;font-size:14px;opacity:.9;">Confirmación de Reserva</p>
        </td></tr>
        <!-- Body -->
        <tr><td style="padding:32px;">
          <p style="font-size:16px;color:#333;">Hola <strong>{$nombre}</strong>,</p>
          <p style="color:#555;line-height:1.6;">Hemos recibido tu reserva correctamente. Adjunto encontrarás el PDF con todos los detalles. ¡Estamos deseando mostrarte Málaga!</p>

          <table width="100%" cellpadding="0" cellspacing="0" style="background:#fdf8ee;border-left:4px solid #f0a500;border-radius:4px;margin:24px 0;">
            <tr><td style="padding:20px 24px;">
              <table width="100%" cellpadding="6" cellspacing="0">
                <tr><td style="color:#888;font-size:13px;width:140px;">Referencia</td><td style="font-weight:700;color:#333;">{$id}</td></tr>
                <tr><td style="color:#888;font-size:13px;">Tour</td><td style="color:#333;">{$tour}</td></tr>
                <tr><td style="color:#888;font-size:13px;">Fecha</td><td style="color:#333;">{$fechaFmt}</td></tr>
                <tr><td style="color:#888;font-size:13px;">Hora</td><td style="color:#333;">{$horaFmt}</td></tr>
                <tr><td style="color:#888;font-size:13px;">Personas</td><td style="color:#333;">{$personas}</td></tr>
                <tr><td style="color:#888;font-size:13px;">Importe</td><td style="font-weight:700;color:#f0a500;">{$montoStr}</td></tr>
                {$necRow}
              </table>
            </td></tr>
          </table>

          <p style="color:#555;font-size:14px;"><strong>📍 Punto de encuentro:</strong><br>{$puntoHtml}</p>

          <table width="100%" cellpadding="0" cellspacing="0" style="background:#fff8f0;border-radius:4px;margin:20px 0;padding:0;">
            <tr><td style="padding:16px 20px;">
              <p style="margin:0 0 8px;font-size:13px;font-weight:700;color:#c0392b;">⚠️ Política de cancelación</p>
              <p style="margin:0;font-size:13px;color:#555;line-height:1.6;">
                Con más de 24 h de antelación: reembolso del 100%<br>
                Con menos de 24 h: reembolso del 50%
              </p>
            </td></tr>
          </table>

          <p style="color:#555;font-size:14px;">¿Tienes alguna pregunta? Responde a este correo o llámanos al <strong>{$sitePhone}</strong>.</p>
          <p style="color:#888;font-size:13px;margin-top:32px;">¡Hasta pronto en Málaga! 🌞<br><strong style="color:#f0a500;">{$siteName}</strong></p>
        </td></tr>
        <!-- Footer -->
        <tr><td style="background:#f9f9f9;padding:16px 32px;border-top:1px solid #eee;">
          <p style="margin:0;font-size:11px;color:#aaa;text-align:center;">Este correo ha sido enviado de forma automática. Por favor no respondas a esta dirección si no quieres contestación.</p>
        </td></tr>
      </table>
    </td></tr>
  </table>
</body>
</html>
HTML;
}

// ── HTML email admin ───────────────────────────────────────────
function _ttn_email_html_admin(array $r, string $siteName, string $fechaFmt, string $horaFmt, int $personas, string $montoStr, string $necesidades = ''): string {
    $nombre   = htmlspecialchars($r['nombre']    ?? '', ENT_QUOTES);
    $email    = htmlspecialchars($r['email']     ?? '', ENT_QUOTES);
    $telefono = htmlspecialchars($r['telefono']  ?? '', ENT_QUOTES);
    $tour     = htmlspecialchars($r['tipo_tour'] ?? '', ENT_QUOTES);
    $id       = htmlspecialchars($r['id']        ?? '', ENT_QUOTES);
    $idioma   = htmlspecialchars($r['idioma']    ?? 'Español', ENT_QUOTES);
    $adminUrl = SITE_URL . '/reservas/admin.php';

    $necAdminRow = '';
    if (!empty($necesidades)) {
        $n = htmlspecialchars($necesidades, ENT_QUOTES);
        $necAdminRow = "<tr style=\"background:#fff3cd;\"><td style=\"color:#888;font-size:13px;border-bottom:1px solid #f0f0f0;padding:10px 12px;font-weight:700;\">⚠️ Necesidades</td><td style=\"border-bottom:1px solid #f0f0f0;padding:10px 12px;color:#c0392b;font-weight:700;\">$n</td></tr>";
    }
    $mensajeRow = '';
    if (!empty($r['mensaje'])) {
        $m = nl2br(htmlspecialchars($r['mensaje'], ENT_QUOTES));
        $mensajeRow = "<tr style=\"background:#fafafa;\"><td style=\"color:#888;font-size:13px;padding:10px 12px;vertical-align:top;\">Mensaje</td><td style=\"padding:10px 12px;\">$m</td></tr>";
    }

    return <<<HTML
<!DOCTYPE html>
<html lang="es">
<head><meta charset="UTF-8"></head>
<body style="margin:0;padding:0;background:#f5f5f5;font-family:Arial,Helvetica,sans-serif;">
  <table width="100%" cellpadding="0" cellspacing="0" style="background:#f5f5f5;padding:30px 0;">
    <tr><td align="center">
      <table width="600" cellpadding="0" cellspacing="0" style="background:#ffffff;border-radius:8px;overflow:hidden;max-width:600px;">
        <tr><td style="background:#2c3e50;padding:24px 32px;">
          <h1 style="margin:0;color:#f0a500;font-size:20px;">🛺 Nueva reserva recibida</h1>
          <p style="margin:4px 0 0;color:#aaa;font-size:13px;">{$siteName} · Panel Admin</p>
        </td></tr>
        <tr><td style="padding:28px 32px;">
          <table width="100%" cellpadding="8" cellspacing="0" style="border-collapse:collapse;">
            <tr style="background:#fdf8ee;"><td style="color:#888;font-size:13px;width:140px;border-bottom:1px solid #f0f0f0;padding:10px 12px;">Referencia</td><td style="font-weight:700;border-bottom:1px solid #f0f0f0;padding:10px 12px;">{$id}</td></tr>
            <tr><td style="color:#888;font-size:13px;border-bottom:1px solid #f0f0f0;padding:10px 12px;">Cliente</td><td style="border-bottom:1px solid #f0f0f0;padding:10px 12px;">{$nombre}</td></tr>
            <tr style="background:#fafafa;"><td style="color:#888;font-size:13px;border-bottom:1px solid #f0f0f0;padding:10px 12px;">Email</td><td style="border-bottom:1px solid #f0f0f0;padding:10px 12px;"><a href="mailto:{$email}" style="color:#f0a500;">{$email}</a></td></tr>
            <tr><td style="color:#888;font-size:13px;border-bottom:1px solid #f0f0f0;padding:10px 12px;">Teléfono</td><td style="border-bottom:1px solid #f0f0f0;padding:10px 12px;"><a href="tel:{$telefono}" style="color:#f0a500;">{$telefono}</a></td></tr>
            <tr style="background:#fafafa;"><td style="color:#888;font-size:13px;border-bottom:1px solid #f0f0f0;padding:10px 12px;">Tour</td><td style="border-bottom:1px solid #f0f0f0;padding:10px 12px;">{$tour}</td></tr>
            <tr><td style="color:#888;font-size:13px;border-bottom:1px solid #f0f0f0;padding:10px 12px;">Fecha</td><td style="border-bottom:1px solid #f0f0f0;padding:10px 12px;">{$fechaFmt}</td></tr>
            <tr style="background:#fafafa;"><td style="color:#888;font-size:13px;border-bottom:1px solid #f0f0f0;padding:10px 12px;">Hora</td><td style="border-bottom:1px solid #f0f0f0;padding:10px 12px;">{$horaFmt}</td></tr>
            <tr><td style="color:#888;font-size:13px;border-bottom:1px solid #f0f0f0;padding:10px 12px;">Personas</td><td style="border-bottom:1px solid #f0f0f0;padding:10px 12px;">{$personas}</td></tr>
            <tr style="background:#fafafa;"><td style="color:#888;font-size:13px;border-bottom:1px solid #f0f0f0;padding:10px 12px;">Importe</td><td style="font-weight:700;color:#f0a500;border-bottom:1px solid #f0f0f0;padding:10px 12px;">{$montoStr}</td></tr>
            <tr><td style="color:#888;font-size:13px;border-bottom:1px solid #f0f0f0;padding:10px 12px;">Idioma</td><td style="border-bottom:1px solid #f0f0f0;padding:10px 12px;">{$idioma}</td></tr>
            {$necAdminRow}
            {$mensajeRow}
          </table>

          <div style="text-align:center;margin-top:28px;">
            <a href="{$adminUrl}" style="display:inline-block;background:#f0a500;color:#fff;text-decoration:none;padding:12px 32px;border-radius:4px;font-weight:700;font-size:14px;">Ver en el panel admin →</a>
          </div>
        </td></tr>
        <tr><td style="background:#f9f9f9;padding:14px 32px;border-top:1px solid #eee;">
          <p style="margin:0;font-size:11px;color:#aaa;text-align:center;">Notificación automática · {$siteName}</p>
        </td></tr>
      </table>
    </td></tr>
  </table>
</body>
</html>
HTML;
}
