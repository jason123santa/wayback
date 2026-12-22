<?php
/**
 * WayBack14 launcher bundle - SQLite storage.
 *
 * The bundle deliberately uses SQLite instead of MySQL: no extra service to
 * install, nothing to configure, and pdo_sqlite is built into the PHP 5.4
 * Windows build we ship. The table shapes mirror the MySQL schema of the full
 * WayBack14 site so the endpoint scripts could be copied over with minimal
 * changes.
 */

require_once __DIR__ . '/config.php';

/**
 * The games table.
 *
 * id is the place id the 2014 client sees. It is NOT unique: every ordinary
 * place uses 1818, exactly like the real launchers of the era. row_id is the
 * launcher's own key, and source_path (the map or .7z archive) is the stable
 * identity. A .7z may put its own id in info.ini, in which case that id is
 * used instead.
 */
function wb14_games_table_sql($ifNotExists)
{
    return 'CREATE TABLE ' . ($ifNotExists ? 'IF NOT EXISTS ' : '') . 'games (
            row_id INTEGER PRIMARY KEY AUTOINCREMENT,
            id INTEGER NOT NULL DEFAULT 1818,
            ip TEXT NOT NULL DEFAULT "127.0.0.1",
            port INTEGER NOT NULL DEFAULT 53640,
            name TEXT NOT NULL DEFAULT "Untitled",
            creator_id INTEGER NOT NULL DEFAULT 1,
            created_at TEXT,
            updated_at TEXT,
            gdesc TEXT DEFAULT "",
            vis INTEGER NOT NULL DEFAULT 0,
            fav INTEGER NOT NULL DEFAULT 0,
            genre TEXT DEFAULT "",
            online INTEGER NOT NULL DEFAULT 0,
            sonline INTEGER NOT NULL DEFAULT 0,
            last_shutdown TEXT,
            uptime_seconds INTEGER NOT NULL DEFAULT 0,
            is_active INTEGER NOT NULL DEFAULT 1,
            image_url TEXT DEFAULT "",
            asset_file TEXT DEFAULT "",
            source_path TEXT
        )';
}

/**
 * Older bundles had id INTEGER PRIMARY KEY, which cannot hold 1818 for every
 * map. Rebuild the table once, keeping ports, visits and names; the place id
 * becomes 1818 and register() restores a .7z's info.ini id on the next scan.
 */
function wb14_db_migrate_games($db)
{
    $cols = $db->query('PRAGMA table_info(games)')->fetchAll(PDO::FETCH_ASSOC);
    $have = array();
    foreach ($cols as $col) {
        $have[$col['name']] = $col;
    }

    if (isset($have['row_id'])) {
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS games_source_path ON games (source_path)');
        return;
    }

    $db->beginTransaction();
    try {
        $db->exec('DROP INDEX IF EXISTS games_source_path');
        $db->exec('ALTER TABLE games RENAME TO games_legacy');
        $db->exec(wb14_games_table_sql(false));

        $rows = $db->query('SELECT * FROM games_legacy')->fetchAll(PDO::FETCH_ASSOC);
        $insert = $db->prepare(
            'INSERT INTO games
                (id, ip, port, name, creator_id, created_at, updated_at, gdesc,
                 vis, fav, genre, online, sonline, last_shutdown, uptime_seconds,
                 is_active, image_url, asset_file, source_path)
             VALUES
                (1818, :ip, :port, :name, :creator, :created, :updated, :gdesc,
                 :vis, :fav, :genre, :online, :sonline, :shutdown, :uptime,
                 :active, :image, :asset, :source)'
        );

        foreach ($rows as $row) {
            $source = isset($row['source_path']) ? $row['source_path'] : null;
            if (($source === null || $source === '') && isset($row['asset_file'])) {
                $source = $row['asset_file'];
            }
            $insert->execute(array(
                ':ip'      => isset($row['ip']) ? $row['ip'] : '127.0.0.1',
                ':port'    => isset($row['port']) ? (int)$row['port'] : 53640,
                ':name'    => isset($row['name']) ? $row['name'] : 'Untitled',
                ':creator' => isset($row['creator_id']) ? (int)$row['creator_id'] : 1,
                ':created' => isset($row['created_at']) ? $row['created_at'] : null,
                ':updated' => isset($row['updated_at']) ? $row['updated_at'] : null,
                ':gdesc'   => isset($row['gdesc']) ? $row['gdesc'] : '',
                ':vis'     => isset($row['vis']) ? (int)$row['vis'] : 0,
                ':fav'     => isset($row['fav']) ? (int)$row['fav'] : 0,
                ':genre'   => isset($row['genre']) ? $row['genre'] : '',
                ':online'  => isset($row['online']) ? (int)$row['online'] : 0,
                ':sonline' => isset($row['sonline']) ? (int)$row['sonline'] : 0,
                ':shutdown'=> isset($row['last_shutdown']) ? $row['last_shutdown'] : null,
                ':uptime'  => isset($row['uptime_seconds']) ? (int)$row['uptime_seconds'] : 0,
                ':active'  => isset($row['is_active']) ? (int)$row['is_active'] : 1,
                ':image'   => isset($row['image_url']) ? $row['image_url'] : '',
                ':asset'   => isset($row['asset_file']) ? $row['asset_file'] : '',
                ':source'  => $source,
            ));
        }

        $db->exec('DROP TABLE games_legacy');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS games_source_path ON games (source_path)');
        $db->commit();
    } catch (Exception $e) {
        $db->rollBack();
        throw $e;
    }
}

