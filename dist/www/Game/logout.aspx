<?php
/**
 * game/logout.aspx - clear the editor's login state.
 *
 * The bundle has no password login, so "logging out" only has to drop the
 * tickets the client may be holding. Studio expects an empty 200 response.
 */

require_once __DIR__ . '/../inc/site.php';

$expire = time() - 3600;
foreach (array('ROBLOSECURITY', '_ROBLOSECURITY', '.ROBLOSECURITY') as $name) {
    setcookie($name, '', $expire, '/');
    if (isset($_COOKIE[$name])) {
        unset($_COOKIE[$name]);
    }
}

if (session_id() !== '') {
    session_destroy();
}

header('Content-Type: text/plain');
header('Cache-Control: no-store');
