<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';

$in      = vy_api_post();
$generic = ['ok' => false, 'message' => 'Usuario o contraseña incorrectos.'];
$id      = mb_strtolower(trim((string)($in['id'] ?? '')));
$pw      = (string)($in['password'] ?? '');
if ($id === '' || strlen($id) > 190 || $pw === '' || strlen($pw) > 1024) vy_json($generic, 401);

try {
    $pdo   = vy_db();
    $ident = hash('sha256', 'login:' . $id);

    if (vy_blocked($pdo, $ident, 5, 40)) {
        vy_json(['ok' => false, 'message' => 'Demasiados intentos. Espera 15 minutos e inténtalo de nuevo.'], 429);
    }

    $st = $pdo->prepare('SELECT id, username, nick, password_hash, role, banned FROM users WHERE username = ? OR email = ? LIMIT 1');
    $st->execute([$id, $id]);
    $u = $st->fetch();

    $valid = password_verify($pw, $u['password_hash'] ?? VY_DUMMY_HASH) && $u;
    if (!$valid) { vy_record_fail($pdo, $ident); vy_json($generic, 401); }

    if ((int)$u['banned'] === 1) {
        vy_json(['ok' => false, 'message' => 'Tu cuenta está suspendida. Escríbenos a soporte.'], 403);
    }

    $uid  = (int)$u['id'];
    $role = (string)$u['role'];

    vy_session_destroy($pdo, false);   // evita reutilizar una sesión anterior
    $pdo->prepare('DELETE FROM login_attempts WHERE identifier_hash = ? AND success = 0')->execute([$ident]);
    if (vy_needs_rehash((string)$u['password_hash'])) {
        $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([vy_hash($pw), $uid]);
    }
    $pdo->prepare('UPDATE users SET last_login_at = UTC_TIMESTAMP(), last_login_ip = UNHEX(?), failed_logins = 0 WHERE id = ?')
        ->execute([vy_ip_hex(), $uid]);
    vy_session_create($pdo, $uid, $role);
    if ($role !== 'player') vy_audit($pdo, $uid, (string)$u['username'], $role, 'Inició sesión', 'users', (string)$uid);

    vy_json([
        'ok'       => true,
        'user'     => ['nick' => $u['nick'], 'user' => $u['username'], 'role' => $role],
        'redirect' => $role === 'admin' ? 'panel/admin.html' : ($role === 'staff' ? 'panel/staff.html' : null),
    ]);
} catch (PDOException $e) {
    error_log('[ZYRON-login] ' . $e->getMessage());
    vy_json(['ok' => false, 'message' => 'Servicio no disponible. Inténtalo más tarde.'], 500);
}
