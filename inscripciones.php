<?php
declare(strict_types=1);
/* Inscripciones a torneos.
   POST create                 → el jugador se inscribe (solo o con su escuadra completa)
   POST cancel                 → el jugador cancela la suya
   GET ?mine=1                 → mis inscripciones
   GET [?tournament=ID]        → (staff/admin) todas, con jugadores y estado
   GET ?tournament=ID&missing=1→ (staff/admin) jugadores que NO están inscritos en ese torneo
   POST mark_paid|unpay|confirm|reject|reopen|cancel_admin  (staff/admin) → cada acción queda en el historial */
require __DIR__ . '/_init.php';

function reg_status(array $r): array {
    if ($r['cancelled']) return ['cancelled', 'Cancelada'];
    if ($r['rejected'])  return ['rejected', 'Rechazada'];
    if ($r['waitlist_pos'] !== null) return ['waitlist', 'Lista de espera'];
    if ($r['confirmed']) return ['confirmed', 'Confirmada'];
    if ($r['paid'])      return ['paid', 'Pagada · por confirmar'];
    return ['unpaid', 'Sin pagar'];
}
function is_solo(?string $mode): bool { return (bool)preg_match('/solo|1v1|individual/i', (string)$mode); }

/* Si se libera un cupo, sube al primero de la lista de espera */
function promote_waitlist(PDO $pdo, int $tid): void {
    $t = $pdo->prepare('SELECT slots FROM tournaments WHERE id = ?'); $t->execute([$tid]); $slots = (int)$t->fetchColumn();
    $c = $pdo->prepare('SELECT COUNT(*) FROM registrations WHERE tournament_id = ? AND rejected = 0 AND cancelled = 0 AND waitlist_pos IS NULL'); $c->execute([$tid]);
    $free = $slots - (int)$c->fetchColumn();
    while ($free-- > 0) {
        $n = $pdo->prepare('SELECT id FROM registrations WHERE tournament_id = ? AND rejected = 0 AND cancelled = 0 AND waitlist_pos IS NOT NULL ORDER BY waitlist_pos LIMIT 1'); $n->execute([$tid]);
        $id = $n->fetchColumn(); if (!$id) break;
        $pdo->prepare('UPDATE registrations SET waitlist_pos = NULL WHERE id = ?')->execute([$id]);
    }
}
function reg_json(array $r, array $players = []): array {
    [$code, $label] = reg_status($r);
    return ['id' => (int)$r['id'], 'tid' => (int)$r['tournament_id'], 'tournament' => $r['t_title'] ?? '', 'game' => $r['t_game'] ?? '', 'squad' => $r['squad_name'], 'squadId' => $r['squad_id'] !== null ? (int)$r['squad_id'] : null,
            'status' => $code, 'label' => $label, 'paid' => (bool)$r['paid'], 'confirmed' => (bool)$r['confirmed'], 'rejected' => (bool)$r['rejected'], 'cancelled' => (bool)$r['cancelled'],
            'waitlist' => $r['waitlist_pos'] !== null ? (int)$r['waitlist_pos'] : null, 'reason' => $r['reject_reason'], 'created' => vy_iso($r['created_at']), 'paidAt' => vy_iso($r['paid_at']), 'confirmedAt' => vy_iso($r['confirmed_at']),
            'captain' => isset($r['cap_nick']) ? ['nick' => $r['cap_nick'], 'user' => $r['cap_user'], 'phone' => $r['cap_phone'] ?? null] : null, 'players' => $players];
}
const R_SELECT = "SELECT r.*, t.title AS t_title, t.game_id AS t_game, u.nick AS cap_nick, u.username AS cap_user, u.phone AS cap_phone
                    FROM registrations r JOIN tournaments t ON t.id = r.tournament_id JOIN users u ON u.id = r.user_id";

