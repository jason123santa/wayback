<?php
/**
 * game/join2019.php - the join script the 2019 client runs to enter a place.
 *
 * Unlike the 2014 client, which runs a Lua payload, the 2019 client expects a
 * JSON document signed with the site key:
 *
 *   --rbxsig%<base64 sha1 signature>%<json>
 *
 * MachineAddress/ServerPort point at the RCCService game server; everything
 * else tells the client who it is and where the site lives. The field list
 * matches what RBLXHub's 2019 join script sends, which is what this client
 * build was made against.
 */

require_once __DIR__ . '/../inc/site.php';

// TEMPORARY: record what the client sends when it fetches the join script.
$wbReqDump = array('uri' => isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '');
foreach ($_SERVER as $wbK => $wbV) {
    if (strpos($wbK, 'HTTP_') === 0) {
        $wbReqDump[$wbK] = $wbV;
    }
}
@file_put_contents(WB14_DIST . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR
    . 'join2019-req.txt', print_r($wbReqDump, true) . "\n", FILE_APPEND);

// TEMPORARY: ?sig=slow delays the join script so we can see whether the client
// is actually waiting for it.
if (wb14_get('sig', '') === 'slow') {
    sleep(6);
}

$playerToken = wb14_get('pt', '');
if (!is_string($playerToken) || $playerToken === '') {
    die('Invalid PlayerToken');
}

$user = wb14_token_user($playerToken);
if (!$user) {
    die('Invalid PlayerToken');
}

$userId = (int)$user['id'];
$username = preg_replace('/[^A-Za-z0-9_]/', '', $user['username']);
if ($username === '') {
    $username = 'Player';
}

// The Games tab can override the name shown in game; the id still comes from
// the ticket, which is what the avatar and visits are keyed on.
$displayName = wb14_get('user', '');
if (is_string($displayName)) {
    $displayName = preg_replace('/[^A-Za-z0-9_]/', '', $displayName);
    if ($displayName !== '') {
        $username = substr($displayName, 0, 20);
    }
}

$placeId = wb14_get('placeId', '');
if (!ctype_digit((string)$placeId) || (int)$placeId <= 0) {
    die('placeId missing');
}

$db = wb14_db();
$game = wb14_game_by_place_id($placeId);
if (!$game) {
    die('Game not found');
}

$stmt = $db->prepare('UPDATE games SET vis = vis + 1 WHERE row_id = :row');
$stmt->execute(array(':row' => $game['row_id']));
if ($userId > 0) {
    $stmt = $db->prepare('UPDATE users SET visits = visits + 1 WHERE id = :uid');
    $stmt->execute(array(':uid' => $userId));
}

$port = (int)$game['port'];
if ($port < 1 || $port > 65535) {
    $port = 53640;
}

// A stored address other than loopback means the game server runs on another
// PC. Loopback means "this machine": use the address the client reached this
// page on, so a LAN player is not sent to their own machine.
$storedIp = isset($game['ip']) ? trim($game['ip']) : '';
$isLocal = $storedIp === ''
    || $storedIp === '127.0.0.1'
    || $storedIp === '::1'
    || strcasecmp($storedIp, 'localhost') === 0;

if ($isLocal) {
    $ip = isset($_SERVER['SERVER_ADDR']) ? $_SERVER['SERVER_ADDR'] : '';
    if ($ip === '' || $ip === '::1' || $ip === null) {
        $ip = '127.0.0.1';
    }
} else {
    $ip = $storedIp;
}

$queryIp = wb14_get('ip', '');
if (is_string($queryIp)) {
    $queryIp = trim($queryIp);
    if ($queryIp !== '' && preg_match('/^[A-Za-z0-9.\-]+$/', $queryIp)) {
        $ip = $queryIp;
    }
}
$queryPort = (int)wb14_get('port', 0);
if ($queryPort >= 1 && $queryPort <= 65535) {
    $port = $queryPort;
}

$createdAt = strtotime($user['created_at']);
$days = $createdAt ? (int)floor((time() - $createdAt) / 86400) : 0;
$membership = isset($user['MembershipType']) ? $user['MembershipType'] : 'None';
if (!is_string($membership) || $membership === '') {
    $membership = 'None';
}

$site = wb14_request_site_url();
$gameId = (int)$game['id'];

$session = sprintf(
    '%s|00000000-0000-0000-0000-000000000000|0|%s|8|%s|0|null|null',
    '39412c34-2f9b-436f-b19d-b8db90c2e186',
    $ip,
    date('c')
);

$join = array(
    'ClientPort'             => 0,
    'MachineAddress'         => $ip,
    'ServerPort'             => (string)$port,
    'PingUrl'                => '',
    'PingInterval'           => 20,
    'UserName'               => $username,
    'SeleniumTestMode'       => true,
    'UserId'                 => $userId,
    'SuperSafeChat'          => false,
    'CharacterAppearance'    => $site . '/v1.1/avatar-fetch/?placeId=' . $gameId
                                . '&userId=' . $userId,
    'ClientTicket'           => '',
    'GameId'                 => $gameId,
    'PlaceId'                => $gameId,
    'MeasurementUrl'         => '',
    'WaitingForCharacterGuid'=> '26eb3e21-aa80-475b-a777-b43c3ea5f7d2',
    'BaseUrl'                => $site,
    'ChatStyle'              => 'ClassicAndBubble',
    'GameChatType'           => 'AllUsers',
    'VendorId'               => 0,
    'ScreenShotInfo'         => '',
    'VideoInfo'              => '',
    'CreatorId'              => 1,
    'CreatorTypeEnum'        => 'User',
    'MembershipType'         => $membership,
    'AccountAge'             => $days,
    'CookieStoreFirstTimePlayKey' => 'rbx_evt_ftp',
    'CookieStoreFiveMinutePlayKey'=> 'rbx_evt_fmp',
    'CookieStoreEnabled'     => true,
    'IsRobloxPlace'          => true,
    'GenerateTeleportJoin'   => false,
    'IsUnknownOrUnder13'     => false,
    'SessionId'              => $session,
    'DataCenterId'           => 0,
    'UniverseId'             => $gameId,
    'BrowserTrackerId'       => 0,
    'UsePortraitMode'        => false,
    'FollowUserId'           => 0,
    'characterAppearanceId'  => $userId,
);

