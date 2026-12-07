<?php
declare(strict_types=1);
/* ¿Quién soy? La web lo usa para saber si hay sesión (jugador, staff o admin). */
require __DIR__ . '/_init.php';
try {
    $u = vy_session_user(vy_db());
    vy_json(['ok' => true, 'user' => $u ? ['id' => $u['id'], 'user' => $u['username'], 'nick' => $u['nick'], 'role' => $u['role']] : null]);
} catch (Throwable $e) { vy_fail_json($e, 'me'); }
