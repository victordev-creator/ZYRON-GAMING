<?php
declare(strict_types=1);
/* Torneos.  GET = lista pública con cupos reales.  POST (staff/admin) = crear, editar, cambiar estado, borrar. */
require __DIR__ . '/_init.php';
require VY_PRIVATE . '/src/media.php';

const TOURN_STATUS = ['open', 'live', 'done', 'cancelled'];

function t_row(array $r): array {
    return [
        'id' => (int)$r['id'], 'game' => $r['game_id'], 'title' => $r['title'], 'format' => $r['format'], 'mode' => $r['mode'],
        'slots' => (int)$r['slots'], 'taken' => (int)$r['taken'], 'waiting' => (int)$r['waiting'],
        'fee' => (float)$r['entry_fee_cup'], 'feeSaldo' => $r['entry_fee_saldo'] !== null ? (float)$r['entry_fee_saldo'] : null,
        'prize' => $r['prize'] ?: 'Por definir', 'org' => $r['organizer'], 'status' => $r['status'], 'date' => $r['date_label'] ?: 'Por confirmar',
        'at' => vy_iso($r['starts_at']), 'desc' => $r['description'] ?? '', 'rules' => $r['rules'] ?? '', 'schedule' => $r['schedule'] ?? '',
        'img' => $r['image_path'] ?? '', 'logo' => $r['logo_path'] ?? '',
    ];
}
const T_SELECT = "SELECT t.*,
    (SELECT COUNT(*) FROM registrations r WHERE r.tournament_id = t.id AND r.rejected = 0 AND r.cancelled = 0 AND r.waitlist_pos IS NULL) AS taken,
    (SELECT COUNT(*) FROM registrations r WHERE r.tournament_id = t.id AND r.rejected = 0 AND r.cancelled = 0 AND r.waitlist_pos IS NOT NULL) AS waiting
  FROM tournaments t";

