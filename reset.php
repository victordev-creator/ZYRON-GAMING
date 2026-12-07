<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';

$in    = vy_api_post();
$token = (string)($in['token'] ?? '');
$pw    = (string)($in['password'] ?? '');
$bad   = fn(string $m, int $c = 422) => vy_json(['ok' => false, 'message' => $m], $c);
$invalid = 'El enlace no es válido o ya caducó. Pide uno nuevo desde «Olvidé mi contraseña».';

if (!preg_match('/^[a-f0-9]{64}$/', $token)) $bad($invalid);
if ($p = vy_password_problem($pw)) $bad($p);

try {
    $pdo   = vy_db();
    $ident = hash('sha256', 'reset:' . (vy_ip_hex() ?? 'x'));
    if (vy_blocked($pdo, $ident, 10, null, 60)) $bad('Demasiados intentos. Espera un rato.', 429);

    $pdo->beginTransaction();
    $st = $pdo->prepare("SELECT t.id, t.user_id, u.username, u.role FROM auth_tokens t JOIN users u ON u.id = t.user_id
                          WHERE t.token_hash = ? AND t.purpose = 'reset' AND t.used_at IS NULL AND t.expires_at > UTC_TIMESTAMP() AND u.banned = 0
                          LIMIT 1 FOR UPDATE");
    $st->execute([hash('sha256', $token)]);
    $row = $st->fetch();
    if (!$row) { $pdo->rollBack(); vy_record_fail($pdo, $ident); $bad($invalid, 400); }

    $uid = (int)$row['user_id'];
    $pdo->prepare('UPDATE users SET password_hash = ?, failed_logins = 0, locked_until = NULL WHERE id = ?')->execute([vy_hash($pw), $uid]);
    $pdo->prepare('UPDATE auth_tokens SET used_at = UTC_TIMESTAMP() WHERE id = ?')->execute([(int)$row['id']]);
    $pdo->prepare('DELETE FROM sessions WHERE user_id = ?')->execute([$uid]);      // cierra todas las sesiones abiertas
    vy_audit($pdo, $uid, (string)$row['username'], (string)$row['role'], 'Restableció su contraseña', 'users', (string)$uid);
    $pdo->commit();
    vy_json(['ok' => true]);
} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('[ZYRON-reset] ' . $e->getMessage());
    vy_json(['ok' => false, 'message' => 'Servicio no disponible. Inténtalo más tarde.'], 500);
}
