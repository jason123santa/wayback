<?php
/**
 * WayBack14 launcher bundle - shared helpers.
 *
 * PHP 5.4 compatible: no ??, no type hints, no arrow functions.
 */

require_once __DIR__ . '/../cfg/config.php';
require_once __DIR__ . '/../cfg/db.php';
require_once __DIR__ . '/avatar.php';
require_once __DIR__ . '/archive.php';

/**
 * Sign a Lua script the way the 2014 client expects:
 *   --rbxsig%<base64 sha1 signature>%<script>
 */
function wb14_sign($script)
{
    $keyFile = WB14_SECRET . DIRECTORY_SEPARATOR . 'PrivateKey.pem';
    if (!is_file($keyFile)) {
        header('HTTP/1.1 500 Internal Server Error');
        die('Private key not found. Expected: ' . $keyFile);
    }
    $key = file_get_contents($keyFile);
    $signature = '';
    $pkey = openssl_pkey_get_private($key);
    if ($pkey === false || !openssl_sign($script, $signature, $pkey, OPENSSL_ALGO_SHA1)) {
        header('HTTP/1.1 500 Internal Server Error');
        die('Failed to sign script.');
    }
    return '--rbxsig%' . base64_encode($signature) . '%' . $script;
}

/**
 * Base URL this request actually arrived on.
 *
 * The 2014 PC client always asks for http://wayback.ll, which is fine on the
 * machine that has the hosts entries. A phone or tablet on the LAN cannot
 * resolve that name, so it reaches the server by IP instead; every link the
 * server hands back then has to use the same IP or the device chases a name
 * it cannot look up.
 */
function wb14_request_site_url($useRequestScheme = false)
{
    $host = isset($_SERVER['HTTP_HOST']) ? trim($_SERVER['HTTP_HOST']) : '';
    if ($host === '' || !preg_match('/^[A-Za-z0-9.\-]+(:\d+)?$/', $host)) {
        return WB14_SITE;
    }
    $scheme = 'http';
    if ($useRequestScheme) {
        $scheme = wb14_request_scheme();
    }
    return $scheme . '://' . $host;
}

/** The host name (and port, if any) this request arrived on, or the default. */
function wb14_request_host()
{
    $host = isset($_SERVER['HTTP_HOST']) ? trim($_SERVER['HTTP_HOST']) : '';
    if ($host === '' || !preg_match('/^[A-Za-z0-9.\-]+(:\d+)?$/', $host)) {
        return wb14_host();
    }
    return $host;
}

/** "https" when this request came in over TLS, otherwise "http". */
function wb14_request_scheme()
{
    if (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off') {
        return 'https';
    }
    if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO'])
        && strtolower(trim($_SERVER['HTTP_X_FORWARDED_PROTO'])) === 'https') {
        return 'https';
    }
    return 'http';
}

/**
 * Finish a buffered Lua response: swap the canonical host for the address the
 * request came in on (so a non-default port and a LAN client both work), sign
 * it and send it.
 */
function wb14_finish_lua($body)
{
    $body = str_replace('http://wayback.ll', wb14_request_site_url(), $body);
    $data = "\r\n" . $body;
    header('Content-Type: text/plain');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    echo wb14_sign($data);
}

function wb14_json($data)
{
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
}

