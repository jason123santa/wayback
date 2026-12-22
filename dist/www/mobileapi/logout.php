<?php
/**
 * mobileapi/logout - the iOS client's Log Out button.
 *
 * The bundle has no sessions to destroy; dropping the sign-in cookie is the
 * whole log-out. The client shows its Games tab again straight away, and the
 * passwordless Games page serves that without a cookie.
 */

if (isset($_COOKIE['ROBLOSECURITY'])) {
    setcookie('ROBLOSECURITY', '', time() - 3600, '/');
}

header('Content-Type: application/json');
header('Cache-Control: no-store');
echo '{}';
