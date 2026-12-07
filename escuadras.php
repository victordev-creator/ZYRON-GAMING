<?php
declare(strict_types=1);
/* Escuadras.
   GET                → lista pública (nombre, juego, logo, cuántos miembros, si acepta solicitudes)
   GET ?mine=1        → mis escuadras, mis invitaciones y mis solicitudes (con sesión)
   GET ?admin=1       → todas con miembros completos (staff/admin)
   POST action        → create · invite · respond_invite · request_join · respond_request · cancel_request
                        leave · kick · settings · delete                                                   */
require __DIR__ . '/_init.php';

const MAX_SQUADS_PER_USER = 5;

function roster(PDO $pdo, string $game): array {
    $st = $pdo->prepare('SELECT roster_main, roster_subs FROM games WHERE id = ?'); $st->execute([$game]);
    $r = $st->fetch();
    return $r ? ['main' => (int)$r['roster_main'], 'subs' => (int)$r['roster_subs']] : ['main' => 4, 'subs' => 2];
}
/* Miembros que ocupan sitio: activos + invitados pendientes */
function seats(PDO $pdo, int $squad): array {
    $st = $pdo->prepare("SELECT COALESCE(SUM(status='active'),0) a, COALESCE(SUM(status='invited'),0) i, COALESCE(SUM(status IN ('active','invited') AND is_sub=0),0) m FROM squad_members WHERE squad_id = ?");
    $st->execute([$squad]); $r = $st->fetch();
    return ['active' => (int)$r['a'], 'invited' => (int)$r['i'], 'mainTaken' => (int)$r['m']];
}
/* ¿Este jugador ya está (o está invitado) en otra escuadra del mismo juego? */
function in_game_squad(PDO $pdo, int $user, string $game, int $exceptSquad = 0): bool {
    $st = $pdo->prepare("SELECT 1 FROM squad_members m JOIN squads s ON s.id = m.squad_id WHERE m.user_id = ? AND m.status = 'active' AND s.game_id = ? AND s.id <> ? LIMIT 1");
    $st->execute([$user, $game, $exceptSquad]);
    return (bool)$st->fetchColumn();
}
function squad_or_fail(PDO $pdo, int $id): array {
    $st = $pdo->prepare('SELECT * FROM squads WHERE id = ?'); $st->execute([$id]);
    $s = $st->fetch(); if (!$s) vy_json(['ok' => false, 'message' => 'Esa escuadra no existe.'], 404);
    return $s;
}
function captain_or_fail(PDO $pdo, int $id, array $u): array {
    $s = squad_or_fail($pdo, $id);
    if ((int)$s['captain_user_id'] !== $u['id']) vy_json(['ok' => false, 'message' => 'Solo el capitán puede hacer esto.'], 403);
    return $s;
}
function members_of(PDO $pdo, int $squad): array {
    $st = $pdo->prepare("SELECT m.id, m.user_id, m.nick, m.game_uid, m.is_sub, m.status, u.username FROM squad_members m LEFT JOIN users u ON u.id = m.user_id WHERE m.squad_id = ? ORDER BY m.status = 'active' DESC, m.is_sub, m.id");
    $st->execute([$squad]);
    return array_map(fn($m) => ['id' => (int)$m['id'], 'userId' => $m['user_id'] !== null ? (int)$m['user_id'] : null, 'nick' => $m['nick'], 'user' => $m['username'], 'uid' => $m['game_uid'], 'sub' => (bool)$m['is_sub'], 'status' => $m['status']], $st->fetchAll());
}
function squad_json(PDO $pdo, array $s, bool $withMembers = false): array {
    $ro = roster($pdo, $s['game_id']); $se = seats($pdo, (int)$s['id']);
    $o = ['id' => (int)$s['id'], 'name' => $s['name'], 'game' => $s['game_id'], 'logo' => $s['logo_data'] ?? '', 'open' => (bool)$s['open_to_join'],
          'members' => $se['active'], 'need' => $ro['main'], 'max' => $ro['main'] + $ro['subs'], 'complete' => $se['active'] >= $ro['main'],
          'full' => ($se['active'] + $se['invited']) >= ($ro['main'] + $ro['subs']), 'captainId' => (int)$s['captain_user_id'], 'created' => vy_iso($s['created_at'])];
    if ($withMembers) $o['list'] = members_of($pdo, (int)$s['id']);
    return $o;
}
function add_member(PDO $pdo, array $squad, array $user, string $status): void {
    $ro = roster($pdo, $squad['game_id']); $se = seats($pdo, (int)$squad['id']);
    $isSub = $se['mainTaken'] >= $ro['main'] ? 1 : 0;
    $pdo->prepare('INSERT INTO squad_members (squad_id, user_id, nick, game_uid, is_sub, status) VALUES (?,?,?,?,?,?)
                   ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), status = VALUES(status), is_sub = VALUES(is_sub), game_uid = VALUES(game_uid)')
        ->execute([(int)$squad['id'], (int)$user['id'], $user['nick'], $user['game_uid'], $isSub, $status]);
}