function wb14_user($id)
{
    $db = wb14_db();
    $stmt = $db->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
    $stmt->execute(array(':id' => (int)$id));
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

/**
 * A guest has a negative id and no row in users.
 *
 * Kanvas used a negative player id for guests, and the 2014 client passes
 * player.userId through unchanged, so a negative id reaches the game server
 * without needing a fake account. Everything that needs a user row (visits,
 * persistence) simply finds nothing for a guest.
 */
function wb14_guest_user($id)
{
    $id = (int)$id;
    $number = $id < 0 ? -$id : $id;
    return array(
        'id'           => $id,
        'username'     => 'Guest' . $number,
        'MembershipType' => 'None',
        'created_at'   => date('Y-m-d H:i:s'),
        'visits'       => 0,
        'headcolor'    => 24,
        'torsocolor'   => 194,
        'rightarmcolor'=> 24,
        'leftarmcolor' => 24,
        'rightlegcolor'=> 37,
        'leftlegcolor' => 37,
        'description'  => '',
    );
}

/**
 * The id of the account the launcher is currently acting as.
 *
 * The bundle started life with a single account, so the first row was "the"
 * account. The iOS client and the launcher's own ID field can create other
 * rows, so the active one is remembered in settings instead of guessed from
 * the sort order. config.ini is the fallback for a fresh database or one
 * written before this setting existed.
 */
function wb14_active_user_id()
{
    $db = wb14_db();

    $id = (int)wb14_setting_get('account_user_id', 0);
    if ($id > 0) {
        $stmt = $db->prepare('SELECT id FROM users WHERE id = :id LIMIT 1');
        $stmt->execute(array(':id' => $id));
        if ($stmt->fetchColumn() !== false) {
            return $id;
        }
    }

    $id = (int)wb14_cfg('account', 'user_id', 0);
    if ($id > 0) {
        $stmt = $db->prepare('SELECT id FROM users WHERE id = :id LIMIT 1');
        $stmt->execute(array(':id' => $id));
        if ($stmt->fetchColumn() !== false) {
            return $id;
        }
    }

    $id = (int)$db->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
    return $id > 0 ? $id : 0;
}

function wb14_set_active_user_id($id)
{
    wb14_setting_set('account_user_id', (int)$id);
}

/**
 * The account the launcher, the site and a passwordless mobile request act
 * as. Never null when the database has at least one row.
 */
function wb14_default_user()
{
    $id = wb14_active_user_id();
    if ($id > 0) {
        $user = wb14_user($id);
        if ($user) {
            return $user;
        }
    }
    // Force schema creation/seed and try once more.
    wb14_db();
    $user = wb14_db()->query('SELECT * FROM users ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    return $user ? $user : false;
}

/**
 * The map the launcher is hosting right now.
 *
 * Every ordinary place uses the same id (1818), so the id alone cannot say
 * which row /Asset/?id=1818 should serve. Hosting records the archive path
 * here and the lookup prefers it when several rows share an id.
 */
function wb14_active_place_path()
{
    return (string)wb14_setting_get('active_place_path', '');
}

function wb14_set_active_place_path($path)
{
    wb14_setting_set('active_place_path', (string)wb14_path_to_host((string)$path));
}

/** A game row by the archive/place path the launcher registered. */
function wb14_game_by_path($path)
{
    $path = trim((string)wb14_path_to_host((string)$path));
    if ($path === '') {
        return false;
    }
    $real = @realpath($path);
    if ($real !== false) {
        $path = $real;
    }
    $db = wb14_db();
    $stmt = $db->prepare('SELECT * FROM games WHERE source_path = :p COLLATE NOCASE LIMIT 1');
    $stmt->execute(array(':p' => $path));
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ? $row : false;
}

/**
 * A game row by place id. When more than one row shares the id (all .rbxl
 * maps use 1818), the one being hosted wins; otherwise the newest one does.
 */
function wb14_game_by_place_id($placeId)
{
    $placeId = (int)$placeId;
    if ($placeId <= 0) {
        return false;
    }
    $db = wb14_db();
    $stmt = $db->prepare(
        'SELECT * FROM games WHERE id = :id ORDER BY updated_at DESC, row_id DESC'
    );
    $stmt->execute(array(':id' => $placeId));
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) {
        return false;
    }
    if (count($rows) === 1) {
        return $rows[0];
    }

    $active = wb14_active_place_path();
    if ($active !== '') {
        foreach ($rows as $row) {
            if (isset($row['source_path'])
                && strcasecmp($row['source_path'], $active) === 0) {
                return $row;
            }
        }
    }
    return $rows[0];
}

function wb14_random_token()
{
    if (function_exists('random_bytes')) {
        return bin2hex(random_bytes(32));
    }
    if (function_exists('openssl_random_pseudo_bytes')) {
        return bin2hex(openssl_random_pseudo_bytes(32));
    }
    $s = '';
    for ($i = 0; $i < 64; $i++) {
        $s .= dechex(mt_rand(0, 15));
    }
    return $s;
}

/**
 * Create a fresh player token for a user.
 *
 * Tokens are additive: hosting and joining at the same time on one account
 * needs both tickets to stay valid, so we do not clear the user's older
 * tokens. Expired ones are swept out instead.
 */
function wb14_token_create($userId)
{
    $db = wb14_db();
    $token = wb14_random_token();
    $now = time();

    // Tickets only live for the handshake, so anything from the previous
    // half-day is dead weight.
    $stmt = $db->prepare('DELETE FROM player_tokens WHERE created_at < :cutoff');
    $stmt->execute(array(':cutoff' => date('Y-m-d H:i:s', $now - 12 * 3600)));

    $stmt = $db->prepare('INSERT INTO player_tokens (token, user_id, created_at) VALUES (:t, :u, :d)');
    $stmt->execute(array(':t' => $token, ':u' => (int)$userId, ':d' => date('Y-m-d H:i:s')));
    return $token;
}

function wb14_token_user($token)
{
    if ($token === '' || $token === null) {
        return null;
    }
    $db = wb14_db();
    $stmt = $db->prepare('SELECT user_id FROM player_tokens WHERE token = :t LIMIT 1');
    $stmt->execute(array(':t' => $token));
    $uid = $stmt->fetchColumn();
    if ($uid === false || $uid === null) {
        return null;
    }
    $uid = (int)$uid;
    if ($uid < 0) {
        return wb14_guest_user($uid);
    }
    if ($uid === 0) {
        return null;
    }
    return wb14_user($uid);
}

/** Request parameter helper that works on PHP 5.4. */
function wb14_get($name, $default)
{
    return isset($_GET[$name]) ? $_GET[$name] : $default;
}

function wb14_post($name, $default)
{
    return isset($_POST[$name]) ? $_POST[$name] : $default;
}

/**
 * Client IP as seen by the web server, without the IPv6-mapped prefix.
 */
function wb14_client_ip()
{
    $ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '127.0.0.1';
    if (strpos($ip, '::ffff:') === 0) {
        $ip = substr($ip, 7);
    }
    return $ip;
}

function wb14_is_local_request()
{
    $ip = wb14_client_ip();
    return $ip === '127.0.0.1' || $ip === '::1';
}

/** True for an address another machine on the same network could dial. */
function wb14_is_lan_ip($ip)
{
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        return false;
    }
    if ($ip === '127.0.0.1' || strpos($ip, '169.254.') === 0) {
        return false;
    }
    $long = ip2long($ip);
    if ($long === false) {
        return false;
    }
    return ($long >= ip2long('10.0.0.0')    && $long <= ip2long('10.255.255.255'))
        || ($long >= ip2long('172.16.0.0')  && $long <= ip2long('172.31.255.255'))
        || ($long >= ip2long('192.168.0.0') && $long <= ip2long('192.168.255.255'));
}

