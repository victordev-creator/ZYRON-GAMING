<?php
declare(strict_types=1);
require __DIR__ . '/_init.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') { header('Allow: GET'); vy_json(['ok' => false], 405); }
try {
    $row = vy_db('stats')->query('SELECT tournamentsPlayed, teams, players FROM v_stats')->fetch();
    header('Cache-Control: public, max-age=60');          // 1 minuto de caché: protege la base de datos
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    echo json_encode([
        'tournamentsPlayed' => (int)($row['tournamentsPlayed'] ?? 0),
        'teams'             => (int)($row['teams'] ?? 0),
        'players'           => (int)($row['players'] ?? 0),
    ]);
} catch (Throwable $e) {
    error_log('[ZYRON-stats] ' . $e->getMessage());
    vy_json(['ok' => false], 500);
}
