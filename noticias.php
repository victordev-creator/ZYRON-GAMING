<?php
declare(strict_types=1);
/* Noticias.  GET = las publicadas (pública; con ?all=1 y sesión de staff, también borradores).
   POST (staff/admin) = crear/editar, publicar, fijar.  Borrar: solo administrador. */
require __DIR__ . '/_init.php';
require VY_PRIVATE . '/src/media.php';

const NEWS_CATS = ['Anuncios', 'Torneos', 'Comunidad', 'Resultados'];

function n_row(array $r, bool $panel): array {
    $at = vy_iso($r['published_at']);
    $o = [
        'id' => 'n' . $r['id'], 'cat' => $r['category'], 'title' => $r['title'], 'summary' => (string)($r['summary'] ?? ''),
        'body' => array_values(array_filter(array_map('trim', preg_split('/\R{1,}/u', (string)($r['body'] ?? '')) ?: []), fn($p) => $p !== '')),
        'img' => (string)($r['image_path'] ?? ''), 'pinned' => (bool)$r['pinned'], 'date' => substr((string)$r['published_at'], 0, 10), 'at' => $at,
    ];
    if ($panel) { $o['nid'] = (int)$r['id']; $o['text'] = (string)($r['body'] ?? ''); $o['published'] = (bool)$r['published']; }
    return $o;
}

try {
    $pdo = vy_db();

    if (vy_method() === 'GET') {
        header('Cache-Control: no-store');
        $panel = false;
        if (!empty($_GET['all'])) { vy_need_user($pdo, ['staff', 'admin']); $panel = true; }
        $sql = 'SELECT * FROM news' . ($panel ? '' : ' WHERE published = 1 AND published_at <= UTC_TIMESTAMP()') . ' ORDER BY pinned DESC, published_at DESC, id DESC LIMIT 100';
        vy_json(['ok' => true, 'news' => array_map(fn($r) => n_row($r, $panel), $pdo->query($sql)->fetchAll())]);
    }

    $in = vy_api_post(40000);
    $u  = vy_need_user($pdo, ['staff', 'admin']);
    $act = (string)($in['action'] ?? '');
    $bad = fn(string $m, int $c = 422) => vy_json(['ok' => false, 'message' => $m], $c);

    if ($act === 'save') {
        $id = (int)($in['id'] ?? 0);
        $cat = (string)($in['cat'] ?? 'Anuncios'); if (!in_array($cat, NEWS_CATS, true)) $bad('Categoría no válida.');
        $title = vy_str($in['title'] ?? '', 160); if (mb_strlen($title) < 3) $bad('La noticia necesita un título (mínimo 3 letras).');
        $summary = vy_str($in['summary'] ?? '', 300);
        $body = trim((string)($in['text'] ?? '')); $body = mb_substr($body, 0, 20000);
        if ($summary === '' && $body === '') $bad('Escribe un resumen o el texto de la noticia.');
        $img = vy_media_path($in['img'] ?? '');
        $pinned = !empty($in['pinned']) ? 1 : 0; $pub = !empty($in['published']) ? 1 : 0;
        $date = (string)($in['date'] ?? '');
        $ts = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? strtotime($date . ' 12:00:00 UTC') : false;
        $when = gmdate('Y-m-d H:i:s', $ts !== false ? $ts : time());
        if ($id > 0) {
            $o = $pdo->prepare('SELECT image_path FROM news WHERE id = ?'); $o->execute([$id]);
            $old = $o->fetchColumn(); if ($old === false) $bad('Esa noticia no existe.', 404);
            $pdo->prepare('UPDATE news SET category=?, title=?, summary=?, body=?, image_path=?, pinned=?, published=?, published_at=? WHERE id=?')
                ->execute([$cat, $title, $summary ?: null, $body ?: null, $img ?: null, $pinned, $pub, $when, $id]);
            vy_media_release($pdo, $old ?: null, $img);
            vy_audit($pdo, $u['id'], $u['nick'], $u['role'], "Editó la noticia «$title»", 'news', (string)$id);
        } else {
            $ascii = function_exists('iconv') ? (string)@iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $title) : $title;
            $slug = trim((string)preg_replace('/[^a-z0-9]+/', '-', strtolower($ascii)), '-');
            $slug = substr($slug !== '' ? $slug : 'noticia', 0, 60) . '-' . bin2hex(random_bytes(3));
            $pdo->prepare('INSERT INTO news (slug, category, title, summary, body, image_path, pinned, published, published_at, author_id) VALUES (?,?,?,?,?,?,?,?,?,?)')
                ->execute([$slug, $cat, $title, $summary ?: null, $body ?: null, $img ?: null, $pinned, $pub, $when, $u['id']]);
            $id = (int)$pdo->lastInsertId();
            vy_audit($pdo, $u['id'], $u['nick'], $u['role'], "Creó la noticia «$title»", 'news', (string)$id);
        }
        $row = $pdo->prepare('SELECT * FROM news WHERE id = ?'); $row->execute([$id]);
        vy_json(['ok' => true, 'news' => n_row($row->fetch(), true)]);
    }

    if ($act === 'flag') { // fijar / publicar sin abrir el formulario
        $id = (int)($in['id'] ?? 0); $f = (string)($in['field'] ?? '');
        if (!in_array($f, ['pinned', 'published'], true)) $bad('Acción no válida.');
        $v = !empty($in['value']) ? 1 : 0;
        $st = $pdo->prepare('SELECT title FROM news WHERE id = ?'); $st->execute([$id]);
        $title = $st->fetchColumn(); if ($title === false) $bad('Esa noticia no existe.', 404);
        $pdo->prepare("UPDATE news SET $f = ? WHERE id = ?")->execute([$v, $id]);
        $txt = $f === 'pinned' ? ($v ? 'Fijó' : 'Quitó de fijadas') : ($v ? 'Publicó' : 'Ocultó');
        vy_audit($pdo, $u['id'], $u['nick'], $u['role'], "$txt la noticia «$title»", 'news', (string)$id);
        vy_json(['ok' => true]);
    }

    if ($act === 'delete') {
        if ($u['role'] !== 'admin') $bad('Solo el administrador puede borrar noticias. Puedes ocultarla.', 403);
        $id = (int)($in['id'] ?? 0);
        $st = $pdo->prepare('SELECT title, image_path FROM news WHERE id = ?'); $st->execute([$id]);
        $r = $st->fetch(); if (!$r) $bad('Esa noticia no existe.', 404);
        $pdo->prepare('DELETE FROM news WHERE id = ?')->execute([$id]);
        vy_media_release($pdo, $r['image_path']);
        vy_audit($pdo, $u['id'], $u['nick'], $u['role'], "Borró la noticia «{$r['title']}»", 'news', (string)$id);
        vy_json(['ok' => true]);
    }

    $bad('Acción no válida.');
} catch (Throwable $e) { vy_fail_json($e, 'noticias'); }
