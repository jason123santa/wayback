<?php
/**
 * api/launcher.php - the small JSON API the WinForms launcher talks to.
 *
 * Everything here is loopback-only. The launcher runs the web server and the
 * game client on the same machine, so there is no reason to expose map paths
 * or ticket creation to the LAN.
 *
 * Actions
 *   ping                       readiness probe
 *   status                     server + game list
 *   register  path,name        add/refresh a map, returns its place id
 *   setuser   userId,username  rename the single account and/or change its id
 *   setcolor  part,color       change one body part's BrickColor
 *   setitems  hats,gear,...    change worn hats, gear, face or clothing
 *   setpart   part,assetId     change one body part's custom mesh
 *   avatar    sub,file,name    list/load/save the INI avatar library
 *   launch    path,name,mode,port,guest
 *                              register, issue a ticket and build the client
 *                              command line arguments
 *   setport   placeId,port     change the port a place hosts on
 *   setip     placeId,ip       change the address a place connects to
 *   rename    placeId,name     rename a place
 *   forget    placeId          remove a place from the list
 */

require_once __DIR__ . '/../inc/site.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

function wb14_api_out($data, $status)
{
    if ($status !== 200) {
        header('HTTP/1.1 ' . $status . ' ' . ($status === 400 ? 'Bad Request' : 'Error'));
    }
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}

function wb14_api_fail($message, $status = 400)
{
    wb14_api_out(array('ok' => false, 'error' => $message), $status ? $status : 400);
}

/** True for an IPv4/IPv6 address or a plain DNS name (localhost included). */
function wb14_is_host($host)
{
    $host = trim((string)$host);
    if ($host === '' || strlen($host) > 253) {
        return false;
    }
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        return true;
    }
    return preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?$/', $host) === 1;
}

if (!wb14_is_local_request()) {
    wb14_api_fail('This API is local-only.', 403);
}

$action = wb14_get('action', 'ping');

/**
 * Resolve the game a request is about.
 *
 * The launcher sends the map path (the only stable identity now that every
 * place may share id 1818). placeId remains as a fallback for older callers.
 */
function wb14_api_game_from_request()
{
    $path = trim((string)wb14_get('path', ''));
    if ($path !== '') {
        $game = wb14_game_by_path($path);
        if ($game) {
            return $game;
        }
    }
    $placeId = wb14_get('placeId', '');
    if (is_scalar($placeId) && $placeId !== '') {
        $game = wb14_game_by_place_id($placeId);
        if ($game) {
            return $game;
        }
    }
    return false;
}

