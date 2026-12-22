<?php
/**
 * Shared helpers for the 2016 Android client (2.271.x).
 *
 * The Android shell derives api./clientsettings.api./www. hosts from its base
 * URL, so the sign-in cookie must be valid across *.wayback.ll. The WebView
 * cookie store is copied into libcurl's jar by the native shell on every
 * response, and libcurl trims the first label of the domain when the cookie
 * is loaded. A parent-domain cookie therefore works on the API, www, and
 * native join requests alike.
 */

require_once __DIR__ . '/site.php';

/** Set the login cookie for every wayback.ll subdomain when possible. */
function wb14_auth_cookie_2016($token)
{
    $host = isset($_SERVER['HTTP_HOST']) ? trim($_SERVER['HTTP_HOST']) : '';
    $host = preg_replace('/:\d+$/', '', $host);
    $domain = '';
    if ($host === 'wayback.ll' || substr($host, -11) === '.wayback.ll') {
        $domain = '.wayback.ll';
    }
    $secure = (wb14_request_scheme() === 'https');
    setcookie('ROBLOSECURITY', $token, time() + 86400 * 30, '/', $domain, $secure, true);
}

/**
 * The in-game name used by an Android join for a WayBack account. The player
 * should appear under the exact username they signed in with, so no suffix is
 * added. (The join script still gives the phone a distinct UserId so it can
 * share a hosted game with the desktop player using the same account.)
 */
function wb14_mobile_ingame_name($username)
{
    $name = preg_replace('/[^A-Za-z0-9_]/', '', (string)$username);
    if ($name === '') {
        $name = 'Player';
    }
    return substr($name, 0, 20);
}

/** The signed-in account from a cookie, falling back to the bundle account. */
function wb14_mobile_user_2016()
{
    $cookie = isset($_COOKIE['ROBLOSECURITY']) ? $_COOKIE['ROBLOSECURITY'] : '';
    if ($cookie !== '') {
        $user = wb14_token_user($cookie);
        if ($user) {
            return $user;
        }
    }
    return wb14_default_user();
}

/** Origin (scheme + host) for this request, including HTTPS. */
function wb14_site_url_2016()
{
    return wb14_request_site_url(true);
}

/** True for the shipped 2.271 Android shell's native HTTP client. */
function wb14_is_android_2016_ua($ua)
{
    if (!is_string($ua) || $ua === '') {
        return false;
    }
    if (stripos($ua, 'RobloxAndroidClient') !== false) {
        return true;
    }
    return (bool)preg_match('/ROBLOX Android App 2\.(27[0-9]|28[0-9])/i', $ua);
}

function wb14_json_2016($data, $status = 200)
{
    if ($status !== 200) {
        header('HTTP/1.1 ' . (int)$status . ' ' . ($status === 400 ? 'Bad Request' : 'Forbidden'));
    }
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
}
