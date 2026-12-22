<?php
/**
 * Shared chrome for the small HTML pages the mobile client loads.
 * Kept deliberately plain: the 2014 iOS web view is an old WebKit build.
 */

require_once __DIR__ . '/site.php';

function wb14_mobile_header($title)
{
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
    echo '<!DOCTYPE html><html><head><meta charset="utf-8">';
    echo '<meta http-equiv="Cache-Control" content="no-store, no-cache, must-revalidate">';
    echo '<meta http-equiv="Pragma" content="no-cache">';
    echo '<meta http-equiv="Expires" content="0">';
    echo '<meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<title>' . htmlspecialchars($title) . '</title>';
    echo '<style>';
    echo 'body{font-family:-apple-system,Helvetica,Arial,sans-serif;margin:0;background:#fff;color:#222}';
    echo '.bar{background:#3F48CC;color:#fff;padding:10px 14px;font-size:20px;font-weight:bold}';
    echo '.wrap{padding:14px}';
    echo 'h2{font-size:16px;margin:18px 0 8px}';
    echo '.row{background:#f2f2f2;border:1px solid #d8d8d8;padding:10px;margin-bottom:8px}';
    echo '.name{font-weight:bold}';
    echo '.muted{color:#666;font-size:12px}';
    echo 'input{font-size:16px;padding:6px;width:100%;box-sizing:border-box;margin-bottom:8px}';
    echo 'button{font-size:16px;padding:8px 16px;background:#22B14C;color:#fff;border:0;border-radius:3px}';
    echo 'a.btn{display:inline-block;background:#22B14C;color:#fff;text-decoration:none;padding:8px 16px;border-radius:3px}';
    echo '</style></head><body>';
    echo '<div class="bar">WayBack</div><div class="wrap">';
}

function wb14_mobile_footer()
{
    echo '</div></body></html>';
}

/** The account the mobile client is signed in as, or null. */
function wb14_mobile_user()
{
    $cookie = isset($_COOKIE['ROBLOSECURITY']) ? $_COOKIE['ROBLOSECURITY'] : '';
    $user = wb14_token_user($cookie);
    if ($user) {
        return $user;
    }
    // The bundle is passwordless: a request with no cookie is still "logged
    // in" as the single configured account.
    return wb14_default_user();
}

function wb14_mobile_login_token()
{
    $user = wb14_default_user();
    if (!$user) {
        return '';
    }
    $cookie = isset($_COOKIE['ROBLOSECURITY']) ? $_COOKIE['ROBLOSECURITY'] : '';
    if ($cookie !== '' && wb14_token_user($cookie)) {
        return $cookie;
    }
    return wb14_token_create($user['id']);
}

/**
 * The username and id the Games tab last asked to join as.
 *
 * The iOS client has no password field to fill in, so the Games tab asks for
 * the two things that make up an identity instead. They default to the
 * launcher's account and are remembered in cookies after the first join.
 */
function wb14_mobile_identity()
{
    $username = isset($_COOKIE['wb14_game_user']) ? trim($_COOKIE['wb14_game_user']) : '';
    if ($username === '') {
        $username = (string)wb14_cfg('account', 'username', 'Player');
    }
    $username = preg_replace('/[^A-Za-z0-9_]/', '', $username);
    if ($username === '') {
        $username = 'Player';
    }

    $userId = isset($_COOKIE['wb14_game_uid']) ? (int)$_COOKIE['wb14_game_uid'] : 0;
    if ($userId === 0) {
        $userId = (int)wb14_cfg('account', 'user_id', 1);
    }
    if ($userId === 0) {
        $userId = 1;
    }

    return array($userId, $username);
}

/**
 * Fetch the user row for an id, creating it with default colours if this is a
 * new id. An existing row is never renamed: the launcher's account keeps the
 * name it was given, and the Games tab's name is only the join-time display
 * name.
 */
function wb14_ensure_user($userId, $username)
{
    // Guests have no row: the site invents a name and the default avatar.
    if ((int)$userId < 0) {
        return wb14_guest_user((int)$userId);
    }

    $db = wb14_db();

    $stmt = $db->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
    $stmt->execute(array(':id' => (int)$userId));
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($user) {
        return $user;
    }

    $stmt = $db->prepare(
        'INSERT INTO users
            (id, username, MembershipType, created_at, visits,
             headcolor, torsocolor, rightarmcolor, leftarmcolor, rightlegcolor, leftlegcolor, description)
         VALUES
            (:id, :u, "None", :d, 0, 24, 194, 24, 24, 37, 37, "")'
    );
    $stmt->execute(array(
        ':id' => (int)$userId,
        ':u'  => $username,
        ':d'  => date('Y-m-d H:i:s'),
    ));

    $stmt = $db->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
    $stmt->execute(array(':id' => (int)$userId));
    return $stmt->fetch(PDO::FETCH_ASSOC);
}