try {
    $pdo = vy_db();

    /* ---------------------------- LECTURA ---------------------------- */
    if (vy_method() === 'GET') {
        header('Cache-Control: no-store');
        if (!empty($_GET['mine'])) {
            $u = vy_need_user($pdo);
            $st = $pdo->prepare(R_SELECT . ' WHERE r.user_id = ? ORDER BY r.created_at DESC LIMIT 100'); $st->execute([$u['id']]);
            vy_json(['ok' => true, 'registrations' => array_map(fn($r) => reg_json($r), $st->fetchAll())]);
        }
        vy_need_user($pdo, ['staff', 'admin']);
        $tid = (int)($_GET['tournament'] ?? 0);

        if (!empty($_GET['missing'])) {
            if ($tid < 1) vy_json(['ok' => false, 'message' => 'Falta el torneo.'], 422);
            $st = $pdo->prepare("SELECT u.id, u.username, u.nick, u.phone, u.game_uid, u.main_game_id FROM users u
                                  WHERE u.role = 'player' AND u.banned = 0
                                    AND NOT EXISTS (SELECT 1 FROM registrations r WHERE r.tournament_id = ? AND r.cancelled = 0 AND r.rejected = 0
                                                      AND (r.user_id = u.id OR EXISTS (SELECT 1 FROM registration_players p WHERE p.registration_id = r.id AND p.user_id = u.id)))
                                  ORDER BY u.nick LIMIT 500");
            $st->execute([$tid]);
            vy_json(['ok' => true, 'players' => array_map(fn($p) => ['id' => (int)$p['id'], 'user' => $p['username'], 'nick' => $p['nick'], 'phone' => $p['phone'], 'uid' => $p['game_uid'], 'game' => $p['main_game_id']], $st->fetchAll())]);
        }

        $st = $pdo->prepare(R_SELECT . ($tid ? ' WHERE r.tournament_id = ?' : '') . ' ORDER BY r.created_at DESC LIMIT 1000');
        $st->execute($tid ? [$tid] : []);
        $rows = $st->fetchAll(); $byReg = [];
        if ($rows) {
            $ids = implode(',', array_map(fn($r) => (int)$r['id'], $rows));   // solo enteros: seguro
            foreach ($pdo->query("SELECT registration_id, nick, game_uid, is_sub, user_id FROM registration_players WHERE registration_id IN ($ids) ORDER BY is_sub, id")->fetchAll() as $p)
                $byReg[(int)$p['registration_id']][] = ['nick' => $p['nick'], 'uid' => $p['game_uid'], 'sub' => (bool)$p['is_sub']];
        }
        vy_json(['ok' => true, 'registrations' => array_map(fn($r) => reg_json($r, $byReg[(int)$r['id']] ?? []), $rows)]);
    }

    /* ---------------------------- ESCRITURA ---------------------------- */
    $in  = vy_api_post();
    $u   = vy_need_user($pdo);
    $act = (string)($in['action'] ?? '');
    $bad = fn(string $m, int $c = 422) => vy_json(['ok' => false, 'message' => $m], $c);

    if ($act === 'create') {
        $tid = (int)($in['tournament_id'] ?? 0);
        $t = $pdo->prepare('SELECT * FROM tournaments WHERE id = ?'); $t->execute([$tid]); $t = $t->fetch();
        if (!$t) $bad('Ese torneo no existe.', 404);
        if ($t['status'] !== 'open') $bad('Las inscripciones de este torneo están cerradas.');
        $me = $pdo->prepare('SELECT id, nick, game_uid, phone FROM users WHERE id = ?'); $me->execute([$u['id']]); $me = $me->fetch();

        $squad = null; $players = [];
        if (is_solo($t['mode'])) {
            $name = $me['nick'];
            $players[] = ['user_id' => $me['id'], 'nick' => $me['nick'], 'uid' => $me['game_uid'], 'phone' => $me['phone'], 'sub' => 0];
        } else {
            $sid = (int)($in['squad_id'] ?? 0);
            $s = $pdo->prepare('SELECT * FROM squads WHERE id = ? AND captain_user_id = ?'); $s->execute([$sid, $u['id']]); $squad = $s->fetch();
            if (!$squad) $bad('Este torneo es por equipos: elige una escuadra tuya (solo el capitán inscribe).');
            if ($squad['game_id'] !== $t['game_id']) $bad('Esa escuadra es de otro juego.');
            $ro = $pdo->prepare('SELECT roster_main FROM games WHERE id = ?'); $ro->execute([$t['game_id']]); $need = (int)$ro->fetchColumn();
            $m = $pdo->prepare("SELECT m.user_id, m.nick, m.game_uid, m.is_sub, u.phone FROM squad_members m LEFT JOIN users u ON u.id = m.user_id WHERE m.squad_id = ? AND m.status = 'active' ORDER BY m.is_sub, m.id"); $m->execute([$sid]);
            foreach ($m->fetchAll() as $x) $players[] = ['user_id' => $x['user_id'], 'nick' => $x['nick'], 'uid' => $x['game_uid'], 'phone' => $x['phone'], 'sub' => (int)$x['is_sub']];
            $mainCount = count(array_filter($players, fn($p) => !$p['sub']));
            if ($mainCount < $need) $bad("Tu escuadra aún no está completa: tiene $mainCount de $need jugadores oficiales. Invita al resto desde Mi perfil.");
            $name = $squad['name'];
        }

        $pdo->beginTransaction();
        try {
            $pdo->prepare('SELECT id FROM tournaments WHERE id = ? FOR UPDATE')->execute([$tid]);   // evita pasarse del cupo
            $c = $pdo->prepare('SELECT COUNT(*) FROM registrations WHERE tournament_id = ? AND rejected = 0 AND cancelled = 0 AND waitlist_pos IS NULL'); $c->execute([$tid]);
            $full = (int)$c->fetchColumn() >= (int)$t['slots'];
            $wl = null;
            if ($full) { $w = $pdo->prepare('SELECT COALESCE(MAX(waitlist_pos),0)+1 FROM registrations WHERE tournament_id = ?'); $w->execute([$tid]); $wl = (int)$w->fetchColumn(); }
            $pdo->prepare('INSERT INTO registrations (tournament_id, user_id, squad_id, squad_name, waitlist_pos) VALUES (?,?,?,?,?)')->execute([$tid, $u['id'], $squad['id'] ?? null, $name, $wl]);
            $rid = (int)$pdo->lastInsertId();
            $ip = $pdo->prepare('INSERT INTO registration_players (registration_id, user_id, nick, game_uid, phone, is_sub) VALUES (?,?,?,?,?,?)');
            foreach ($players as $p) $ip->execute([$rid, $p['user_id'], $p['nick'], $p['uid'], $p['phone'], $p['sub']]);
            $pdo->commit();
        } catch (PDOException $e) {
            $pdo->rollBack();
            if ($e->getCode() === '23000') $bad('Ya estás inscrito en este torneo.', 409);
            throw $e;
        }
        vy_json(['ok' => true, 'id' => $rid, 'waitlist' => $wl, 'message' => $wl ? "Cupos llenos: quedaste en la lista de espera (puesto $wl)." : 'Inscripción registrada. Envía tu comprobante por WhatsApp para confirmar el pago.']);
    }

    if ($act === 'cancel') {
        $st = $pdo->prepare('SELECT r.id, r.tournament_id, r.confirmed FROM registrations r WHERE r.id = ? AND r.user_id = ? AND r.cancelled = 0'); $st->execute([(int)($in['id'] ?? 0), $u['id']]); $r = $st->fetch();
        if (!$r) $bad('No encontramos esa inscripción.', 404);
        if ((int)$r['confirmed'] === 1) $bad('Tu inscripción ya está confirmada: escríbenos por WhatsApp para cancelarla.');
        $pdo->prepare('UPDATE registrations SET cancelled = 1 WHERE id = ?')->execute([$r['id']]);
        promote_waitlist($pdo, (int)$r['tournament_id']);
        vy_json(['ok' => true]);
    }

    /* Acciones del staff */
    if (!in_array($act, ['mark_paid', 'unpay', 'confirm', 'reject', 'reopen', 'cancel_admin'], true)) $bad('Acción no válida.');
    if (!in_array($u['role'], ['staff', 'admin'], true)) $bad('No tienes permiso para esto.', 403);
    $st = $pdo->prepare('SELECT r.*, t.title AS t_title FROM registrations r JOIN tournaments t ON t.id = r.tournament_id WHERE r.id = ?'); $st->execute([(int)($in['id'] ?? 0)]); $r = $st->fetch();
    if (!$r) $bad('Esa inscripción no existe.', 404);
    $who = $r['squad_name'] . ' en «' . $r['t_title'] . '»'; $rid = (int)$r['id'];

    switch ($act) {
        case 'mark_paid':
            if ($r['cancelled'] || $r['rejected']) $bad('Esta inscripción está cancelada o rechazada.');
            $pdo->prepare('UPDATE registrations SET paid = 1, paid_at = COALESCE(paid_at, UTC_TIMESTAMP()) WHERE id = ?')->execute([$rid]);
            vy_audit($pdo, $u['id'], $u['nick'], $u['role'], "Validó el pago de $who", 'registrations', (string)$rid); break;
        case 'unpay':
            $pdo->prepare('UPDATE registrations SET paid = 0, confirmed = 0, paid_at = NULL, confirmed_at = NULL, confirmed_by = NULL WHERE id = ?')->execute([$rid]);
            vy_audit($pdo, $u['id'], $u['nick'], $u['role'], "Quitó el pago de $who", 'registrations', (string)$rid); break;
        case 'confirm':
            if (!$r['paid']) $bad('Primero valida el pago.');
            if ($r['cancelled'] || $r['rejected']) $bad('Esta inscripción está cancelada o rechazada.');
            if ($r['waitlist_pos'] !== null) $bad('Está en lista de espera: no tiene cupo todavía.');
            $pdo->prepare('UPDATE registrations SET confirmed = 1, confirmed_at = UTC_TIMESTAMP(), confirmed_by = ? WHERE id = ?')->execute([$u['id'], $rid]);
            vy_audit($pdo, $u['id'], $u['nick'], $u['role'], "Confirmó el cupo de $who", 'registrations', (string)$rid); break;
        case 'reject':
            $reason = vy_str($in['reason'] ?? '', 255) ?: null;
            $pdo->prepare('UPDATE registrations SET rejected = 1, confirmed = 0, confirmed_at = NULL, reject_reason = ? WHERE id = ?')->execute([$reason, $rid]);
            promote_waitlist($pdo, (int)$r['tournament_id']);
            vy_audit($pdo, $u['id'], $u['nick'], $u['role'], "Rechazó a $who" . ($reason ? " ($reason)" : ''), 'registrations', (string)$rid); break;
        case 'reopen':
            $pdo->prepare('UPDATE registrations SET rejected = 0, cancelled = 0, reject_reason = NULL WHERE id = ?')->execute([$rid]);
            vy_audit($pdo, $u['id'], $u['nick'], $u['role'], "Reabrió la inscripción de $who", 'registrations', (string)$rid); break;
        case 'cancel_admin':
            $pdo->prepare('UPDATE registrations SET cancelled = 1, confirmed = 0 WHERE id = ?')->execute([$rid]);
            promote_waitlist($pdo, (int)$r['tournament_id']);
            vy_audit($pdo, $u['id'], $u['nick'], $u['role'], "Canceló la inscripción de $who", 'registrations', (string)$rid); break;
    }
    vy_json(['ok' => true]);
} catch (Throwable $e) { vy_fail_json($e, 'inscripciones'); }