/**
 * Preference order when a machine has several private addresses.
 *
 * 192.168.x is what home routers hand out; VPN clients and virtual adapters
 * tend to sit on 10.x. A phone on the home Wi-Fi cannot reach the VPN address,
 * so the router-style one is the better guess. The config.ini override exists
 * for the setups where this guess is wrong.
 */
function wb14_lan_ip_rank($ip)
{
    if (strpos($ip, '192.168.') === 0) {
        return 4;
    }
    $long = ip2long($ip);
    if ($long !== false && $long >= ip2long('172.16.0.0') && $long <= ip2long('172.31.255.255')) {
        return 3;
    }
    if (strpos($ip, '10.') === 0) {
        return 2;
    }
    return 1;
}

/** Best guess at the address other machines should use to reach us. */
function wb14_lan_ip()
{
    // An explicit choice wins: only the user knows which adapter the phone can
    // actually see.
    $forced = trim(wb14_cfg('general', 'lan_ip', ''));
    if ($forced !== '' && wb14_is_lan_ip($forced)) {
        return $forced;
    }

    // A request from another machine arrived on the address that machine used,
    // so that is the answer. A local request arrives on loopback, which tells
    // us nothing.
    $ip = isset($_SERVER['SERVER_ADDR']) ? $_SERVER['SERVER_ADDR'] : '';
    if (strpos($ip, '::ffff:') === 0) {
        $ip = substr($ip, 7);
    }
    if (wb14_is_lan_ip($ip)) {
        return $ip;
    }

    // Ask Windows for every address this machine answers on. gethostbynamel
    // returns them all, including the VPN adapter's.
    $candidates = @gethostbynamel(gethostname());
    if (is_array($candidates)) {
        $best = '';
        $bestRank = 0;
        foreach ($candidates as $candidate) {
            if (!wb14_is_lan_ip($candidate)) {
                continue;
            }
            $rank = wb14_lan_ip_rank($candidate);
            if ($rank > $bestRank) {
                $bestRank = $rank;
                $best = $candidate;
            }
        }
        if ($best !== '') {
            return $best;
        }
    }

    // PHP 7.3+ can enumerate interfaces directly. This also covers Linux
    // hosts whose hostname is not present in /etc/hosts, where the resolver
    // fallback above only sees loopback.
    if (function_exists('net_get_interfaces')) {
        $interfaces = @net_get_interfaces();
        if (is_array($interfaces)) {
            $best = '';
            $bestRank = 0;
            foreach ($interfaces as $info) {
                if (empty($info['unicast'])) {
                    continue;
                }
                foreach ($info['unicast'] as $addr) {
                    $candidate = isset($addr['address']) ? $addr['address'] : '';
                    if (strpos($candidate, '::ffff:') === 0) {
                        $candidate = substr($candidate, 7);
                    }
                    if (!wb14_is_lan_ip($candidate)) {
                        continue;
                    }
                    $rank = wb14_lan_ip_rank($candidate);
                    if ($rank > $bestRank) {
                        $bestRank = $rank;
                        $best = $candidate;
                    }
                }
            }
            if ($best !== '') {
                return $best;
            }
        }
    }

    return '127.0.0.1';
}