// TEMPORARY: ?v=<name> tweaks individual fields so the launcher can be tested
// against this client build without editing the file between runs.
$variant = wb14_get('v', '');
if ($variant === 'ticket') {
    $join['ClientTicket'] = $playerToken;
} elseif ($variant === 'nosel') {
    $join['SeleniumTestMode'] = false;
} elseif ($variant === 'both') {
    $join['ClientTicket'] = $playerToken;
    $join['SeleniumTestMode'] = false;
} elseif ($variant === 'noid') {
    unset($join['characterAppearanceId']);
} elseif ($variant === 'gid3') {
    $join['GameId'] = 3;
    $join['UniverseId'] = 3;
}

$json = json_encode($join, JSON_UNESCAPED_SLASHES);

// TEMPORARY: emit the reference (RBLXHub) join script shape verbatim, with the
// same leading/trailing newlines, signed with the reference key.
if (wb14_get('shape', '') === 'ref') {
    $refJson = '{"ClientPort":0,"MachineAddress":"' . $ip . '","ServerPort":"' . $port . '"'
        . ',"PingUrl":"","PingInterval":20,"UserName":"' . $username . '"'
        . ',"SeleniumTestMode":true,"UserId":' . $userId
        . ',"SuperSafeChat":false'
        . ',"CharacterAppearance":"' . $site . '/v1.1/avatar-fetch/?placeId=1818&userId=' . $userId . '"'
        . ',"ClientTicket":"","GameId":3,"PlaceId":1818'
        . ',"MeasurementUrl":"","WaitingForCharacterGuid":"26eb3e21-aa80-475b-a777-b43c3ea5f7d2"'
        . ',"BaseUrl":"' . $site . '","ChatStyle":"ClassicAndBubble","GameChatType":"AllUsers"'
        . ',"VendorId":0,"ScreenShotInfo":"","VideoInfo":"","CreatorId":1,"CreatorTypeEnum":"User"'
        . ',"MembershipType":"None","AccountAge":3000000'
        . ',"CookieStoreFirstTimePlayKey":"rbx_evt_ftp","CookieStoreFiveMinutePlayKey":"rbx_evt_fmp"'
        . ',"CookieStoreEnabled":true,"IsRobloxPlace":true,"GenerateTeleportJoin":false'
        . ',"IsUnknownOrUnder13":false'
        . ',"SessionId":"39412c34-2f9b-436f-b19d-b8db90c2e186|00000000-0000-0000-0000-000000000000|0|'
        . $ip . '|8|' . date('c') . '|0|null|null"'
        . ',"DataCenterId":0,"UniverseId":3,"BrowserTrackerId":0,"UsePortraitMode":false'
        . ',"FollowUserId":0,"characterAppearanceId":9999999999999999999999999999999999999999999}';
    $data = "\n\n" . $refJson . "\n\n";
    $pkey = openssl_pkey_get_private(
        file_get_contents(WB14_SECRET . DIRECTORY_SEPARATOR . 'PrivateKeyRef.pem'));
    $signature = '';
    openssl_sign($data, $signature, $pkey, OPENSSL_ALGO_SHA1);
    header('Content-Type: text/plain');
    echo '--rbxsig' . sprintf('%%%s%%%s', base64_encode($signature), $data);
    exit;
}

header('Content-Type: text/plain');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

// TEMPORARY diagnostic hook: ?sig=sha1|sha2|none|500|empty&key=ours|ref
$sigMode = wb14_get('sig', 'sha1');
if ($sigMode === '500') {
    header('HTTP/1.1 500 Internal Server Error');
    echo 'boom';
} elseif ($sigMode === 'empty') {
    echo '';
} elseif ($sigMode === 'none') {
    echo $json;
} else {
    $algo = ($sigMode === 'sha2') ? OPENSSL_ALGO_SHA256 : OPENSSL_ALGO_SHA1;
    $tag = ($sigMode === 'sha2') ? '--rbxsig2%' : '--rbxsig%';
    $keyName = wb14_get('key', 'ours');
    $keyFile = WB14_SECRET . DIRECTORY_SEPARATOR
        . ($keyName === 'ref' ? 'PrivateKeyRef.pem' : 'PrivateKey.pem');
    $pkey = openssl_pkey_get_private(file_get_contents($keyFile));
    $signature = '';
    if ($pkey === false || !openssl_sign($json, $signature, $pkey, $algo)) {
        header('HTTP/1.1 500 Internal Server Error');
        die('sign failed');
    }
    echo $tag . base64_encode($signature) . '%' . $json;
}
