<?php
require_once __DIR__ . '/config.php';
session_start();

header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['admin'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'No autorizado']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Método no permitido']);
    exit;
}

if (!hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'] ?? '')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Token inválido']);
    exit;
}

$number = preg_replace('/\D/', '', trim($_POST['number'] ?? ''));
if (strlen($number) < 8 || strlen($number) > 15) {
    echo json_encode(['success' => false, 'message' => 'Número inválido. Usa solo dígitos con prefijo de país, ej: 34612345678']);
    exit;
}

if (empty(EVOLUTION_API_URL) || empty(EVOLUTION_INSTANCE) || empty(EVOLUTION_API_KEY)) {
    echo json_encode(['success' => false, 'message' => 'Evolution no está configurado. Guarda primero la URL, instancia y API key.']);
    exit;
}

$message = "✅ *Prueba TukTuk Norris*\n\n"
         . "Este es un mensaje de prueba del sistema de notificaciones.\n\n"
         . "Si recibes este mensaje, la integración de WhatsApp con Evolution API funciona correctamente. 🛺\n\n"
         . "_TukTuk Norris — Málaga_";

$url     = EVOLUTION_API_URL . '/message/sendText/' . EVOLUTION_INSTANCE;
$payload = json_encode([
    'number'      => $number,
    'options'     => ['delay' => 1200, 'presence' => 'composing'],
    'textMessage' => ['text' => $message],
]);

$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => $payload,
    CURLOPT_TIMEOUT        => 15,
    CURLOPT_HTTPHEADER     => [
        'Content-Type: application/json',
        'apikey: ' . EVOLUTION_API_KEY,
    ],
]);
$body = curl_exec($ch);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$err  = curl_error($ch);
curl_close($ch);

if ($err) {
    echo json_encode(['success' => false, 'message' => 'Error de conexión: ' . $err]);
    exit;
}

$resp = json_decode($body ?: '{}', true);
if ($code >= 200 && $code < 300) {
    echo json_encode(['success' => true]);
} else {
    $detail = $resp['message'] ?? $resp['error'] ?? ('HTTP ' . $code);
    echo json_encode(['success' => false, 'message' => $detail]);
}
