<?php
/**
 * Login/Negotiate.ashx - the 2014 client's ticket login.
 *
 * The launcher hands the client a one-shot ticket with "-t". The client then
 * posts it here as ?suggest=..., and we turn it into a .ROBLOSECURITY cookie.
 * There is no password in the bundle: the site only listens on the player's
 * own machine (or LAN) and the only account is the one in config.ini.
 */

require_once __DIR__ . '/../inc/site.php';

$token = wb14_get('suggest', '');
if (!is_string($token) || $token === '') {
    header('HTTP/1.1 401 Unauthorized');
    exit();
}

$user = wb14_token_user($token);
if (!$user) {
    header('HTTP/1.1 401 Unauthorized');
    exit();
}

// The client stores this and sends it back on later requests. Keep it for the
// same 2h45m the original site used.
setcookie('ROBLOSECURITY', $token, time() + 9900, '/');
header('Content-Type: text/plain');
header('Cache-Control: no-store');
echo $token;
