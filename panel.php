<?php
declare(strict_types=1);
/* Puerta de los paneles: /panel/admin.html y /panel/staff.html llegan aquí (ver ../.htaccess).
   Solo entrega la página si hay una sesión del servidor con el rol correcto. */
require __DIR__ . '/_init.php';

$which = $_GET['p'] ?? '';
if (!in_array($which, ['admin', 'staff'], true)) { http_response_code(404); exit; }

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

try { $u = vy_session_user(vy_db()); }
catch (PDOException $e) { error_log('[ZYRON-panel] ' . $e->getMessage()); http_response_code(503); echo 'Servicio no disponible.'; exit; }

if (!$u) { header('Location: ../pages/login.html#entrar', true, 302); exit; }

$allowed = $which === 'admin' ? ($u['role'] === 'admin') : in_array($u['role'], ['staff', 'admin'], true);
if (!$allowed) { http_response_code(403); header('Content-Type: text/plain; charset=utf-8'); echo 'No tienes permiso para entrar aquí.'; exit; }

$file = VY_PRIVATE . '/panel/' . $which . '.html';
$html = is_file($file) ? file_get_contents($file) : false;
if ($html === false) { http_response_code(500); echo 'Panel no disponible.'; exit; }

/* El panel guarda su sesión en la pestaña: se la entregamos ya verificada por el servidor */
$session = json_encode(['role' => $u['role'], 'user' => $u['username'], 'name' => $u['nick']],
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
$inject  = '<script>try{sessionStorage.setItem("vy-panel-session",' . $session . ')}catch(e){}</script>';
$html    = str_replace('<main id="app"></main>', '<main id="app"></main>' . $inject, $html, $n);
if ($n !== 1) { http_response_code(500); echo 'Panel no disponible.'; exit; }

header('Content-Type: text/html; charset=utf-8');
echo $html;