try {
    $pdo = vy_db();

    if (vy_method() === 'GET') {
        $rows = $pdo->query(T_SELECT . " WHERE t.status <> 'cancelled' ORDER BY FIELD(t.status,'live','open','done'), t.starts_at IS NULL, t.starts_at, t.id DESC LIMIT 200")->fetchAll();
        header('Cache-Control: no-store');
        vy_json(['ok' => true, 'tournaments' => array_map('t_row', $rows)]);
    }

    $in = vy_api_post();
    $u  = vy_need_user($pdo, ['staff', 'admin']);
    $act = (string)($in['action'] ?? '');
    $bad = fn(string $m, int $c = 422) => vy_json(['ok' => false, 'message' => $m], $c);

    if ($act === 'save') {
        $id    = (int)($in['id'] ?? 0);
        $game  = vy_str($in['game'] ?? '', 20);
        $title = vy_str($in['title'] ?? '', 120);
        $slots = (int)($in['slots'] ?? 0);
        $status = (string)($in['status'] ?? 'open');
        if (mb_strlen($title) < 3) $bad('El torneo necesita un nombre (mínimo 3 letras).');
        if ($slots < 2 || $slots > 512) $bad('Los cupos deben estar entre 2 y 512.');
        if (!in_array($status, TOURN_STATUS, true)) $bad('Estado no válido.');
        $g = $pdo->prepare('SELECT 1 FROM games WHERE id = ?'); $g->execute([$game]);
        if (!$g->fetchColumn()) $bad('Elige un juego válido.');
        $at = null;
        if (!empty($in['at'])) { $ts = strtotime((string)$in['at']); if ($ts === false) $bad('La fecha no es válida.'); $at = gmdate('Y-m-d H:i:s', $ts); }
        $fee = max(0, round((float)($in['fee'] ?? 0), 2));
        $feeS = isset($in['feeSaldo']) && $in['feeSaldo'] !== '' ? max(0, round((float)$in['feeSaldo'], 2)) : null;
        $vals = [$game, $title, vy_str($in['format'] ?? '', 60) ?: null, vy_str($in['mode'] ?? '', 30) ?: null, $slots, $fee, $feeS,
                 vy_str($in['prize'] ?? '', 120) ?: null, vy_str($in['org'] ?? 'ZYRON', 80) ?: 'ZYRON', $status,
                 vy_str($in['date'] ?? '', 60) ?: null, $at, vy_str($in['desc'] ?? '', 4000) ?: null, vy_str($in['rules'] ?? '', 4000) ?: null, vy_str($in['schedule'] ?? '', 4000) ?: null];
        $img = vy_media_path($in['img'] ?? '');
        $vals[] = $img ?: null;
        if ($id > 0) {
            $o = $pdo->prepare('SELECT image_path FROM tournaments WHERE id = ?'); $o->execute([$id]); $old = $o->fetchColumn();
            $pdo->prepare('UPDATE tournaments SET game_id=?, title=?, format=?, mode=?, slots=?, entry_fee_cup=?, entry_fee_saldo=?, prize=?, organizer=?, status=?, date_label=?, starts_at=?, description=?, rules=?, schedule=?, image_path=? WHERE id=?')
                ->execute([...$vals, $id]);
            vy_media_release($pdo, $old ?: null, $img);
            vy_audit($pdo, $u['id'], $u['nick'], $u['role'], "Editó el torneo «$title»", 'tournaments', (string)$id);
        } else {
            $pdo->prepare('INSERT INTO tournaments (game_id, title, format, mode, slots, entry_fee_cup, entry_fee_saldo, prize, organizer, status, date_label, starts_at, description, rules, schedule, image_path, created_by) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([...$vals, $u['id']]);
            $id = (int)$pdo->lastInsertId();
            vy_audit($pdo, $u['id'], $u['nick'], $u['role'], "Creó el torneo «$title»", 'tournaments', (string)$id);
        }
        $row = $pdo->query(T_SELECT . ' WHERE t.id = ' . $id)->fetch();
        vy_json(['ok' => true, 'tournament' => t_row($row)]);
    }

    if ($act === 'status') {
        $id = (int)($in['id'] ?? 0); $status = (string)($in['status'] ?? '');
        if (!in_array($status, TOURN_STATUS, true)) $bad('Estado no válido.');
        $st = $pdo->prepare('SELECT title FROM tournaments WHERE id = ?'); $st->execute([$id]);
        $title = $st->fetchColumn(); if ($title === false) $bad('Ese torneo no existe.', 404);
        $pdo->prepare('UPDATE tournaments SET status = ? WHERE id = ?')->execute([$status, $id]);
        vy_audit($pdo, $u['id'], $u['nick'], $u['role'], "Cambió «$title» a $status", 'tournaments', (string)$id);
        vy_json(['ok' => true]);
    }

    if ($act === 'delete') {
        if ($u['role'] !== 'admin') $bad('Solo el administrador puede borrar torneos.', 403);
        $id = (int)($in['id'] ?? 0);
        $st = $pdo->prepare('SELECT title FROM tournaments WHERE id = ?'); $st->execute([$id]);
        $title = $st->fetchColumn(); if ($title === false) $bad('Ese torneo no existe.', 404);
        $c = $pdo->prepare('SELECT COUNT(*) FROM registrations WHERE tournament_id = ? AND cancelled = 0 AND rejected = 0'); $c->execute([$id]);
        if ((int)$c->fetchColumn() > 0) { // con inscritos no se borra: se cancela
            $pdo->prepare("UPDATE tournaments SET status = 'cancelled' WHERE id = ?")->execute([$id]);
            vy_audit($pdo, $u['id'], $u['nick'], $u['role'], "Canceló «$title» (tenía inscritos)", 'tournaments', (string)$id);
            vy_json(['ok' => true, 'cancelled' => true, 'message' => 'Tenía inscritos, así que se canceló en vez de borrarse.']);
        }
        $pdo->prepare('DELETE FROM tournaments WHERE id = ?')->execute([$id]);
        vy_audit($pdo, $u['id'], $u['nick'], $u['role'], "Borró el torneo «$title»", 'tournaments', (string)$id);
        vy_json(['ok' => true]);
    }

    $bad('Acción no válida.');
} catch (Throwable $e) { vy_fail_json($e, 'torneos'); }
