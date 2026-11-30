<?php
require_once __DIR__ . '/config.php';
session_start();

// ── Security headers ───────────────────────────────────────────
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('X-XSS-Protection: 1; mode=block');
header('Referrer-Policy: same-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'");

// ── Session timeout (30 min inactivity) ────────────────────────
if (isset($_SESSION['admin'])) {
    if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity'] > 1800)) {
        session_destroy();
        header('Location: admin.php?expired=1');
        exit;
    }
    $_SESSION['last_activity'] = time();
}

// ── CSRF token ─────────────────────────────────────────────────
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// ── Logout ─────────────────────────────────────────────────────
if (isset($_GET['logout'])) {
    session_destroy();
    header('Location: admin.php');
    exit;
}

// ── Login ──────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login'])) {
    if ($_POST['username'] === ADMIN_USER && $_POST['password'] === ADMIN_PASS) {
        session_regenerate_id(true);
        $_SESSION['admin'] = true;
        header('Location: admin.php');
        exit;
    }
    $login_error = 'Usuario o contraseña incorrectos';
}

// ── Cambiar estado ─────────────────────────────────────────────
if (isset($_SESSION['admin']) && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['change_status'])) {
    $allowed = ['pendiente', 'confirmada', 'cancelada'];
    $new_status = $_POST['new_status'] ?? '';
    $res_id     = $_POST['res_id']     ?? '';
    if ($res_id && in_array($new_status, $allowed)) {
        $db = getDB();
        $db->prepare("UPDATE reservas SET estado = ? WHERE id = ?")->execute([$new_status, $res_id]);
    }
    $qs = http_build_query(array_filter(['vista' => $_GET['vista'] ?? null, 'fecha' => $_GET['fecha'] ?? null]));
    header('Location: admin.php' . ($qs ? '?' . $qs : ''));
    exit;
}

// ── Eliminar reserva (POST + CSRF) ────────────────────────────
if (isset($_SESSION['admin']) && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['delete_id'])) {
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'] ?? '')) {
        http_response_code(403); die('Token inválido');
    }
    $db = getDB();
    $db->prepare("DELETE FROM reservas WHERE id = ?")->execute([$_POST['delete_id']]);
    $qs = http_build_query(array_filter(['vista' => $_GET['vista'] ?? null, 'fecha' => $_GET['fecha'] ?? null]));
    header('Location: admin.php' . ($qs ? '?' . $qs : ''));
    exit;
}

// ── Actualizar precio ──────────────────────────────────────────
if (isset($_SESSION['admin']) && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_precio'])) {
    $tour_id  = (int)($_POST['tour_id']    ?? 0);
    $precio   = max(0, round((float)str_replace(',', '.', $_POST['precio_base'] ?? '0'), 2));
    $duracion = htmlspecialchars(strip_tags(trim($_POST['duracion'] ?? '')), ENT_QUOTES, 'UTF-8');
    $activo   = isset($_POST['activo']) ? 1 : 0;
    if ($tour_id > 0) {
        $db = getDB();
        $db->prepare("UPDATE precios SET precio_base = ?, duracion = ?, activo = ? WHERE id = ?")
           ->execute([$precio, $duracion, $activo, $tour_id]);
    }
    header('Location: admin.php?vista=precios&ok=1');
    exit;
}

