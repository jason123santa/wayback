<?php
/**
 * game/join2016.php - the join script the 2016 desktop client runs.
 *
 * The 2016 client (0.271.x) uses the newer signed JSON join script instead of
 * the 2014 Lua payload. The envelope is the same one the 2019 client uses:
 *
 *   --rbxsig%<base64 sha1 signature>%\r\n<json>
 *
 * The signature covers the leading CRLF and the JSON text. CharacterAppearance
 * points at CharacterFetch.ashx, which returns the BodyColors URL and the worn
 * item ids separated by semicolons.
 */

require_once __DIR__ . '/../inc/android2016.php';

function wb14_uuid2016()
{
    $hex = wb14_random_token();
    $hex = substr($hex, 0, 32);
    return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-'
        . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-'
        . substr($hex, 20, 12);
}

$playerToken = wb14_get('pt', '');
if (!is_string($playerToken) || $playerToken === '') {
    header('HTTP/1.1 400 Bad Request');
    die('Invalid PlayerToken');
}

$user = wb14_token_user($playerToken);
if (!$user) {
    header('HTTP/1.1 401 Unauthorized');
    die('Invalid PlayerToken');
}

$accountId = (int)$user['id'];
$userId = $accountId;
// A local desktop host auto-launches its own 2016L player using this same
// account. Roblox allows only one Player object per UserId in a game, so a
// mobile client signing in as the same account would collide with the host's
// local player. Give mobile joins a distinct in-game UserId while keeping the
// real account for avatar/appearance lookups.
$device = wb14_get('device', '');
$isAndroidJoin = is_string($device) && strcasecmp($device, 'android') === 0;
if ($isAndroidJoin) {
    $userId = 1000000 + $accountId;
}
$appearanceUserId = $accountId;

// The account row is the source of truth for the in-game name. Ignore any
// stale "user" query value so a renamed account cannot rejoin (or reuse a
// cached join URL) under its previous name. The in-game Player.Name is the
// exact WayBack username, with no suffix.
$username = preg_replace('/[^A-Za-z0-9_]/', '', (string)$user['username']);
if ($username === '') {
    $username = 'Player';
}
if ($isAndroidJoin) {
    $username = wb14_mobile_ingame_name($username);
} else {
    $username = substr($username, 0, 20);
}

$placeId = wb14_get('placeId', '');
if (!ctype_digit((string)$placeId) || (int)$placeId <= 0) {
    header('HTTP/1.1 400 Bad Request');
    die('placeId missing');
}

$db = wb14_db();
$game = wb14_game_by_place_id($placeId);
if (!$game) {
    header('HTTP/1.1 404 Not Found');
    die('Game not found');
}

$stmt = $db->prepare('UPDATE games SET vis = vis + 1 WHERE row_id = :row');
$stmt->execute(array(':row' => $game['row_id']));
if ($accountId > 0) {
    $stmt = $db->prepare('UPDATE users SET visits = visits + 1 WHERE id = :uid');
    $stmt->execute(array(':uid' => $accountId));
}

$port = (int)$game['port'];
if ($port < 1 || $port > 65535) {
    $port = 53640;
}

// A stored address other than loopback means the game server runs elsewhere.
// Loopback means "this machine": use the address the client reached us on, so
// a LAN player is not sent to their own loopback interface.
$storedIp = isset($game['ip']) ? trim($game['ip']) : '';
$isLocal = $storedIp === ''
    || $storedIp === '127.0.0.1'
    || $storedIp === '::1'
    || strcasecmp($storedIp, 'localhost') === 0;

if ($isLocal) {
    $ip = isset($_SERVER['SERVER_ADDR']) ? $_SERVER['SERVER_ADDR'] : '';
    if ($ip === '' || $ip === '::1' || $ip === null) {
        // PHP's built-in server and a loopback Host header don't expose a
        // useful SERVER_ADDR in every SAPI; fall back to the configured host.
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
if ($days < 1) {
    $days = 1;
}
$membership = isset($user['MembershipType']) ? $user['MembershipType'] : 'None';
if (!is_string($membership) || $membership === '') {
    $membership = 'None';
}

$site = wb14_request_site_url(true);
$gameId = (int)$game['id'];

$join = array(
    'ClientPort'                  => 0,
    'MachineAddress'              => $ip,
    'ServerPort'                  => $port,
    'PingUrl'                     => '',
    'PingInterval'                => 30,
    'UserName'                    => $username,
    'DisplayName'                 => $username,
    'LocaleId'                    => 'en-us',
    'UserId'                      => $userId,
    'SuperSafeChat'               => false,
    'CharacterAppearance'         => $site . '/Asset/CharacterFetch.ashx?userId=' . $appearanceUserId
                                     . '&placeId=' . $gameId,
    'characterAppearanceId'       => 0,
    'ClientTicket'                => '',
    'GameId'                      => $gameId,
    'PlaceId'                     => $gameId,
    'UniverseId'                  => $gameId,
    'MeasurementUrl'              => '',
    'WaitingForCharacterGuid'     => wb14_uuid2016(),
    'BaseUrl'                     => $site . '/',
    'ChatStyle'                   => 'ClassicAndBubble',
    'GameChatType'                => 'AllUsers',
    'VendorId'                    => 0,
    'ScreenShotInfo'              => '',
    'VideoInfo'                   => '',
    'CreatorId'                   => 1,
    'CreatorTypeEnum'             => 'User',
    'MembershipType'              => $membership,
    'AccountAge'                  => $days,
    'CookieStoreFirstTimePlayKey' => 'rbx_evt_ftp',
    'CookieStoreFiveMinutePlayKey'=> 'rbx_evt_fmp',
    'CookieStoreEnabled'          => false,
    'IsRobloxPlace'               => true,
    'GenerateTeleportJoin'        => false,
    'IsUnknownOrUnder13'          => false,
    'SessionId'                   => wb14_uuid2016(),
    'DataCenterId'                => 0,
    'BrowserTrackerId'            => 0,
    'UsePortraitMode'             => false,
    'FollowUserId'                => 0,
    'SeleniumTestMode'            => false,
);

$json = json_encode($join, JSON_UNESCAPED_SLASHES);

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
echo wb14_sign("\r\n" . $json);
