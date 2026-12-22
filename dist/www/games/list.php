<?php
/**
 * games/list.php - the Games tab the 2014 iOS client loads.
 *
 * The client opens /games/list in its web view. All this page has to do for
 * now is ask which game server to connect to: the phone cannot resolve
 * wayback.ll, so the address is typed in by hand. It also picks a saved avatar
 * or joins as a guest. Tapping Join stores that address and hands the place
 * over to the client, which reads the stored address when it asks
 * /Game/PlaceLauncher.ashx for a join script.
 */

require_once __DIR__ . '/../inc/mobile.php';

$db = wb14_db();

// Newest first: when the same port is used by more than one place the most
// recently set-up one is the one being hosted now.
$games = $db->query('SELECT * FROM games WHERE source_path IS NOT NULL ORDER BY updated_at DESC, row_id DESC')
    ->fetchAll(PDO::FETCH_ASSOC);

$serverIp = wb14_lan_ip();
$defaultPort = $games ? (int)$games[0]['port'] : (int)wb14_cfg('game', 'default_port', 53640);

$savedIp = isset($_COOKIE['wb14_game_ip']) ? trim($_COOKIE['wb14_game_ip']) : '';
if ($savedIp === '') {
    $savedIp = $serverIp;
}
$savedPort = isset($_COOKIE['wb14_game_port']) ? (int)$_COOKIE['wb14_game_port'] : 0;
if ($savedPort <= 0) {
    $savedPort = $defaultPort;
}

// Who to join as. The client's own Log In screen cannot reach a LAN server by
// name, so the identity is chosen here instead: the username and id are the
// two things the game actually uses.
list($savedUid, $savedUser) = wb14_mobile_identity();

// Saved avatars: every .ini in the avatar folder, plus any Kanvas .json. Guests
// always get the default avatar, so the picker is ignored for them.
$avatarFiles = wb14_avatar_list();
$savedAvatar = isset($_COOKIE['wb14_game_avatar']) ? trim($_COOKIE['wb14_game_avatar']) : '';
if (!in_array($savedAvatar, $avatarFiles, true)) {
    $savedAvatar = '';
}
$guestChecked = $savedUid < 0;

$notice = '';
if (isset($_COOKIE['wb14_avatar_warn'])) {
    $notice = trim($_COOKIE['wb14_avatar_warn']);
    setcookie('wb14_avatar_warn', '', time() - 3600, '/');
}

/**
 * Pick the place whose stored address matches what was typed. The map itself
 * comes from the game server, so any place works; matching keeps the name in
 * the join script right when the server is this PC.
 */
function wb14_place_for_address($games, $ip, $port)
{
    foreach ($games as $g) {
        if ((int)$g['port'] !== (int)$port) {
            continue;
        }
        $storedIp = isset($g['ip']) ? trim($g['ip']) : '';
        $isLocal = $storedIp === ''
            || $storedIp === '127.0.0.1'
            || $storedIp === '::1'
            || strcasecmp($storedIp, 'localhost') === 0;
        if ($isLocal || strcasecmp($storedIp, $ip) === 0) {
            return (int)$g['id'];
        }
    }
    return $games ? (int)$games[0]['id'] : 0;
}

/** A placeId handed in by the client, if it names a real place. */
function wb14_place_from_request($games, $placeId)
{
    foreach ($games as $g) {
        if ((int)$g['id'] === (int)$placeId) {
            return (int)$g['id'];
        }
    }
    return 0;
}