function wb14_db_schema($db)
{
    $db->exec(
        'CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY,
            username TEXT NOT NULL,
            MembershipType TEXT NOT NULL DEFAULT "None",
            created_at TEXT NOT NULL,
            visits INTEGER NOT NULL DEFAULT 0,
            headcolor INTEGER NOT NULL DEFAULT 24,
            torsocolor INTEGER NOT NULL DEFAULT 194,
            rightarmcolor INTEGER NOT NULL DEFAULT 24,
            leftarmcolor INTEGER NOT NULL DEFAULT 24,
            rightlegcolor INTEGER NOT NULL DEFAULT 37,
            leftlegcolor INTEGER NOT NULL DEFAULT 37,
            description TEXT
        )'
    );

    $db->exec(wb14_games_table_sql(true));
    wb14_db_migrate_games($db);

    $db->exec(
        'CREATE TABLE IF NOT EXISTS legacy_persistence (
            placeid INTEGER NOT NULL,
            userid INTEGER NOT NULL,
            data TEXT,
            PRIMARY KEY (placeid, userid)
        )'
    );

    // DataStores. The 2014 client sends and receives JSON text, so value is
    // TEXT rather than the bigint the old MySQL schema used: tables and
    // dictionaries are the whole point of DataStores.
    $db->exec(
        'CREATE TABLE IF NOT EXISTS datastores (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            pid INTEGER NOT NULL DEFAULT 0,
            dkey TEXT NOT NULL DEFAULT "",
            type TEXT NOT NULL DEFAULT "standard",
            scope TEXT NOT NULL DEFAULT "global",
            target TEXT NOT NULL DEFAULT "",
            length INTEGER NOT NULL DEFAULT 0,
            value TEXT,
            updated_at TEXT
        )'
    );
    $db->exec(
        'CREATE UNIQUE INDEX IF NOT EXISTS datastores_entry
            ON datastores (pid, dkey, type, scope, target)'
    );

    $db->exec(
        'CREATE TABLE IF NOT EXISTS player_tokens (
            token TEXT PRIMARY KEY,
            user_id INTEGER NOT NULL,
            created_at TEXT NOT NULL
        )'
    );

    $db->exec(
        'CREATE TABLE IF NOT EXISTS wearing_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            userid INTEGER NOT NULL,
            itemid INTEGER NOT NULL,
            type TEXT NOT NULL DEFAULT "hat",
            part TEXT NOT NULL DEFAULT "",
            used INTEGER NOT NULL DEFAULT 1
        )'
    );

    $db->exec('CREATE TABLE IF NOT EXISTS settings (key TEXT PRIMARY KEY, value TEXT)');

    // wearing_items gained a "part" column when custom body parts arrived.
    $cols = $db->query('PRAGMA table_info(wearing_items)')->fetchAll(PDO::FETCH_ASSOC);
    $have = array();
    foreach ($cols as $col) {
        $have[$col['name']] = true;
    }
    if (!isset($have['part'])) {
        $db->exec('ALTER TABLE wearing_items ADD COLUMN part TEXT NOT NULL DEFAULT ""');
    }

    // The bundle is a single-user install: make sure an account exists.
    // Passwordless by design - the site only ever listens on the player's own
    // machine or LAN. The id comes from config.ini so a fresh database matches
    // the identity the launcher shows. Never touch an existing account here:
    // the launcher's setuser action is the only thing that renames or
    // renumbers it.
    if ((int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0) {
        $username = wb14_cfg('account', 'username', 'Player');
        $userId = (int)wb14_cfg('account', 'user_id', 1);
        if ($userId <= 0) {
            $userId = 1;
        }
        $stmt = $db->prepare(
            'INSERT INTO users (id, username, MembershipType, created_at, headcolor, torsocolor,
                                rightarmcolor, leftarmcolor, rightlegcolor, leftlegcolor)
             VALUES (:id, :u, "None", :d, 24, 194, 24, 24, 37, 37)'
        );
        $stmt->execute(array(':id' => $userId, ':u' => $username, ':d' => date('Y-m-d H:i:s')));
    }
}

