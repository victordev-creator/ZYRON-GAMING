<?php
declare(strict_types=1);
/* Localiza la carpeta private/ (hermana de public_html) y carga el arranque común. */
$vyPrivate = getenv('ZYRON_PRIVATE') ?: dirname(__DIR__, 2) . '/private';
if (!is_file($vyPrivate . '/src/bootstrap.php')) {
    error_log('[ZYRON] No encuentro la carpeta private en ' . $vyPrivate);
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo '{"ok":false,"message":"Servicio no disponible."}';
    exit;
}
require $vyPrivate . '/src/bootstrap.php';
