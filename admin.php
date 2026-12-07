<?php
declare(strict_types=1);
/* Panel de administrador (solo rol admin). Cada cambio queda en el historial.
   GET ?r=overview                 → cifras, pendientes y últimos movimientos
   GET ?r=users[&q=&role=&page=]   → usuarios (30 por página)
   GET ?r=user&id=ID               → ficha completa de una persona
   GET ?r=squads[&q=]              → todas las escuadras con logo y capitán
   GET ?r=squad&id=ID              → una escuadra con miembros e inscripciones
   POST reset_password {id, password?}  → cambia la contraseña (si no pones una, crea una temporal)
   POST set_role {id, role: player|staff} · ban {id, reason} · unban {id} · edit_user {id, ...}
   POST squad_verify {id, verified} · squad_rename {id, name} · squad_delete {id} */
require __DIR__ . '/_init.php';

try {
    $pdo = vy_db();
    $me  = vy_need_user($pdo, ['admin']);
    $bad = fn(string $m, int $c = 422) => vy_json(['ok' => false, 'message' => $m], $c);
    $log = fn(string $a, ?string $e = null, ?string $id = null) => vy_audit($pdo, $me['id'], $me['nick'], $me['role'], $a, $e, $id);

    /* ---------------------------- LECTURA ---------------------------- */
    if (vy_method() === 'GET') {
        header('Cache-Control: no-store');
        $r = (string)($_GET['r'] ?? 'overview');
        $one = fn(string $sql, array $a = []) => (int)(function () use ($pdo, $sql, $a) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchColumn(); })();

        if ($r === 'overview') {
            $live = "r.cancelled = 0 AND r.rejected = 0";
            $recent = $pdo->query('SELECT id, actor_name, actor_role, action, created_at FROM audit_log ORDER BY id DESC LIMIT 8')->fetchAll();
            vy_json(['ok' => true,
                'users' => $one("SELECT COUNT(*) FROM users WHERE role = 'player'"),
                'staff' => $one("SELECT COUNT(*) FROM users WHERE role = 'staff'"),
                'banned' => $one('SELECT COUNT(*) FROM users WHERE banned = 1'),
                'new7' => $one("SELECT COUNT(*) FROM users WHERE created_at > UTC_TIMESTAMP() - INTERVAL 7 DAY"),
                'squads' => $one('SELECT COUNT(*) FROM squads'),
                'logosPending' => $one('SELECT COUNT(*) FROM squads WHERE logo_verified = 0 AND logo_data IS NOT NULL'),
                'tournamentsOpen' => $one("SELECT COUNT(*) FROM tournaments WHERE status IN ('open','live')"),
                'toValidate' => $one("SELECT COUNT(*) FROM registrations r WHERE $live AND r.paid = 0 AND r.waitlist_pos IS NULL"),
                'toConfirm' => $one("SELECT COUNT(*) FROM registrations r WHERE $live AND r.paid = 1 AND r.confirmed = 0 AND r.waitlist_pos IS NULL"),
                'confirmed' => $one("SELECT COUNT(*) FROM registrations r WHERE $live AND r.confirmed = 1"),
                'waitlist' => $one("SELECT COUNT(*) FROM registrations r WHERE $live AND r.waitlist_pos IS NOT NULL"),
                'oldestHours' => $one("SELECT COALESCE(TIMESTAMPDIFF(HOUR, MIN(r.created_at), UTC_TIMESTAMP()), 0) FROM registrations r WHERE $live AND r.confirmed = 0 AND r.waitlist_pos IS NULL"),
                'actions24' => $one("SELECT COUNT(*) FROM audit_log WHERE actor_role = 'staff' AND action <> 'Inició sesión' AND created_at > UTC_TIMESTAMP() - INTERVAL 24 HOUR"),
                'idleStaff' => $one("SELECT COUNT(*) FROM users u WHERE u.role = 'staff' AND NOT EXISTS (SELECT 1 FROM audit_log a WHERE a.user_id = u.id AND a.action <> 'Inició sesión' AND a.created_at > UTC_TIMESTAMP() - INTERVAL 7 DAY)"),
                'recent' => array_map(fn($x) => ['id' => (int)$x['id'], 'who' => $x['actor_name'], 'role' => $x['actor_role'], 'action' => $x['action'], 'at' => vy_iso($x['created_at'])], $recent)]);
        }

        if ($r === 'users') {
            $q = vy_str($_GET['q'] ?? '', 40); $role = (string)($_GET['role'] ?? ''); $page = max(0, (int)($_GET['page'] ?? 0));
            $where = []; $args = [];
            if ($q !== '') { $like = '%' . addcslashes($q, '%_\\') . '%'; $where[] = '(u.username LIKE ? OR u.nick LIKE ? OR u.email LIKE ? OR u.phone LIKE ? OR u.game_uid LIKE ?)'; array_push($args, $like, $like, $like, $like, $like); }
            if (in_array($role, ['player', 'staff', 'admin'], true)) { $where[] = 'u.role = ?'; $args[] = $role; }
            elseif ($role === 'banned') $where[] = 'u.banned = 1';
            $sql = 'SELECT u.id, u.username, u.nick, u.email, u.phone, u.role, u.banned, u.main_game_id, u.game_uid, u.created_at, u.last_login_at,
                      (SELECT COUNT(*) FROM squad_members m WHERE m.user_id = u.id AND m.status = \'active\') AS squads
                    FROM users u' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY u.id DESC LIMIT 31 OFFSET ' . ($page * 30);
            $st = $pdo->prepare($sql); $st->execute($args); $rows = $st->fetchAll();
            $more = count($rows) > 30; $rows = array_slice($rows, 0, 30);
            vy_json(['ok' => true, 'more' => $more, 'users' => array_map(fn($u) => [
                'id' => (int)$u['id'], 'user' => $u['username'], 'nick' => $u['nick'], 'email' => $u['email'], 'phone' => $u['phone'], 'role' => $u['role'], 'banned' => (bool)$u['banned'],
                'game' => $u['main_game_id'], 'uid' => $u['game_uid'], 'squads' => (int)$u['squads'], 'created' => vy_iso($u['created_at']), 'lastLogin' => vy_iso($u['last_login_at'])], $rows)]);
        }

        if ($r === 'user') {
            $id = (int)($_GET['id'] ?? 0);
            $st = $pdo->prepare('SELECT * FROM users WHERE id = ?'); $st->execute([$id]); $u = $st->fetch();
            if (!$u) $bad('Esa persona no existe.', 404);
            $sq = $pdo->prepare("SELECT s.id, s.name, s.game_id, s.logo_data, s.captain_user_id, m.is_sub FROM squad_members m JOIN squads s ON s.id = m.squad_id WHERE m.user_id = ? AND m.status = 'active' ORDER BY s.name");
            $sq->execute([$id]);
            $rg = $pdo->prepare("SELECT r.id, r.squad_name, r.paid, r.confirmed, r.rejected, r.cancelled, r.waitlist_pos, t.title FROM registrations r JOIN tournaments t ON t.id = r.tournament_id
                                 WHERE r.user_id = ? OR EXISTS (SELECT 1 FROM registration_players p WHERE p.registration_id = r.id AND p.user_id = ?) ORDER BY r.created_at DESC LIMIT 30");
            $rg->execute([$id, $id]);
            $au = $pdo->prepare('SELECT action, created_at FROM audit_log WHERE user_id = ? ORDER BY id DESC LIMIT 15'); $au->execute([$id]);
            vy_json(['ok' => true, 'user' => [
                'id' => (int)$u['id'], 'user' => $u['username'], 'nick' => $u['nick'], 'email' => $u['email'], 'name' => $u['full_name'], 'phone' => $u['phone'], 'birth' => $u['birth_date'],
                'game' => $u['main_game_id'], 'uid' => $u['game_uid'], 'role' => $u['role'], 'banned' => (bool)$u['banned'], 'banReason' => $u['ban_reason'],
                'created' => vy_iso($u['created_at']), 'lastLogin' => vy_iso($u['last_login_at'])],
                'squads' => array_map(fn($s) => ['id' => (int)$s['id'], 'name' => $s['name'], 'game' => $s['game_id'], 'logo' => $s['logo_data'] ?? '', 'captain' => (int)$s['captain_user_id'] === $id, 'sub' => (bool)$s['is_sub']], $sq->fetchAll()),
                'regs' => array_map(fn($x) => ['id' => (int)$x['id'], 'tournament' => $x['title'], 'squad' => $x['squad_name'],
                    'status' => $x['cancelled'] ? 'Cancelada' : ($x['rejected'] ? 'Rechazada' : ($x['waitlist_pos'] !== null ? 'Lista de espera' : ($x['confirmed'] ? 'Confirmada' : ($x['paid'] ? 'Pagada · por confirmar' : 'Sin pagar'))))], $rg->fetchAll()),
                'log' => array_map(fn($x) => ['action' => $x['action'], 'at' => vy_iso($x['created_at'])], $au->fetchAll())]);
        }

        if ($r === 'squads') {
            $q = vy_str($_GET['q'] ?? '', 40); $where = ''; $args = [];
            if ($q !== '') { $like = '%' . addcslashes($q, '%_\\') . '%'; $where = ' WHERE s.name LIKE ? OR cu.username LIKE ? OR cu.nick LIKE ?'; $args = [$like, $like, $like]; }
            $st = $pdo->prepare("SELECT s.id, s.name, s.game_id, s.logo_data, s.logo_verified, s.created_at, cu.username AS cap_user, cu.nick AS cap_nick,
                    (SELECT COUNT(*) FROM squad_members m WHERE m.squad_id = s.id AND m.status = 'active') AS members,
                    (SELECT COUNT(*) FROM registrations r WHERE r.squad_id = s.id AND r.cancelled = 0 AND r.rejected = 0) AS regs
                FROM squads s JOIN users cu ON cu.id = s.captain_user_id $where ORDER BY s.logo_verified, s.created_at DESC LIMIT 300");
            $st->execute($args);
            vy_json(['ok' => true, 'squads' => array_map(fn($s) => ['id' => (int)$s['id'], 'name' => $s['name'], 'game' => $s['game_id'], 'logo' => $s['logo_data'] ?? '', 'verified' => (bool)$s['logo_verified'],
                'captain' => ['user' => $s['cap_user'], 'nick' => $s['cap_nick']], 'members' => (int)$s['members'], 'regs' => (int)$s['regs'], 'created' => vy_iso($s['created_at'])], $st->fetchAll())]);
        }

        if ($r === 'squad') {
            $id = (int)($_GET['id'] ?? 0);
            $st = $pdo->prepare('SELECT s.*, cu.username AS cap_user, cu.nick AS cap_nick FROM squads s JOIN users cu ON cu.id = s.captain_user_id WHERE s.id = ?'); $st->execute([$id]); $s = $st->fetch();
            if (!$s) $bad('Esa escuadra no existe.', 404);
            $m = $pdo->prepare("SELECT m.user_id, m.nick, m.game_uid, m.is_sub, m.status, u.username FROM squad_members m LEFT JOIN users u ON u.id = m.user_id WHERE m.squad_id = ? ORDER BY m.status = 'active' DESC, m.is_sub, m.id"); $m->execute([$id]);
            $rg = $pdo->prepare('SELECT r.id, r.paid, r.confirmed, r.rejected, r.cancelled, r.waitlist_pos, t.title FROM registrations r JOIN tournaments t ON t.id = r.tournament_id WHERE r.squad_id = ? ORDER BY r.created_at DESC'); $rg->execute([$id]);
            vy_json(['ok' => true, 'squad' => ['id' => (int)$s['id'], 'name' => $s['name'], 'game' => $s['game_id'], 'logo' => $s['logo_data'] ?? '', 'verified' => (bool)$s['logo_verified'], 'created' => vy_iso($s['created_at']),
                'captain' => ['user' => $s['cap_user'], 'nick' => $s['cap_nick']],
                'members' => array_map(fn($x) => ['userId' => $x['user_id'] !== null ? (int)$x['user_id'] : null, 'user' => $x['username'], 'nick' => $x['nick'], 'uid' => $x['game_uid'], 'sub' => (bool)$x['is_sub'], 'status' => $x['status']], $m->fetchAll()),
                'regs' => array_map(fn($x) => ['id' => (int)$x['id'], 'tournament' => $x['title'],
                    'status' => $x['cancelled'] ? 'Cancelada' : ($x['rejected'] ? 'Rechazada' : ($x['waitlist_pos'] !== null ? 'Lista de espera' : ($x['confirmed'] ? 'Confirmada' : ($x['paid'] ? 'Pagada · por confirmar' : 'Sin pagar'))))], $rg->fetchAll())]]);
        }
        $bad('Consulta no válida.');
    }

    /* ---------------------------- ESCRITURA ---------------------------- */
    $in  = vy_api_post();
    $act = (string)($in['action'] ?? '');
    $id  = (int)($in['id'] ?? 0);

    if (in_array($act, ['reset_password', 'set_role', 'ban', 'unban', 'edit_user'], true)) {
        $st = $pdo->prepare('SELECT id, username, nick, role FROM users WHERE id = ?'); $st->execute([$id]); $t = $st->fetch();
        if (!$t) $bad('Esa persona no existe.', 404);
        $isAdmin = $t['role'] === 'admin';
        $who = '@' . $t['username'];

        if ($act === 'reset_password') {
            if ($isAdmin && (int)$t['id'] !== (int)$me['id']) $bad('No se puede cambiar la contraseña de otro administrador.', 403);
            $pw = (string)($in['password'] ?? ''); $temp = false;
            if ($pw === '') { $pw = substr(strtr(base64_encode(random_bytes(9)), '+/=', 'xyz'), 0, 10) . '7'; $temp = true; }
            $p = vy_password_problem($pw, $t['username']); if ($p !== '') $bad($p);
            $pdo->prepare('UPDATE users SET password_hash = ?, failed_logins = 0, locked_until = NULL WHERE id = ?')->execute([vy_hash($pw), $id]);
            $pdo->prepare('DELETE FROM sessions WHERE user_id = ?')->execute([$id]);       // cierra sus sesiones abiertas
            $pdo->prepare('DELETE FROM auth_tokens WHERE user_id = ?')->execute([$id]);    // y anula enlaces de recuperación viejos
            $log("Cambió la contraseña de $who", 'users', (string)$id);
            vy_json(['ok' => true, 'temp' => $temp, 'password' => $pw, 'message' => 'Contraseña cambiada. Entrégasela a la persona por un medio privado (WhatsApp) y pídele que la cambie al entrar.']);
        }
        if ($isAdmin) $bad('No se puede modificar al administrador.', 403);

        if ($act === 'set_role') {
            $role = (string)($in['role'] ?? '');
            if (!in_array($role, ['player', 'staff'], true)) $bad('Rol no válido.');
            $pdo->prepare('UPDATE users SET role = ? WHERE id = ?')->execute([$role, $id]);
            if ($role === 'player') $pdo->prepare('DELETE FROM sessions WHERE user_id = ?')->execute([$id]);
            $log(($role === 'staff' ? 'Hizo staff a ' : 'Quitó el staff a ') . $who, 'users', (string)$id);
            vy_json(['ok' => true]);
        }
        if ($act === 'ban') {
            $reason = vy_str($in['reason'] ?? '', 255) ?: null;
            $pdo->prepare('UPDATE users SET banned = 1, ban_reason = ?, banned_at = UTC_TIMESTAMP(), banned_by = ? WHERE id = ?')->execute([$reason, $me['id'], $id]);
            $pdo->prepare('DELETE FROM sessions WHERE user_id = ?')->execute([$id]);
            $log("Bloqueó a $who" . ($reason ? " ($reason)" : ''), 'users', (string)$id);
            vy_json(['ok' => true]);
        }
        if ($act === 'unban') {
            $pdo->prepare('UPDATE users SET banned = 0, ban_reason = NULL, banned_at = NULL, banned_by = NULL WHERE id = ?')->execute([$id]);
            $log("Desbloqueó a $who", 'users', (string)$id);
            vy_json(['ok' => true]);
        }
        /* edit_user */
        $nick = vy_str($in['nick'] ?? $t['nick'], 30);
        if (mb_strlen($nick) < 2) $bad('El nick necesita al menos 2 letras.');
        $phone = vy_str($in['phone'] ?? '', 25) ?: null; $uid = vy_str($in['uid'] ?? '', 40) ?: null; $name = vy_str($in['name'] ?? '', 120) ?: null;
        try { $pdo->prepare('UPDATE users SET nick = ?, phone = ?, game_uid = ?, full_name = ? WHERE id = ?')->execute([$nick, $phone, $uid, $name, $id]); }
        catch (PDOException $e) { if ($e->getCode() === '23000') $bad('Ese nick ya lo usa otra persona.', 409); throw $e; }
        $log("Editó los datos de $who", 'users', (string)$id);
        vy_json(['ok' => true]);
    }

    if (in_array($act, ['squad_verify', 'squad_rename', 'squad_delete'], true)) {
        $st = $pdo->prepare('SELECT id, name, game_id FROM squads WHERE id = ?'); $st->execute([$id]); $s = $st->fetch();
        if (!$s) $bad('Esa escuadra no existe.', 404);
        if ($act === 'squad_verify') {
            $v = !empty($in['verified']) ? 1 : 0;
            $pdo->prepare('UPDATE squads SET logo_verified = ? WHERE id = ?')->execute([$v, $id]);
            $log(($v ? 'Verificó el logo de «' : 'Quitó la verificación del logo de «') . $s['name'] . '»', 'squads', (string)$id);
            vy_json(['ok' => true]);
        }
        if ($act === 'squad_rename') {
            $name = vy_str($in['name'] ?? '', 60);
            if (mb_strlen($name) < 3) $bad('El nombre necesita al menos 3 letras.');
            try { $pdo->prepare('UPDATE squads SET name = ? WHERE id = ?')->execute([$name, $id]); }
            catch (PDOException $e) { if ($e->getCode() === '23000') $bad('Ya existe una escuadra con ese nombre en ese juego.', 409); throw $e; }
            $log('Renombró la escuadra «' . $s['name'] . '» a «' . $name . '»', 'squads', (string)$id);
            vy_json(['ok' => true]);
        }
        $pdo->prepare("UPDATE registrations SET cancelled = 1, confirmed = 0 WHERE squad_id = ? AND cancelled = 0 AND confirmed = 0")->execute([$id]);
        $pdo->prepare('DELETE FROM squads WHERE id = ?')->execute([$id]);
        $log('Borró la escuadra «' . $s['name'] . '»', 'squads', (string)$id);
        vy_json(['ok' => true]);
    }

    $bad('Acción no válida.');
} catch (Throwable $e) { vy_fail_json($e, 'admin'); }
