<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';

$in = vy_api_post();
$bad = fn(string $m, int $c = 422) => vy_json(['ok' => false, 'message' => $m], $c);

$nick  = trim((string)($in['nick'] ?? ''));
$user  = trim((string)($in['user'] ?? ''));
$email = mb_strtolower(trim((string)($in['email'] ?? '')));
$birth = trim((string)($in['birth'] ?? ''));
$pw    = (string)($in['password'] ?? '');
$game  = trim((string)($in['game'] ?? ''));
$gid   = trim((string)($in['gameId'] ?? ''));

if (!preg_match('/^[\p{L}\p{N} ._\-]{2,30}$/u', $nick))         $bad('Tu nick debe tener entre 2 y 30 caracteres (letras, números, espacio, . _ -).');
if (!preg_match('/^[A-Za-z0-9_]{3,30}$/', $user))                $bad('El usuario debe tener 3 a 30 caracteres: letras, números y guion bajo.');
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) $bad('Ese correo no parece válido.');
if (!preg_match('/^[A-Za-z0-9_.\-]{4,20}$/', $gid))              $bad('Tu ID de jugador debe tener entre 4 y 20 caracteres.');
if ($p = vy_password_problem($pw, $user))                        $bad($p);

$b = DateTimeImmutable::createFromFormat('!Y-m-d', $birth, new DateTimeZone('UTC'));
$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
if (!$b || $b->format('Y-m-d') !== $birth || $b > $now || (int)$b->format('Y') < 1900) $bad('La fecha de nacimiento no es válida.');
if ($b->diff($now)->y < 15) $bad('Por ahora la comunidad es para personas de 15 años o más.');

try {
    $pdo = vy_db();

    /* Máximo 30 intentos de registro por hora desde la misma conexión */
    $ident = hash('sha256', 'signup:' . (vy_ip_hex() ?? 'x'));
    if (vy_blocked($pdo, $ident, 30, null, 60)) $bad('Demasiados registros desde esta conexión. Inténtalo más tarde.', 429);
    vy_record_fail($pdo, $ident);

    $g = $pdo->prepare('SELECT 1 FROM games WHERE id = ? AND active = 1');
    $g->execute([$game]);
    if (!$g->fetchColumn()) $bad('Elige el juego en el que compites.');

    try {
        $pdo->prepare('INSERT INTO users (username, nick, email, password_hash, role, birth_date, main_game_id, game_uid, terms_version, terms_accepted_at)
                       VALUES (?, ?, ?, ?, \'player\', ?, ?, ?, ?, UTC_TIMESTAMP())')
            ->execute([$user, $nick, $email, vy_hash($pw), $birth, $game, $gid, (string)vy_cfg('terms_version', '')]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') $bad('Ese usuario, nick o correo ya está en uso. Prueba con otros datos.', 409);
        throw $e;
    }
    vy_json(['ok' => true]);
} catch (PDOException $e) {
    error_log('[ZYRON-signup] ' . $e->getMessage());
    vy_json(['ok' => false, 'message' => 'Servicio no disponible. Inténtalo más tarde.'], 500);
}