function wb14_register_game($path, $name)
{
    if (!is_string($path) || trim($path) === '') {
        wb14_api_fail('A map path is required.');
    }

    $hostPath = wb14_path_to_host($path);
    $real = @realpath($hostPath);
    if ($real === false || !is_file($real)) {
        wb14_api_fail('Map file not found: ' . $path, 404);
    }

    $ext = strtolower(pathinfo($real, PATHINFO_EXTENSION));
    $innerExt = '';
    if ($ext === 'gz') {
        $innerExt = strtolower(pathinfo(substr($real, 0, -3), PATHINFO_EXTENSION));
    }
    $isArchive = $ext === '7z';
    $isPlace = $ext === 'rbxl' || $ext === 'rbxlx'
        || ($ext === 'gz' && ($innerExt === 'rbxl' || $innerExt === 'rbxlx'));

    $info = array();
    if ($isArchive) {
        if (wb14_7z_exe() === '') {
            wb14_api_fail('7-Zip was not found. Put 7z.exe in server\\7zip or install 7-Zip.');
        }
        if (wb14_7z_place_entry($real) === '') {
            wb14_api_fail('The archive does not contain a .rbxl or .rbxlx place: ' . basename($real));
        }
        $info = wb14_7z_info($real);
    } elseif (!$isPlace) {
        wb14_api_fail('Not a Roblox place file (.rbxl, .rbxlx, .rbxl.gz or a game .7z): ' . basename($real));
    }

    // The archive's own name wins: it is the game's title, not the file name.
    if (isset($info['name']) && trim($info['name']) !== '') {
        $name = trim($info['name']);
    }
    if (!is_string($name) || trim($name) === '') {
        $plain = $ext === 'gz' ? substr($real, 0, -3) : $real;
        $name = pathinfo($plain, PATHINFO_FILENAME);
    }
    $name = trim($name);

    $placeId = WB14_DEFAULT_PLACE_ID;
    if (isset($info['id']) && ctype_digit((string)$info['id']) && (int)$info['id'] > 0) {
        $placeId = (int)$info['id'];
    }

    $db = wb14_db();
    $game = wb14_game_by_path($real);

    // Studio cannot open a .gz, so the launcher may have unpacked the archive
    // beside it. That is the same place, not a second one: keep its id, port
    // and visit count and just point it at the file that is now on disk.
    if (!$game && $ext !== 'gz' && $ext !== '7z') {
        $game = wb14_game_by_path($real . '.gz');
    }

    if ($game) {
        $stmt = $db->prepare(
            'UPDATE games SET id = :pid, name = :n, asset_file = :f, source_path = :p,
                              updated_at = :now
             WHERE row_id = :row'
        );
        $stmt->execute(array(
            ':pid' => $placeId,
            ':n'   => $name,
            ':f'   => $real,
            ':p'   => $real,
            ':now' => date('Y-m-d H:i:s'),
            ':row' => $game['row_id'],
        ));
        return wb14_game_by_path($real);
    }

    $port = (int)wb14_cfg('game', 'default_port', 53640);
    $stmt = $db->prepare(
        'INSERT INTO games (id, ip, port, name, creator_id, created_at, updated_at, gdesc,
                            vis, fav, genre, online, sonline, is_active, image_url,
                            asset_file, source_path)
         VALUES (:id, "127.0.0.1", :port, :name, 1, :now, :now, "", 0, 0, "", 0, 0, 1, "",
                 :file, :path)'
    );
    $stmt->execute(array(
        ':id' => $placeId,
        ':port' => $port,
        ':name' => $name,
        ':now' => date('Y-m-d H:i:s'),
        ':file' => $real,
        ':path' => $real,
    ));

    return wb14_game_by_path($real);
}

function wb14_game_public($game)
{
    return array(
        'rowId'      => isset($game['row_id']) ? (int)$game['row_id'] : 0,
        'placeId'    => (int)$game['id'],
        'name'       => $game['name'],
        'path'       => wb14_path_to_client($game['source_path']),
        'ip'         => $game['ip'],
        'port'       => (int)$game['port'],
        'online'     => (int)$game['online'],
        'sonline'    => (int)$game['sonline'],
        'visits'     => (int)$game['vis'],
        'hasImage'   => $game['image_url'] !== '' && $game['image_url'] !== null,
        'assetFile'  => wb14_path_to_client($game['asset_file']),
    );
}

/** The avatar fields every caller wants back. */
function wb14_api_avatar_payload($avatar)
{
    return array(
        'bodyColors' => $avatar['colors'],
        'bodyParts'  => $avatar['bodyParts'],
        'hats'       => $avatar['hats'],
        'gear'       => $avatar['gear'],
        'face'       => $avatar['face'],
        'shirt'      => $avatar['shirt'],
        'pants'      => $avatar['pants'],
        'tshirt'     => $avatar['tshirt'],
    );
}

/**
 * Split "1|2|3" into canonical decimal strings. Accepts commas, semicolons
 * and whitespace too so a pasted catalog URL list still works. Duplicates are
 * dropped. Clothing may be a long id; everything else is limited to int32.
 */
