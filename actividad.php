<?php
declare(strict_types=1);
/* Qué hace (y qué NO hace) cada staff. El administrador ve a todos; el staff solo ve lo suyo (?mine=1).
   GET                       → resumen por persona del equipo (acciones en 7 y 30 días, última acción, último acceso)
   GET ?user=ID&before=ID    → historial paso a paso de una persona (20 en 20)
   GET ?all=1&before=ID      → historial de todos */
require __DIR__ . '/_init.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') { header('Allow: GET'); vy_json(['ok' => false], 405); }
try {
    $pdo = vy_db(); $me = vy_need_user($pdo, ['staff', 'admin']);
    $isAdmin = $me['role'] === 'admin';
    if (!$isAdmin) { $_GET = ['user' => (string)$me['id'], 'before' => $_GET['before'] ?? 0]; }   // el staff solo ve su propia actividad
    elseif (!empty($_GET['mine'])) { $_GET['user'] = (string)$me['id']; }
    header('Cache-Control: no-store');

    if (isset($_GET['user']) || !empty($_GET['all'])) {
        $before = (int)($_GET['before'] ?? 0); $uid = (int)($_GET['user'] ?? 0);
        $where = []; $args = [];
        if (!empty($_GET['user'])) { $where[] = 'a.user_id = ?'; $args[] = $uid; }
        if ($before > 0) { $where[] = 'a.id < ?'; $args[] = $before; }
        $st = $pdo->prepare('SELECT a.id, a.actor_name, a.actor_role, a.action, a.entity, a.entity_id, a.created_at FROM audit_log a' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY a.id DESC LIMIT 21');
        $st->execute($args); $rows = $st->fetchAll(); $more = count($rows) > 20; $rows = array_slice($rows, 0, 20);
        vy_json(['ok' => true, 'more' => $more, 'events' => array_map(fn($r) => ['id' => (int)$r['id'], 'who' => $r['actor_name'], 'role' => $r['actor_role'], 'action' => $r['action'], 'entity' => $r['entity'], 'entityId' => $r['entity_id'], 'at' => vy_iso($r['created_at'])], $rows)]);
    }

    $rows = $pdo->query("SELECT u.id, u.username, u.nick, u.role, u.banned, u.last_login_at,
        (SELECT COUNT(*) FROM audit_log a WHERE a.user_id = u.id AND a.action <> 'Inició sesión' AND a.created_at > UTC_TIMESTAMP() - INTERVAL 7 DAY)  AS a7,
        (SELECT COUNT(*) FROM audit_log a WHERE a.user_id = u.id AND a.action <> 'Inició sesión' AND a.created_at > UTC_TIMESTAMP() - INTERVAL 30 DAY) AS a30,
        (SELECT MAX(a.created_at) FROM audit_log a WHERE a.user_id = u.id AND a.action <> 'Inició sesión') AS last_action,
        (SELECT COUNT(*) FROM registrations r WHERE r.confirmed_by = u.id) AS confirmed_total
      FROM users u WHERE u.role IN ('staff','admin') ORDER BY u.role = 'admin' DESC, u.nick")->fetchAll();
    vy_json(['ok' => true, 'team' => array_map(fn($r) => [
        'id' => (int)$r['id'], 'user' => $r['username'], 'nick' => $r['nick'], 'role' => $r['role'], 'banned' => (bool)$r['banned'],
        'lastLogin' => vy_iso($r['last_login_at']), 'lastAction' => vy_iso($r['last_action']), 'actions7' => (int)$r['a7'], 'actions30' => (int)$r['a30'], 'confirmed' => (int)$r['confirmed_total'],
    ], $rows)]);
} catch (Throwable $e) { vy_fail_json($e, 'actividad'); }