$requestedPlace = wb14_place_from_request($games, wb14_get('placeId', wb14_get('placeid', 0)));
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedPlace = wb14_place_from_request($games, wb14_post('placeId', 0));
    if ($postedPlace > 0) {
        $requestedPlace = $postedPlace;
    }
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $ip = isset($_POST['ip']) ? trim($_POST['ip']) : '';
    $port = isset($_POST['port']) ? (int)$_POST['port'] : 0;
    $username = isset($_POST['username']) ? trim($_POST['username']) : '';
    $userId = isset($_POST['id']) ? (int)$_POST['id'] : 0;

    $isGuest = isset($_POST['guest']) && $_POST['guest'] !== '' && $_POST['guest'] !== '0';
    $guestChecked = $isGuest;
    $avatar = isset($_POST['avatar']) ? trim($_POST['avatar']) : '';
    if (!in_array($avatar, $avatarFiles, true)) {
        $avatar = '';
    }
    $savedAvatar = $avatar;

    if ($ip === '' || preg_match('/\s/', $ip) || !preg_match('/^[A-Za-z0-9.\-]+$/', $ip)) {
        $error = 'Enter the server address.';
    } elseif ($port < 1 || $port > 65535) {
        $error = 'Enter a port between 1 and 65535.';
    } elseif ($isGuest) {
        // A guest is a negative id with no account row, so the name and id
        // typed above do not apply. Random per join keeps two guests apart.
        $userId = -mt_rand(100000000, 999999999);
        $username = 'Guest' . (-$userId);
    } elseif (!preg_match('/^[A-Za-z0-9_]{3,20}$/', $username)) {
        $error = 'Enter a username of 3 to 20 letters, numbers or underscores.';
    } elseif ($userId < 1) {
        $error = 'Enter a user ID of 1 or more.';
    } elseif ($avatar !== '') {
        // Loading a saved avatar (or importing Kanvas JSON) makes it the live
        // avatar, so the client and the launcher both show it next spawn.
        $loaded = wb14_avatar_load_named($avatar);
        if (!$loaded['ok']) {
            $error = $loaded['error'];
        } elseif (!empty($loaded['warnings'])) {
            setcookie('wb14_avatar_warn', implode("\n", $loaded['warnings']), time() + 300, '/');
        }
    }

    if ($error !== '') {
        $savedIp = $ip;
        $savedPort = $port;
        $savedUser = $username;
        $savedUid = $userId;
    } else {
        $placeId = $requestedPlace;
        if ($placeId <= 0) {
            $placeId = wb14_place_for_address($games, $ip, $port);
        }

        if ($placeId <= 0) {
            $error = 'No places are set up on this server yet.';
        } else {
            setcookie('wb14_game_ip', $ip, time() + 86400 * 30, '/');
            setcookie('wb14_game_port', (string)$port, time() + 86400 * 30, '/');
            setcookie('wb14_game_user', $username, time() + 86400 * 30, '/');
            setcookie('wb14_game_uid', (string)$userId, time() + 86400 * 30, '/');
            setcookie('wb14_game_avatar', $avatar, time() + 86400 * 30, '/');

            // /games/start is the URL the client watches for: it stops the web
            // view and launches the place. It asks PlaceLauncher.ashx for the
            // join script, which reads the cookies set above.
            //
            // Navigate there from the page instead of sending a 303. The old
            // iOS web view follows a server redirect internally without calling
            // its navigation delegate, so the app never sees the URL and shows
            // Apache's 404 page. A script/meta navigation does go through the
            // delegate, which cancels it and launches the game.
            //
            // The two clients look up the place id with different casing: iOS
            // reads "placeId" while the Android WebViewClient calls
            // Uri.getQueryParameter("placeid"), which is case-sensitive. Send
            // both so either client sees its own spelling.
            $startUrl = '/games/start?placeId=' . (int)$placeId
                . '&placeid=' . (int)$placeId;
            header('Content-Type: text/html; charset=utf-8');
            header('Cache-Control: no-store');
            ?>
<!DOCTYPE html><html><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta http-equiv="refresh" content="0;url=<?php echo htmlspecialchars($startUrl); ?>">
<script>window.location.replace(<?php echo json_encode($startUrl); ?>);</script>
<title>Starting</title></head><body>
<p>Starting game&hellip; <a href="<?php echo htmlspecialchars($startUrl); ?>">Continue</a></p>
</body></html>
<?php
            exit;
        }
    }
}

wb14_mobile_header('Games');
?>
<h2>Games</h2>

<?php if ($error !== ''): ?>
<div class="row"><div class="muted"><?php echo htmlspecialchars($error); ?></div></div>
<?php endif; ?>

<?php if ($notice !== ''): ?>
<div class="row"><div class="muted"><?php echo nl2br(htmlspecialchars($notice)); ?></div></div>
<?php endif; ?>

<form method="post" action="/games/list">
  <?php if ($requestedPlace > 0): ?>
  <input type="hidden" name="placeId" value="<?php echo (int)$requestedPlace; ?>">
  <?php endif; ?>
  <div class="row">
    <label class="muted">Server IP</label>
    <input type="text" name="ip" value="<?php echo htmlspecialchars($savedIp); ?>" autocapitalize="off" autocorrect="off">
    <label class="muted">Port</label>
    <input type="text" name="port" value="<?php echo (int)$savedPort; ?>" inputmode="numeric">
    <label class="muted">Username</label>
    <input type="text" name="username" value="<?php echo htmlspecialchars($savedUser); ?>" autocapitalize="off" autocorrect="off">
    <label class="muted">User ID</label>
    <input type="text" name="id" value="<?php echo (int)$savedUid; ?>" inputmode="numeric">
    <label class="muted">Avatar</label>
    <select name="avatar">
      <option value="">Current avatar</option>
      <?php foreach ($avatarFiles as $file): ?>
      <option value="<?php echo htmlspecialchars($file); ?>"<?php echo $file === $savedAvatar ? ' selected' : ''; ?>><?php echo htmlspecialchars($file); ?></option>
      <?php endforeach; ?>
    </select>
    <label class="muted"><input type="checkbox" name="guest" value="1" style="width:auto"<?php echo $guestChecked ? ' checked' : ''; ?>> Join as guest</label>
    <button type="submit">Join</button>
    <p class="muted">Type the IP and port shown on the host PC's launcher. Guests get a random ID and the default avatar.</p>
  </div>
</form>
<?php
wb14_mobile_footer();
