<?php
/**
 * WayBack14 launcher bundle - shared configuration.
 *
 * Everything here is read from config.ini, which sits next to the launcher
 * executable. The launcher writes that file; PHP only reads it, so the two
 * always agree on the port, the asset cache flag and the Roblox cookie.
 *
 * Target runtime: PHP 5.4 (the last PHP that runs on Windows XP), so this
 * file deliberately avoids PHP 7 syntax: no ??, no scalar type hints, no
 * return types, no arrow functions, no dirname($x, $levels).
 */

if (!defined('WB14_CONFIG_LOADED')) {
    define('WB14_CONFIG_LOADED', true);

    define('WB14_WWW', dirname(__DIR__));            // ...\dist\www
    define('WB14_DIST', dirname(WB14_WWW));          // ...\dist
    define('WB14_DATA', WB14_DIST . DIRECTORY_SEPARATOR . 'data');
    define('WB14_SECRET', WB14_DIST . DIRECTORY_SEPARATOR . 'secret');

    // Every ordinary place uses the same id, like the real launchers of the
    // era. A .7z can override it from its info.ini.
    if (!defined('WB14_DEFAULT_PLACE_ID')) {
        define('WB14_DEFAULT_PLACE_ID', 1818);
    }

    function wb14_ini()
    {
        static $ini = null;
        if ($ini !== null) {
            return $ini;
        }
        $path = WB14_DIST . DIRECTORY_SEPARATOR . 'config.ini';
        $ini = is_file($path) ? @parse_ini_file($path, true) : array();
        if (!is_array($ini)) {
            $ini = array();
        }
        return $ini;
    }

    function wb14_cfg($section, $key, $default)
    {
        $ini = wb14_ini();
        if (isset($ini[$section]) && isset($ini[$section][$key]) && $ini[$section][$key] !== '') {
            return $ini[$section][$key];
        }
        return $default;
    }

    /**
     * Read one value literally, without PHP's INI parser.
     *
     * parse_ini_file() evaluates unquoted values as expressions, and "|" and
     * "-" are operators. A .ROBLOSECURITY cookie starts with
     * "_|WARNING:-DO-NOT-SHARE-...", so the parser returns "0" for it and
     * every authenticated asset request then fails. Anything that is a
     * literal (the cookie, a folder name) must come from here instead.
     */
    function wb14_cfg_raw($section, $key, $default)
    {
        $path = WB14_DIST . DIRECTORY_SEPARATOR . 'config.ini';
        if (!is_file($path)) {
            return $default;
        }
        $lines = @file($path, FILE_IGNORE_NEW_LINES);
        if (!is_array($lines)) {
            return $default;
        }

        $inSection = false;
        $value = null;
        foreach ($lines as $line) {
            $trim = trim($line);
            if ($trim === '' || $trim[0] === ';' || $trim[0] === '#') {
                continue;
            }
            if ($trim[0] === '[') {
                $inSection = (strcasecmp($trim, '[' . $section . ']') === 0);
                continue;
            }
            if (!$inSection) {
                continue;
            }
            $eq = strpos($trim, '=');
            if ($eq === false) {
                continue;
            }
            if (strcasecmp(trim(substr($trim, 0, $eq)), $key) === 0) {
                $value = trim(substr($trim, $eq + 1));
                break;
            }
        }

        if ($value === null) {
            return $default;
        }
        // A quoted value keeps its exact text; the quotes themselves go.
        $len = strlen($value);
        if ($len >= 2) {
            $first = $value[0];
            $last = $value[$len - 1];
            if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                $value = substr($value, 1, $len - 2);
            }
        }
        return $value === '' ? $default : $value;
    }

    function wb14_port()
    {
        return (int)wb14_cfg('general', 'port', 80);
    }

    function wb14_host()
    {
        return wb14_cfg('general', 'host', 'wayback.ll');
    }

    /** Base URL the 2014 client should talk to, without a trailing slash. */
    function wb14_site_url()
    {
        $port = wb14_port();
        return 'http://' . wb14_host() . ($port == 80 ? '' : ':' . $port);
    }

    function wb14_asset_cache_enabled()
    {
        $v = strtolower(wb14_cfg('assets', 'cache', '1'));
        return !($v === '0' || $v === 'off' || $v === 'false' || $v === 'no');
    }

    /** Where the cookie came from, for the launcher's status line. */
    function wb14_roblox_cookie_source()
    {
        if (wb14_cookie_looks_real(trim((string)getenv('WB14_ROBLOX_COOKIE')))) {
            return 'WB14_ROBLOX_COOKIE';
        }
        if (wb14_cookie_looks_real(trim(wb14_cfg_raw('assets', 'cookie', '')))) {
            return 'config.ini';
        }
        foreach (wb14_cookie_files() as $file) {
            if (is_file($file) && wb14_cookie_looks_real(trim(@file_get_contents($file)))) {
                return $file;
            }
        }
        return '';
    }

    /**
     * Places the cookie file may live, in priority order.
     *
     * dist\data is the documented spot. The other two cover running straight
     * from the source tree: the bundle's data\ folder, and the repository's
     * data\ folder one level above the bundle.
     */
    function wb14_cookie_files()
    {
        $launcher = dirname(WB14_DIST);              // ...\launcher
        $repo = dirname($launcher);                  // ...\WB14Rehost
        return array(
            WB14_DATA . DIRECTORY_SEPARATOR . 'roblox-cookie.txt',
            $launcher . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'roblox-cookie.txt',
            $repo . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'roblox-cookie.txt',
        );
    }

    /**
     * A real .ROBLOSECURITY value is several hundred characters. Anything
     * much shorter has been mangled somewhere (the INI expression parser
     * turns it into "0"), so it is safer to fall back to the cookie file.
     */
    function wb14_cookie_looks_real($raw)
    {
        return is_string($raw) && strlen(trim($raw)) >= 100;
    }

    /** .ROBLOSECURITY value used for upstream asset requests, or ''. */
    function wb14_roblox_cookie()
    {
        // The environment variable wins so a user can keep the credential off
        // disk entirely.
        $raw = trim((string)getenv('WB14_ROBLOX_COOKIE'));
        if (!wb14_cookie_looks_real($raw)) {
            $raw = trim(wb14_cfg_raw('assets', 'cookie', ''));
        }
        if (!wb14_cookie_looks_real($raw)) {
            $raw = '';
            foreach (wb14_cookie_files() as $file) {
                if (!is_file($file)) {
                    continue;
                }
                $candidate = trim(@file_get_contents($file));
                if (wb14_cookie_looks_real($candidate)) {
                    $raw = $candidate;
                    break;
                }
            }
        }
        if ($raw === '') {
            return '';
        }
        if (stripos($raw, '.ROBLOSECURITY=') === 0) {
            $raw = substr($raw, strlen('.ROBLOSECURITY='));
        }
        if (strpos($raw, ';') !== false) {
            $raw = trim(substr($raw, 0, strpos($raw, ';')));
        }
        if ($raw === '' || preg_match('/[\s\x00-\x1f]/', $raw)) {
            return '';
        }
        return $raw;
    }

    function wb14_data_path($name)
    {
        if (!is_dir(WB14_DATA)) {
            @mkdir(WB14_DATA, 0777, true);
        }
        return WB14_DATA . DIRECTORY_SEPARATOR . $name;
    }

    /** Create the data/asset directory on first use. */
    function wb14_asset_dir()
    {
        $dir = wb14_data_path('asset');
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        return $dir;
    }

    /**
     * Wine drive mappings for paths sent by the Windows launcher.
     *
     * WayBack.exe runs under Wine/Proton, so the map paths it sends through
     * api/launcher.php use a Windows Wine drive path to dist\maps\foo.rbxl.
     * Native PHP needs the Linux host path instead. The reverse conversion is
     * used when the launcher API hands paths back to WayBack.exe.
     */
    function wb14_wine_prefix()
    {
        $env = getenv('WB14_WINE_PREFIX');
        if (is_string($env) && $env !== '' && is_dir($env)) {
            return rtrim($env, '/\\');
        }
        $prefix = dirname(WB14_DIST) . DIRECTORY_SEPARATOR . 'proton-data'
            . DIRECTORY_SEPARATOR . 'pfx';
        return is_dir($prefix) ? $prefix : '';
    }

    function wb14_wine_drives()
    {
        static $drives = null;
        if ($drives !== null) {
            return $drives;
        }
        $drives = array('z' => '/');
        $prefix = wb14_wine_prefix();
        if ($prefix === '') {
            return $drives;
        }
        $dosdevices = $prefix . DIRECTORY_SEPARATOR . 'dosdevices';
        if (!is_dir($dosdevices)) {
            return $drives;
        }
        $entries = @scandir($dosdevices);
        if (!is_array($entries)) {
            return $drives;
        }
        foreach ($entries as $entry) {
            if (strlen($entry) !== 2 || $entry[1] !== ':' || !ctype_alpha($entry[0])) {
                continue;
            }
            $target = @realpath($dosdevices . DIRECTORY_SEPARATOR . $entry);
            if ($target === false || $target === '') {
                continue;
            }
            $letter = strtolower($entry[0]);
            if ($letter === 'z') {
                continue;
            }
            $drives[$letter] = rtrim(str_replace('\\', '/', $target), '/');
            if ($drives[$letter] === '') {
                $drives[$letter] = '/';
            }
        }
        return $drives;
    }

    /** Convert a Wine/Windows drive path to a native host path. */
    function wb14_path_to_host($path)
    {
        if (!is_string($path) || $path === '') {
            return $path;
        }
        $original = $path;
        $path = trim($path);
        if (strncmp($path, '\\\\?\\', 4) === 0) {
            $path = substr($path, 4);
        }
        $matches = array();
        if (!preg_match('~^([A-Za-z]):[\\\\/](.*)$~', $path, $matches)) {
            return $original;
        }
        $drives = wb14_wine_drives();
        $letter = strtolower($matches[1]);
        if (!isset($drives[$letter])) {
            return $original;
        }
        $rest = str_replace('\\', '/', $matches[2]);
        $base = rtrim($drives[$letter], '/');
        return $base . '/' . $rest;
    }

    /** Convert a native host path back to the form WayBack.exe under Wine expects. */
    function wb14_path_to_client($path)
    {
        if (!is_string($path) || $path === '' || $path[0] !== '/') {
            return $path;
        }
        $path = str_replace('\\', '/', $path);
        $drives = wb14_wine_drives();
        $bestLetter = '';
        $bestBase = '';
        foreach ($drives as $letter => $base) {
            $base = rtrim($base, '/');
            if ($base === '') {
                $match = true;
            } else {
                $match = ($path === $base || strncmp($path, $base . '/', strlen($base) + 1) === 0);
            }
            if ($match && strlen($base) >= strlen($bestBase)) {
                $bestLetter = $letter;
                $bestBase = $base;
            }
        }
        if ($bestLetter === '') {
            $bestLetter = 'z';
            $bestBase = '';
        }
        $rest = ltrim(substr($path, strlen($bestBase)), '/');
        return strtoupper($bestLetter) . ':\\' . str_replace('/', '\\', $rest);
    }

    if (!defined('WB14_SITE')) {
        define('WB14_SITE', wb14_site_url());
    }
}
