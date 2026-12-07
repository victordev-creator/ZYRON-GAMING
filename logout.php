<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';
vy_api_post();
try { vy_session_destroy(vy_db()); } catch (PDOException $e) { error_log('[ZYRON-logout] ' . $e->getMessage()); vy_cookie_set('', time() - 3600); }
vy_json(['ok' => true]);
