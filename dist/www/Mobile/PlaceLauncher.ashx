<?php
/**
 * Mobile/PlaceLauncher.ashx - launch payload for the mobile client.
 *
 * Accepts an optional ip/port pair so the Games tab's manual entry can point
 * the client at a server on another machine. Without them the place's stored
 * address is used.
 */

require_once __DIR__ . '/../inc/mobile.php';

$placeId = wb14_get('placeId', wb14_get('placeid', ''));
if (!ctype_digit((string)$placeId) || (int)$placeId <= 0) {
    header('HTTP/1.1 400 Bad Request');
    header('Content-Type: application/json');
    echo json_encode(array('status' => 4, 'message' => 'Invalid placeId'));
    exit;
}

$db = wb14_db();
$game = wb14_game_by_place_id($placeId);
if (!$game) {
    header('Content-Type: application/json');
    echo json_encode(array('status' => 4, 'message' => 'Place not found'));
    exit;
}

$user = wb14_default_user();
$token = wb14_token_create($user['id']);

$ip = wb14_get('ip', '');
if (!is_string($ip)) {
    $ip = '';
}
$ip = trim($ip);
if ($ip === '' && isset($_COOKIE['wb14_game_ip'])) {
    $ip = trim($_COOKIE['wb14_game_ip']);
}
if ($ip === '') {
    $ip = $game['ip'];
}
if (!preg_match('/^[A-Za-z0-9.\-]+$/', $ip)) {
    $ip = '';
}

$portRaw = wb14_get('port', 0);
$port = is_scalar($portRaw) ? (int)$portRaw : 0;
if ($port <= 0 && isset($_COOKIE['wb14_game_port'])) {
    $port = (int)$_COOKIE['wb14_game_port'];
}
if ($port <= 0) {
    $port = (int)$game['port'];
}

header('Content-Type: application/json');
header('Cache-Control: no-store');

$site = wb14_request_site_url();
$joinUrl = $site . '/game/join2014.php?placeId=' . (int)$game['id'] . '&pt=' . urlencode($token);
if ($ip !== '') {
    $joinUrl .= '&ip=' . urlencode($ip);
}
if ($port > 0) {
    $joinUrl .= '&port=' . (int)$port;
}

echo json_encode(array(
    'jobId'                => 'nojobid',
    'status'               => 2,
    'placeId'              => (int)$game['id'],
    'ip'                   => $ip,
    'port'                 => $port,
    'joinScriptUrl'        => $joinUrl,
    'authenticationUrl'    => $site . '/Login/Negotiate.ashx',
    'authenticationTicket' => $token,
), JSON_UNESCAPED_SLASHES);
