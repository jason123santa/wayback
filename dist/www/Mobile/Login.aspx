<?php
/**
 * Mobile/Login.aspx - passwordless log-in for the iOS client.
 *
 * There is exactly one account in the bundle, so there is nothing to type: a
 * real password would only be security theatre on a server that listens on the
 * player's own LAN. The device only has to reach the server by IP.
 */

require_once __DIR__ . '/../inc/mobile.php';

$cookie = isset($_COOKIE['ROBLOSECURITY']) ? $_COOKIE['ROBLOSECURITY'] : '';
$signedIn = $cookie !== '' && wb14_token_user($cookie);

// Already signed in: the Games tab is the only thing left to show.
if ($signedIn) {
    header('Location: /games/list');
    exit;
}

// A POST from the button, or ?auto=1 from a client that just wants a session.
if ($_SERVER['REQUEST_METHOD'] === 'POST' || wb14_get('auto', '') === '1') {
    $token = wb14_mobile_login_token();
    if ($token !== '') {
        setcookie('ROBLOSECURITY', $token, time() + 86400 * 30, '/');
    }
    header('Location: /games/list');
    exit;
}

$user = wb14_default_user();
wb14_mobile_header('Log In');
?>
<h2>Log In</h2>
<p class="muted">No password is needed on this server.</p>
<div class="row">
  <div class="name"><?php echo htmlspecialchars($user ? $user['username'] : 'Player'); ?></div>
  <div class="muted">The only account on this server.</div>
</div>
<form method="post" action="/Mobile/Login.aspx">
  <button type="submit">Log In</button>
</form>
<?php
wb14_mobile_footer();
