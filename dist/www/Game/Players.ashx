<?php
/**
 * Game/Players.ashx - online player counters, called by the game server.
 * Local requests only, same as the full site.
 */

require_once __DIR__ . '/../inc/site.php';

if (!wb14_is_local_request()) {
    header('HTTP/1.1 403 Forbidden');
    exit;
}

define('WB14_ACCESS_KEY', '34be9335-b334-48a9-8373-26ccc7449180');

if (wb14_get('access', '') !== WB14_ACCESS_KEY) {
    header('Content-Type: text/plain');
    echo 'Access denied';
    exit;
}

$db = wb14_db();
$putin = wb14_get('putin', '');
$zeleboba = wb14_get('zeleboba', '');

if ($putin !== '' && ctype_digit((string)$putin)) {
    $game = wb14_game_by_place_id($putin);
    if ($game) {
        $stmt = $db->prepare('UPDATE games SET sonline = sonline + 1 WHERE row_id = :row');
        $stmt->execute(array(':row' => $game['row_id']));
    }
}

if ($zeleboba !== '' && ctype_digit((string)$zeleboba)) {
    $game = wb14_game_by_place_id($zeleboba);
    if ($game) {
        $stmt = $db->prepare('UPDATE games SET sonline = MAX(sonline - 1, 0) WHERE row_id = :row');
        $stmt->execute(array(':row' => $game['row_id']));
    }
}

header('Content-Type: text/plain');
echo 'OK';
