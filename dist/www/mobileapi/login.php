<?php
/**
 * mobileapi/login - the iOS client's Log In button.
 *
 * The bundle has a single account and no password on it, so any non-empty
 * password is accepted: the client's form insists on one, and a real check
 * would only lock the owner out of their own LAN server. The reply is the
 * shape the 2014 client parses, and the sign-in cookie is the same one the
 * web pages use.
 */

require_once __DIR__ . '/../inc/mobile.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

$username = isset($_POST['username']) ? trim($_POST['username']) : '';
$password = isset($_POST['password']) ? trim($_POST['password']) : '';

if ($username === '' || $password === '') {
    echo json_encode(array('Status' => 'MissingRequiredField'), JSON_UNESCAPED_SLASHES);
    exit;
}

$user = wb14_default_user();
if (!$user) {
    echo json_encode(array('Status' => 'AccountNotApproved'), JSON_UNESCAPED_SLASHES);
    exit;
}

$token = wb14_token_create($user['id']);
setcookie('ROBLOSECURITY', $token, time() + 86400 * 30, '/');

$site = wb14_request_site_url();
$thumbnail = $site . '/images/Icons/roblox-icon-round-tiny.jpg';

echo json_encode(array(
    'Status'   => 'OK',
    'UserInfo' => array(
        'UserID'                  => (int)$user['id'],
        'UserName'                => $user['username'],
        'RobuxBalance'            => 0,
        'TicketsBalance'          => 0,
        'IsAnyBuildersClubMember' => false,
        'ThumbnailUrl'            => $thumbnail,
    ),
), JSON_UNESCAPED_SLASHES);
