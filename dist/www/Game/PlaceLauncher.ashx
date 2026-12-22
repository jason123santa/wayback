<?php
/**
 * Game/PlaceLauncher.ashx - "Play" from the 2014 client, desktop or mobile.
 *
 * Answers the client's RequestGame call with a join script URL and a fresh
 * one-shot authentication ticket. Status 2 means "joining".
 *
 * The address the join script should use is, in order: the ip/port passed in
 * the query, the ones the mobile Games tab stored in a cookie, or the place's
 * stored address. The URL handed back is built from the host this request
 * arrived on, so a phone on the LAN gets its own address rather than
 * wayback.ll, which it cannot resolve.
 *
 * client=2019 selects the JSON join script the 2019 client needs; everything
 * else keeps using the 2014 Lua join script.
 */

require_once __DIR__ . '/../inc/mobile.php';
require_once __DIR__ . '/../inc/android2016.php';

$client = wb14_get('client', '');
$is2019 = is_string($client) && strpos($client, '2019') === 0;
$userAgent = isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '';
$isAndroid2016 = wb14_is_android_2016_ua($userAgent)
    || (is_string($client) && strpos($client, '2016') === 0);

$placeId = wb14_get('placeId', wb14_get('placeid', ''));
if (!ctype_digit((string)$placeId) || (int)$placeId <= 0) {
    wb14_json(array('jobId' => 'nojobid', 'status' => 4, 'message' => 'Invalid placeId'));
    exit;
}

$db = wb14_db();
$game = wb14_game_by_place_id($placeId);
if (!$game) {
    wb14_json(array('jobId' => 'nojobid', 'status' => 4, 'message' => 'Place not found'));
    exit;
}

if ($isAndroid2016) {
    // The 2016 Android native PlaceLauncher calls the same URL as the desktop
    // client but authenticates with the login cookie, not a pt query value.
    $user = wb14_mobile_user_2016();
    if (!$user) {
        wb14_json(array('jobId' => 'nojobid', 'status' => 4, 'message' => 'No account'));
        exit;
    }
    $cookieToken = isset($_COOKIE['ROBLOSECURITY']) ? $_COOKIE['ROBLOSECURITY'] : '';
    $token = ($cookieToken !== '' && wb14_token_user($cookieToken))
        ? $cookieToken
        : wb14_token_create($user['id']);

    $androidIp = wb14_get('ip', '');
    if (!is_string($androidIp)) {
        $androidIp = '';
    }
    $androidIp = trim($androidIp);
    if ($androidIp === '' && isset($_COOKIE['wb14_game_ip'])) {
        $androidIp = trim($_COOKIE['wb14_game_ip']);
    }
    if ($androidIp === '') {
        $androidIp = isset($game['ip']) ? trim($game['ip']) : '';
    }
    $androidLoopback = $androidIp === ''
        || $androidIp === '127.0.0.1'
        || $androidIp === '::1'
        || strcasecmp($androidIp, 'localhost') === 0;
    if ($androidLoopback) {
        // The phone cannot reach the server PC's loopback, even when the
        // request itself arrived through a local reverse proxy.
        $androidIp = wb14_lan_ip();
    }
    if ($androidIp !== '' && !preg_match('/^[A-Za-z0-9.\-]+$/', $androidIp)) {
        $androidIp = wb14_lan_ip();
    }

    $androidPort = wb14_get('port', 0);
    $androidPort = is_scalar($androidPort) ? (int)$androidPort : 0;
    if ($androidPort <= 0 && isset($_COOKIE['wb14_game_port'])) {
        $androidPort = (int)$_COOKIE['wb14_game_port'];
    }
    if ($androidPort <= 0) {
        $androidPort = isset($game['port']) ? (int)$game['port'] : 0;
    }

    // The phone keeps the account's exact username so in-game names, chat,
    // and the top bar all match what was typed at Android login. The join
    // script still assigns Android a distinct in-game UserId so it does not
    // collide with the desktop player using the same account.
    $androidUser = wb14_mobile_ingame_name($user['username']);

    $androidSite = wb14_site_url_2016();
    $androidJoin = $androidSite . '/Game/join2016.php?placeId=' . (int)$game['id']
        . '&pt=' . urlencode($token)
        . '&ip=' . urlencode($androidIp)
        . '&port=' . (int)$androidPort
        . '&user=' . urlencode($androidUser)
        . '&device=android';

    wb14_json(array(
        'jobId'                => 'nojobid',
        'status'               => 2,
        'placeId'              => (int)$game['id'],
        'ip'                   => $androidIp,
        'port'                 => (int)$androidPort,
        'joinScriptUrl'        => $androidJoin,
        'authenticationUrl'    => $androidSite . '/Login/Negotiate.ashx',
        'authenticationTicket' => $token,
        'message'              => '',
    ));
    exit;
}

