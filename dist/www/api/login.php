<?php
/**
 * API login for the 2016 Android client (POST /login/v1 and /v2/login).
 *
 * The bundle has one passwordless account, so any non-empty credentials are
 * accepted. login/v1 expects {"UserInfo":{...},"userId":N}; v2 only uses the
 * top-level userId and then calls /users/account-info and /my/balance.
 */

require_once __DIR__ . '/../inc/android2016.php';

$username = isset($_POST['username']) ? trim($_POST['username']) : '';
$password = isset($_POST['password']) ? trim($_POST['password']) : '';

if ($username === '' || $password === '') {
    wb14_json_2016(array('message' => 'Credentials'), 400);
    exit;
}

$db = wb14_db();

// The bundle is passwordless, but the submitted username is still the name
// the player wants to use. If it matches an existing account, sign in to that
// account. Otherwise rename the active account (preserving its avatar/items).
$username = preg_replace('/[^A-Za-z0-9_]/', '', $username);
if (strlen($username) < 3 || strlen($username) > 20) {
    wb14_json_2016(array('message' => 'Credentials'), 400);
    exit;
}

$stmt = $db->prepare('SELECT * FROM users WHERE lower(username) = lower(:n) LIMIT 1');
$stmt->execute(array(':n' => $username));
$user = $stmt->fetch(PDO::FETCH_ASSOC);

if ($user) {
    wb14_set_active_user_id((int)$user['id']);
} else {
    $active = wb14_default_user();
    if (!$active) {
        wb14_json_2016(array('message' => 'AccountNotApproved'), 403);
        exit;
    }
    $stmt = $db->prepare('UPDATE users SET username = :n WHERE id = :id');
    $stmt->execute(array(':n' => $username, ':id' => (int)$active['id']));
    $user = wb14_user($active['id']);
}

if (!$user) {
    wb14_json_2016(array('message' => 'AccountNotApproved'), 403);
    exit;
}

$token = wb14_token_create($user['id']);
wb14_auth_cookie_2016($token);

$site = wb14_site_url_2016();
$thumbnail = $site . '/images/Icons/roblox-icon-round-tiny.jpg';

wb14_json_2016(array(
    'userId'   => (int)$user['id'],
    'UserInfo' => array(
        'UserID'                  => (int)$user['id'],
        'userId'                  => (int)$user['id'],
        'UserName'                => $user['username'],
        'RobuxBalance'            => 0,
        'TicketsBalance'          => 0,
        'IsAnyBuildersClubMember' => false,
        'ThumbnailUrl'            => $thumbnail,
    ),
));
