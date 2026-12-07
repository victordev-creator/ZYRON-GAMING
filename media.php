<?php
declare(strict_types=1);
/* Fotos del panel.  GET ?id=N = muestra la foto (pública).  POST (staff/admin) = subir o quitar. */
require __DIR__ . '/_init.php';
require VY_PRIVATE . '/src/media.php';

try {
    $pdo = vy_db();

    if (vy_method() === 'GET') {
        $id = (int)($_GET['id'] ?? 0);
        $st = $pdo->prepare('SELECT mime, data FROM media WHERE id = ?'); $st->execute([$id]);
        $r = $st->fetch();
        if (!$r) { http_response_code(404); exit; }
        header('Content-Type: ' . $r['mime']);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: public, max-age=2592000, immutable'); // cada foto nueva tiene id nuevo
        header('Content-Length: ' . strlen((string)$r['data']));
        echo $r['data'];
        exit;
    }

    $in = vy_api_post(1500000);
    $u  = vy_need_user($pdo, ['staff', 'admin']);
    $act = (string)($in['action'] ?? '');
    $bad = fn(string $m, int $c = 422) => vy_json(['ok' => false, 'message' => $m], $c);

    if ($act === 'upload') {
        $d = (string)($in['data'] ?? '');
        if (!preg_match('#^data:image/(jpeg|png|webp);base64,([A-Za-z0-9+/=]+)$#', $d, $m)) $bad('Esa foto no sirve. Usa JPG, PNG o WebP.');
        $bin = base64_decode($m[2], true);
        if ($bin === false || strlen($bin) < 200) $bad('No pude leer la foto.');
        if (strlen($bin) > 1000000) $bad('La foto pesa demasiado (máximo 1 MB). Prueba con otra más pequeña.');
        $info = @getimagesizefromstring($bin);
        $okMime = ['image/jpeg', 'image/png', 'image/webp'];
        if (!$info || !in_array($info['mime'] ?? '', $okMime, true)) $bad('Ese archivo no es una imagen válida.');
        if ($info[0] > 4096 || $info[1] > 4096) $bad('La foto es demasiado grande en píxeles (máximo 4096).');
        $pdo->prepare('INSERT INTO media (mime, data, bytes, created_by) VALUES (?,?,?,?)')->execute([$info['mime'], $bin, strlen($bin), $u['id']]);
        $id = (int)$pdo->lastInsertId();
        // limpieza: fotos subidas hace más de 1 día que nadie usa
        $pdo->exec("DELETE FROM media WHERE created_at < UTC_TIMESTAMP() - INTERVAL 1 DAY AND CONCAT('api/media.php?id=', id) NOT IN (SELECT image_path FROM tournaments WHERE image_path IS NOT NULL) AND CONCAT('api/media.php?id=', id) NOT IN (SELECT image_path FROM news WHERE image_path IS NOT NULL)");
        vy_audit($pdo, $u['id'], $u['nick'], $u['role'], 'Subió una foto', 'media', (string)$id);
        vy_json(['ok' => true, 'id' => $id, 'url' => "api/media.php?id=$id"]);
    }

    $bad('Acción no válida.');
} catch (Throwable $e) { vy_fail_json($e, 'media'); }
