<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';

$in    = vy_api_post();
$email = mb_strtolower(trim((string)($in['email'] ?? '')));
$done  = ['ok' => true];                      // siempre la misma respuesta: no revela si el correo existe
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) vy_json($done);

try {
    $pdo   = vy_db();
    $ident = hash('sha256', 'recover:' . (vy_ip_hex() ?? 'x'));
    if (vy_blocked($pdo, $ident, 5, null, 60)) vy_json($done);
    vy_record_fail($pdo, $ident);

    $st = $pdo->prepare('SELECT id FROM users WHERE email = ? AND banned = 0 LIMIT 1');
    $st->execute([$email]);
    $uid = $st->fetchColumn();
    if ($uid) {
        $uid   = (int)$uid;
        $token = bin2hex(random_bytes(32));
        $pdo->prepare("UPDATE auth_tokens SET used_at = UTC_TIMESTAMP() WHERE user_id = ? AND purpose = 'reset' AND used_at IS NULL")->execute([$uid]);
        $pdo->prepare("INSERT INTO auth_tokens (user_id, purpose, token_hash, expires_at, ip) VALUES (?, 'reset', ?, ?, UNHEX(?))")
            ->execute([$uid, hash('sha256', $token), gmdate('Y-m-d H:i:s', time() + 3600), vy_ip_hex()]);
        $link = rtrim((string)vy_cfg('site_url', ''), '/') . '/pages/restablecer.html#t=' . $token;
        $ok = vy_mail($email, 'Restablece tu contraseña · ZYRON GAMING',
            "Hola,\n\nRecibimos una solicitud para restablecer tu contraseña de ZYRON GAMING.\nAbre este enlace (vale 1 hora y solo se puede usar una vez):\n\n$link\n\nSi no fuiste tú, ignora este mensaje: tu contraseña no cambiará.\n\nZYRON GAMING");
        if (!$ok) error_log('[ZYRON-recover] mail() no pudo enviar el correo');
    }
} catch (Throwable $e) {
    error_log('[ZYRON-recover] ' . $e->getMessage());
}
vy_json($done);