function wb14_parse_id_list($raw, $max, $label, $allowBig)
{
    $parts = preg_split('/[|,;\s]+/', trim((string)$raw));
    $ids = array();
    foreach ($parts as $part) {
        if ($part === '') {
            continue;
        }
        if (!ctype_digit($part)) {
            wb14_api_fail('"' . $part . '" is not a positive ' . $label . ' ID.');
        }
        $id = ltrim($part, '0');
        if ($id === '') {
            wb14_api_fail('"' . $part . '" is not a positive ' . $label . ' ID.');
        }
        if (!$allowBig && wb14_id_is_big($id)) {
            wb14_api_fail(wb14_avatar_new_format_error($label));
        }
        if (!in_array($id, $ids, true)) {
            $ids[] = $id;
        }
    }
    if (count($ids) > $max) {
        wb14_api_fail('At most ' . $max . ' ' . $label . ' ID' . ($max === 1 ? '' : 's') . ' allowed.');
    }
    return $ids;
}

if ($action === 'ping') {
    wb14_api_out(array('ok' => true, 'site' => WB14_SITE, 'php' => PHP_VERSION), 200);
}

if ($action === 'status') {
    $db = wb14_db();
    $rows = $db->query('SELECT * FROM games WHERE source_path IS NOT NULL ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
    $games = array();
    foreach ($rows as $row) {
        $games[] = wb14_game_public($row);
    }
    $user = wb14_default_user();
    $avatar = wb14_avatar_load($user ? $user['id'] : 1);
    $payload = wb14_api_avatar_payload($avatar);

    // Last identity the launcher wrote to config.ini. The launcher uses this
    // to tell a hand-edited config.ini apart from a rename made elsewhere
    // (such as the Android login screen): if config.ini still matches these
    // values, the newer database username wins instead of being reverted.
    $syncedName = (string)wb14_setting_get('launcher_username', '');
    $syncedId = (int)wb14_setting_get('launcher_user_id', 0);
    if ($syncedId <= 0 || $syncedName === '') {
        $syncedName = $user ? (string)$user['username'] : '';
        $syncedId = $user ? (int)$user['id'] : 0;
        if ($syncedId > 0) {
            wb14_setting_set('launcher_username', $syncedName);
            wb14_setting_set('launcher_user_id', $syncedId);
        }
    }

    wb14_api_out(array(
        'ok'          => true,
        'site'        => WB14_SITE,
        'host'        => wb14_host(),
        'port'        => wb14_port(),
        'php'         => PHP_VERSION,
        'assetCache'  => wb14_asset_cache_enabled(),
        'cookieSet'   => wb14_roblox_cookie() !== '',
        'cookieSource'=> wb14_roblox_cookie_source(),
        'username'    => $user ? $user['username'] : '',
        'userId'      => $user ? (int)$user['id'] : 0,
        'syncedUsername' => $syncedName,
        'syncedUserId'   => $syncedId,
        'bodyColors'  => $payload['bodyColors'],
        'hats'        => $payload['hats'],
        'gear'        => $payload['gear'],
        'bodyParts'   => $payload['bodyParts'],
        'face'        => $payload['face'],
        'shirt'       => $payload['shirt'],
        'pants'       => $payload['pants'],
        'tshirt'      => $payload['tshirt'],
        'avatars'     => wb14_avatar_list(),
        'lanIp'       => wb14_lan_ip(),
        'games'       => $games,
    ), 200);
}

if ($action === 'register') {
    $game = wb14_register_game(wb14_get('path', ''), wb14_get('name', ''));
    wb14_api_out(array('ok' => true, 'game' => wb14_game_public($game)), 200);
}

if ($action === 'setuser') {
    $userId = (int)wb14_get('userId', 0);
    $username = trim((string)wb14_get('username', ''));
    if ($userId <= 0) {
        wb14_api_fail('The ID must be a positive number.');
    }
    if (!preg_match('/^[A-Za-z0-9_]{3,20}$/', $username)) {
        wb14_api_fail('The username must be 3-20 letters, digits or underscores.');
    }

    $db = wb14_db();
    $active = wb14_default_user();
    $activeId = $active ? (int)$active['id'] : 0;

    // 1. The requested id already exists. That is the account the launcher
    //    wants: make it active and rename it if the field changed.
    $target = wb14_user($userId);
    if ($target) {
        // A launcher that was opened before the name changed on another
        // surface (e.g. Android sign-in) still believes the old launcher
        // username is current and tries to restore it on refresh. If the
        // request just repeats the last launcher-synced name while the
        // database already has a different name for this same account, keep
        // the newer database name and report it back so the launcher adopts it.
        $launcherName = (string)wb14_setting_get('launcher_username', '');
        if ($activeId === $userId
            && $launcherName !== ''
            && strcasecmp($username, $launcherName) === 0
            && strcasecmp((string)$target['username'], $username) !== 0)
        {
            wb14_api_out(array(
                'ok'       => true,
                'userId'   => $userId,
                'username' => $target['username'],
            ), 200);
        }
        if ((string)$target['username'] !== $username) {
            $stmt = $db->prepare('SELECT id FROM users WHERE username = :n AND id != :id LIMIT 1');
            $stmt->execute(array(':n' => $username, ':id' => $userId));
            if ($stmt->fetchColumn() !== false) {
                wb14_api_fail('Another account already uses the name ' . $username . '.');
            }
            $stmt = $db->prepare('UPDATE users SET username = :n WHERE id = :id');
            $stmt->execute(array(':n' => $username, ':id' => $userId));
        }
        wb14_set_active_user_id($userId);
        wb14_setting_set('launcher_username', $username);
        wb14_setting_set('launcher_user_id', $userId);
        wb14_api_out(array('ok' => true, 'userId' => $userId, 'username' => $username), 200);
    }

    // 2. No row has that id, but the name is taken. Do not silently make a
    //    second account with the same name; tell the caller which id to use.
    $stmt = $db->prepare('SELECT id FROM users WHERE username = :n LIMIT 1');
    $stmt->execute(array(':n' => $username));
    $nameId = $stmt->fetchColumn();
    if ($nameId !== false) {
        wb14_api_fail('The name ' . $username . ' already uses ID ' . (int)$nameId
            . '. Use that ID, or pick another name.');
    }

    // 3. The id is free. A single-account install, or a request that keeps the
    //    current name, renumbers the active row so its colours and items come
    //    along. A database with other accounts keeps them and gets a new row.
    $count = (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn();
    $renumber = $activeId > 0 && ($count <= 1 || (string)$active['username'] === $username);

    if ($renumber) {
        $db->beginTransaction();
        try {
            $stmt = $db->prepare('UPDATE users SET id = :new, username = :name WHERE id = :old');
            $stmt->execute(array(':new' => $userId, ':name' => $username, ':old' => $activeId));

            // Keep the account's rows pointing at its new id.
            $stmt = $db->prepare('UPDATE wearing_items SET userid = :new WHERE userid = :old');
            $stmt->execute(array(':new' => $userId, ':old' => $activeId));
            $stmt = $db->prepare('UPDATE legacy_persistence SET userid = :new WHERE userid = :old');
            $stmt->execute(array(':new' => $userId, ':old' => $activeId));
            $stmt = $db->prepare('UPDATE games SET creator_id = :new WHERE creator_id = :old');
            $stmt->execute(array(':new' => $userId, ':old' => $activeId));
            // Tickets carry the old id; make the clients ask for new ones.
            $db->exec('DELETE FROM player_tokens');
            $db->commit();
        } catch (Exception $e) {
            $db->rollBack();
            wb14_api_fail('Could not save the account: ' . $e->getMessage(), 500);
        }

        wb14_set_active_user_id($userId);
        wb14_setting_set('launcher_username', $username);
        wb14_setting_set('launcher_user_id', $userId);
        wb14_api_out(array('ok' => true, 'userId' => $userId, 'username' => $username), 200);
    }

    $stmt = $db->prepare(
        'INSERT INTO users
            (id, username, MembershipType, created_at, visits,
             headcolor, torsocolor, rightarmcolor, leftarmcolor, rightlegcolor, leftlegcolor, description)
         VALUES
            (:id, :u, "None", :d, 0, 24, 194, 24, 24, 37, 37, "")'
    );
    $stmt->execute(array(
        ':id' => $userId,
        ':u'  => $username,
        ':d'  => date('Y-m-d H:i:s'),
    ));
    wb14_set_active_user_id($userId);
    wb14_setting_set('launcher_username', $username);
    wb14_setting_set('launcher_user_id', $userId);

    wb14_api_out(array('ok' => true, 'userId' => $userId, 'username' => $username), 200);
}

if ($action === 'setcolor') {
    $part = (string)wb14_get('part', '');
    $color = (int)wb14_get('color', 0);

    if (!in_array($part, wb14_avatar_color_keys(), true)) {
        wb14_api_fail('Unknown body part.');
    }
    if ($color <= 0 || $color > 1100) {
        wb14_api_fail('That is not a BrickColor.');
    }

    $user = wb14_default_user();
    if (!$user) {
        wb14_api_fail('No account row. Delete dist\\data\\wb14.sqlite and retry.', 500);
    }

    $avatar = wb14_avatar_load($user['id']);
    $avatar['colors'][$part] = $color;
    if (!wb14_avatar_save_current($avatar)) {
        wb14_api_fail('Could not write current.ini.', 500);
    }

    wb14_api_out(array('ok' => true, 'part' => $part, 'color' => $color), 200);
}

if ($action === 'setitems') {
    $user = wb14_default_user();
    if (!$user) {
        wb14_api_fail('No account row. Delete dist\\data\\wb14.sqlite and retry.', 500);
    }

    // Only the fields the caller actually sent are replaced. The Player tab
    // sends hats and gear together; the body-part dialog sends a single face
    // or the three clothing slots, without disturbing anything else.
    $replace = array();
    if (array_key_exists('hats', $_GET)) {
        $replace['hats'] = wb14_parse_id_list(wb14_get('hats', ''), 16, 'hat', false);
    }
    if (array_key_exists('gear', $_GET)) {
        $ids = wb14_parse_id_list(wb14_get('gear', ''), 1, 'gear', false);
        $replace['gear'] = count($ids) > 0 ? $ids[0] : '0';
    }
    $slots = array('face' => 'face', 'shirt' => 'shirt', 'pants' => 'pants', 'tshirt' => 't-shirt');
    foreach ($slots as $slot => $label) {
        if (array_key_exists($slot, $_GET)) {
            // Shirts, pants and t-shirts can be modern long ids. A face cannot.
            $allowBig = $slot !== 'face';
            $ids = wb14_parse_id_list(wb14_get($slot, ''), 1, $label, $allowBig);
            $replace[$slot] = count($ids) > 0 ? $ids[0] : '0';
        }
    }
    if (count($replace) === 0) {
        wb14_api_fail('Nothing to save: send hats, gear, face, shirt, pants or tshirt.');
    }

    $avatar = wb14_avatar_load($user['id']);
    foreach ($replace as $key => $value) {
        $avatar[$key] = $value;
    }
    if (!wb14_avatar_save_current($avatar)) {
        wb14_api_fail('Could not write current.ini.', 500);
    }

    $out = array('ok' => true);
    foreach ($replace as $key => $value) {
        $out[$key] = $value;
    }
    wb14_api_out($out, 200);
}

if ($action === 'setpart') {
    $part = (string)wb14_get('part', '');
    if (!in_array($part, wb14_avatar_part_keys(), true)) {
        wb14_api_fail('Unknown body part.');
    }

    $raw = trim((string)wb14_get('assetId', ''));
    $assetId = '0';
    if ($raw !== '' && $raw !== '0') {
        if (!ctype_digit($raw)) {
            wb14_api_fail('The asset ID must be zero (default) or a positive number.');
        }
        $assetId = ltrim($raw, '0');
        if ($assetId === '') {
            $assetId = '0';
        }
        if (wb14_id_is_big($assetId)) {
            wb14_api_fail(wb14_avatar_new_format_error('body part'));
        }
    }

    $user = wb14_default_user();
    if (!$user) {
        wb14_api_fail('No account row. Delete dist\\data\\wb14.sqlite and retry.', 500);
    }

    $avatar = wb14_avatar_load($user['id']);
    $avatar['bodyParts'][$part] = $assetId;
    if (!wb14_avatar_save_current($avatar)) {
        wb14_api_fail('Could not write current.ini.', 500);
    }

    wb14_api_out(array('ok' => true, 'part' => $part, 'assetId' => $assetId), 200);
}

if ($action === 'avatar') {
    $sub = (string)wb14_get('sub', 'list');

    if ($sub === 'list') {
        wb14_api_out(array('ok' => true, 'avatars' => wb14_avatar_list()), 200);
    }

    if ($sub === 'load') {
        $result = wb14_avatar_load_named(wb14_get('file', ''));
        if (!$result['ok']) {
            wb14_api_fail($result['error'], 400);
        }
        wb14_api_out(array(
            'ok'       => true,
            'file'     => $result['file'],
            'avatar'   => wb14_api_avatar_payload($result['avatar']),
            'avatars'  => wb14_avatar_list(),
            'warnings' => isset($result['warnings']) ? $result['warnings'] : array(),
        ), 200);
    }

    if ($sub === 'save') {
        $result = wb14_avatar_save_named(wb14_get('name', ''));
        if (!$result['ok']) {
            wb14_api_fail($result['error'], 400);
        }
        wb14_api_out(array(
            'ok'      => true,
            'file'    => $result['file'],
            'avatars' => wb14_avatar_list(),
        ), 200);
    }

    wb14_api_fail('Unknown avatar action.');
}

if ($action === 'launch') {
    $mode = wb14_get('mode', 'play');
    if ($mode !== 'play' && $mode !== 'host') {
        wb14_api_fail('mode must be "play" or "host".');
    }

    $client = strtoupper(trim((string)wb14_get('client', '2014M')));
    if ($client === '') {
        $client = '2014M';
    }
    $is2016 = strpos($client, '2016') === 0;

    $game = wb14_register_game(wb14_get('path', ''), wb14_get('name', ''));

    $port = (int)wb14_get('port', $game['port']);
    if ($port < 1 || $port > 65535) {
        wb14_api_fail('Port must be between 1 and 65535.');
    }

    // Hosting always runs on this machine; playing can target another PC's
    // game server. Loopback means "this host" and lets the join script pick
    // the address the client actually reached us on.
    $ip = trim((string)wb14_get('ip', $game['ip']));
    if ($mode === 'host' || $ip === '') {
        $ip = '127.0.0.1';
    }
    if (!wb14_is_host($ip)) {
        wb14_api_fail('The IP must be an IPv4/IPv6 address or a host name.');
    }

    $db = wb14_db();
    $stmt = $db->prepare(
        'UPDATE games SET ip = :ip, port = :p, updated_at = :now WHERE row_id = :row'
    );
    $stmt->execute(array(
        ':ip' => $ip,
        ':p' => $port,
        ':now' => date('Y-m-d H:i:s'),
        ':row' => $game['row_id'],
    ));

    // Hosting makes this the place /Asset/?id=1818 resolves to. A play launch
    // must not change it: this machine may be hosting another map at the same
    // time.
    if ($mode === 'host') {
        wb14_set_active_place_path($game['source_path']);
    }

    // A guest joins under a negative id and has no account row. Hosting always
    // uses the launcher's own account, because the host is the machine.
    $guestId = 0;
    if ($mode !== 'host') {
        $guestRaw = wb14_get('guest', '');
        if (is_string($guestRaw) && $guestRaw !== '') {
            if (!preg_match('/^-[0-9]+$/', $guestRaw) || (int)$guestRaw >= 0) {
                wb14_api_fail('The guest ID must be a negative number.');
            }
            $guestId = (int)$guestRaw;
        }
    }

    $user = $guestId < 0 ? wb14_guest_user($guestId) : wb14_default_user();
    if (!$user) {
        wb14_api_fail('No account row. Delete dist\\data\\wb14.sqlite and retry.', 500);
    }

    $token = wb14_token_create($user['id']);

    if ($mode === 'host' && $is2016) {
        // 2016 hosts through RCCService.exe instead of a client started with
        // -j. The launcher fetches this Lua job script and submits it in an
        // OpenJob SOAP call to the RCC instance it starts.
        $joinScriptUrl = WB14_SITE . '/game/host2016.php?placeId=' . (int)$game['id']
            . '&port=' . (int)$port;
    } elseif ($mode === 'host') {
        $joinScriptUrl = WB14_SITE . '/game/gameserver.ashx?placeid=' . (int)$game['id']
            . '&dfregrege=fenwfyw21879341274424';
    } elseif ($is2016) {
        $joinScriptUrl = WB14_SITE . '/game/join2016.php?placeId=' . (int)$game['id']
            . '&pt=' . urlencode($token)
            . '&ip=' . urlencode($ip)
            . '&port=' . (int)$port;
    } else {
        // The address is explicit: with every place id 1818, the join script
        // cannot infer which row's stored ip/port was meant.
        $joinScriptUrl = WB14_SITE . '/game/join2014.php?placeId=' . (int)$game['id']
            . '&pt=' . urlencode($token)
            . '&ip=' . urlencode($ip)
            . '&port=' . (int)$port;
    }

    wb14_api_out(array(
        'ok'                  => true,
        'mode'                => $mode,
        'client'              => $client,
        'hostMode'            => ($is2016 ? 'rcc' : 'client'),
        'game'                => wb14_game_public($game),
        'placeId'             => (int)$game['id'],
        'ip'                  => $ip,
        'port'                => $port,
        'username'            => $user['username'],
        'authenticationUrl'   => WB14_SITE . '/Login/Negotiate.ashx',
        'authenticationTicket'=> $token,
        'joinScriptUrl'       => $joinScriptUrl,
    ), 200);
}

if ($action === 'setport') {
    $game = wb14_api_game_from_request();
    if (!$game) {
        wb14_api_fail('Place not found.', 404);
    }
    $port = (int)wb14_get('port', 0);
    if ($port < 1 || $port > 65535) {
        wb14_api_fail('Port must be between 1 and 65535.');
    }
    $db = wb14_db();
    $stmt = $db->prepare('UPDATE games SET port = :p WHERE row_id = :row');
    $stmt->execute(array(':p' => $port, ':row' => $game['row_id']));
    wb14_api_out(array('ok' => true, 'port' => $port), 200);
}

if ($action === 'setip') {
    $game = wb14_api_game_from_request();
    if (!$game) {
        wb14_api_fail('Place not found.', 404);
    }
    $ip = trim((string)wb14_get('ip', ''));
    if ($ip === '') {
        $ip = '127.0.0.1';
    }
    if (!wb14_is_host($ip)) {
        wb14_api_fail('The IP must be an IPv4/IPv6 address or a host name.');
    }
    $db = wb14_db();
    $stmt = $db->prepare('UPDATE games SET ip = :ip WHERE row_id = :row');
    $stmt->execute(array(':ip' => $ip, ':row' => $game['row_id']));
    wb14_api_out(array('ok' => true, 'ip' => $ip), 200);
}

if ($action === 'rename') {
    $game = wb14_api_game_from_request();
    if (!$game) {
        wb14_api_fail('Place not found.', 404);
    }
    $name = trim((string)wb14_get('name', ''));
    if ($name === '') {
        wb14_api_fail('A name is required.');
    }
    $db = wb14_db();
    $stmt = $db->prepare('UPDATE games SET name = :n WHERE row_id = :row');
    $stmt->execute(array(':n' => $name, ':row' => $game['row_id']));
    wb14_api_out(array('ok' => true, 'name' => $name), 200);
}

if ($action === 'forget') {
    $game = wb14_api_game_from_request();
    if (!$game) {
        wb14_api_fail('Place not found.', 404);
    }
    $db = wb14_db();
    $stmt = $db->prepare('DELETE FROM games WHERE row_id = :row');
    $stmt->execute(array(':row' => $game['row_id']));
    wb14_api_out(array('ok' => true), 200);
}

wb14_api_fail('Unknown action: ' . $action, 400);