// Who is joining. A 2019 launch hands us a player token, the 2014 desktop
// client signs in normally and has a cookie, and the mobile Games tab has no
// password field so it passes the username and id it collected. Either way the
// account row is created on demand and the ticket belongs to that id.
$token = wb14_get('pt', '');
$tokenUser = is_string($token) && $token !== '' ? wb14_token_user($token) : null;
if ($tokenUser) {
    $user = $tokenUser;
} else {
    list($userId, $userName) = wb14_mobile_identity();
    $user = wb14_ensure_user($userId, $userName);
}
if (!$user) {
    wb14_json(array('jobId' => 'nojobid', 'status' => 4, 'message' => 'No account'));
    exit;
}

// Reuse the token the launcher already issued: the client was started with it
// and the join script looks the user up by the same token.
if (!is_string($token) || $token === '' || !$tokenUser) {
    $token = wb14_token_create($user['id']);
}

// Query first, then the Games tab's cookie, then whatever the place stores.
$ip = wb14_get('ip', '');
if (!is_string($ip)) {
    $ip = '';
}
$ip = trim($ip);
if ($ip === '' && isset($_COOKIE['wb14_game_ip'])) {
    $ip = trim($_COOKIE['wb14_game_ip']);
}
if ($ip === '') {
    $ip = isset($game['ip']) ? trim($game['ip']) : '';
}
if ($ip !== '' && !preg_match('/^[A-Za-z0-9.\-]+$/', $ip)) {
    $ip = '';
}

// A place stores loopback when it is hosted on this PC. A device on the LAN
// cannot connect to its own loopback, so send it to the address it reached
// this server on instead.
$isLoopback = $ip === ''
    || $ip === '127.0.0.1'
    || $ip === '::1'
    || strcasecmp($ip, 'localhost') === 0;
if ($ip !== '' && $isLoopback && !wb14_is_local_request()) {
    $serverAddr = isset($_SERVER['SERVER_ADDR']) ? $_SERVER['SERVER_ADDR'] : '';
    if ($serverAddr !== '' && $serverAddr !== '::1') {
        $ip = $serverAddr;
    }
}

$portRaw = wb14_get('port', 0);
$port = is_scalar($portRaw) ? (int)$portRaw : 0;
if ($port <= 0 && isset($_COOKIE['wb14_game_port'])) {
    $port = (int)$_COOKIE['wb14_game_port'];
}
if ($port <= 0) {
    $port = (int)$game['port'];
}

$site = wb14_request_site_url();
$joinUrl = $site . ($is2019 ? '/game/join2019.php' : '/game/join2014.php')
    . '?placeId=' . (int)$game['id'] . '&pt=' . urlencode($token);

// TEMPORARY: pass the join-script signing diagnostics through.
foreach (array('sig', 'key', 'shape') as $extraKey) {
    $extraVal = wb14_get($extraKey, '');
    if (is_string($extraVal) && $extraVal !== '') {
        $joinUrl .= '&' . $extraKey . '=' . urlencode($extraVal);
    }
}
if ($ip !== '') {
    $joinUrl .= '&ip=' . urlencode($ip);
}
if ($port > 0) {
    $joinUrl .= '&port=' . (int)$port;
}
$joinUrl .= '&user=' . urlencode($user['username']);

wb14_json(array(
    'jobId'                => $is2019 ? wb14_random_token() : 'nojobid',
    'status'               => 2,
    'placeId'              => (int)$game['id'],
    'ip'                   => $ip,
    'port'                 => $port,
    'joinScriptUrl'        => $joinUrl,
    'authenticationUrl'    => $site . '/Login/Negotiate.ashx',
    'authenticationTicket' => $token,
    'message'              => '',
));