/**
 * Older databases written by the Windows/Wine launcher store map paths as
 * Z:\... (or C:\...). Normalise them to native host paths so the Linux web
 * server can open the files. The launcher API translates back to Z:\... on
 * the way out.
 */
function wb14_db_migrate_paths($db)
{
    try {
        $rows = $db->query('SELECT row_id, source_path, asset_file FROM games')->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return;
    }
    $update = $db->prepare(
        'UPDATE games SET source_path = :p, asset_file = :f WHERE row_id = :row'
    );
    foreach ($rows as $row) {
        $source = wb14_path_to_host($row['source_path']);
        $asset = wb14_path_to_host($row['asset_file']);
        // Only rewrite entries that really point at something in the new
        // layout; stale rows from an older Windows install are left alone.
        if ($source !== $row['source_path'] && !@file_exists($source)) {
            $source = $row['source_path'];
        }
        if ($asset !== $row['asset_file'] && !@file_exists($asset)) {
            $asset = $row['asset_file'];
        }
        if ($source !== $row['source_path'] || $asset !== $row['asset_file']) {
            $update->execute(array(
                ':p'   => $source,
                ':f'   => $asset,
                ':row' => $row['row_id'],
            ));
        }
    }

    try {
        $active = $db->query("SELECT value FROM settings WHERE key = 'active_place_path'")->fetchColumn();
        if ($active !== false && $active !== null && $active !== '') {
            $host = wb14_path_to_host($active);
            if ($host !== $active) {
                $stmt = $db->prepare("UPDATE settings SET value = :v WHERE key = 'active_place_path'");
                $stmt->execute(array(':v' => $host));
            }
        }
    } catch (Exception $e) {
    }
}

function wb14_db()
{
    static $db = null;
    if ($db !== null) {
        return $db;
    }

    $file = wb14_data_path('wb14.sqlite');
    $db = new PDO('sqlite:' . $file);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $db->exec('PRAGMA busy_timeout = 5000');
    wb14_db_schema($db);
    wb14_db_migrate_paths($db);
    return $db;
}

function wb14_setting_get($key, $default)
{
    $db = wb14_db();
    $stmt = $db->prepare('SELECT value FROM settings WHERE key = :k');
    $stmt->execute(array(':k' => $key));
    $v = $stmt->fetchColumn();
    if ($v === false || $v === null) {
        return $default;
    }
    return $v;
}

function wb14_setting_set($key, $value)
{
    $db = wb14_db();
    $stmt = $db->prepare('REPLACE INTO settings (key, value) VALUES (:k, :v)');
    $stmt->execute(array(':k' => $key, ':v' => (string)$value));
}

// The endpoint scripts expect a ready $db, exactly like the full site's
// cfg/db.php provides.
$db = wb14_db();
