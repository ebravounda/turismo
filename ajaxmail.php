<?php
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_POST)) {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Método no permitido']);
    exit;
}

// Load contact email from site settings
$settings_file = __DIR__ . '/reservas/site_settings.json';
$settings = file_exists($settings_file) ? (json_decode(file_get_contents($settings_file), true) ?: []) : [];
$to_email  = !empty($settings['footer_email1']) ? $settings['footer_email1'] : 'hola@tuktuknorris.es';

// Sanitize inputs
function clean_field(string $val): string {
    return htmlspecialchars(strip_tags(trim($val)), ENT_QUOTES, 'UTF-8');
}

$nombre   = clean_field($_POST['full_name'] ?? '');
$email    = filter_var(trim($_POST['email'] ?? ''), FILTER_VALIDATE_EMAIL) ? trim($_POST['email']) : '';
$asunto   = clean_field($_POST['subject']   ?? '');
$telefono = clean_field($_POST['phone']     ?? '');
$mensaje  = clean_field($_POST['message']   ?? '');

// Validation
$errors = [];
if (empty($nombre))  $errors[] = 'El nombre es obligatorio';
if (empty($email))   $errors[] = 'El email no es válido';
if (empty($asunto))  $errors[] = 'El asunto es obligatorio';
if (empty($mensaje)) $errors[] = 'El mensaje es obligatorio';

if (!empty($errors)) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => implode('. ', $errors)]);
    exit;
}

$subject = '[TukTuk Norris Web] ' . $asunto;
$body    = "
<html><body style='font-family:sans-serif;color:#333;'>
<h2 style='color:#f0a500;'>Nuevo mensaje de contacto</h2>
<table style='width:100%;border-collapse:collapse;'>
<tr><td style='padding:8px;font-weight:bold;width:120px;'>Nombre:</td><td style='padding:8px;'>{$nombre}</td></tr>
<tr><td style='padding:8px;font-weight:bold;'>Email:</td><td style='padding:8px;'><a href='mailto:{$email}'>{$email}</a></td></tr>
" . ($telefono ? "<tr><td style='padding:8px;font-weight:bold;'>Teléfono:</td><td style='padding:8px;'>{$telefono}</td></tr>" : "") . "
<tr><td style='padding:8px;font-weight:bold;'>Asunto:</td><td style='padding:8px;'>{$asunto}</td></tr>
<tr><td style='padding:8px;font-weight:bold;vertical-align:top;'>Mensaje:</td><td style='padding:8px;'>" . nl2br($mensaje) . "</td></tr>
</table>
<hr style='margin:20px 0;border:none;border-top:1px solid #eee;'>
<p style='color:#aaa;font-size:12px;'>Enviado desde tuktuknorris.es — Contacta al remitente en {$email}</p>
</body></html>";

$headers  = "MIME-Version: 1.0\r\n";
$headers .= "Content-Type: text/html; charset=UTF-8\r\n";
$headers .= "From: TukTuk Norris Web <noreply@tuktuknorris.es>\r\n";
$headers .= "Reply-To: {$nombre} <{$email}>\r\n";
$headers .= "X-Mailer: PHP/" . phpversion();

if (mail($to_email, $subject, $body, $headers)) {
    echo json_encode(['success' => true, 'message' => '¡Mensaje enviado! Te responderemos pronto.']);
} else {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'No se pudo enviar. Por favor llámanos directamente.']);
}