/**
 * Places may be shipped as .rbxl.gz to save space. The client cannot open a
 * gzip archive, so the launcher stores the archive and this serves the bytes
 * inside it.
 */
function wb14_place_is_compressed($path)
{
    return strtolower(substr((string)$path, -3)) === '.gz';
}

/** True for a game stored as a .7z archive. */
function wb14_place_is_7z($path)
{
    return wb14_is_7z($path);
}

/** The .rbxl/.rbxlx path a .gz archive holds, whether or not it exists yet. */
function wb14_place_uncompressed_name($path)
{
    if (!wb14_place_is_compressed($path)) {
        return $path;
    }
    $inner = substr($path, 0, -3);
    $ext = strtolower(pathinfo($inner, PATHINFO_EXTENSION));
    if ($ext !== 'rbxl' && $ext !== 'rbxlx') {
        $inner .= '.rbxl';
    }
    return $inner;
}

/**
 * Unpack a .7z game into data\mapcache and return the place file inside it.
 *
 * The archive is keyed by its path and re-extracted when its size, timestamp
 * or the chosen entry changes, so a replaced archive is picked up without a
 * manual cache clear.
 */
function wb14_place_file_7z($path)
{
    if (!is_file($path)) {
        return false;
    }

    $stat = @stat($path);
    if ($stat === false) {
        return false;
    }

    $entry = wb14_7z_place_entry($path);
    if ($entry === '') {
        return false;
    }

    $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
    if ($ext !== 'rbxl' && $ext !== 'rbxlx') {
        $ext = 'rbxl';
    }

    $dir = wb14_data_path('mapcache');
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }

    $key = sha1($path) . '-7z';
    $out = $dir . DIRECTORY_SEPARATOR . $key . '.' . $ext;
    $meta = $dir . DIRECTORY_SEPARATOR . $key . '.meta';
    $stamp = $stat['size'] . ' ' . $stat['mtime'] . ' ' . $entry;

    if (is_file($out) && filesize($out) > 0 && @file_get_contents($meta) === $stamp) {
        return $out;
    }

    if (!wb14_7z_extract_entry($path, $entry, $out)) {
        // Another request may have finished the same archive first.
        if (is_file($out) && filesize($out) > 0) {
            return $out;
        }
        return false;
    }
    @file_put_contents($meta, $stamp);
    return $out;
}

/**
 * Path to a readable, uncompressed copy of a place file.
 *
 * An ordinary .rbxl is returned as-is. A .rbxl.gz is decompressed once into
 * data\mapcache and reused until the archive's size or timestamp changes, so
 * joining repeatedly does not pay for decompression each time. A .7z game is
 * unpacked the same way (the archive holds the place, a picture and info.ini).
 * Returns false when the archive cannot be read.
 */
function wb14_place_file($path)
{
    $path = wb14_path_to_host($path);
    if (wb14_place_is_7z($path)) {
        return wb14_place_file_7z($path);
    }
    if (!wb14_place_is_compressed($path)) {
        return is_file($path) ? $path : false;
    }
    if (!is_file($path)) {
        return false;
    }

    $stat = @stat($path);
    if ($stat === false) {
        return false;
    }

    $dir = wb14_data_path('mapcache');
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }

    $ext = strtolower(pathinfo(wb14_place_uncompressed_name($path), PATHINFO_EXTENSION));
    if ($ext !== 'rbxl' && $ext !== 'rbxlx') {
        $ext = 'rbxl';
    }

    $key = sha1($path);
    $out = $dir . DIRECTORY_SEPARATOR . $key . '.' . $ext;
    $meta = $dir . DIRECTORY_SEPARATOR . $key . '.meta';
    $stamp = $stat['size'] . ' ' . $stat['mtime'];

    if (is_file($out) && filesize($out) > 0 && @file_get_contents($meta) === $stamp) {
        return $out;
    }

    $input = @gzopen($path, 'rb');
    if (!$input) {
        return false;
    }
    // A unique temp name: the host and a joining player can ask for the same
    // archive at the same moment.
    $temp = $out . '.tmp' . getmypid();
    $output = @fopen($temp, 'wb');
    if (!$output) {
        gzclose($input);
        return false;
    }

    $ok = true;
    while (!gzeof($input)) {
        $chunk = gzread($input, 262144);
        if ($chunk === false || ($chunk !== '' && fwrite($output, $chunk) === false)) {
            $ok = false;
            break;
        }
    }
    fclose($output);
    gzclose($input);

    if (!$ok) {
        @unlink($temp);
        return false;
    }

    if (!@rename($temp, $out)) {
        @unlink($temp);
        // Another request may have finished the same archive first.
        if (is_file($out) && filesize($out) > 0 && @file_get_contents($meta) === $stamp) {
            return $out;
        }
        return false;
    }
    @file_put_contents($meta, $stamp);
    return $out;
}

