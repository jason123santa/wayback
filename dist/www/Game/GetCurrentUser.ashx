<?php
/**
 * game/GetCurrentUser.ashx - "who is logged in?" for the 2014 editor.
 *
 * Answers with a bare numeric user id, exactly like the original site. The
 * editor has no login dialog in this bundle: when it presents a valid
 * .ROBLOSECURITY ticket we use that account, otherwise we fall back to the
 * single account in config.ini so Studio is always usable.
 *
 * PHP 5.4: no ??, no scalar type hints.
 */

require_once __DIR__ . '/../inc/site.php';

header('Content-Type: text/plain');
header('Cache-Control: no-store');

$token = '';
$names = array('ROBLOSECURITY', '_ROBLOSECURITY', '.ROBLOSECURITY');
foreach ($names as $name) {
    if (isset($_COOKIE[$name]) && is_string($_COOKIE[$name]) && $_COOKIE[$name] !== '') {
        $token = $_COOKIE[$name];
        break;
    }
}

$id = 0;
if ($token !== '') {
    $user = wb14_token_user($token);
    if ($user) {
        $id = (int)$user['id'];
    }
}

if ($id === 0) {
    $user = wb14_default_user();
    if ($user) {
        $id = (int)$user['id'];
    }
}

echo $id;