// ── Guardar tours dinámicos (tours_data.json) ─────────────────
if (isset($_SESSION['admin']) && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_tours_dynamic'])) {
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'] ?? '')) die('Token inválido');
    $tours_file2 = __DIR__ . '/tours_data.json';
    $existing_t  = file_exists($tours_file2) ? (json_decode(file_get_contents($tours_file2), true) ?: []) : [];
    // Build updated list from POST
    $ids      = $_POST['t_id']             ?? [];
    $emojis   = $_POST['t_emoji']          ?? [];
    $nombres  = $_POST['t_nombre']         ?? [];
    $descs    = $_POST['t_desc']           ?? [];
    $durs     = $_POST['t_duracion']       ?? [];
    $precios  = $_POST['t_precio']         ?? [];
    $puntos   = $_POST['t_punto_encuentro']?? [];
    $activos  = $_POST['t_activo']         ?? [];
    $newTours = [];
    $maxId = 0;
    foreach ($existing_t as $et) { if ((int)$et['id'] > $maxId) $maxId = (int)$et['id']; }
    foreach ($ids as $i => $tid) {
        $tid = (int)$tid;
        if ($tid === 0) { $maxId++; $tid = $maxId; }
        $newTours[] = [
            'id'              => $tid,
            'emoji'           => htmlspecialchars(strip_tags(trim($emojis[$i]  ?? '')), ENT_QUOTES, 'UTF-8'),
            'nombre'          => htmlspecialchars(strip_tags(trim($nombres[$i] ?? '')), ENT_QUOTES, 'UTF-8'),
            'desc'            => htmlspecialchars(strip_tags(trim($descs[$i]   ?? '')), ENT_QUOTES, 'UTF-8'),
            'duracion'        => htmlspecialchars(strip_tags(trim($durs[$i]    ?? '')), ENT_QUOTES, 'UTF-8'),
            'precio'          => htmlspecialchars(strip_tags(trim($precios[$i] ?? '')), ENT_QUOTES, 'UTF-8'),
            'punto_encuentro' => htmlspecialchars(strip_tags(trim($puntos[$i]  ?? '')), ENT_QUOTES, 'UTF-8'),
            'activo'          => isset($activos[$i]) && $activos[$i] === '1',
        ];
    }
    file_put_contents($tours_file2, json_encode($newTours, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    header('Location: admin.php?vista=tours2&ok=1');
    exit;
}

// ── Guardar tours ──────────────────────────────────────────────
if (isset($_SESSION['admin']) && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_tours'])) {
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'] ?? '')) die('Token inválido');
    $settings_file = __DIR__ . '/site_settings.json';
    $existing = file_exists($settings_file) ? (json_decode(file_get_contents($settings_file), true) ?: []) : [];
    $tour_keys = [];
    for ($n = 1; $n <= 3; $n++) {
        foreach (['emoji','nombre','desc','duracion','precio'] as $f) {
            $tour_keys[] = "tour{$n}_{$f}";
        }
    }
    foreach ($tour_keys as $key) {
        if (isset($_POST[$key])) {
            $existing[$key] = htmlspecialchars(strip_tags(trim($_POST[$key])), ENT_QUOTES, 'UTF-8');
        }
    }
    file_put_contents($settings_file, json_encode($existing, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    header('Location: admin.php?vista=tours&ok=1');
    exit;
}

// ── Guardar textos del index ───────────────────────────────────
if (isset($_SESSION['admin']) && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_texts'])) {
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'] ?? '')) {
        die('Token inválido');
    }
    $settings_file = __DIR__ . '/site_settings.json';
    $existing = file_exists($settings_file) ? (json_decode(file_get_contents($settings_file), true) ?: []) : [];
    $text_keys = [
        'hero_subtitle','hero_title',
        'tours_heading','tours_subtext',
        'dest1_title','dest2_title','dest3_title','dest4_title','dest5_title','dest6_title','dest7_title','dest8_title',
        'srv_heading','srv_subtext','srv1_title','srv2_title','srv3_title','srv4_title',
        'features_heading','features_subtext',
        'feat1_title','feat1_desc','feat2_title','feat2_desc','feat3_title','feat3_desc','feat4_title','feat4_desc',
        'gallery_heading','gallery_subtext',
        'testi_heading','testi1_text','testi1_name','testi2_text','testi2_name','testi3_text','testi3_name',
        'team_heading','team_subtext','guide1_name','guide1_role','guide2_name','guide2_role','guide3_name','guide3_role',
    ];
    foreach ($text_keys as $key) {
        if (isset($_POST[$key])) {
            $existing[$key] = htmlspecialchars(strip_tags(trim($_POST[$key])), ENT_QUOTES, 'UTF-8');
        }
    }
    file_put_contents($settings_file, json_encode($existing, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    header('Location: admin.php?vista=textos&ok=1');
    exit;
}

// ── Guardar configuración ──────────────────────────────────────
if (isset($_SESSION['admin']) && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_settings'])) {
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'] ?? '')) {
        die('Token inválido');
    }
    $settings_file = __DIR__ . '/site_settings.json';
    $defaults = ['punto_encuentro' => 'Costado Ayuntamiento de Málaga', 'telefono' => '+34 677228416', 'cancelacion' => 'Gratuita hasta 24h antes', 'pago' => 'El día del tour en efectivo o tarjeta', 'whatsapp' => '', 'logo_size' => 72, 'footer_direccion' => 'Calle Larios 5, Centro Histórico, Málaga, España', 'footer_telefono1' => '+34 677228416', 'footer_telefono2' => '', 'footer_email1' => 'hola@tuktuknorris.es', 'footer_email2' => 'reservas@tuktuknorris.es'];
    $existing = file_exists($settings_file) ? (json_decode(file_get_contents($settings_file), true) ?: []) : [];
    $settings = array_merge($defaults, $existing);
    foreach (['instagram', 'punto_encuentro', 'telefono', 'cancelacion', 'pago', 'whatsapp', 'footer_direccion', 'footer_telefono1', 'footer_telefono2', 'footer_email1', 'footer_email2'] as $key) {
        if (isset($_POST[$key])) {
            $settings[$key] = htmlspecialchars(strip_tags(trim($_POST[$key])), ENT_QUOTES, 'UTF-8');
        }
    }
    if (isset($_POST['logo_size'])) {
        $settings['logo_size'] = max(30, min(300, (int)$_POST['logo_size']));
    }
    file_put_contents($settings_file, json_encode($settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    header('Location: admin.php?vista=config&ok=1');
    exit;
}

// ── Guardar API keys (Stripe / Twilio) ────────────────────────
if (isset($_SESSION['admin']) && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_apikeys'])) {
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'] ?? '')) die('Token inválido');
    $api_file = __DIR__ . '/api_keys.json';
    $keys = [];
    foreach ([
        'stripe_public','stripe_secret','stripe_webhook','site_url',
        'resend_api_key','resend_from','admin_email',
        'evo_url','evo_instance','evo_api_key','evo_admin_number',
    ] as $k) {
        $keys[$k] = trim($_POST[$k] ?? '');
    }
    file_put_contents($api_file, json_encode($keys, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    header('Location: admin.php?vista=apikeys&ok=1');
    exit;
}

// ── Parámetros de vista ────────────────────────────────────────
$raw_date    = $_GET['fecha'] ?? '';
$filter_date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw_date) ? $raw_date : date('Y-m-d');
$filter_date_esc = htmlspecialchars($filter_date, ENT_QUOTES, 'UTF-8');
$view_mode   = $_GET['vista'] ?? 'dia';
$precio_ok   = isset($_GET['ok']) && $view_mode === 'precios';
$img_ok      = isset($_GET['ok']) && $view_mode === 'imagenes';
$config_ok   = isset($_GET['ok']) && $view_mode === 'config';
$text_ok     = isset($_GET['ok']) && $view_mode === 'textos';
$tour_ok     = isset($_GET['ok']) && ($view_mode === 'tours' || $view_mode === 'tours2');

// ── Consultas MySQL ────────────────────────────────────────────
$filtered = [];
$stats    = ['hoy' => 0, 'pendientes' => 0, 'confirmadas' => 0, 'total' => 0];

if (isset($_SESSION['admin'])) {
    $db = getDB();

    // Estadísticas globales
    $stats['total']      = (int)$db->query("SELECT COUNT(*) FROM reservas")->fetchColumn();
    $stats['hoy']        = (int)$db->query("SELECT COUNT(*) FROM reservas WHERE fecha = CURDATE()")->fetchColumn();
    $stats['pendientes'] = (int)$db->query("SELECT COUNT(*) FROM reservas WHERE estado = 'pendiente'")->fetchColumn();
    $stats['confirmadas']= (int)$db->query("SELECT COUNT(*) FROM reservas WHERE estado = 'confirmada'")->fetchColumn();

    // Precios
    $all_precios = [];
    if ($view_mode === 'precios' || $view_mode === 'imagenes') {
        $all_precios = $db->query("SELECT * FROM precios ORDER BY id")->fetchAll();
    }

    // Reservas según vista
    if ($view_mode === 'semana') {
        $week_start = date('Y-m-d', strtotime('monday this week', strtotime($filter_date)));
        $week_end   = date('Y-m-d', strtotime('sunday this week', strtotime($filter_date)));
        $stmt = $db->prepare("SELECT * FROM reservas WHERE fecha BETWEEN ? AND ? ORDER BY fecha, hora");
        $stmt->execute([$week_start, $week_end]);
        $filtered = $stmt->fetchAll();
    } elseif ($view_mode === 'todas') {
        $filtered = $db->query("SELECT * FROM reservas ORDER BY fecha DESC, hora ASC")->fetchAll();
    } elseif ($view_mode === 'precios') {
        $filtered = [];
    } else { // día
        $stmt = $db->prepare("SELECT * FROM reservas WHERE fecha = ? ORDER BY hora");
        $stmt->execute([$filter_date]);
        $filtered = $stmt->fetchAll();
    }

    // Conteo por día para la semana (puntos calendario)
    $week_start_nav = date('Y-m-d', strtotime('monday this week', strtotime($filter_date)));
    $week_end_nav   = date('Y-m-d', strtotime('sunday this week', strtotime($filter_date)));
    $stmt_week = $db->prepare("
        SELECT fecha, estado, COUNT(*) as cnt
        FROM reservas
        WHERE fecha BETWEEN ? AND ?
        GROUP BY fecha, estado
    ");
    $stmt_week->execute([$week_start_nav, $week_end_nav]);
    $week_counts = [];
    foreach ($stmt_week->fetchAll() as $row) {
        $week_counts[$row['fecha']][$row['estado']] = $row['cnt'];
    }
}

// ── Agrupar por fecha ──────────────────────────────────────────
$by_date = [];
foreach ($filtered as $r) {
    $by_date[$r['fecha']][] = $r;
}

$days_of_week = [];
$ws_ts = strtotime('monday this week', strtotime($filter_date));
for ($i = 0; $i < 7; $i++) {
    $days_of_week[] = date('Y-m-d', $ws_ts + $i * 86400);
}

$status_colors = ['pendiente' => '#f0a500', 'confirmada' => '#28a745', 'cancelada' => '#dc3545'];
$status_labels = ['pendiente' => 'Pendiente', 'confirmada' => 'Confirmada', 'cancelada' => 'Cancelada'];
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Panel Admin — TukTuk Norris</title>
<link rel="stylesheet" href="../assets/css/bootstrap.min.css">
<link rel="stylesheet" href="../assets/css/font-awesome.min.css">
<style>
*{box-sizing:border-box}
body{background:#f4f6fb;font-family:'Segoe UI',sans-serif;margin:0}
/* LOGIN */
.login_wrap{min-height:100vh;display:flex;align-items:center;justify-content:center;background:linear-gradient(135deg,#f0a500,#e07b00)}
.login_card{background:#fff;border-radius:16px;padding:48px 40px;width:360px;box-shadow:0 20px 60px rgba(0,0,0,.15)}
.login_card .logo{text-align:center;margin-bottom:28px}
.login_card .logo h2{font-size:22px;font-weight:800;color:#f0a500;margin:0}
.login_card .logo p{color:#888;font-size:14px;margin:4px 0 0}
.login_card input{width:100%;padding:12px 16px;border:1.5px solid #e0e0e0;border-radius:8px;font-size:15px;margin-bottom:14px;outline:none}
.login_card input:focus{border-color:#f0a500}
.login_card button{width:100%;padding:13px;background:#f0a500;color:#fff;border:none;border-radius:8px;font-size:16px;font-weight:700;cursor:pointer}
.login_card button:hover{background:#d4940a}
.login_error{background:#f8d7da;color:#721c24;padding:10px 14px;border-radius:6px;font-size:14px;margin-bottom:14px}
/* LAYOUT */
.sidebar{width:230px;background:#1a1a2e;min-height:100vh;position:fixed;top:0;left:0}
.sidebar .brand{padding:24px 20px;border-bottom:1px solid rgba(255,255,255,.08)}
.sidebar .brand h3{color:#f0a500;font-size:18px;font-weight:800;margin:0}
.sidebar .brand p{color:rgba(255,255,255,.4);font-size:12px;margin:2px 0 0}
.sidebar nav{padding:16px 0}
.sidebar nav a{display:flex;align-items:center;gap:10px;padding:11px 20px;color:rgba(255,255,255,.6);text-decoration:none;font-size:14px;transition:all .2s}
.sidebar nav a:hover,.sidebar nav a.active{background:rgba(240,165,0,.15);color:#f0a500}
.sidebar nav a i{width:18px;text-align:center}
.sidebar .logout{position:absolute;bottom:20px;left:0;right:0;padding:0 20px}
.sidebar .logout a{display:block;text-align:center;padding:10px;background:rgba(220,53,69,.2);color:#ff6b7a;border-radius:8px;text-decoration:none;font-size:13px}
.main_content{margin-left:230px;padding:28px}
/* TOPBAR */
.topbar{display:flex;align-items:center;justify-content:space-between;margin-bottom:28px}
.topbar h1{font-size:22px;font-weight:700;color:#1a1a2e;margin:0}
.topbar .date_info{color:#888;font-size:14px}
/* STATS */
.stats_grid{display:grid;grid-template-columns:repeat(4,1fr);gap:16px;margin-bottom:28px}
.stat_card{background:#fff;border-radius:12px;padding:20px;box-shadow:0 2px 12px rgba(0,0,0,.06)}
.stat_card .number{font-size:32px;font-weight:800;color:#1a1a2e;line-height:1}
.stat_card .label{font-size:13px;color:#888;margin-top:6px}
.stat_card .icon{float:right;font-size:28px;opacity:.2;margin-top:-4px}
.stat_card.orange .number{color:#f0a500}
.stat_card.green .number{color:#28a745}
.stat_card.blue .number{color:#007bff}
/* CONTROLS */
.controls{background:#fff;border-radius:12px;padding:16px 20px;box-shadow:0 2px 12px rgba(0,0,0,.06);margin-bottom:20px;display:flex;align-items:center;gap:12px;flex-wrap:wrap}
.controls input[type=date]{padding:8px 12px;border:1.5px solid #e0e0e0;border-radius:8px;font-size:14px;outline:none}
.controls input[type=date]:focus{border-color:#f0a500}
.view_btns a{padding:8px 16px;border-radius:8px;text-decoration:none;font-size:13px;font-weight:600;border:1.5px solid #e0e0e0;color:#666;margin-right:4px}
.view_btns a.active{background:#f0a500;border-color:#f0a500;color:#fff}
.controls .nav_arrows a{padding:8px 12px;border-radius:8px;border:1.5px solid #e0e0e0;color:#666;text-decoration:none;font-size:13px}
/* WEEK GRID */
.week_grid{display:grid;grid-template-columns:repeat(7,1fr);gap:10px;margin-bottom:20px}
.week_day{background:#fff;border-radius:10px;padding:12px;box-shadow:0 2px 8px rgba(0,0,0,.05);min-height:80px;cursor:pointer;transition:.2s}
.week_day:hover{transform:translateY(-2px);box-shadow:0 4px 16px rgba(0,0,0,.1)}
.week_day .day_header{font-size:12px;font-weight:700;color:#888;text-transform:uppercase;letter-spacing:.5px}
.week_day .day_num{font-size:22px;font-weight:800;color:#1a1a2e;line-height:1.2}
.week_day.today .day_num{color:#f0a500}
.week_day .day_count{font-size:11px;color:#888;margin-top:4px}
.res_dot{display:inline-block;width:8px;height:8px;border-radius:50%;margin:1px}
/* TABLE */
.table_card{background:#fff;border-radius:12px;box-shadow:0 2px 12px rgba(0,0,0,.06);overflow:hidden}
.table_card .table_header{padding:16px 20px;border-bottom:1px solid #f0f0f0;display:flex;align-items:center;justify-content:space-between}
.table_card .table_header h4{margin:0;font-size:16px;font-weight:700;color:#1a1a2e}
.count_badge{background:#f0f0f0;color:#666;padding:3px 10px;border-radius:20px;font-size:13px}
table{width:100%;border-collapse:collapse}
table th{background:#fafafa;padding:12px 16px;text-align:left;font-size:12px;font-weight:700;color:#888;text-transform:uppercase;letter-spacing:.5px;border-bottom:1px solid #f0f0f0}
table td{padding:14px 16px;border-bottom:1px solid #f8f8f8;font-size:14px;color:#333;vertical-align:middle}
table tr:last-child td{border-bottom:none}
table tr:hover td{background:#fafafa}
.badge_status{display:inline-block;padding:4px 12px;border-radius:20px;font-size:12px;font-weight:700}
.badge_pendiente{background:#fff8e6;color:#f0a500}
.badge_confirmada{background:#e8f5e9;color:#28a745}
.badge_cancelada{background:#fde8e8;color:#dc3545}
.action_btn{border:none;padding:6px 11px;border-radius:6px;cursor:pointer;font-size:12px;font-weight:600;margin-right:3px;transition:.15s}
.action_btn:hover{opacity:.8}
.btn_confirm{background:#e8f5e9;color:#28a745}
.btn_cancel{background:#fde8e8;color:#dc3545}
.btn_pending{background:#fff8e6;color:#f0a500}
.btn_delete{background:#f0f0f0;color:#888}
.tour_pill{display:inline-block;background:#f0f7ff;color:#007bff;padding:3px 10px;border-radius:20px;font-size:12px;font-weight:600}
.empty_state{text-align:center;padding:48px 20px;color:#bbb}
.empty_state i{font-size:48px;display:block;margin-bottom:12px}
.section_date{padding:10px 20px;background:#f9f9f9;border-bottom:1px solid #f0f0f0;font-size:13px;font-weight:700;color:#888;text-transform:uppercase;letter-spacing:.5px}
/* ── Mobile top bar ── */
.mobile_topbar{display:none;position:fixed;top:0;left:0;right:0;height:54px;background:#1a1a2e;z-index:1001;align-items:center;justify-content:space-between;padding:0 16px;box-shadow:0 2px 8px rgba(0,0,0,.3)}
.mobile_topbar .m_brand{color:#f0a500;font-weight:800;font-size:16px;letter-spacing:.3px}
.mobile_topbar .m_hamburger{background:none;border:none;color:#fff;font-size:22px;cursor:pointer;padding:6px 4px;line-height:1}
.sidebar_overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.55);z-index:999;cursor:pointer}
.sidebar_overlay.open{display:block}
/* ── Responsive ── */
@media(max-width:900px){
  .mobile_topbar{display:flex}
  .sidebar{transform:translateX(-100%);transition:transform .28s ease;z-index:1000;top:0;min-height:100vh}
  .sidebar.open{transform:translateX(0)}
  .sidebar .logout{position:relative;bottom:auto;margin:20px 20px 24px}
  .main_content{margin-left:0;padding:16px;padding-top:70px}
  .stats_grid{grid-template-columns:repeat(2,1fr);gap:12px}
  .week_grid{grid-template-columns:repeat(4,1fr);gap:8px}
  .table_card{overflow-x:auto;-webkit-overflow-scrolling:touch}
  table{min-width:640px}
  .topbar{flex-direction:column;align-items:flex-start;gap:6px;margin-bottom:20px}
  .topbar h1{font-size:18px}
  .controls{flex-wrap:wrap;gap:8px}
}
@media(max-width:600px){
  .week_grid{grid-template-columns:repeat(2,1fr)}
  .stats_grid{grid-template-columns:repeat(2,1fr);gap:10px}
  .stat_card{padding:14px}
  .stat_card .number{font-size:26px}
  .controls input[type=date]{width:100%}
  .view_btns{display:flex;flex-wrap:wrap;gap:6px}
  .view_btns a{flex:1;text-align:center}
  .main_content{padding:12px;padding-top:66px}
}
@media(max-width:400px){
  .login_card{width:100%;border-radius:12px;padding:36px 20px;margin:16px}
  .stats_grid{grid-template-columns:1fr 1fr}
}
</style>
</head>
<body>
<?php if (!isset($_SESSION['admin'])): ?>

<!-- ════ LOGIN ════ -->
<div class="login_wrap">
    <div class="login_card">
        <div class="logo">
            <h2>🛺 TukTuk Norris</h2>
            <p>Panel de Administración</p>
        </div>
        <?php if (isset($login_error)): ?>
            <div class="login_error"><i class="fa fa-exclamation-circle"></i> <?= $login_error ?></div>
        <?php endif; ?>
        <form method="POST">
            <input type="text" name="username" placeholder="Usuario" required>
            <input type="password" name="password" placeholder="Contraseña" required autofocus>
            <input type="hidden" name="login" value="1">
            <button type="submit">Entrar al panel →</button>
        </form>
    </div>
</div>

<?php else: ?>

<!-- ════ DASHBOARD ════ -->
<!-- Mobile top bar -->
<div class="mobile_topbar">
    <span class="m_brand">🛺 TukTuk Norris</span>
    <button class="m_hamburger" onclick="toggleSidebar()" aria-label="Menú">
        <i class="fa fa-bars"></i>
    </button>
</div>
<div class="sidebar_overlay" id="sidebar_overlay" onclick="closeSidebar()"></div>

<div class="sidebar" id="admin_sidebar">
    <div class="brand"><h3>🛺 TukTuk Norris</h3><p>Panel Admin</p></div>
    <nav>
        <a href="admin.php" class="<?= in_array($view_mode, ['dia','semana']) ? 'active' : '' ?>">
            <i class="fa fa-calendar"></i> Horario
        </a>
        <a href="admin.php?vista=todas" class="<?= $view_mode === 'todas' ? 'active' : '' ?>">
            <i class="fa fa-list"></i> Todas las reservas
        </a>
        <a href="admin.php?vista=precios" class="<?= $view_mode === 'precios' ? 'active' : '' ?>">
            <i class="fa fa-tag"></i> Precios
        </a>
        <a href="admin.php?vista=imagenes" class="<?= $view_mode === 'imagenes' ? 'active' : '' ?>">
            <i class="fa fa-picture-o"></i> Imágenes
        </a>
        <a href="admin.php?vista=tours2" class="<?= $view_mode === 'tours2' ? 'active' : '' ?>">
            <i class="fa fa-map-o"></i> Gestionar Tours
        </a>
        <a href="admin.php?vista=textos" class="<?= $view_mode === 'textos' ? 'active' : '' ?>">
            <i class="fa fa-pencil"></i> Textos del inicio
        </a>
        <a href="admin.php?vista=apikeys" class="<?= $view_mode === 'apikeys' ? 'active' : '' ?>">
            <i class="fa fa-key"></i> APIs y Pagos
        </a>
        <a href="admin.php?vista=config" class="<?= $view_mode === 'config' ? 'active' : '' ?>">
            <i class="fa fa-cog"></i> Configuración
        </a>
        <div style="border-top:1px solid rgba(255,255,255,.1);margin:8px 0 6px;"></div>
        <a href="admin.php?vista=tutorial" class="<?= $view_mode === 'tutorial' ? 'active' : '' ?>"
            style="background:rgba(240,165,0,.15);border:1px solid rgba(240,165,0,.35);border-radius:8px;<?= $view_mode === 'tutorial' ? '' : 'color:#f0c040;font-weight:700;' ?>">
            <i class="fa fa-book"></i> 📖 Tutorial / Ayuda
        </a>
        <div style="border-top:1px solid rgba(255,255,255,.1);margin:6px 0 8px;"></div>
        <a href="../index.html" target="_blank"><i class="fa fa-globe"></i> Ver web</a>
        <a href="../reservar.html" target="_blank"><i class="fa fa-plus-circle"></i> Nueva reserva</a>
    </nav>
    <div class="logout"><a href="admin.php?logout=1"><i class="fa fa-sign-out"></i> Cerrar sesión</a></div>
</div>

<div class="main_content">
    <div class="topbar">
        <div>
            <h1>
                <?php if ($view_mode === 'dia'): ?>
                    <?= date('l, j \d\e F \d\e Y', strtotime($filter_date)) ?>
                <?php elseif ($view_mode === 'semana'): ?>
                    Semana del <?= date('j M', strtotime($week_start_nav)) ?> al <?= date('j M Y', strtotime($week_end_nav)) ?>
                <?php elseif ($view_mode === 'todas'): ?>
                    Todas las reservas
                <?php elseif ($view_mode === 'precios'): ?>
                    Precios
                <?php elseif ($view_mode === 'imagenes'): ?>
                    Imágenes
                <?php elseif ($view_mode === 'tours2'): ?>
                    Gestionar Tours
                <?php elseif ($view_mode === 'textos'): ?>
                    Textos del inicio
                <?php elseif ($view_mode === 'apikeys'): ?>
                    APIs y Pagos
                <?php elseif ($view_mode === 'config'): ?>
                    Configuración
                <?php elseif ($view_mode === 'tutorial'): ?>
                    📖 Tutorial / Ayuda
                <?php else: ?>
                    Panel de administración
                <?php endif; ?>
            </h1>
            <div class="date_info">Hoy es <?= date('l, j \d\e F \d\e Y') ?></div>
        </div>
    </div>

    <!-- Stats -->
    <div class="stats_grid">
        <div class="stat_card"><i class="fa fa-calendar-check-o icon"></i><div class="number"><?= $stats['hoy'] ?></div><div class="label">Reservas hoy</div></div>
        <div class="stat_card orange"><i class="fa fa-clock-o icon"></i><div class="number"><?= $stats['pendientes'] ?></div><div class="label">Pendientes</div></div>
        <div class="stat_card green"><i class="fa fa-check-circle icon"></i><div class="number"><?= $stats['confirmadas'] ?></div><div class="label">Confirmadas</div></div>
        <div class="stat_card blue"><i class="fa fa-users icon"></i><div class="number"><?= $stats['total'] ?></div><div class="label">Total reservas</div></div>
    </div>

    <?php if ($view_mode !== 'todas'): ?>
    <!-- Controls -->
    <div class="controls">
        <div class="view_btns">
            <a href="admin.php?vista=dia&fecha=<?= $filter_date_esc ?>" class="<?= $view_mode === 'dia' ? 'active' : '' ?>"><i class="fa fa-calendar-o"></i> Día</a>
            <a href="admin.php?vista=semana&fecha=<?= $filter_date_esc ?>" class="<?= $view_mode === 'semana' ? 'active' : '' ?>"><i class="fa fa-th"></i> Semana</a>
        </div>
        <div class="nav_arrows">
            <?php
            $prev = ($view_mode === 'dia')
                ? date('Y-m-d', strtotime($filter_date . ' -1 day'))
                : date('Y-m-d', strtotime($week_start_nav . ' -7 days'));
            $next = ($view_mode === 'dia')
                ? date('Y-m-d', strtotime($filter_date . ' +1 day'))
                : date('Y-m-d', strtotime($week_start_nav . ' +7 days'));
            ?>
            <a href="admin.php?vista=<?= $view_mode ?>&fecha=<?= $prev ?>">← Anterior</a>
            <a href="admin.php?vista=<?= $view_mode ?>&fecha=<?= date('Y-m-d') ?>" style="margin:0 4px;background:#f0a500;color:#fff;border-color:#f0a500">Hoy</a>
            <a href="admin.php?vista=<?= $view_mode ?>&fecha=<?= $next ?>">Siguiente →</a>
        </div>
        <input type="date" value="<?= $filter_date_esc ?>"
               onchange="window.location='admin.php?vista=<?= $view_mode ?>&fecha='+this.value">
    </div>

    <?php if ($view_mode === 'semana'): ?>
    <div class="week_grid">
        <?php foreach ($days_of_week as $day): ?>
        <?php
            $day_data  = $week_counts[$day] ?? [];
            $day_total = array_sum($day_data);
            $is_today  = ($day === date('Y-m-d'));
        ?>
        <div class="week_day <?= $is_today ? 'today' : '' ?>"
             onclick="window.location='admin.php?vista=dia&fecha=<?= $day ?>'">
            <div class="day_header"><?= date('D', strtotime($day)) ?></div>
            <div class="day_num"><?= date('j', strtotime($day)) ?></div>
            <div class="day_count"><?= $day_total ?> reserva<?= $day_total !== 1 ? 's' : '' ?></div>
            <div style="margin-top:4px">
                <?php foreach (['confirmada','pendiente','cancelada'] as $st): ?>
                    <?php for ($x = 0; $x < min(5, $day_data[$st] ?? 0); $x++): ?>
                        <span class="res_dot" style="background:<?= $status_colors[$st] ?>"></span>
                    <?php endfor; ?>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>

    <?php if ($view_mode === 'precios'): ?>
    <!-- ════ GESTIÓN DE PRECIOS ════ -->
    <style>
    .precios_grid{display:grid;gap:16px}
    .precio_card{background:#fff;border-radius:12px;box-shadow:0 2px 12px rgba(0,0,0,.06);padding:24px 28px;display:grid;grid-template-columns:1fr auto;gap:20px;align-items:center}
    .precio_card .tour_info .nombre{font-size:16px;font-weight:700;color:#1a1a2e;margin-bottom:2px}
    .precio_card .tour_info .tour_id{font-size:12px;color:#aaa}
    .precio_card .campos{display:flex;align-items:center;gap:12px;flex-wrap:wrap}
    .precio_campo{display:flex;flex-direction:column;gap:4px}
    .precio_campo label{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:#888}
    .precio_campo input[type=text],
    .precio_campo input[type=number]{padding:9px 12px;border:1.5px solid #e0e0e0;border-radius:8px;font-size:15px;font-weight:600;width:110px;outline:none;color:#1a1a2e}
    .precio_campo input[type=text]{width:130px}
    .precio_campo input:focus{border-color:#f0a500;box-shadow:0 0 0 3px rgba(240,165,0,.1)}
    .precio_campo .toggle{display:flex;align-items:center;gap:8px;padding-top:4px;font-size:13px;color:#555}
    .precio_campo .toggle input[type=checkbox]{width:18px;height:18px;accent-color:#f0a500;cursor:pointer}
    .btn_guardar_precio{background:#f0a500;color:#fff;border:none;padding:10px 22px;border-radius:8px;font-size:13px;font-weight:700;cursor:pointer;white-space:nowrap;transition:.15s}
    .btn_guardar_precio:hover{background:#d4940a}
    .alerta_precios_ok{background:#d4edda;border:1px solid #b8dfc6;color:#155724;padding:12px 18px;border-radius:8px;margin-bottom:20px;font-size:14px}
    @media(max-width:768px){.precio_card{grid-template-columns:1fr}.precio_card .campos{gap:10px}}
    </style>

    <div class="topbar" style="margin-bottom:20px">
        <div>
            <h1><i class="fa fa-tag"></i> Gestión de precios</h1>
            <div class="date_info">Modifica el precio base por persona de cada tour</div>
        </div>
    </div>

    <?php if ($precio_ok): ?>
    <div class="alerta_precios_ok"><i class="fa fa-check-circle"></i> <strong>¡Precio actualizado!</strong> Los cambios ya son visibles en el formulario de reservas.</div>
    <?php endif; ?>

    <div class="precios_grid">
    <?php
    $iconos = [
        'Tour Centro Histórico' => '🏛️',
        'Tour Playa y Puerto'   => '🏖️',
        'Tour Ruta Picasso'     => '🎨',
        'Tour Atardecer'        => '🌅',
        'Tour Personalizado'    => '✨',
    ];
    foreach ($all_precios as $p):
        $icono = $iconos[$p['tour_nombre']] ?? '🛺';
    ?>
    <div class="precio_card">
        <div class="tour_info">
            <div class="nombre"><?= $icono ?> <?= htmlspecialchars($p['tour_nombre']) ?></div>
            <div class="tour_id">ID #<?= (int)$p['id'] ?></div>
        </div>
        <form method="POST" action="admin.php?vista=precios" style="display:contents">
            <input type="hidden" name="update_precio" value="1">
            <input type="hidden" name="tour_id" value="<?= (int)$p['id'] ?>">
            <div class="campos">
                <div class="precio_campo">
                    <label>Precio base (€/persona)</label>
                    <input type="number" name="precio_base" value="<?= number_format((float)$p['precio_base'], 2, '.', '') ?>"
                           min="0" step="0.50"
                           <?= $p['tour_nombre'] === 'Tour Personalizado' ? 'placeholder="0 = a consultar"' : '' ?>>
                </div>
                <div class="precio_campo">
                    <label>Duración</label>
                    <input type="text" name="duracion" value="<?= htmlspecialchars($p['duracion']) ?>" placeholder="p.ej. 90 min">
                </div>
                <div class="precio_campo">
                    <label>Visible</label>
                    <div class="toggle">
                        <input type="checkbox" name="activo" <?= $p['activo'] ? 'checked' : '' ?>>
                        <span><?= $p['activo'] ? 'Activo' : 'Oculto' ?></span>
                    </div>
                </div>
                <button type="submit" class="btn_guardar_precio"><i class="fa fa-save"></i> Guardar</button>
            </div>
        </form>
    </div>
    <?php endforeach; ?>
    </div>

    <?php elseif ($view_mode === 'imagenes'): ?>
    <!-- ════ GESTIÓN DE IMÁGENES ════ -->
    <style>
    .img_grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:18px;margin-bottom:32px}
    .img_slot_card{background:#fff;border-radius:12px;box-shadow:0 2px 12px rgba(0,0,0,.06);overflow:hidden;display:flex;flex-direction:column}
    .img_slot_card .slot_preview{width:100%;height:150px;object-fit:cover;background:#f0f0f0;display:block}
    .img_slot_card .slot_preview_placeholder{width:100%;height:150px;background:#f4f6fb;display:flex;align-items:center;justify-content:center;color:#ccc;font-size:36px}
    .img_slot_card .slot_body{padding:14px 16px;flex:1;display:flex;flex-direction:column;gap:10px}
    .img_slot_card .slot_label{font-size:13px;font-weight:700;color:#1a1a2e;margin:0}
    .img_slot_card .slot_id{font-size:11px;color:#aaa;font-family:monospace}
    .img_slot_card .slot_actions{display:flex;gap:8px;flex-wrap:wrap}
    .img_slot_card .slot_actions label{display:inline-block;padding:7px 14px;background:#f0a500;color:#fff;border-radius:8px;font-size:12px;font-weight:700;cursor:pointer;transition:.15s;white-space:nowrap}
    .img_slot_card .slot_actions label:hover{background:#d4940a}
    .img_slot_card .slot_actions input[type=file]{display:none}
    .btn_reset_slot{padding:7px 12px;background:#fde8e8;color:#dc3545;border:none;border-radius:8px;font-size:12px;font-weight:700;cursor:pointer;transition:.15s;white-space:nowrap}
    .btn_reset_slot:hover{background:#f5c0c0}
    .img_section_title{font-size:15px;font-weight:800;color:#1a1a2e;margin:0 0 14px;padding-bottom:8px;border-bottom:2px solid #f0a500;display:flex;align-items:center;gap:8px}
    .alerta_img_ok{background:#d4edda;border:1px solid #b8dfc6;color:#155724;padding:12px 18px;border-radius:8px;margin-bottom:20px;font-size:14px}
    </style>

    <div class="topbar" style="margin-bottom:20px">
        <div>
            <h1><i class="fa fa-picture-o"></i> Gestión de imágenes</h1>
            <div class="date_info">Sube imágenes personalizadas para cada sección de la web</div>
        </div>
    </div>

    <?php if ($img_ok): ?>
    <div class="alerta_img_ok"><i class="fa fa-check-circle"></i> <strong>Imagen actualizada.</strong></div>
    <?php endif; ?>

    <?php
    $img_cfg_file = __DIR__ . '/images_config.json';
    $img_cfg = file_exists($img_cfg_file) ? (json_decode(file_get_contents($img_cfg_file), true) ?: []) : [];

    $img_slots = [
        'Logo' => [
            'site_logo' => 'Logo del sitio (header)',
        ],
        'Fondos de sección' => [
            'hero_bg'      => 'Banner principal (hero)',
            'cta_bg'       => 'Fondo: Call to Action',
            'packages_bg'  => 'Fondo: Sección Paquetes',
            'booking_bg'   => 'Fondo: Sección Reservas',
            'pagetitle_bg' => 'Fondo: Título de página',
        ],
        'Destinos' => [
            'dest_1' => 'Casco Antiguo',
            'dest_2' => 'La Malagueta',
            'dest_3' => 'El Soho',
            'dest_4' => 'Pedregalejo',
            'dest_5' => 'Teatinos',
            'dest_6' => 'Destino slide 3-2',
            'dest_7' => 'Destino slide 4-1',
            'dest_8' => 'Destino slide 4-2',
        ],
        'Tours' => [
            'service_1' => 'Tour: Centro Histórico',
            'service_2' => 'Tour: Ruta Picasso',
            'service_3' => 'Tour: Playa y Puerto',
            'service_4' => 'Tour: Atardecer',
        ],
        'Paquetes' => [
            'package_1' => 'Paquete: Centro Histórico',
            'package_2' => 'Paquete: Malagueta y Puerto',
            'package_3' => 'Paquete: Ruta Picasso',
            'package_4' => 'Paquete: Tour Atardecer',
        ],
        'Galería' => [
            'gallery_1' => 'Galería 1',
            'gallery_2' => 'Galería 2',
            'gallery_3' => 'Galería 3',
            'gallery_4' => 'Galería 4',
            'gallery_5' => 'Galería 5',
            'gallery_6' => 'Galería 6',
            'gallery_7' => 'Galería 7',
        ],
        'Guías' => [
            'guide_1' => 'Guía: Sebastian Mateo',
            'guide_2' => 'Guía: Theodore Aiden',
            'guide_3' => 'Guía: Lincoln Anthony',
        ],
    ];
    foreach ($img_slots as $cat => $slots):
    ?>
    <div class="img_section_title"><i class="fa fa-folder-open-o"></i> <?= htmlspecialchars($cat) ?></div>
    <div class="img_grid">
    <?php foreach ($slots as $slot_id => $slot_label):
        $has_img = isset($img_cfg[$slot_id]);
        $img_url = $has_img ? '../' . $img_cfg[$slot_id] : '';
    ?>
    <div class="img_slot_card">
        <?php if ($has_img): ?>
            <img class="slot_preview" src="<?= htmlspecialchars($img_url) ?>" alt="" id="prev_<?= $slot_id ?>">
        <?php else: ?>
            <div class="slot_preview_placeholder" id="prev_<?= $slot_id ?>"><i class="fa fa-image"></i></div>
        <?php endif; ?>
        <div class="slot_body">
            <div>
                <div class="slot_label"><?= htmlspecialchars($slot_label) ?></div>
                <div class="slot_id"><?= htmlspecialchars($slot_id) ?></div>
            </div>
            <div class="slot_actions" id="actions_<?= $slot_id ?>">
                <input type="file" id="file_<?= $slot_id ?>" accept="image/jpeg,image/png,image/webp"
                       onchange="doUpload(this,'<?= $slot_id ?>')" style="display:none">
                <label for="file_<?= $slot_id ?>"><i class="fa fa-upload"></i> Subir</label>
                <?php if ($has_img): ?>
                <button type="button" class="btn_reset_slot" onclick="doReset('<?= $slot_id ?>')"><i class="fa fa-undo"></i> Reset</button>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
    </div>
    <?php endforeach; ?>

    <script>
    function setPreview(slot, url) {
        var prev = document.getElementById('prev_' + slot);
        if (!prev) return;
        if (url) {
            var img = document.createElement('img');
            img.className = 'slot_preview';
            img.src = url;
            img.id = 'prev_' + slot;
            prev.parentNode.replaceChild(img, prev);
        } else {
            var ph = document.createElement('div');
            ph.className = 'slot_preview_placeholder';
            ph.id = 'prev_' + slot;
            ph.innerHTML = '<i class="fa fa-image"></i>';
            prev.parentNode.replaceChild(ph, prev);
        }
    }
    function setResetBtn(slot, show) {
        var actions = document.getElementById('actions_' + slot);
        if (!actions) return;
        var btn = actions.querySelector('.btn_reset_slot');
        if (show && !btn) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'btn_reset_slot';
            b.innerHTML = '<i class="fa fa-undo"></i> Reset';
            b.onclick = function(){ doReset(slot); };
            actions.appendChild(b);
        } else if (!show && btn) {
            btn.remove();
        }
    }
    function doUpload(input, slot) {
        if (!input.files || !input.files[0]) return;
        var file = input.files[0];
        var reader = new FileReader();
        reader.onload = function(e){ setPreview(slot, e.target.result); };
        reader.readAsDataURL(file);
        var fd = new FormData();
        fd.append('action', 'upload');
        fd.append('slot', slot);
        fd.append('file', file);
        fetch('imagenes.php', {method:'POST', body:fd})
            .then(function(r){ return r.json(); })
            .then(function(d){
                if (d.success) {
                    setPreview(slot, '../' + d.url);
                    setResetBtn(slot, true);
                } else {
                    alert(d.error || 'Error al subir');
                }
            }).catch(function(){ alert('Error de conexión'); });
        input.value = '';
    }
    function doReset(slot) {
        if (!confirm('¿Restablecer imagen por defecto?')) return;
        var fd = new FormData();
        fd.append('action', 'reset');
        fd.append('slot', slot);
        fetch('imagenes.php', {method:'POST', body:fd})
            .then(function(r){ return r.json(); })
            .then(function(d){
                if (d.success) {
                    setPreview(slot, null);
                    setResetBtn(slot, false);
                } else {
                    alert(d.error || 'Error al restablecer');
                }
            }).catch(function(){ alert('Error de conexión'); });
    }
    </script>

    <?php elseif ($view_mode === 'tours'): ?>
    <!-- Tours -->
    <?php
    $sf_t = __DIR__ . '/site_settings.json';
    $ex_t = file_exists($sf_t) ? (json_decode(file_get_contents($sf_t), true) ?: []) : [];
    $dt = [
        'tour1_emoji'=>'🏛️','tour1_nombre'=>'Centro Histórico','tour1_desc'=>'Catedral, Alcazaba, calle Larios y los rincones más emblemáticos','tour1_duracion'=>'90 min','tour1_precio'=>'Desde 15€',
        'tour2_emoji'=>'🏖️','tour2_nombre'=>'Playa y Puerto','tour2_desc'=>'Malagueta, Muelle Uno, Palmeral de las Sorpresas y paseo marítimo','tour2_duracion'=>'60 min','tour2_precio'=>'Desde 12€',
        'tour3_emoji'=>'🎨','tour3_nombre'=>'Ruta Picasso','tour3_desc'=>'Museo Picasso, casa natal, barrio de la Trinidad y arte urbano','tour3_duracion'=>'75 min','tour3_precio'=>'Desde 14€',
    ];
    $tt = array_merge($dt, $ex_t);
    $esc2 = fn($v) => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    ?>
    <?php if ($tour_ok): ?>
        <div style="background:#d4edda;border:1px solid #b8dfc6;color:#155724;border-radius:8px;padding:14px 18px;margin-bottom:20px;font-size:14px;">
            <i class="fa fa-check-circle"></i> <strong>Tours guardados correctamente.</strong>
        </div>
    <?php endif; ?>
    <form method="POST" action="admin.php?vista=tours">
    <input type="hidden" name="update_tours" value="1">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <div style="max-width:700px;display:flex;flex-direction:column;gap:20px;">
        <p style="color:#888;font-size:13px;margin:0 0 4px;">Edita los 3 tours que aparecen en la página de reserva y en el formulario rápido de la portada.</p>
        <?php for ($n = 1; $n <= 3; $n++): ?>
        <div style="background:#fff;border-radius:14px;box-shadow:0 2px 12px rgba(0,0,0,.06);padding:24px 28px;">
            <h3 style="font-size:15px;font-weight:800;color:#1a1a2e;margin:0 0 18px;">
                <span style="font-size:22px;"><?= $esc2($tt["tour{$n}_emoji"]) ?></span> Tour <?= $n ?>
            </h3>
            <div style="display:grid;grid-template-columns:80px 1fr;gap:10px;margin-bottom:12px;">
                <div>
                    <label style="display:block;font-size:11px;font-weight:700;color:#999;margin-bottom:5px;text-transform:uppercase;">Emoji</label>
                    <input type="text" name="tour<?= $n ?>_emoji" value="<?= $esc2($tt["tour{$n}_emoji"]) ?>"
                        style="width:100%;padding:9px 10px;border:1.5px solid #e2e5eb;border-radius:7px;font-size:20px;text-align:center;box-sizing:border-box;">
                </div>
                <div>
                    <label style="display:block;font-size:11px;font-weight:700;color:#999;margin-bottom:5px;text-transform:uppercase;">Nombre del tour</label>
                    <input type="text" name="tour<?= $n ?>_nombre" value="<?= $esc2($tt["tour{$n}_nombre"]) ?>"
                        style="width:100%;padding:9px 12px;border:1.5px solid #e2e5eb;border-radius:7px;font-size:14px;box-sizing:border-box;">
                </div>
            </div>
            <div style="margin-bottom:12px;">
                <label style="display:block;font-size:11px;font-weight:700;color:#999;margin-bottom:5px;text-transform:uppercase;">Descripción corta</label>
                <textarea name="tour<?= $n ?>_desc" rows="2"
                    style="width:100%;padding:9px 12px;border:1.5px solid #e2e5eb;border-radius:7px;font-size:13px;box-sizing:border-box;resize:vertical;"><?= $esc2($tt["tour{$n}_desc"]) ?></textarea>
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                <div>
                    <label style="display:block;font-size:11px;font-weight:700;color:#999;margin-bottom:5px;text-transform:uppercase;">Duración</label>
                    <input type="text" name="tour<?= $n ?>_duracion" value="<?= $esc2($tt["tour{$n}_duracion"]) ?>"
                        placeholder="Ej: 90 min"
                        style="width:100%;padding:9px 12px;border:1.5px solid #e2e5eb;border-radius:7px;font-size:13px;box-sizing:border-box;">
                </div>
                <div>
                    <label style="display:block;font-size:11px;font-weight:700;color:#999;margin-bottom:5px;text-transform:uppercase;">Precio</label>
                    <input type="text" name="tour<?= $n ?>_precio" value="<?= $esc2($tt["tour{$n}_precio"]) ?>"
                        placeholder="Ej: Desde 15€"
                        style="width:100%;padding:9px 12px;border:1.5px solid #e2e5eb;border-radius:7px;font-size:13px;box-sizing:border-box;">
                </div>
            </div>
        </div>
        <?php endfor; ?>
        <div>
            <button type="submit" style="background:#f0a500;color:#fff;border:none;border-radius:8px;padding:13px 32px;font-size:15px;font-weight:800;cursor:pointer;">
                <i class="fa fa-save"></i> Guardar tours
            </button>
        </div>
    </div>
    </form>

    <?php elseif ($view_mode === 'tours2'): ?>
    <!-- Gestionar Tours Dinámicos -->
    <?php
    $tours_file2 = __DIR__ . '/tours_data.json';
    $tours_list  = file_exists($tours_file2) ? (json_decode(file_get_contents($tours_file2), true) ?: []) : [];
    ?>
    <?php if ($tour_ok): ?>
    <div style="background:#d4edda;border:1px solid #b8dfc6;color:#155724;border-radius:8px;padding:14px 18px;margin-bottom:20px;font-size:14px;">
        <i class="fa fa-check-circle"></i> <strong>Tours guardados correctamente.</strong>
    </div>
    <?php endif; ?>
    <div style="max-width:900px;">
      <div style="background:#fff;border-radius:14px;box-shadow:0 2px 12px rgba(0,0,0,.06);padding:32px;">
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:24px;">
          <h3 style="font-size:18px;font-weight:800;color:#1a1a2e;margin:0;">Tours disponibles</h3>
          <button type="button" id="btn_add_tour" onclick="addTourRow()"
            style="background:#f0a500;color:#fff;border:none;border-radius:8px;padding:9px 18px;font-size:13px;font-weight:700;cursor:pointer;">
            <i class="fa fa-plus"></i> Agregar tour
          </button>
        </div>
        <style>
        .tour_card{border:1.5px solid #e2e5eb;border-radius:12px;padding:20px 22px;margin-bottom:16px;background:#fafafa;position:relative;}
        .tour_card:focus-within{border-color:#f0a500;background:#fffdf5;}
        .tc_row1{display:grid;grid-template-columns:60px 1fr auto auto;gap:10px;align-items:center;margin-bottom:12px;}
        .tc_row2{margin-bottom:10px;}
        .tc_row3{display:grid;grid-template-columns:1fr 110px 110px;gap:10px;align-items:center;}
        .tc_lbl{font-size:11px;font-weight:700;color:#aaa;text-transform:uppercase;letter-spacing:.4px;margin-bottom:4px;}
        .tc_inp{border:1.5px solid #e2e5eb;border-radius:8px;padding:9px 12px;width:100%;box-sizing:border-box;font-size:14px;background:#fff;outline:none;font-family:inherit;}
        .tc_inp:focus{border-color:#f0a500;}
        .tc_ta{border:1.5px solid #e2e5eb;border-radius:8px;padding:10px 12px;width:100%;box-sizing:border-box;font-size:14px;background:#fff;outline:none;font-family:inherit;resize:vertical;min-height:80px;line-height:1.6;}
        .tc_ta:focus{border-color:#f0a500;}
        @media(max-width:600px){.tc_row1{grid-template-columns:50px 1fr auto auto;}.tc_row3{grid-template-columns:1fr 1fr;}}
        </style>
        <form method="POST" action="admin.php?vista=tours2" id="tours2_form">
          <input type="hidden" name="save_tours_dynamic" value="1">
          <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
          <div id="tours_rows">
            <?php foreach ($tours_list as $idx => $t): ?>
            <div class="tour_card">
              <input type="hidden" name="t_id[]" value="<?= (int)$t['id'] ?>">
              <!-- Fila 1: emoji · nombre · activo · eliminar -->
              <div class="tc_row1">
                <div>
                  <div class="tc_lbl">Emoji</div>
                  <input type="text" name="t_emoji[]" value="<?= htmlspecialchars($t['emoji'] ?? '') ?>"
                    placeholder="🏛️" class="tc_inp" style="font-size:22px;text-align:center;padding:6px 4px;">
                </div>
                <div>
                  <div class="tc_lbl">Nombre del tour</div>
                  <input type="text" name="t_nombre[]" value="<?= htmlspecialchars($t['nombre'] ?? '') ?>"
                    placeholder="Ej: Centro Histórico" class="tc_inp" style="font-size:15px;font-weight:600;">
                </div>
                <label style="display:flex;flex-direction:column;align-items:center;gap:4px;font-size:11px;font-weight:700;color:#aaa;cursor:pointer;white-space:nowrap;text-transform:uppercase;letter-spacing:.4px;padding-top:4px;">
                  <input type="checkbox" name="t_activo[]" value="1" <?= !empty($t['activo']) ? 'checked' : '' ?> style="width:18px;height:18px;accent-color:#f0a500;">
                  Activo
                </label>
                <button type="button" onclick="this.closest('.tour_card').remove()"
                  style="background:#fee2e2;border:1.5px solid #fca5a5;color:#c0392b;border-radius:8px;padding:8px 11px;cursor:pointer;font-size:15px;align-self:flex-end;">
                  <i class="fa fa-trash"></i>
                </button>
              </div>
              <!-- Fila 2: descripción (textarea grande) -->
              <div class="tc_row2">
                <div class="tc_lbl">Descripción del tour <span style="font-weight:400;text-transform:none;letter-spacing:0;">(visible en la web y en el PDF de reserva)</span></div>
                <textarea name="t_desc[]" class="tc_ta" rows="3"
                  placeholder="Describe el recorrido, los lugares que se visitan, qué incluye..."><?= htmlspecialchars($t['desc'] ?? '') ?></textarea>
              </div>
              <!-- Fila 3: punto de encuentro · duración · precio -->
              <div class="tc_row3">
                <div>
                  <div class="tc_lbl">📍 Punto de encuentro</div>
                  <input type="text" name="t_punto_encuentro[]" value="<?= htmlspecialchars($t['punto_encuentro'] ?? '') ?>"
                    placeholder="Ej: Costado Ayuntamiento de Málaga" class="tc_inp">
                </div>
                <div>
                  <div class="tc_lbl">⏱ Duración</div>
                  <input type="text" name="t_duracion[]" value="<?= htmlspecialchars($t['duracion'] ?? '') ?>"
                    placeholder="90 min" class="tc_inp">
                </div>
                <div>
                  <div class="tc_lbl">💶 Precio p/p (€)</div>
                  <div style="display:flex;align-items:center;border:1.5px solid #e2e5eb;border-radius:8px;background:#fff;padding:0 10px 0 0;overflow:hidden;">
                    <input type="text" name="t_precio[]" value="<?= htmlspecialchars($t['precio'] ?? '') ?>"
                      placeholder="15" style="border:none;outline:none;padding:9px 10px;font-size:14px;width:100%;background:transparent;font-family:inherit;">
                    <span style="color:#aaa;font-size:13px;flex-shrink:0;">€</span>
                  </div>
                </div>
              </div>
            </div>
            <?php endforeach; ?>
          </div>
          <button type="submit" style="background:#f0a500;color:#fff;border:none;border-radius:8px;padding:13px 32px;font-size:15px;font-weight:800;cursor:pointer;margin-top:4px;">
            <i class="fa fa-save"></i> Guardar tours
          </button>
        </form>
      </div>
    </div>
    <script>
    function addTourRow() {
        var r = document.createElement('div');
        r.className = 'tour_card';
        r.innerHTML = '<input type="hidden" name="t_id[]" value="0">'
          + '<div class="tc_row1">'
          +   '<div><div class="tc_lbl">Emoji</div><input type="text" name="t_emoji[]" placeholder="🗺️" class="tc_inp" style="font-size:22px;text-align:center;padding:6px 4px;"></div>'
          +   '<div><div class="tc_lbl">Nombre del tour</div><input type="text" name="t_nombre[]" placeholder="Nombre del tour" class="tc_inp" style="font-size:15px;font-weight:600;"></div>'
          +   '<label style="display:flex;flex-direction:column;align-items:center;gap:4px;font-size:11px;font-weight:700;color:#aaa;cursor:pointer;white-space:nowrap;text-transform:uppercase;letter-spacing:.4px;padding-top:4px;"><input type="checkbox" name="t_activo[]" value="1" checked style="width:18px;height:18px;accent-color:#f0a500;"> Activo</label>'
          +   '<button type="button" onclick="this.closest(\'.tour_card\').remove()" style="background:#fee2e2;border:1.5px solid #fca5a5;color:#c0392b;border-radius:8px;padding:8px 11px;cursor:pointer;font-size:15px;align-self:flex-end;"><i class="fa fa-trash"></i></button>'
          + '</div>'
          + '<div class="tc_row2"><div class="tc_lbl">Descripción del tour <span style="font-weight:400;text-transform:none;letter-spacing:0;">(visible en la web y en el PDF de reserva)</span></div><textarea name="t_desc[]" class="tc_ta" rows="3" placeholder="Describe el recorrido, los lugares que se visitan, qué incluye..."></textarea></div>'
          + '<div class="tc_row3">'
          +   '<div><div class="tc_lbl">📍 Punto de encuentro</div><input type="text" name="t_punto_encuentro[]" placeholder="Costado Ayuntamiento de Málaga" class="tc_inp"></div>'
          +   '<div><div class="tc_lbl">⏱ Duración</div><input type="text" name="t_duracion[]" placeholder="90 min" class="tc_inp"></div>'
          +   '<div><div class="tc_lbl">💶 Precio p/p (€)</div><div style="display:flex;align-items:center;border:1.5px solid #e2e5eb;border-radius:8px;background:#fff;padding:0 10px 0 0;overflow:hidden;"><input type="text" name="t_precio[]" placeholder="15" style="border:none;outline:none;padding:9px 10px;font-size:14px;width:100%;background:transparent;font-family:inherit;"><span style="color:#aaa;font-size:13px;flex-shrink:0;">€</span></div></div>'
          + '</div>';
        document.getElementById('tours_rows').appendChild(r);
        r.querySelector('input[name="t_nombre[]"]').focus();
    }
    </script>

    <?php elseif ($view_mode === 'textos'): ?>
    <!-- Textos del index -->
    <?php
    $sf_tx = __DIR__ . '/site_settings.json';
    $ex_tx = file_exists($sf_tx) ? (json_decode(file_get_contents($sf_tx), true) ?: []) : [];
    $def_tx = [
        'hero_subtitle'=>'Descubre Málaga de una forma única','hero_title'=>'¿Listo para tu aventura en tuk-tuk?',
        'tours_heading'=>'Nuestros Tours','tours_subtext'=>'Descubre los barrios y rincones más emblemáticos de Málaga a bordo de nuestros tuk-tuks.',
        'dest1_title'=>'Casco Antiguo','dest2_title'=>'La Malagueta','dest3_title'=>'El Soho','dest4_title'=>'Pedregalejo',
        'dest5_title'=>'Teatinos','dest6_title'=>'El Palo','dest7_title'=>'Muelle Uno','dest8_title'=>'La Victoria',
        'srv_heading'=>'Explora Málaga en Tuk-Tuk','srv_subtext'=>'Sube a nuestros tuk-tuks y descubre los rincones más emblemáticos de Málaga.',
        'srv1_title'=>'Centro Histórico','srv2_title'=>'Ruta del Picasso','srv3_title'=>'Playa y Puerto','srv4_title'=>'Tour Atardecer',
        'features_heading'=>'Por qué Elegirnos','features_subtext'=>'Más de 10 años recorriendo Málaga en tuk-tuk.',
        'feat1_title'=>'Tours Exclusivos','feat1_desc'=>'Diseñamos cada tour a tu medida.',
        'feat2_title'=>'Guías Apasionados','feat2_desc'=>'Nuestros guías conocen cada rincón de Málaga.',
        'feat3_title'=>'Calidad Premium','feat3_desc'=>'Nuestros tuk-tuks están equipados y mantenidos.',
        'feat4_title'=>'Reserva Segura','feat4_desc'=>'Pago 100% seguro y cancelación flexible.',
        'gallery_heading'=>'Galería de Tours','gallery_subtext'=>'Cada ruta es una historia distinta.',
        'testi_heading'=>'Lo que dicen nuestros viajeros',
        'testi1_text'=>'"Fue una experiencia increíble."','testi1_name'=>'María G. — Madrid',
        'testi2_text'=>'"Reservamos el Tour Atardecer y fue mágico."','testi2_name'=>'James T. — Londres',
        'testi3_text'=>'"El guía fue muy amable y divertido."','testi3_name'=>'Sophie L. — París',
        'team_heading'=>'Nuestro Equipo','team_subtext'=>'Somos un equipo apasionado por Málaga.',
        'guide1_name'=>'Carlos Norris','guide1_role'=>'Fundador & Guía',
        'guide2_name'=>'Elena Vega','guide2_role'=>'Guía Oficial',
        'guide3_name'=>'Marcos Ruiz','guide3_role'=>'Copiloto & Fotógrafo',
    ];
    $tx = array_merge($def_tx, $ex_tx);
    $esc = fn($v) => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $inp = fn($name,$val,$rows=0) => $rows
        ? '<textarea name="'.$name.'" rows="'.$rows.'" style="width:100%;padding:9px 12px;border:1.5px solid #e2e5eb;border-radius:7px;font-size:13px;box-sizing:border-box;resize:vertical;">'.$val.'</textarea>'
        : '<input type="text" name="'.$name.'" value="'.$val.'" style="width:100%;padding:9px 12px;border:1.5px solid #e2e5eb;border-radius:7px;font-size:13px;box-sizing:border-box;">';
    $section = fn($icon,$title) => '<div style="background:#fff;border-radius:14px;box-shadow:0 2px 12px rgba(0,0,0,.06);padding:24px 28px;margin-bottom:20px;"><h3 style="font-size:15px;font-weight:800;color:#1a1a2e;margin:0 0 18px;display:flex;align-items:center;gap:8px;"><i class=\"fa '.$icon.'\" style=\"color:#f0a500;\"></i> '.$title.'</h3>';
    $field = fn($label,$html) => '<div style="margin-bottom:14px;"><label style="display:block;font-size:11px;font-weight:700;color:#999;margin-bottom:5px;text-transform:uppercase;letter-spacing:.4px;">'.$label.'</label>'.$html.'</div>';
    ?>
    <?php if ($text_ok): ?>
        <div style="background:#d4edda;border:1px solid #b8dfc6;color:#155724;border-radius:8px;padding:14px 18px;margin-bottom:20px;font-size:14px;">
            <i class="fa fa-check-circle"></i> <strong>Textos guardados correctamente.</strong>
        </div>
    <?php endif; ?>
    <form method="POST" action="admin.php?vista=textos">
    <input type="hidden" name="update_texts" value="1">
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
    <div style="max-width:700px;">

    <!-- HERO -->
    <?= $section('fa-image','Hero — Portada') ?>
        <?= $field('Subtítulo', $inp('hero_subtitle',$esc($tx['hero_subtitle']))) ?>
        <?= $field('Título principal', $inp('hero_title',$esc($tx['hero_title']))) ?>
    </div>

    <!-- NUESTROS TOURS -->
    <?= $section('fa-map-marker','Nuestros Tours') ?>
        <?= $field('Título de sección', $inp('tours_heading',$esc($tx['tours_heading']))) ?>
        <?= $field('Descripción', $inp('tours_subtext',$esc($tx['tours_subtext']),2)) ?>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:14px;">
            <?php foreach(range(1,8) as $n): ?>
            <div><?= $field("Destino $n", $inp("dest{$n}_title",$esc($tx["dest{$n}_title"]))) ?></div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- EXPLORA MÁLAGA (servicios) -->
    <?= $section('fa-car','Explora Málaga en Tuk-Tuk') ?>
        <?= $field('Título de sección', $inp('srv_heading',$esc($tx['srv_heading']))) ?>
        <?= $field('Descripción', $inp('srv_subtext',$esc($tx['srv_subtext']),2)) ?>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:14px;">
            <?= $field('Tour 1', $inp('srv1_title',$esc($tx['srv1_title']))) ?>
            <?= $field('Tour 2', $inp('srv2_title',$esc($tx['srv2_title']))) ?>
            <?= $field('Tour 3', $inp('srv3_title',$esc($tx['srv3_title']))) ?>
            <?= $field('Tour 4', $inp('srv4_title',$esc($tx['srv4_title']))) ?>
        </div>
    </div>

    <!-- POR QUÉ ELEGIRNOS -->
    <?= $section('fa-star','Por qué Elegirnos') ?>
        <?= $field('Título de sección', $inp('features_heading',$esc($tx['features_heading']))) ?>
        <?= $field('Descripción', $inp('features_subtext',$esc($tx['features_subtext']),2)) ?>
        <?php foreach(range(1,4) as $n): ?>
        <div style="border:1.5px solid #f0f2f5;border-radius:10px;padding:14px;margin-bottom:12px;">
            <div style="font-size:11px;font-weight:800;color:#f0a500;margin-bottom:10px;text-transform:uppercase;">Tarjeta <?= $n ?></div>
            <?= $field('Título', $inp("feat{$n}_title",$esc($tx["feat{$n}_title"]))) ?>
            <?= $field('Descripción', $inp("feat{$n}_desc",$esc($tx["feat{$n}_desc"]),2)) ?>
        </div>
        <?php endforeach; ?>
    </div>

    <!-- GALERÍA -->
    <?= $section('fa-picture-o','Galería de Tours') ?>
        <?= $field('Título de sección', $inp('gallery_heading',$esc($tx['gallery_heading']))) ?>
        <?= $field('Descripción', $inp('gallery_subtext',$esc($tx['gallery_subtext']),2)) ?>
    </div>

    <!-- TESTIMONIOS -->
    <?= $section('fa-comments','Lo que dicen nuestros viajeros') ?>
        <?= $field('Título de sección', $inp('testi_heading',$esc($tx['testi_heading']))) ?>
        <?php foreach(range(1,3) as $n): ?>
        <div style="border:1.5px solid #f0f2f5;border-radius:10px;padding:14px;margin-bottom:12px;">
            <div style="font-size:11px;font-weight:800;color:#f0a500;margin-bottom:10px;text-transform:uppercase;">Testimonio <?= $n ?></div>
            <?= $field('Texto', $inp("testi{$n}_text",$esc($tx["testi{$n}_text"]),2)) ?>
            <?= $field('Nombre', $inp("testi{$n}_name",$esc($tx["testi{$n}_name"]))) ?>
        </div>
        <?php endforeach; ?>
    </div>

    <!-- EQUIPO -->
    <?= $section('fa-users','Nuestro Equipo') ?>
        <?= $field('Título de sección', $inp('team_heading',$esc($tx['team_heading']))) ?>
        <?= $field('Descripción', $inp('team_subtext',$esc($tx['team_subtext']),2)) ?>
        <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:10px;margin-bottom:14px;">
            <?php foreach(range(1,3) as $n): ?>
            <div>
                <?= $field("Nombre $n", $inp("guide{$n}_name",$esc($tx["guide{$n}_name"]))) ?>
                <?= $field("Cargo $n", $inp("guide{$n}_role",$esc($tx["guide{$n}_role"]))) ?>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    </div><!-- max-width -->
    <div style="margin-top:4px;">
        <button type="submit" style="background:#f0a500;color:#fff;border:none;border-radius:8px;padding:13px 32px;font-size:15px;font-weight:800;cursor:pointer;">
            <i class="fa fa-save"></i> Guardar todos los textos
        </button>
    </div>
    </form>

    <?php elseif ($view_mode === 'config'): ?>
    <!-- Configuración General -->
    <?php
    $settings_file_adm = __DIR__ . '/site_settings.json';
    $defaults_adm = ['instagram' => '', 'punto_encuentro' => 'Costado Ayuntamiento de Málaga', 'telefono' => '+34 677228416', 'cancelacion' => 'Gratuita hasta 24h antes', 'pago' => 'El día del tour en efectivo o tarjeta', 'whatsapp' => '', 'logo_size' => 72, 'footer_direccion' => 'Calle Larios 5, Centro Histórico, Málaga, España', 'footer_telefono1' => '+34 677228416', 'footer_telefono2' => '', 'footer_email1' => 'hola@tuktuknorris.es', 'footer_email2' => 'reservas@tuktuknorris.es'];
    $existing_adm = file_exists($settings_file_adm) ? (json_decode(file_get_contents($settings_file_adm), true) ?: []) : [];
    $cfg_adm = array_merge($defaults_adm, $existing_adm);
    ?>
    <?php if ($config_ok): ?>
        <div style="background:#d4edda;border:1px solid #b8dfc6;color:#155724;border-radius:8px;padding:14px 18px;margin-bottom:20px;font-size:14px;">
            <i class="fa fa-check-circle"></i> <strong>Configuración guardada correctamente.</strong>
        </div>
    <?php endif; ?>
    <div style="max-width:600px;">
        <div style="background:#fff;border-radius:14px;box-shadow:0 2px 12px rgba(0,0,0,.06);padding:32px 36px;">
            <h3 style="font-size:18px;font-weight:800;color:#1a1a2e;margin:0 0 6px;">Información para el formulario de reserva</h3>
            <p style="color:#888;font-size:13px;margin:0 0 28px;">Estos datos se muestran al cliente en la página de reserva.</p>
            <form method="POST" action="admin.php?vista=config">
                <input type="hidden" name="update_settings" value="1">
                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">

                <div style="margin-bottom:20px;">
                    <label style="display:block;font-size:13px;font-weight:700;color:#444;margin-bottom:7px;">
                        <i class="fa fa-map-marker" style="color:#f0a500;margin-right:6px;"></i> Punto de encuentro
                    </label>
                    <input type="text" name="punto_encuentro"
                        value="<?= htmlspecialchars($cfg_adm['punto_encuentro'], ENT_QUOTES, 'UTF-8') ?>"
                        placeholder="Ej: Calle Larios 5, Málaga"
                        style="width:100%;padding:11px 14px;border:1.5px solid #e2e5eb;border-radius:8px;font-size:14px;outline:none;box-sizing:border-box;">
                </div>

                <div style="margin-bottom:20px;">
                    <label style="display:block;font-size:13px;font-weight:700;color:#444;margin-bottom:7px;">
                        <i class="fa fa-phone" style="color:#f0a500;margin-right:6px;"></i> Teléfono de contacto
                    </label>
                    <input type="text" name="telefono"
                        value="<?= htmlspecialchars($cfg_adm['telefono'], ENT_QUOTES, 'UTF-8') ?>"
                        placeholder="Ej: +34 951 234 567"
                        style="width:100%;padding:11px 14px;border:1.5px solid #e2e5eb;border-radius:8px;font-size:14px;outline:none;box-sizing:border-box;">
                </div>

                <div style="margin-bottom:20px;">
                    <label style="display:block;font-size:13px;font-weight:700;color:#444;margin-bottom:7px;">
                        <i class="fa fa-times-circle-o" style="color:#f0a500;margin-right:6px;"></i> Política de cancelación
                    </label>
                    <input type="text" name="cancelacion"
                        value="<?= htmlspecialchars($cfg_adm['cancelacion'], ENT_QUOTES, 'UTF-8') ?>"
                        placeholder="Ej: Gratuita hasta 24h antes"
                        style="width:100%;padding:11px 14px;border:1.5px solid #e2e5eb;border-radius:8px;font-size:14px;outline:none;box-sizing:border-box;">
                </div>

                <div style="margin-bottom:28px;">
                    <label style="display:block;font-size:13px;font-weight:700;color:#444;margin-bottom:7px;">
                        <i class="fa fa-credit-card" style="color:#f0a500;margin-right:6px;"></i> Método de pago
                    </label>
                    <input type="text" name="pago"
                        value="<?= htmlspecialchars($cfg_adm['pago'] ?? 'El día del tour en efectivo o tarjeta', ENT_QUOTES, 'UTF-8') ?>"
                        placeholder="Ej: El día del tour en efectivo o tarjeta"
                        style="width:100%;padding:11px 14px;border:1.5px solid #e2e5eb;border-radius:8px;font-size:14px;outline:none;box-sizing:border-box;">
                    <span style="font-size:11px;color:#aaa;margin-top:4px;display:block;">Se muestra en el formulario de reserva como información de pago.</span>
                </div>

                <?php $logo_sz = max(30, min(300, (int)($cfg_adm['logo_size'] ?? 72))); ?>
                <div style="margin-bottom:28px;">
                    <label style="display:block;font-size:13px;font-weight:700;color:#444;margin-bottom:10px;">
                        <i class="fa fa-picture-o" style="color:#f0a500;margin-right:6px;"></i> Tamaño del logo
                    </label>
                    <div style="display:flex;align-items:center;gap:10px;">
                        <button type="button" onclick="changeLogoSize(-8)"
                            style="width:38px;height:38px;border:1.5px solid #e2e5eb;border-radius:8px;background:#f9f9f9;font-size:20px;font-weight:700;cursor:pointer;color:#444;line-height:1;display:flex;align-items:center;justify-content:center;">−</button>
                        <span id="logo_size_display"
                            style="min-width:64px;text-align:center;font-size:15px;font-weight:700;color:#1a1a2e;"><?= $logo_sz ?> px</span>
                        <button type="button" onclick="changeLogoSize(+8)"
                            style="width:38px;height:38px;border:1.5px solid #e2e5eb;border-radius:8px;background:#f9f9f9;font-size:20px;font-weight:700;cursor:pointer;color:#444;line-height:1;display:flex;align-items:center;justify-content:center;">+</button>
                        <input type="hidden" name="logo_size" id="logo_size_input" value="<?= $logo_sz ?>">
                    </div>
                    <div style="margin-top:14px;background:#f5f6fa;border-radius:10px;padding:18px;text-align:center;border:1.5px dashed #e2e5eb;">
                        <img src="../assets/images/logo-tuktuk.svg" id="logo_preview"
                            style="height:<?= $logo_sz ?>px;width:auto;max-width:100%;"
                            onerror="this.style.display='none'">
                        <p style="font-size:11px;color:#aaa;margin:8px 0 0;">Vista previa del logo</p>
                    </div>
                </div>
                <script>
                function changeLogoSize(delta){
                    var inp  = document.getElementById('logo_size_input');
                    var disp = document.getElementById('logo_size_display');
                    var prev = document.getElementById('logo_preview');
                    var val  = Math.max(30, Math.min(300, parseInt(inp.value) + delta));
                    inp.value       = val;
                    disp.textContent = val + ' px';
                    if(prev) prev.style.height = val + 'px';
                }
                </script>

                <div style="margin-bottom:24px;">
                    <label style="display:block;font-size:13px;font-weight:700;color:#444;margin-bottom:7px;">
                        <i class="fa fa-instagram" style="color:#e1306c;margin-right:6px;"></i> Instagram (URL del perfil)
                    </label>
                    <input type="url" name="instagram"
                        value="<?= htmlspecialchars($cfg_adm['instagram'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                        placeholder="https://www.instagram.com/tunegocio"
                        style="width:100%;padding:11px 14px;border:1.5px solid #e2e5eb;border-radius:8px;font-size:14px;outline:none;box-sizing:border-box;">
                    <span style="font-size:11px;color:#aaa;margin-top:4px;display:block;">URL completa del perfil de Instagram. Aparece en el footer de todas las páginas.</span>
                </div>

                <div style="margin-bottom:28px;">
                    <label style="display:block;font-size:13px;font-weight:700;color:#444;margin-bottom:7px;">
                        <i class="fa fa-whatsapp" style="color:#25d366;margin-right:6px;"></i> Número de WhatsApp (botón flotante)
                    </label>
                    <input type="text" name="whatsapp"
                        value="<?= htmlspecialchars($cfg_adm['whatsapp'], ENT_QUOTES, 'UTF-8') ?>"
                        placeholder="Ej: 34612345678 (sin + ni espacios)"
                        style="width:100%;padding:11px 14px;border:1.5px solid #e2e5eb;border-radius:8px;font-size:14px;outline:none;box-sizing:border-box;">
                    <span style="font-size:11px;color:#aaa;margin-top:4px;display:block;">Incluye el código de país sin el +. Ej: 34612345678 — aparece como botón verde flotante en todas las páginas.</span>
                </div>

                <hr style="margin:28px 0;border:none;border-top:1.5px solid #f0f0f0;">
                <h3 style="font-size:16px;font-weight:800;color:#1a1a2e;margin:0 0 6px;">Información del pie de página</h3>
                <p style="color:#888;font-size:13px;margin:0 0 20px;">Estos datos aparecen en el footer de la web.</p>

                <div style="margin-bottom:20px;">
                    <label style="display:block;font-size:13px;font-weight:700;color:#444;margin-bottom:7px;">
                        <i class="fa fa-map-marker" style="color:#f0a500;margin-right:6px;"></i> Dirección (footer)
                    </label>
                    <input type="text" name="footer_direccion"
                        value="<?= htmlspecialchars($cfg_adm['footer_direccion'], ENT_QUOTES, 'UTF-8') ?>"
                        placeholder="Ej: Calle Larios 5, Centro Histórico, Málaga"
                        style="width:100%;padding:11px 14px;border:1.5px solid #e2e5eb;border-radius:8px;font-size:14px;outline:none;box-sizing:border-box;">
                </div>

                <div style="margin-bottom:20px;">
                    <label style="display:block;font-size:13px;font-weight:700;color:#444;margin-bottom:7px;">
                        <i class="fa fa-phone" style="color:#f0a500;margin-right:6px;"></i> Teléfono 1 (footer)
                    </label>
                    <input type="text" name="footer_telefono1"
                        value="<?= htmlspecialchars($cfg_adm['footer_telefono1'], ENT_QUOTES, 'UTF-8') ?>"
                        placeholder="Ej: +34 951 234 567"
                        style="width:100%;padding:11px 14px;border:1.5px solid #e2e5eb;border-radius:8px;font-size:14px;outline:none;box-sizing:border-box;">
                </div>

                <div style="margin-bottom:20px;">
                    <label style="display:block;font-size:13px;font-weight:700;color:#444;margin-bottom:7px;">
                        <i class="fa fa-phone" style="color:#f0a500;margin-right:6px;"></i> Teléfono 2 (footer)
                    </label>
                    <input type="text" name="footer_telefono2"
                        value="<?= htmlspecialchars($cfg_adm['footer_telefono2'], ENT_QUOTES, 'UTF-8') ?>"
                        placeholder="Ej: +34 600 123 456"
                        style="width:100%;padding:11px 14px;border:1.5px solid #e2e5eb;border-radius:8px;font-size:14px;outline:none;box-sizing:border-box;">
                </div>

                <div style="margin-bottom:20px;">
                    <label style="display:block;font-size:13px;font-weight:700;color:#444;margin-bottom:7px;">
                        <i class="fa fa-envelope-o" style="color:#f0a500;margin-right:6px;"></i> Email 1 (footer)
                    </label>
                    <input type="text" name="footer_email1"
                        value="<?= htmlspecialchars($cfg_adm['footer_email1'], ENT_QUOTES, 'UTF-8') ?>"
                        placeholder="Ej: hola@tuktuknorris.es"
                        style="width:100%;padding:11px 14px;border:1.5px solid #e2e5eb;border-radius:8px;font-size:14px;outline:none;box-sizing:border-box;">
                </div>

                <div style="margin-bottom:28px;">
                    <label style="display:block;font-size:13px;font-weight:700;color:#444;margin-bottom:7px;">
                        <i class="fa fa-envelope-o" style="color:#f0a500;margin-right:6px;"></i> Email 2 (footer)
                    </label>
                    <input type="text" name="footer_email2"
                        value="<?= htmlspecialchars($cfg_adm['footer_email2'], ENT_QUOTES, 'UTF-8') ?>"
                        placeholder="Ej: reservas@tuktuknorris.es"
                        style="width:100%;padding:11px 14px;border:1.5px solid #e2e5eb;border-radius:8px;font-size:14px;outline:none;box-sizing:border-box;">
                </div>

                <button type="submit" style="background:#f0a500;color:#fff;border:none;border-radius:8px;padding:13px 28px;font-size:15px;font-weight:800;cursor:pointer;transition:background .2s;">
                    <i class="fa fa-save"></i> Guardar cambios
                </button>
            </form>
        </div>
    </div>

    <?php elseif ($view_mode === 'apikeys'):
        $api_file = __DIR__ . '/api_keys.json';
        $ak = file_exists($api_file) ? (json_decode(file_get_contents($api_file), true) ?: []) : [];
        $apikeys_ok = isset($_GET['ok']) && $view_mode === 'apikeys';
        $esc = fn($v) => htmlspecialchars($v ?? '', ENT_QUOTES, 'UTF-8');
        $inp_style = 'width:100%;padding:11px 14px;border:1.5px solid #e2e5eb;border-radius:8px;font-size:13px;font-family:monospace;outline:none;box-sizing:border-box;';
    ?>
    <div class="content_card" style="max-width:720px;">
        <h2 style="font-size:20px;font-weight:800;color:#1a1a2e;margin:0 0 6px;"><i class="fa fa-key" style="color:#f0a500;margin-right:8px;"></i>APIs y Pagos</h2>
        <div style="background:#fff3cd;border:2px solid #ffc107;border-radius:12px;padding:16px 20px;margin-bottom:20px;display:flex;align-items:flex-start;gap:14px;">
            <span style="font-size:28px;flex-shrink:0;line-height:1;">⚠️</span>
            <div>
                <strong style="font-size:14px;color:#856404;display:block;margin-bottom:4px;">¡ZONA DE PELIGRO — Solo modificar si sabes lo que haces!</strong>
                <span style="font-size:13px;color:#856404;line-height:1.6;">
                    Estos campos contienen las claves secretas de Stripe, Resend y WhatsApp.
                    <strong>Si borras o cambias un valor incorrecto, el sistema de pagos y notificaciones dejará de funcionar.</strong>
                    Solo modifica algo aquí si Stripe, Resend o Evolution te ha dado una clave nueva.
                    Si algo deja de funcionar, consulta la pestaña <strong>Tutorial</strong> para restaurar la configuración.
                </span>
            </div>
        </div>
        <p style="color:#888;font-size:13px;margin:0 0 24px;">Configura las claves de Stripe, Resend (email) y Evolution (WhatsApp). Se guardan en el servidor de forma segura.</p>
        <?php if ($apikeys_ok): ?>
        <div style="background:#e8f5e9;border:1.5px solid #a5d6a7;border-radius:10px;padding:14px 18px;margin-bottom:20px;color:#2e7d32;font-weight:700;"><i class="fa fa-check-circle"></i> Claves guardadas correctamente.</div>
        <?php endif; ?>
        <form method="POST" action="admin.php?vista=apikeys">
            <input type="hidden" name="update_apikeys" value="1">
            <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">

            <div style="background:#fff;border-radius:14px;box-shadow:0 2px 12px rgba(0,0,0,.06);padding:24px 28px;margin-bottom:20px;">
                <h3 style="font-size:15px;font-weight:800;color:#1a1a2e;margin:0 0 4px;display:flex;align-items:center;gap:8px;"><i class="fa fa-credit-card" style="color:#635bff;"></i> Stripe — Pagos online</h3>
                <p style="color:#888;font-size:12px;margin:0 0 20px;">Obtén tus claves en <strong>dashboard.stripe.com → Desarrolladores → Claves de API</strong></p>
                <div style="margin-bottom:16px;">
                    <label style="display:block;font-size:12px;font-weight:700;color:#555;margin-bottom:6px;text-transform:uppercase;letter-spacing:.5px;">Clave pública (Publishable key) <span style="color:#888;font-weight:400;">— empieza por pk_</span></label>
                    <input type="text" name="stripe_public" value="<?= $esc($ak['stripe_public'] ?? '') ?>" placeholder="pk_live_..." style="<?= $inp_style ?>">
                </div>
                <div style="margin-bottom:16px;">
                    <label style="display:block;font-size:12px;font-weight:700;color:#555;margin-bottom:6px;text-transform:uppercase;letter-spacing:.5px;">Clave secreta (Secret key) <span style="color:#888;font-weight:400;">— empieza por sk_</span></label>
                    <input type="password" name="stripe_secret" value="<?= $esc($ak['stripe_secret'] ?? '') ?>" placeholder="sk_live_..." style="<?= $inp_style ?>">
                </div>
                <div style="margin-bottom:16px;">
                    <label style="display:block;font-size:12px;font-weight:700;color:#555;margin-bottom:6px;text-transform:uppercase;letter-spacing:.5px;">Webhook Secret <span style="color:#888;font-weight:400;">— empieza por whsec_</span></label>
                    <input type="password" name="stripe_webhook" value="<?= $esc($ak['stripe_webhook'] ?? '') ?>" placeholder="whsec_..." style="<?= $inp_style ?>">
                </div>
                <div style="margin-bottom:0;">
                    <label style="display:block;font-size:12px;font-weight:700;color:#555;margin-bottom:6px;text-transform:uppercase;letter-spacing:.5px;">URL del sitio</label>
                    <input type="text" name="site_url" value="<?= $esc($ak['site_url'] ?? 'https://www.tuktuknorris.es') ?>" placeholder="https://www.tuktuknorris.es" style="<?= $inp_style ?>">
                </div>
                <!-- Tutorial Stripe inline -->
                <details open style="margin-top:18px;">
                    <summary style="cursor:pointer;font-size:13px;font-weight:700;color:#635bff;user-select:none;">
                        📖 ¿Cómo obtener las claves de Stripe? (haz clic para ver el tutorial)
                    </summary>
                    <div style="margin-top:12px;background:#f5f4ff;border-radius:10px;padding:16px 20px;font-size:13px;color:#333;line-height:1.75;">
                        <ol style="padding-left:18px;margin:0;">
                            <li><strong>Crea tu cuenta</strong> en <strong>stripe.com</strong> → <em>Comenzar ahora</em>. Verifica tu email.</li>
                            <li><strong>Activa los pagos reales</strong>: en Stripe ve a <em>Configuración → Negocio</em> y rellena tus datos de empresa o autónomo, país España, y tu IBAN para recibir los cobros.</li>
                            <li><strong>Obtén las claves</strong>: menú lateral → <em>Desarrolladores → Claves de API</em>.<br>
                                · Clave pública: empieza por <code style="background:#e8e6ff;padding:1px 5px;border-radius:4px;">pk_live_</code><br>
                                · Clave secreta: haz clic en <em>Mostrar</em>, empieza por <code style="background:#e8e6ff;padding:1px 5px;border-radius:4px;">sk_live_</code>
                            </li>
                            <li><strong>Crea el Webhook</strong>: <em>Desarrolladores → Webhooks → Añadir endpoint</em>.<br>
                                URL: <code style="background:#e8e6ff;padding:1px 5px;border-radius:4px;">https://www.tuktuknorris.es/reservas/stripe_checkout.php</code><br>
                                Evento: <code style="background:#e8e6ff;padding:1px 5px;border-radius:4px;">checkout.session.completed</code><br>
                                Copia la <em>Signing Secret</em> que empieza por <code style="background:#e8e6ff;padding:1px 5px;border-radius:4px;">whsec_</code>
                            </li>
                            <li><strong>Modo test</strong>: mientras pruebas usa claves <code style="background:#e8e6ff;padding:1px 5px;border-radius:4px;">pk_test_</code> / <code style="background:#e8e6ff;padding:1px 5px;border-radius:4px;">sk_test_</code> y la tarjeta <code style="background:#e8e6ff;padding:1px 5px;border-radius:4px;">4242 4242 4242 4242</code> con cualquier fecha futura.</li>
                            <li>Cuando todo funcione, cambia al <strong>modo live</strong> (toggle arriba a la derecha en Stripe) y vuelve a copiar las claves live aquí.</li>
                        </ol>
                    </div>
                </details>
            </div>

            <div style="background:#fff;border-radius:14px;box-shadow:0 2px 12px rgba(0,0,0,.06);padding:24px 28px;margin-bottom:20px;">
                <h3 style="font-size:15px;font-weight:800;color:#1a1a2e;margin:0 0 4px;display:flex;align-items:center;gap:8px;"><span style="color:#0d9373;font-size:18px;">✉</span> Resend — Emails automáticos</h3>
                <p style="color:#888;font-size:12px;margin:0 0 20px;">Envío de confirmaciones por email con PDF adjunto. Obtén tu API key en <strong>resend.com/api-keys</strong></p>
                <div style="margin-bottom:16px;">
                    <label style="display:block;font-size:12px;font-weight:700;color:#555;margin-bottom:6px;text-transform:uppercase;letter-spacing:.5px;">API Key de Resend <span style="color:#888;font-weight:400;">— empieza por re_</span></label>
                    <input type="password" name="resend_api_key" value="<?= $esc($ak['resend_api_key'] ?? '') ?>" placeholder="re_xxxxxxxxxxxxxxxxxxxx" style="<?= $inp_style ?>">
                </div>
                <div style="margin-bottom:16px;">
                    <label style="display:block;font-size:12px;font-weight:700;color:#555;margin-bottom:6px;text-transform:uppercase;letter-spacing:.5px;">Email de envío (From) <span style="color:#888;font-weight:400;">— debe ser de tu dominio verificado en Resend</span></label>
                    <input type="email" name="resend_from" value="<?= $esc($ak['resend_from'] ?? 'reservas@tuktuknorris.es') ?>" placeholder="reservas@tuktuknorris.es" style="<?= $inp_style ?>">
                </div>
                <div style="margin-bottom:0;">
                    <label style="display:block;font-size:12px;font-weight:700;color:#555;margin-bottom:6px;text-transform:uppercase;letter-spacing:.5px;">Email del admin (recibe copia de cada reserva)</label>
                    <input type="email" name="admin_email" value="<?= $esc($ak['admin_email'] ?? 'hola@tuktuknorris.es') ?>" placeholder="hola@tuktuknorris.es" style="<?= $inp_style ?>">
                </div>
            </div>

            <div style="background:#fff;border-radius:14px;box-shadow:0 2px 12px rgba(0,0,0,.06);padding:24px 28px;margin-bottom:24px;">
                <h3 style="font-size:15px;font-weight:800;color:#1a1a2e;margin:0 0 4px;display:flex;align-items:center;gap:8px;"><i class="fa fa-whatsapp" style="color:#25d366;"></i> Evolution — WhatsApp automático</h3>
                <p style="color:#888;font-size:12px;margin:0 0 20px;">Envío de WhatsApp al cliente y al admin via Evolution API (auto-hosted). El número del cliente se toma del formulario de reserva.</p>
                <div style="margin-bottom:16px;">
                    <label style="display:block;font-size:12px;font-weight:700;color:#555;margin-bottom:6px;text-transform:uppercase;letter-spacing:.5px;">URL de tu servidor Evolution <span style="color:#888;font-weight:400;">— ej: https://evo.tuktuknorris.es</span></label>
                    <input type="text" name="evo_url" value="<?= $esc($ak['evo_url'] ?? '') ?>" placeholder="https://evo.tudominio.com" style="<?= $inp_style ?>">
                </div>
                <div style="margin-bottom:16px;">
                    <label style="display:block;font-size:12px;font-weight:700;color:#555;margin-bottom:6px;text-transform:uppercase;letter-spacing:.5px;">Nombre de la instancia (instanceName)</label>
                    <input type="text" name="evo_instance" value="<?= $esc($ak['evo_instance'] ?? '') ?>" placeholder="my-instance-name" style="<?= $inp_style ?>">
                </div>
                <div style="margin-bottom:16px;">
                    <label style="display:block;font-size:12px;font-weight:700;color:#555;margin-bottom:6px;text-transform:uppercase;letter-spacing:.5px;">API Key (Bearer token) <span style="color:#888;font-weight:400;">— empieza por sk_live_</span></label>
                    <input type="password" name="evo_api_key" value="<?= $esc($ak['evo_api_key'] ?? '') ?>" placeholder="sk_live_..." style="<?= $inp_style ?>">
                </div>
                <div style="margin-bottom:0;">
                    <label style="display:block;font-size:12px;font-weight:700;color:#555;margin-bottom:6px;text-transform:uppercase;letter-spacing:.5px;">Número del admin (WhatsApp) <span style="color:#888;font-weight:400;">— solo dígitos con prefijo, ej: 34612345678</span></label>
                    <input type="text" name="evo_admin_number" value="<?= $esc($ak['evo_admin_number'] ?? '') ?>" placeholder="34612345678" style="<?= $inp_style ?>">
                </div>
            </div>

            <button type="submit" style="background:#f0a500;color:#fff;border:none;border-radius:8px;padding:13px 32px;font-size:15px;font-weight:800;cursor:pointer;">
                <i class="fa fa-save"></i> Guardar claves
            </button>
        </form>

        <!-- ── Prueba de WhatsApp ─────────────────────────────── -->
        <div style="background:#fff;border-radius:14px;box-shadow:0 2px 12px rgba(0,0,0,.06);padding:24px 28px;margin-top:24px;">
            <h3 style="font-size:15px;font-weight:800;color:#1a1a2e;margin:0 0 4px;display:flex;align-items:center;gap:8px;">
                <i class="fa fa-whatsapp" style="color:#25d366;font-size:18px;"></i> Probar WhatsApp
            </h3>
            <p style="color:#888;font-size:12px;margin:0 0 16px;">Envía un mensaje de prueba a cualquier número para verificar que la integración con Evolution funciona.</p>
            <div id="wa_test_result" style="display:none;border-radius:8px;padding:11px 16px;margin-bottom:14px;font-size:13px;font-weight:600;"></div>
            <div style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;">
                <div style="flex:1;min-width:200px;">
                    <label style="display:block;font-size:11px;font-weight:700;color:#aaa;text-transform:uppercase;letter-spacing:.4px;margin-bottom:5px;">Número destino (con prefijo país, sin +)</label>
                    <input type="text" id="wa_test_number" placeholder="34612345678"
                        style="width:100%;padding:11px 14px;border:1.5px solid #e2e5eb;border-radius:8px;font-size:14px;box-sizing:border-box;outline:none;font-family:monospace;">
                </div>
                <button onclick="enviarWATest()" id="wa_test_btn"
                    style="background:#25d366;color:#fff;border:none;border-radius:8px;padding:11px 22px;font-size:14px;font-weight:700;cursor:pointer;white-space:nowrap;flex-shrink:0;">
                    <i class="fa fa-paper-plane"></i> Enviar prueba
                </button>
            </div>
            <p style="color:#aaa;font-size:11px;margin:10px 0 0;">Solo funciona si ya guardaste la URL, instancia y API key de Evolution arriba. El mensaje llegará con el texto de prueba de TukTuk Norris.</p>
        </div>
        <script>
        function enviarWATest() {
            var num = document.getElementById('wa_test_number').value.trim().replace(/\D/g, '');
            var btn = document.getElementById('wa_test_btn');
            var res = document.getElementById('wa_test_result');
            if (!num) { alert('Introduce un número de WhatsApp'); return; }
            btn.disabled = true;
            btn.textContent = 'Enviando...';
            res.style.display = 'none';
            fetch('wa_test.php', {
                method: 'POST',
                headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                body: 'number=' + encodeURIComponent(num) + '&csrf_token=<?= $_SESSION['csrf_token'] ?>'
            }).then(r => r.json()).then(d => {
                res.style.display = 'block';
                if (d.success) {
                    res.style.background = '#e8f5e9'; res.style.color = '#2e7d32'; res.style.border = '1.5px solid #a5d6a7';
                    res.textContent = '✅ Mensaje enviado correctamente al número ' + num;
                } else {
                    res.style.background = '#fee'; res.style.color = '#c0392b'; res.style.border = '1.5px solid #f5c6cb';
                    res.textContent = '❌ Error: ' + (d.message || 'No se pudo enviar. Verifica la URL, instancia y API key de Evolution.');
                }
            }).catch(() => {
                res.style.display = 'block';
                res.style.background = '#fee'; res.style.color = '#c0392b'; res.style.border = '1.5px solid #f5c6cb';
                res.textContent = '❌ Error de red. Recarga la página e inténtalo de nuevo.';
            }).finally(() => {
                btn.disabled = false;
                btn.innerHTML = '<i class="fa fa-paper-plane"></i> Enviar prueba';
            });
        }
        </script>
    </div>

    <?php elseif ($view_mode === 'tutorial'): ?>
    <!-- ════ TUTORIAL ════ -->
    <style>
    .tut_section{background:#fff;border-radius:14px;box-shadow:0 2px 12px rgba(0,0,0,.06);padding:28px 32px;margin-bottom:24px}
    .tut_section h3{font-size:17px;font-weight:800;color:#1a1a2e;margin:0 0 6px;display:flex;align-items:center;gap:10px}
    .tut_section h3 .tut_icon{font-size:22px}
    .tut_section p{color:#555;font-size:14px;line-height:1.7;margin:8px 0}
    .tut_section ul,.tut_section ol{color:#555;font-size:14px;line-height:1.9;padding-left:22px;margin:8px 0}
    .tut_section li{margin-bottom:2px}
    .tut_step{display:flex;gap:14px;padding:12px 0;border-top:1px solid #f4f4f4}
    .tut_step:first-of-type{border-top:none;padding-top:0}
    .tut_num{width:28px;height:28px;border-radius:50%;background:#f0a500;color:#fff;font-size:13px;font-weight:800;display:flex;align-items:center;justify-content:center;flex-shrink:0;margin-top:1px}
    .tut_step_body strong{font-size:14px;font-weight:700;display:block;margin-bottom:3px;color:#1a1a2e}
    .tut_step_body p{margin:3px 0;font-size:13.5px;color:#666}
    .tut_warn{background:#fff3cd;border:1.5px solid #ffc107;border-radius:10px;padding:13px 18px;margin:12px 0;font-size:13px;color:#856404;display:flex;gap:10px;align-items:flex-start}
    .tut_info{background:#e8f4ff;border:1.5px solid #bee3f8;border-radius:10px;padding:13px 18px;margin:12px 0;font-size:13px;color:#1a4a7a;display:flex;gap:10px;align-items:flex-start}
    .tut_ok{background:#e8f5e9;border:1.5px solid #a5d6a7;border-radius:10px;padding:13px 18px;margin:12px 0;font-size:13px;color:#2e7d32;display:flex;gap:10px;align-items:flex-start}
    .tut_code{background:#1e1c18;color:#e8e4d8;border-radius:8px;padding:10px 14px;font-family:monospace;font-size:12.5px;margin:8px 0;line-height:1.6}
    .tut_tabs{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:20px}
    .tut_tab{padding:7px 16px;border-radius:20px;border:1.5px solid #e2e5eb;font-size:12.5px;font-weight:700;cursor:pointer;color:#555;background:#fafafa}
    .tut_tab.active,.tut_tab:hover{background:#f0a500;color:#fff;border-color:#f0a500}
    .tut_panel{display:none}.tut_panel.active{display:block}
    </style>
    <div class="content_card" style="max-width:800px;">
        <h2 style="font-size:20px;font-weight:800;color:#1a1a2e;margin:0 0 4px;"><i class="fa fa-book" style="color:#f0a500;margin-right:8px;"></i>Tutorial — Cómo usar el panel</h2>
        <p style="color:#888;font-size:13px;margin:0 0 24px;">Guía rápida para gestionar el sitio sin romper nada.</p>

        <div class="tut_tabs">
            <button class="tut_tab active" onclick="showTut('tours')">🗺️ Tours y precios</button>
            <button class="tut_tab" onclick="showTut('horarios')">📅 Horarios</button>
            <button class="tut_tab" onclick="showTut('reservas')">📋 Reservas</button>
            <button class="tut_tab" onclick="showTut('textos')">✏️ Textos e imágenes</button>
            <button class="tut_tab" onclick="showTut('config')">⚙️ Configuración</button>
            <button class="tut_tab" onclick="showTut('apis')">🔐 APIs</button>
        </div>

        <!-- ── TOURS ── -->
        <div class="tut_panel active" id="tut_tours">
            <div class="tut_section">
                <h3><span class="tut_icon">🗺️</span> Gestionar Tours y Precios</h3>

                <div class="tut_warn"><span>⚠️</span><span>Hay <strong>dos lugares</strong> donde se definen los tours: la pestaña <em>Gestionar Tours</em> y la pestaña <em>Precios</em>. Los tours de <em>Gestionar Tours</em> son los que aparecen en la web y en el formulario de reserva. <em>Precios</em> es una tabla de respaldo que se usa si no hay tours dinámicos.</span></div>

                <div class="tut_step">
                    <div class="tut_num">1</div>
                    <div class="tut_step_body">
                        <strong>Crear o editar un tour → Pestaña "Gestionar Tours"</strong>
                        <p>Haz clic en <strong>+ Añadir tour</strong>. Rellena: emoji, nombre, descripción, duración y precio por persona. Marca "Activo" para que aparezca en la web.</p>
                        <p>El <strong>nombre del tour</strong> es el que verá el cliente y el que aparece en las reservas. No lo cambies si ya hay reservas con ese nombre.</p>
                    </div>
                </div>
                <div class="tut_step">
                    <div class="tut_num">2</div>
                    <div class="tut_step_body">
                        <strong>Cambiar el precio de un tour</strong>
                        <p>En <em>Gestionar Tours</em>, edita el campo <em>Precio</em> del tour y guarda. El precio se multiplica automáticamente por el número de personas al reservar.</p>
                    </div>
                </div>
                <div class="tut_step">
                    <div class="tut_num">3</div>
                    <div class="tut_step_body">
                        <strong>Desactivar un tour temporalmente</strong>
                        <p>Desmarca la casilla <em>Activo</em> en el tour y guarda. El tour desaparecerá del formulario de reserva en la web inmediatamente. No borra reservas existentes.</p>
                    </div>
                </div>
                <div class="tut_step">
                    <div class="tut_num">4</div>
                    <div class="tut_step_body">
                        <strong>Eliminar un tour</strong>
                        <p>Usa el botón 🗑️ del tour en <em>Gestionar Tours</em>. Las reservas antiguas con ese tour seguirán en la base de datos.</p>
                    </div>
                </div>
                <div class="tut_ok"><span>✅</span><span>Después de guardar, abre la web en otra pestaña y comprueba que el tour aparece o desaparece en el formulario.</span></div>
            </div>
        </div>

        <!-- ── HORARIOS ── -->
        <div class="tut_panel" id="tut_horarios">
            <div class="tut_section">
                <h3><span class="tut_icon">📅</span> Ver y gestionar horarios</h3>
                <p>El sistema no limita automáticamente las horas disponibles: el cliente elige la hora libremente en el formulario. El control de disponibilidad lo haces tú manualmente.</p>

                <div class="tut_step">
                    <div class="tut_num">1</div>
                    <div class="tut_step_body">
                        <strong>Ver las reservas del día</strong>
                        <p>Desde la pantalla principal (<em>Horario</em>), usa los botones <strong>← Anterior / Hoy / Siguiente →</strong> para navegar entre días. También puedes seleccionar una fecha en el selector de calendario.</p>
                    </div>
                </div>
                <div class="tut_step">
                    <div class="tut_num">2</div>
                    <div class="tut_step_body">
                        <strong>Ver la semana de un vistazo</strong>
                        <p>Haz clic en el botón <em>Semana</em> para ver todas las reservas de la semana agrupadas por día.</p>
                    </div>
                </div>
                <div class="tut_step">
                    <div class="tut_num">3</div>
                    <div class="tut_step_body">
                        <strong>Confirmar o cancelar una reserva</strong>
                        <p>En la tabla de reservas, usa los botones de acción: ✓ confirmar, ⏳ pendiente, ✕ cancelar. El estado se cambia al instante.</p>
                        <p>Las reservas pagadas online con Stripe se confirman automáticamente.</p>
                    </div>
                </div>
                <div class="tut_step">
                    <div class="tut_num">4</div>
                    <div class="tut_step_body">
                        <strong>Descargar el PDF de una reserva</strong>
                        <p>En la columna de acciones, haz clic en el icono 📄. Se abre el PDF de confirmación que el cliente recibió por email.</p>
                    </div>
                </div>
                <div class="tut_info"><span>ℹ️</span><span>Si quieres controlar los horarios disponibles (por ejemplo, bloquear las 14:00), tendrías que editar el archivo <code>reservar.html</code> y quitar esa hora del selector. Avisa a tu técnico para hacerlo.</span></div>
            </div>
        </div>

        <!-- ── RESERVAS ── -->
        <div class="tut_panel" id="tut_reservas">
            <div class="tut_section">
                <h3><span class="tut_icon">📋</span> Gestionar reservas</h3>

                <div class="tut_step">
                    <div class="tut_num">1</div>
                    <div class="tut_step_body">
                        <strong>Ver todas las reservas</strong>
                        <p>Haz clic en <em>Todas las reservas</em> en el menú. Las reservas están ordenadas de más reciente a más antigua.</p>
                    </div>
                </div>
                <div class="tut_step">
                    <div class="tut_num">2</div>
                    <div class="tut_step_body">
                        <strong>Contactar con un cliente</strong>
                        <p>En la columna <em>Contacto</em> tienes el email, teléfono y un enlace directo a WhatsApp del cliente. El enlace de WhatsApp abre una conversación con un mensaje predefinido.</p>
                    </div>
                </div>
                <div class="tut_step">
                    <div class="tut_num">3</div>
                    <div class="tut_step_body">
                        <strong>Eliminar una reserva</strong>
                        <p>Usa el botón 🗑️. Se pedirá confirmación. <strong>Esta acción es irreversible.</strong> Solo elimina reservas de prueba o erróneas.</p>
                    </div>
                </div>
                <div class="tut_step">
                    <div class="tut_num">4</div>
                    <div class="tut_step_body">
                        <strong>Las reservas con 💳 (pago online)</strong>
                        <p>El icono 💳 indica que el cliente pagó online con Stripe. El importe aparece en verde debajo. Estas reservas se confirman automáticamente.</p>
                        <p>Las reservas sin 💳 son reservas manuales o sin pago todavía.</p>
                    </div>
                </div>
                <div class="tut_step">
                    <div class="tut_num">5</div>
                    <div class="tut_step_body">
                        <strong>Necesidades especiales</strong>
                        <p>Si el cliente marcó necesidades (silla de niño, silla de ruedas, etc.) aparecen en su email de confirmación y en el PDF.</p>
                    </div>
                </div>
            </div>
        </div>

        <!-- ── TEXTOS E IMÁGENES ── -->
        <div class="tut_panel" id="tut_textos">
            <div class="tut_section">
                <h3><span class="tut_icon">✏️</span> Cambiar textos e imágenes del sitio</h3>

                <div class="tut_step">
                    <div class="tut_num">1</div>
                    <div class="tut_step_body">
                        <strong>Cambiar los títulos y textos de la web</strong>
                        <p>Ve a la pestaña <em>Textos del inicio</em>. Puedes cambiar el título principal (hero), el subtítulo, los textos de cada sección, los testimonios y los nombres del equipo. Haz clic en <strong>Guardar cambios</strong> y recarga la web.</p>
                    </div>
                </div>
                <div class="tut_step">
                    <div class="tut_num">2</div>
                    <div class="tut_step_body">
                        <strong>Cambiar las imágenes</strong>
                        <p>Ve a la pestaña <em>Imágenes</em>. Verás miniaturas de las imágenes actuales. Haz clic en <em>Cambiar</em> junto a la que quieras reemplazar y sube la nueva imagen. Las imágenes deben ser JPG o PNG.</p>
                        <p><strong>Tamaño recomendado:</strong> mínimo 1200×800 px para las imágenes grandes del hero.</p>
                    </div>
                </div>
                <div class="tut_step">
                    <div class="tut_num">3</div>
                    <div class="tut_step_body">
                        <strong>Cambiar el tamaño del logo</strong>
                        <p>En <em>Configuración</em>, hay un campo <em>Tamaño del logo</em>. El valor predeterminado es 120 px. Auméntalo o disminúyelo según necesites.</p>
                    </div>
                </div>
                <div class="tut_warn"><span>⚠️</span><span>No subas imágenes de más de 2MB. Las imágenes muy pesadas ralentizan el sitio y pueden no subirse correctamente.</span></div>
            </div>
        </div>

        <!-- ── CONFIGURACIÓN ── -->
        <div class="tut_panel" id="tut_config">
            <div class="tut_section">
                <h3><span class="tut_icon">⚙️</span> Configuración del sitio</h3>
                <p>En la pestaña <em>Configuración</em> puedes cambiar los datos de contacto que aparecen en la web.</p>

                <div class="tut_step">
                    <div class="tut_num">1</div>
                    <div class="tut_step_body">
                        <strong>Cambiar el número de WhatsApp del botón flotante</strong>
                        <p>Escribe el número en formato internacional sin espacios ni símbolos: <strong>34612345678</strong> (34 = prefijo España).</p>
                    </div>
                </div>
                <div class="tut_step">
                    <div class="tut_num">2</div>
                    <div class="tut_step_body">
                        <strong>Cambiar el enlace de Instagram</strong>
                        <p>Pega la URL completa de tu perfil de Instagram, por ejemplo: <code>https://www.instagram.com/tuktuknorris2026</code>. El icono de Instagram en el footer de todas las páginas usará este enlace.</p>
                    </div>
                </div>
                <div class="tut_step">
                    <div class="tut_num">3</div>
                    <div class="tut_step_body">
                        <strong>Cambiar el punto de encuentro o teléfono</strong>
                        <p>Edita los campos <em>Punto de encuentro</em> y <em>Teléfono</em> y guarda. Los cambios se reflejan en la web inmediatamente.</p>
                    </div>
                </div>
                <div class="tut_step">
                    <div class="tut_num">4</div>
                    <div class="tut_step_body">
                        <strong>Cambiar la contraseña del panel admin</strong>
                        <p>La contraseña se cambia editando el archivo <code>reservas/config.php</code> en el servidor (a través del Administrador de Archivos de Plesk). Busca la línea <code>ADMIN_PASS</code> y cambia el valor.</p>
                    </div>
                </div>
            </div>
        </div>

        <!-- ── APIS ── -->
        <div class="tut_panel" id="tut_apis">
            <div class="tut_section">
                <h3><span class="tut_icon">🔐</span> APIs — ¿Cuándo y cómo tocar esta sección?</h3>

                <div class="tut_warn"><span>⚠️</span><strong>Regla de oro: solo entra en la pestaña "APIs y Pagos" si Stripe, Resend o Evolution te ha dado una clave nueva.</strong> Si entras y guardas sin poner todos los datos correctos, los pagos y los emails dejarán de funcionar.</div>

                <div class="tut_step">
                    <div class="tut_num">🏦</div>
                    <div class="tut_step_body">
                        <strong>Stripe — ¿Cuándo actualizo las claves?</strong>
                        <p>Cuando cambiéis del modo <em>test</em> al modo <em>live</em> (claves que empiezan por <code>pk_live_</code> / <code>sk_live_</code>). También si regeneráis las claves en el panel de Stripe por seguridad.</p>
                        <p>Tras cambiar las claves de Stripe, haz una reserva de prueba para verificar que el pago funciona.</p>
                    </div>
                </div>
                <div class="tut_step">
                    <div class="tut_num">✉️</div>
                    <div class="tut_step_body">
                        <strong>Resend — ¿Cuándo actualizo la API key?</strong>
                        <p>Solo si la clave de Resend caduca o la revocáis. Las claves de Resend no caducan a no ser que las borréis manualmente.</p>
                        <p>También actualiza el <em>Email del admin</em> si quieres recibir las copias en otra dirección.</p>
                    </div>
                </div>
                <div class="tut_step">
                    <div class="tut_num">📱</div>
                    <div class="tut_step_body">
                        <strong>Evolution (WhatsApp) — ¿Cuándo actualizo?</strong>
                        <p>Si cambias de servidor Evolution, si regeneras la API key o si cambias el número de WhatsApp del admin.</p>
                    </div>
                </div>
                <div class="tut_ok"><span>✅</span><span>Si algo deja de funcionar después de tocar las APIs, comprueba que copiaste la clave completa y sin espacios al principio ni al final.</span></div>
            </div>
        </div>
    </div>

    <script>
    function showTut(id) {
        document.querySelectorAll('.tut_panel').forEach(function(p){ p.classList.remove('active'); });
        document.querySelectorAll('.tut_tab').forEach(function(b){ b.classList.remove('active'); });
        document.getElementById('tut_'+id).classList.add('active');
        event.currentTarget.classList.add('active');
    }
    </script>

    <?php elseif ($view_mode !== 'precios' && $view_mode !== 'imagenes'): ?>
    <!-- Tabla -->
    <div class="table_card">
        <div class="table_header">
            <h4>
                <?php if ($view_mode === 'dia'): ?><i class="fa fa-calendar-o"></i> Reservas del día
                <?php elseif ($view_mode === 'semana'): ?><i class="fa fa-th"></i> Reservas de la semana
                <?php else: ?><i class="fa fa-list"></i> Todas las reservas
                <?php endif; ?>
            </h4>
            <span class="count_badge"><?= count($filtered) ?> reserva<?= count($filtered) !== 1 ? 's' : '' ?></span>
        </div>

        <?php if (empty($filtered)): ?>
            <div class="empty_state"><i class="fa fa-calendar-times-o"></i><p>No hay reservas para este período</p></div>
        <?php else: ?>
        <table>
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Fecha / Hora</th>
                    <th>Cliente</th>
                    <th>Tour</th>
                    <th style="text-align:center">Pers.</th>
                    <th style="text-align:center">Pago</th>
                    <th>Contacto</th>
                    <th>Estado</th>
                    <th>Acciones</th>
                </tr>
            </thead>
            <tbody>
            <?php
            $section_date = null;
            foreach ($filtered as $r):
                if ($view_mode !== 'dia' && $r['fecha'] !== $section_date):
                    $section_date = $r['fecha'];
            ?>
            <tr>
                <td colspan="9" class="section_date">
                    📅 <?= date('l, j \d\e F \d\e Y', strtotime($r['fecha'])) ?>
                </td>
            </tr>
            <?php endif; ?>
            <tr>
                <td><code style="font-size:11px;color:#aaa"><?= htmlspecialchars($r['id']) ?></code></td>
                <td>
                    <strong><?= date('d/m/Y', strtotime($r['fecha'])) ?></strong><br>
                    <span style="color:#f0a500;font-weight:700;font-size:16px"><?= substr($r['hora'], 0, 5) ?></span>
                </td>
                <td>
                    <strong><?= htmlspecialchars($r['nombre']) ?></strong>
                    <?php if ($r['idioma']): ?><br><span style="color:#888;font-size:12px"><?= htmlspecialchars($r['idioma']) ?></span><?php endif; ?>
                </td>
                <td><span class="tour_pill"><?= htmlspecialchars($r['tipo_tour']) ?></span></td>
                <td style="text-align:center">
                    <strong style="font-size:18px"><?= (int)$r['personas'] ?></strong>
                </td>
                <td style="text-align:center">
                    <?php if (!empty($r['pagado'])): ?>
                        <span title="Pagado online" style="font-size:18px;">💳</span><br>
                        <span style="color:#28a745;font-size:11px;font-weight:700;"><?= !empty($r['monto']) ? number_format((float)$r['monto'],2,',','.').' €' : '' ?></span>
                    <?php elseif (!empty($r['monto']) && $r['monto'] > 0): ?>
                        <span title="Pendiente de pago" style="font-size:16px;">⏳</span><br>
                        <span style="color:#f0a500;font-size:11px;font-weight:700;"><?= number_format((float)$r['monto'],2,',','.').' €' ?></span>
                    <?php else: ?>
                        <span style="color:#ccc;font-size:12px;">—</span>
                    <?php endif; ?>
                </td>
                <td>
                    <a href="mailto:<?= htmlspecialchars($r['email']) ?>" style="color:#007bff;font-size:13px;display:block">
                        <i class="fa fa-envelope"></i> <?= htmlspecialchars($r['email']) ?>
                    </a>
                    <a href="tel:<?= htmlspecialchars($r['telefono']) ?>" style="color:#28a745;font-size:13px;display:block">
                        <i class="fa fa-phone"></i> <?= htmlspecialchars($r['telefono']) ?>
                    </a>
                    <?php
                    $wa_num = preg_replace('/[^0-9]/', '', $r['telefono']);
                    $wa_msg = rawurlencode('Hola ' . $r['nombre'] . ', te escribimos desde TukTuk Norris sobre tu reserva ' . $r['id'] . ' del ' . date('d/m/Y', strtotime($r['fecha'])) . '.');
                    ?>
                    <a href="https://wa.me/<?= $wa_num ?>?text=<?= $wa_msg ?>" target="_blank" rel="noopener"
                        style="color:#25d366;font-size:13px;display:block;margin-top:2px;">
                        <i class="fa fa-whatsapp"></i> WhatsApp
                    </a>
                    <?php if (!empty($r['mensaje'])): ?>
                        <span style="color:#aaa;font-size:11px" title="<?= htmlspecialchars($r['mensaje']) ?>">
                            💬 <?= mb_strimwidth(htmlspecialchars($r['mensaje']), 0, 35, '...') ?>
                        </span>
                    <?php endif; ?>
                </td>
                <td>
                    <span class="badge_status badge_<?= $r['estado'] ?>">
                        <?= $status_labels[$r['estado']] ?>
                    </span>
                    <br><small style="color:#ccc;font-size:10px">
                        <?= date('d/m H:i', strtotime($r['created_at'])) ?>
                    </small>
                </td>
                <td>
                    <?php
                    $qs = http_build_query(array_filter(['vista' => $_GET['vista'] ?? null, 'fecha' => $_GET['fecha'] ?? null]));
                    $back = 'admin.php' . ($qs ? '?' . $qs : '');
                    ?>
                    <form method="POST" action="<?= $back ?>" style="display:inline">
                        <input type="hidden" name="res_id" value="<?= $r['id'] ?>">
                        <input type="hidden" name="change_status" value="1">
                        <?php if ($r['estado'] !== 'confirmada'): ?>
                            <button type="submit" name="new_status" value="confirmada" class="action_btn btn_confirm" title="Confirmar"><i class="fa fa-check"></i></button>
                        <?php endif; ?>
                        <?php if ($r['estado'] !== 'pendiente'): ?>
                            <button type="submit" name="new_status" value="pendiente" class="action_btn btn_pending" title="Pendiente"><i class="fa fa-clock-o"></i></button>
                        <?php endif; ?>
                        <?php if ($r['estado'] !== 'cancelada'): ?>
                            <button type="submit" name="new_status" value="cancelada" class="action_btn btn_cancel" title="Cancelar"><i class="fa fa-times"></i></button>
                        <?php endif; ?>
                    </form>
                    <a href="descargar_pdf.php?res_id=<?= urlencode($r['id']) ?>" target="_blank"
                        class="action_btn" title="Descargar PDF"
                        style="background:#e8f4fd;border:1.5px solid #bee3f8;color:#2b6cb0;display:inline-flex;align-items:center;justify-content:center;width:32px;height:32px;border-radius:6px;text-decoration:none;">
                        <i class="fa fa-file-pdf-o"></i>
                    </a>
                    <form method="post" action="admin.php<?= $qs ? '?'.$qs : '' ?>" style="display:inline" onsubmit="return confirm('¿Eliminar esta reserva definitivamente?')">
                        <input type="hidden" name="delete_id" value="<?= htmlspecialchars($r['id'], ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                        <button type="submit" class="action_btn btn_delete" title="Eliminar"><i class="fa fa-trash"></i></button>
                    </form>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
    <?php endif; // end elseif ($view_mode !== 'precios') ?>
</div>

<?php endif; ?>
<script>
function toggleSidebar(){
    document.getElementById('admin_sidebar').classList.toggle('open');
    document.getElementById('sidebar_overlay').classList.toggle('open');
}
function closeSidebar(){
    document.getElementById('admin_sidebar').classList.remove('open');
    document.getElementById('sidebar_overlay').classList.remove('open');
}
// Close sidebar when a nav link is tapped on mobile
document.querySelectorAll('#admin_sidebar nav a').forEach(function(a){
    a.addEventListener('click', function(){ if(window.innerWidth <= 900) closeSidebar(); });
});
</script>
</body>
</html>