try {
    $pdo = vy_db();

    /* ---------------------------- LECTURA ---------------------------- */
    if (vy_method() === 'GET') {
        header('Cache-Control: no-store');

        if (!empty($_GET['admin'])) {
            vy_need_user($pdo, ['staff', 'admin']);
            $rows = $pdo->query("SELECT s.*, u.username AS cap_user, u.nick AS cap_nick FROM squads s JOIN users u ON u.id = s.captain_user_id ORDER BY s.created_at DESC LIMIT 500")->fetchAll();
            $out = [];
            foreach ($rows as $s) { $j = squad_json($pdo, $s, true); $j['captain'] = ['user' => $s['cap_user'], 'nick' => $s['cap_nick']]; $out[] = $j; }
            vy_json(['ok' => true, 'squads' => $out]);
        }

        if (!empty($_GET['mine'])) {
            $u = vy_need_user($pdo);
            $st = $pdo->prepare("SELECT DISTINCT s.* FROM squads s LEFT JOIN squad_members m ON m.squad_id = s.id AND m.user_id = ? WHERE s.captain_user_id = ? OR (m.user_id IS NOT NULL AND m.status IN ('active','invited')) ORDER BY s.created_at DESC");
            $st->execute([$u['id'], $u['id']]);
            $mine = []; $invites = [];
            foreach ($st->fetchAll() as $s) {
                $j = squad_json($pdo, $s, true);
                $j['isCaptain'] = (int)$s['captain_user_id'] === $u['id'];
                $myRow = null; foreach ($j['list'] as $m) if ($m['userId'] === $u['id']) $myRow = $m;
                if ($myRow && $myRow['status'] === 'invited') { $invites[] = ['memberId' => $myRow['id'], 'squad' => ['id' => $j['id'], 'name' => $j['name'], 'game' => $j['game'], 'logo' => $j['logo']]]; continue; }
                if ($j['isCaptain']) {
                    $q = $pdo->prepare("SELECT r.id, r.message, r.created_at, u.username, u.nick, u.game_uid FROM squad_join_requests r JOIN users u ON u.id = r.user_id WHERE r.squad_id = ? AND r.status = 'pending' ORDER BY r.id");
                    $q->execute([$j['id']]);
                    $j['requests'] = array_map(fn($r) => ['id' => (int)$r['id'], 'user' => $r['username'], 'nick' => $r['nick'], 'uid' => $r['game_uid'], 'message' => $r['message'], 'at' => vy_iso($r['created_at'])], $q->fetchAll());
                }
                $mine[] = $j;
            }
            $q = $pdo->prepare("SELECT r.id, r.status, s.id AS sid, s.name, s.game_id FROM squad_join_requests r JOIN squads s ON s.id = r.squad_id WHERE r.user_id = ? AND r.status = 'pending'");
            $q->execute([$u['id']]);
            $sent = array_map(fn($r) => ['id' => (int)$r['id'], 'squadId' => (int)$r['sid'], 'name' => $r['name'], 'game' => $r['game_id']], $q->fetchAll());
            vy_json(['ok' => true, 'squads' => $mine, 'invites' => $invites, 'sent' => $sent]);
        }

        $u = vy_session_user($pdo);
        $rows = $pdo->query('SELECT * FROM squads WHERE is_public = 1 ORDER BY created_at DESC LIMIT 300')->fetchAll();
        $reqd = []; $memberOf = [];
        if ($u) {
            $q = $pdo->prepare("SELECT squad_id FROM squad_join_requests WHERE user_id = ? AND status = 'pending'"); $q->execute([$u['id']]); $reqd = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
            $q = $pdo->prepare("SELECT squad_id FROM squad_members WHERE user_id = ? AND status IN ('active','invited')"); $q->execute([$u['id']]); $memberOf = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
        }
        $out = array_map(function ($s) use ($pdo, $u, $reqd, $memberOf) {
            $j = squad_json($pdo, $s);
            $j['mine'] = $u && ((int)$s['captain_user_id'] === $u['id'] || in_array($j['id'], $memberOf, true));
            $j['requested'] = in_array($j['id'], $reqd, true);
            return $j;
        }, $rows);
        vy_json(['ok' => true, 'squads' => $out, 'logged' => (bool)$u]);
    }

    /* ---------------------------- ESCRITURA ---------------------------- */
    $in  = vy_api_post(300000);                 // el logo (imagen pequeña) puede pesar hasta ~250 KB
    $u   = vy_need_user($pdo);
    $act = (string)($in['action'] ?? '');
    $bad = fn(string $m, int $c = 422) => vy_json(['ok' => false, 'message' => $m], $c);
    $me  = $pdo->prepare('SELECT id, username, nick, game_uid FROM users WHERE id = ?'); $me->execute([$u['id']]); $me = $me->fetch();

    if ($act === 'create') {
        $name = vy_str($in['name'] ?? '', 24); $game = vy_str($in['game'] ?? '', 20);
        if (mb_strlen($name) < 3) $bad('El nombre necesita al menos 3 letras.');
        if (!preg_match('/^[\p{L}\p{N} ._\-]+$/u', $name)) $bad('El nombre solo puede llevar letras, números, espacios, . _ -');
        $g = $pdo->prepare('SELECT 1 FROM games WHERE id = ? AND active = 1'); $g->execute([$game]); if (!$g->fetchColumn()) $bad('Elige un juego válido.');
        $c = $pdo->prepare('SELECT COUNT(*) FROM squads WHERE captain_user_id = ?'); $c->execute([$u['id']]);
        if ((int)$c->fetchColumn() >= MAX_SQUADS_PER_USER) $bad('Ya tienes ' . MAX_SQUADS_PER_USER . ' escuadras. Borra una para crear otra.');
        if (in_game_squad($pdo, $u['id'], $game)) $bad('Ya perteneces a una escuadra de ese juego. Sal de ella primero.');
        $logo = isset($in['logo']) && $in['logo'] !== '' ? vy_clean_image((string)$in['logo']) : '';
        if (!empty($in['logo']) && $logo === '') $bad('El logo debe ser PNG, JPG o WEBP y pesar poco.');
        $pdo->beginTransaction();
        try {
            $pdo->prepare('INSERT INTO squads (name, game_id, captain_user_id, logo_data) VALUES (?,?,?,?)')->execute([$name, $game, $u['id'], $logo ?: null]);
            $sid = (int)$pdo->lastInsertId();
            $pdo->prepare("INSERT INTO squad_members (squad_id, user_id, nick, game_uid, is_sub, status) VALUES (?,?,?,?,0,'active')")->execute([$sid, $u['id'], $me['nick'], $me['game_uid']]);
            $pdo->commit();
        } catch (PDOException $e) {
            $pdo->rollBack();
            if ($e->getCode() === '23000') $bad('Ya existe una escuadra con ese nombre en ese juego.', 409);
            throw $e;
        }
        vy_json(['ok' => true, 'id' => $sid]);
    }

    if ($act === 'invite') {
        $s = captain_or_fail($pdo, (int)($in['squad_id'] ?? 0), $u);
        $uname = ltrim(vy_str($in['username'] ?? '', 31), '@');
        if (!preg_match('/^[A-Za-z0-9_]{3,30}$/', $uname)) $bad('Escribe el @usuario exacto del jugador.');
        $t = $pdo->prepare('SELECT id, username, nick, game_uid, banned FROM users WHERE username = ?'); $t->execute([$uname]); $t = $t->fetch();
        if (!$t || (int)$t['banned'] === 1) $bad('No encontramos a @' . $uname . '. Pídele que se registre y te dé su usuario exacto.', 404);
        if ((int)$t['id'] === $u['id']) $bad('Tú ya eres el capitán.');
        $ex = $pdo->prepare('SELECT status FROM squad_members WHERE squad_id = ? AND user_id = ?'); $ex->execute([$s['id'], $t['id']]); $exs = $ex->fetchColumn();
        if ($exs === 'active') $bad('@' . $uname . ' ya está en tu escuadra.');
        if ($exs === 'invited') $bad('Ya invitaste a @' . $uname . '. Espera a que acepte.');
        if (in_game_squad($pdo, (int)$t['id'], $s['game_id'])) $bad('@' . $uname . ' ya está en otra escuadra de este juego.');
        $ro = roster($pdo, $s['game_id']); $se = seats($pdo, (int)$s['id']);
        if ($se['active'] + $se['invited'] >= $ro['main'] + $ro['subs']) $bad('Tu escuadra ya está completa.');
        add_member($pdo, $s, $t, 'invited');
        vy_json(['ok' => true]);
    }

    if ($act === 'respond_invite') {
        $mid = (int)($in['member_id'] ?? 0); $accept = !empty($in['accept']);
        $m = $pdo->prepare("SELECT m.*, s.game_id FROM squad_members m JOIN squads s ON s.id = m.squad_id WHERE m.id = ? AND m.user_id = ? AND m.status = 'invited'"); $m->execute([$mid, $u['id']]); $m = $m->fetch();
        if (!$m) $bad('Esa invitación ya no está disponible.', 404);
        if ($accept) {
            if (in_game_squad($pdo, $u['id'], $m['game_id'], (int)$m['squad_id'])) $bad('Ya perteneces a otra escuadra de este juego.');
            $pdo->prepare("UPDATE squad_members SET status = 'active' WHERE id = ?")->execute([$mid]);
            $pdo->prepare("UPDATE squad_join_requests SET status = 'cancelled' WHERE user_id = ? AND status = 'pending' AND squad_id IN (SELECT id FROM squads WHERE game_id = ?)")->execute([$u['id'], $m['game_id']]);
        } else {
            $pdo->prepare("UPDATE squad_members SET status = 'declined' WHERE id = ?")->execute([$mid]);
        }
        vy_json(['ok' => true]);
    }

    if ($act === 'request_join') {
        $s = squad_or_fail($pdo, (int)($in['squad_id'] ?? 0));
        if (!$s['open_to_join']) $bad('Esa escuadra no acepta solicitudes ahora.');
        if ((int)$s['captain_user_id'] === $u['id']) $bad('Esa escuadra es tuya.');
        $ex = $pdo->prepare("SELECT 1 FROM squad_members WHERE squad_id = ? AND user_id = ? AND status IN ('active','invited')"); $ex->execute([$s['id'], $u['id']]);
        if ($ex->fetchColumn()) $bad('Ya estás en esa escuadra (o te invitaron: revisa tus invitaciones).');
        if (in_game_squad($pdo, $u['id'], $s['game_id'])) $bad('Ya perteneces a una escuadra de este juego.');
        $ro = roster($pdo, $s['game_id']); $se = seats($pdo, (int)$s['id']);
        if ($se['active'] + $se['invited'] >= $ro['main'] + $ro['subs']) $bad('Esa escuadra ya está completa.');
        $ident = hash('sha256', 'join:' . $u['id']);
        if (vy_blocked($pdo, $ident, 20, null, 60)) $bad('Has enviado muchas solicitudes. Inténtalo más tarde.', 429);
        vy_record_fail($pdo, $ident);
        $pdo->prepare("INSERT INTO squad_join_requests (squad_id, user_id, message) VALUES (?,?,?) ON DUPLICATE KEY UPDATE status = 'pending', message = VALUES(message), created_at = UTC_TIMESTAMP(), decided_at = NULL")
            ->execute([$s['id'], $u['id'], vy_str($in['message'] ?? '', 200) ?: null]);
        vy_json(['ok' => true]);
    }

    if ($act === 'respond_request') {
        $r = $pdo->prepare("SELECT * FROM squad_join_requests WHERE id = ? AND status = 'pending'"); $r->execute([(int)($in['request_id'] ?? 0)]); $r = $r->fetch();
        if (!$r) $bad('Esa solicitud ya no está disponible.', 404);
        $s = captain_or_fail($pdo, (int)$r['squad_id'], $u);
        if (!empty($in['accept'])) {
            $t = $pdo->prepare('SELECT id, username, nick, game_uid FROM users WHERE id = ?'); $t->execute([$r['user_id']]); $t = $t->fetch();
            if (in_game_squad($pdo, (int)$r['user_id'], $s['game_id'])) { $pdo->prepare("UPDATE squad_join_requests SET status='cancelled', decided_at=UTC_TIMESTAMP() WHERE id=?")->execute([$r['id']]); $bad('Ese jugador ya entró a otra escuadra de este juego.'); }
            $ro = roster($pdo, $s['game_id']); $se = seats($pdo, (int)$s['id']);
            if ($se['active'] + $se['invited'] >= $ro['main'] + $ro['subs']) $bad('Tu escuadra ya está completa.');
            add_member($pdo, $s, $t, 'active');
            $pdo->prepare("UPDATE squad_join_requests SET status='accepted', decided_at=UTC_TIMESTAMP() WHERE id=?")->execute([$r['id']]);
        } else {
            $pdo->prepare("UPDATE squad_join_requests SET status='rejected', decided_at=UTC_TIMESTAMP() WHERE id=?")->execute([$r['id']]);
        }
        vy_json(['ok' => true]);
    }

    if ($act === 'cancel_request') {
        $pdo->prepare("UPDATE squad_join_requests SET status='cancelled', decided_at=UTC_TIMESTAMP() WHERE id = ? AND user_id = ? AND status = 'pending'")->execute([(int)($in['request_id'] ?? 0), $u['id']]);
        vy_json(['ok' => true]);
    }

    if ($act === 'leave') {
        $s = squad_or_fail($pdo, (int)($in['squad_id'] ?? 0));
        if ((int)$s['captain_user_id'] === $u['id']) $bad('El capitán no puede salir: borra la escuadra o pásale el mando al staff.');
        $pdo->prepare('DELETE FROM squad_members WHERE squad_id = ? AND user_id = ?')->execute([$s['id'], $u['id']]);
        vy_json(['ok' => true]);
    }

    if ($act === 'kick') {
        $m = $pdo->prepare('SELECT * FROM squad_members WHERE id = ?'); $m->execute([(int)($in['member_id'] ?? 0)]); $m = $m->fetch();
        if (!$m) $bad('Ese miembro no existe.', 404);
        captain_or_fail($pdo, (int)$m['squad_id'], $u);
        if ((int)$m['user_id'] === $u['id']) $bad('No puedes sacarte a ti mismo.');
        $pdo->prepare('DELETE FROM squad_members WHERE id = ?')->execute([$m['id']]);
        vy_json(['ok' => true]);
    }

    if ($act === 'settings') {
        $s = captain_or_fail($pdo, (int)($in['squad_id'] ?? 0), $u);
        if (array_key_exists('open', $in)) $pdo->prepare('UPDATE squads SET open_to_join = ? WHERE id = ?')->execute([!empty($in['open']) ? 1 : 0, $s['id']]);
        if (array_key_exists('logo', $in)) {
            $logo = $in['logo'] === '' ? '' : vy_clean_image((string)$in['logo']);
            if ($in['logo'] !== '' && $logo === '') $bad('El logo debe ser PNG, JPG o WEBP y pesar poco.');
            $pdo->prepare('UPDATE squads SET logo_data = ?, logo_verified = 0 WHERE id = ?')->execute([$logo ?: null, $s['id']]);
        }
        vy_json(['ok' => true]);
    }

    if ($act === 'delete') {
        $s = captain_or_fail($pdo, (int)($in['squad_id'] ?? 0), $u);
        $c = $pdo->prepare("SELECT COUNT(*) FROM registrations r JOIN tournaments t ON t.id = r.tournament_id WHERE r.squad_id = ? AND r.cancelled = 0 AND r.rejected = 0 AND t.status IN ('open','live')");
        $c->execute([$s['id']]);
        if ((int)$c->fetchColumn() > 0) $bad('Tu escuadra está inscrita en un torneo activo. Pide al staff que cancele esa inscripción primero.');
        $pdo->prepare('DELETE FROM squads WHERE id = ?')->execute([$s['id']]);
        vy_json(['ok' => true]);
    }

    $bad('Acción no válida.');
} catch (Throwable $e) { vy_fail_json($e, 'escuadras'); }
