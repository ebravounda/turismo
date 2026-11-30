<?php
// ══════════════════════════════════════════════════════════════
//  TukTuk Norris — Configuración de base de datos
//  Edita estos valores con los datos de tu Plesk
// ══════════════════════════════════════════════════════════════

define('DB_HOST',    '127.0.0.1');
define('DB_NAME',    'tuktuk_norris');
define('DB_USER',    'tuktusr');
define('DB_PASS',    '6OMP4c5hsdb?jpo@');
define('DB_CHARSET', 'utf8mb4');

// ── Contraseña del panel admin ─────────────────────────────────
define('ADMIN_USER', 'admin');
define('ADMIN_PASS', 'tuktuk2024');

// ── Zona horaria ───────────────────────────────────────────────
date_default_timezone_set('Europe/Madrid');

// ── Producción segura ──────────────────────────────────────────
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('session.cookie_httponly', 1);
ini_set('session.cookie_secure', 1);
ini_set('session.cookie_samesite', 'Strict');
ini_set('session.use_strict_mode', 1);

// ── API keys: lee desde api_keys.json si existe (configurado desde el admin) ──
$_ttn_api_file = __DIR__ . '/api_keys.json';
$_ttn_ak = file_exists($_ttn_api_file) ? (json_decode(file_get_contents($_ttn_api_file), true) ?: []) : [];

define('STRIPE_PUBLIC_KEY',      !empty($_ttn_ak['stripe_public'])    ? $_ttn_ak['stripe_public']    : 'pk_test_REPLACE_WITH_YOUR_KEY');
define('STRIPE_SECRET_KEY',      !empty($_ttn_ak['stripe_secret'])    ? $_ttn_ak['stripe_secret']    : 'sk_test_REPLACE_WITH_YOUR_KEY');
define('STRIPE_WEBHOOK_SECRET',  !empty($_ttn_ak['stripe_webhook'])   ? $_ttn_ak['stripe_webhook']   : 'whsec_REPLACE_WITH_YOUR_WEBHOOK_SECRET');
define('SITE_URL',               !empty($_ttn_ak['site_url'])         ? $_ttn_ak['site_url']         : 'https://www.tuktuknorris.es');
// Resend (email)
define('RESEND_API_KEY',         !empty($_ttn_ak['resend_api_key'])   ? $_ttn_ak['resend_api_key']   : '');
define('RESEND_FROM_EMAIL',      !empty($_ttn_ak['resend_from'])      ? $_ttn_ak['resend_from']      : 'reservas@tuktuknorris.es');
define('ADMIN_EMAIL',            !empty($_ttn_ak['admin_email'])      ? $_ttn_ak['admin_email']      : 'hola@tuktuknorris.es');
// Evolution (WhatsApp)
define('EVOLUTION_API_URL',      !empty($_ttn_ak['evo_url'])          ? rtrim($_ttn_ak['evo_url'],'/') : '');
define('EVOLUTION_INSTANCE',     !empty($_ttn_ak['evo_instance'])     ? $_ttn_ak['evo_instance']     : '');
define('EVOLUTION_API_KEY',      !empty($_ttn_ak['evo_api_key'])      ? $_ttn_ak['evo_api_key']      : '');
define('EVOLUTION_ADMIN_NUMBER', !empty($_ttn_ak['evo_admin_number']) ? $_ttn_ak['evo_admin_number'] : '');
unset($_ttn_api_file, $_ttn_ak);

// ── Ajustes del sitio (site_settings.json) ────────────────────
function getSettings(): array {
    $file = __DIR__ . '/site_settings.json';
    $defaults = [
        'punto_encuentro' => 'Costado Ayuntamiento de Málaga',
        'telefono'        => '+34 677228416',
        'cancelacion'     => 'Gratuita hasta 24h antes',
        'pago'            => 'El día del tour en efectivo o tarjeta',
        'site_name'       => 'TukTuk Norris',
        'whatsapp'        => '',
    ];
    if (!file_exists($file)) return $defaults;
    $data = json_decode(file_get_contents($file), true);
    return is_array($data) ? array_merge($defaults, $data) : $defaults;
}

// ── Conexión PDO (no tocar) ────────────────────────────────────
function getDB(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    }
    return $pdo;
}
