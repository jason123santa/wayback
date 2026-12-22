<?php
/**
 * asset/index.php - serves places, avatar items and cached Roblox assets.
 *
 * Lookup order:
 *   1. a map registered by the launcher (games.asset_file)
 *   2. a cached asset under dist\data\asset\<id>
 *   3. a live fetch from Roblox's asset delivery API
 *
 * The third step is what makes old hats, faces and textures work without
 * shipping them. config.ini controls whether the result is cached.
 *
 * A place stored as .rbxl.gz is decompressed into data\mapcache first: the
 * client has no idea what a gzip archive is.
 */

require_once __DIR__ . '/../inc/site.php';
require_once __DIR__ . '/../inc/assetfetch.php';
$conv = __DIR__ . '/../inc/assetconvert.php';
if (is_file($conv)) { require_once $conv; }

$get = array_change_key_case($_GET, CASE_LOWER);
$assetId = isset($get['id']) ? trim($get['id']) : '';
if ($assetId === '' && isset($get['assetversionid'])) {
    // Versioned requests are not modelled; the client falls back to ?id=.
    $assetId = '';
}

// Keep the id as a decimal string: modern clothing ids are past signed 32-bit
// and this PHP is 32-bit, so (int) would wrap them.
$assetId = wb14_asset_normalize_id($assetId);
if ($assetId === '') {
    header('HTTP/1.1 400 Bad Request');
    header('Content-Type: text/plain');
    echo 'Invalid asset ID.';
    exit;
}

$db = wb14_db();

/**
 * Places are only served to clients that are allowed to play them. On a LAN
 * every player has a different private address, so only enforce the exact-IP
 * match for clients on a public address.
 */
function wb14_is_lan_client($ip)
{
    if ($ip === '127.0.0.1' || $ip === '::1') {
        return true;
    }
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
        return false;
    }
    return filter_var(
        $ip,
        FILTER_VALIDATE_IP,
        FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
    ) === false;
}

function wb14_serve_file($path)
{
    if (!is_file($path)) {
        return false;
    }
    header('Content-Type: ' . wb14_asset_content_type($path));
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: no-store');
    readfile($path);
    return true;
}

/**
 * Serve an avatar item, rewriting roblox.com links inside XML wrappers so the
 * client fetches the textures from us instead of from Roblox.
 *
 * The replacement always uses the configured site address (wayback.ll) rather
 * than whatever host the request arrived on, so the XML the client receives is
 * the same no matter how it reached us.
 */
function wb14_serve_asset_file($path)
{
    $body = @file_get_contents($path);
    if ($body === false) {
        return false;
    }
    $body = wb14_asset_rewrite($body, WB14_SITE);
    header('Content-Type: ' . wb14_asset_type_from_bytes($body));
    header('Content-Length: ' . strlen($body));
    header('Cache-Control: no-store');
    echo $body;
    return true;
}

/**
 * Core scripts (health bar, player list, chat) are raw Lua files that the
 * client only accepts with the "rbxassetid" header and a signature over the
 * whole blob. Ordinary assets use a different envelope.
 */
function wb14_serve_core_script($path, $assetId)
{
    if (!is_file($path)) {
        return false;
    }
    $body = "\r\n--rbxassetid%" . $assetId . "%\r\n" . file_get_contents($path);
    header('Content-Type: text/plain');
    header('Cache-Control: no-store');
    echo wb14_sign($body);
    return true;
}

// Places and avatar items share /Asset/. Game ids are small; a 64-bit
// clothing id must never be cast to int on this 32-bit PHP.
$game = false;
if (!wb14_id_is_big($assetId)) {
    $game = wb14_game_by_place_id($assetId);
}

if ($game) {
    $clientIp = wb14_client_ip();
    if ($game['ip'] !== $clientIp && !wb14_is_lan_client($clientIp)) {
        header('HTTP/1.1 403 Forbidden');
        header('Content-Type: text/plain');
        echo 'Forbidden: this IP is not allowed to access this game asset.';
        exit;
    }

    $file = $game['asset_file'];
    if ($file !== '' && $file !== null && is_file($file)) {
        $readable = wb14_place_file($file);
        if ($readable !== false && wb14_serve_file($readable)) {
            exit;
        }
        if (wb14_place_is_compressed($file) || wb14_place_is_7z($file)) {
            header('HTTP/1.1 500 Internal Server Error');
            header('Content-Type: text/plain');
            echo 'Could not unpack place archive: ' . htmlspecialchars(basename($file));
            exit;
        }
    }

    // The map moved or was deleted after it was registered.
    header('HTTP/1.1 404 Not Found');
    header('Content-Type: text/plain');
    echo 'Place file not found: ' . htmlspecialchars(basename($file));
    exit;
}

// Core scripts live beside the asset cache, not in it: they are small, shipped
// with the bundle and always signed.
if (wb14_serve_core_script(__DIR__ . DIRECTORY_SEPARATOR . 'CoreScripts' . DIRECTORY_SEPARATOR . $assetId, $assetId)) {
    exit;
}

$cached = wb14_asset_path($assetId);
if (is_file($cached) && filesize($cached) > 0) {
    $body = @file_get_contents($cached);
    if ($body !== false && $body !== '') {
        // Convert legacy-incompatible modern formats (mesh v3/v4/v5 etc.) once.
        if (function_exists('wb14_asset_convert_legacy')) {
            $converted = wb14_asset_convert_legacy($body, $assetId);
            if ($converted !== $body) {
                $body = $converted;
                // Update cache with converted form so we don't reconvert.
                @file_put_contents($cached, $body);
            }
        }
        $body = wb14_asset_rewrite($body, WB14_SITE);
        header('Content-Type: ' . wb14_asset_type_from_bytes($body));
        header('Content-Length: ' . strlen($body));
        header('Cache-Control: no-store');
        echo $body;
        exit;
    }
}
$body = wb14_asset_fetch($assetId, false);
if ($body !== false) {
    // Shirt/pants/t-shirt/face/hat XML points at www.roblox.com; send the
    // client back to this server for the texture instead. Always the
    // configured site address, not the request host.
    $body = wb14_asset_rewrite($body, WB14_SITE);
    header('Content-Type: ' . wb14_asset_type_from_bytes($body));
    header('Content-Length: ' . strlen($body));
    header('Cache-Control: no-store');
    echo $body;
    exit;
}

header('HTTP/1.1 404 Not Found');
header('Content-Type: text/plain');
echo 'Asset ' . $assetId . ' not found';
