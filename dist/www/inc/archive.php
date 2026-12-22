<?php
/**
 * WayBack14 launcher bundle - 7-Zip archive helpers.
 *
 * A game can be stored as <name>.7z holding the place file, a picture and an
 * info.ini with the game's own id and name. PHP cannot unpack 7z by itself and
 * the bundle has no 7z extension, so this shells out to 7z.exe. The launcher
 * ships one under server\7zip; an installed 7-Zip is used as a fallback.
 *
 * PHP 5.4 compatible: no scalar type hints, no return types, no ??.
 */

if (!defined('WB14_ARCHIVE_LOADED')) {
    define('WB14_ARCHIVE_LOADED', true);

    /**
     * Quote one argument for cmd.exe.
     *
     * escapeshellarg() is unusable here: on Windows it replaces "!", "%" and
     * '"' with spaces, and "!" is perfectly legal in a game archive name (the
     * shipped example is "Survive The Disasters! (...).7z"). Windows file
     * names cannot contain a double quote, so wrapping is enough.
     */
    function wb14_cmd_quote($value)
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            return '"' . $value . '"';
        }
        return escapeshellarg($value);
    }

    /** Shell redirection that hides 7z's stderr on this platform. */
    function wb14_stderr_redirect()
    {
        return DIRECTORY_SEPARATOR === '\\' ? ' 2>NUL' : ' 2>/dev/null';
    }

    /** Places 7z may live, in priority order. */
    function wb14_7z_candidates()
    {
        $dist = defined('WB14_DIST') ? WB14_DIST : dirname(dirname(__DIR__));
        if (DIRECTORY_SEPARATOR === '/') {
            return array(
                $dist . '/server-linux/7zip/7z',
                $dist . '/server/7zip/7z',
                $dist . '/7z',
            );
        }
        return array(
            $dist . DIRECTORY_SEPARATOR . 'server' . DIRECTORY_SEPARATOR . '7zip' . DIRECTORY_SEPARATOR . '7z.exe',
            $dist . DIRECTORY_SEPARATOR . '7z.exe',
            'C:\\Program Files\\7-Zip\\7z.exe',
            'C:\\Program Files (x86)\\7-Zip\\7z.exe',
        );
    }

    /** Path to 7z/7z.exe, or '' when it is not installed. */
    function wb14_7z_exe()
    {
        static $exe = null;
        if ($exe !== null) {
            return $exe;
        }
        $exe = '';
        foreach (wb14_7z_candidates() as $candidate) {
            if (is_file($candidate)) {
                $exe = $candidate;
                break;
            }
        }
        if ($exe === '') {
            // Last resort: 7z somewhere on PATH.
            $path = getenv('PATH');
            if (is_string($path) && $path !== '') {
                $names = DIRECTORY_SEPARATOR === '/' ? array('7z', '7zz', '7za') : array('7z.exe');
                foreach (preg_split('/' . preg_quote(PATH_SEPARATOR, '/') . '/', $path) as $dir) {
                    $dir = trim($dir);
                    if ($dir === '') {
                        continue;
                    }
                    foreach ($names as $name) {
                        $candidate = rtrim($dir, '\\/') . DIRECTORY_SEPARATOR . $name;
                        if (is_file($candidate)) {
                            $exe = $candidate;
                            break 2;
                        }
                    }
                }
            }
        }
        return $exe;
    }

    /** True for a .7z game archive. */
    function wb14_is_7z($path)
    {
        return strtolower(substr((string)$path, -3)) === '.7z';
    }

    /**
     * Run 7z.exe and return its stdout, or false on failure.
     *
     * @param string $arguments already-quoted argument string
     */
    function wb14_7z_run($arguments)
    {
        $exe = wb14_7z_exe();
        if ($exe === '') {
            return false;
        }
        $out = array();
        $rc = 0;
        @exec(wb14_cmd_quote($exe) . ' ' . $arguments . wb14_stderr_redirect(), $out, $rc);
        if ($rc !== 0) {
            return false;
        }
        return implode("\n", $out);
    }

    /** Entry names in an archive, in archive order. */
    function wb14_7z_list($archive)
    {
        if (!is_file($archive)) {
            return array();
        }
        $text = wb14_7z_run('l -ba -slt ' . wb14_cmd_quote($archive));
        if ($text === false) {
            return array();
        }
        $names = array();
        foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
            if (strncmp($line, 'Path = ', 7) === 0) {
                $names[] = substr($line, 7);
            }
        }
        return $names;
    }

    /** Case-insensitive lookup of one entry by its file name. */
    function wb14_7z_find_entry($archive, $basename)
    {
        foreach (wb14_7z_list($archive) as $name) {
            $leaf = basename(str_replace('\\', '/', $name));
            if (strcasecmp($leaf, $basename) === 0) {
                return $name;
            }
        }
        return '';
    }

    /**
     * The place file inside an archive: game.rbxl/game.rbxlx if present,
     * otherwise the first .rbxl/.rbxlx entry.
     */
    function wb14_7z_place_entry($archive)
    {
        $fallback = '';
        foreach (wb14_7z_list($archive) as $name) {
            $leaf = strtolower(basename(str_replace('\\', '/', $name)));
            if ($leaf === 'game.rbxl' || $leaf === 'game.rbxlx') {
                return $name;
            }
            $ext = strtolower(pathinfo($leaf, PATHINFO_EXTENSION));
            if (($ext === 'rbxl' || $ext === 'rbxlx') && $fallback === '') {
                $fallback = $name;
            }
        }
        return $fallback;
    }

    /** Read a small text entry (info.ini) out of an archive. */
    function wb14_7z_read_text($archive, $entry)
    {
        if ($entry === '') {
            return false;
        }
        return wb14_7z_run('e -so ' . wb14_cmd_quote($archive) . ' ' . wb14_cmd_quote($entry));
    }

    /**
     * Extract one entry to a file. The archive is unpacked into a temporary
     * folder first so a half-written place is never served.
     */
    function wb14_7z_extract_entry($archive, $entry, $dest)
    {
        $exe = wb14_7z_exe();
        if ($exe === '' || !is_file($archive) || $entry === '') {
            return false;
        }

        $dir = dirname($dest);
        if (!is_dir($dir) && !@mkdir($dir, 0777, true)) {
            return false;
        }

        $tempDir = $dest . '.tmp' . getmypid() . mt_rand(1000, 9999);
        if (!@mkdir($tempDir, 0777, true)) {
            return false;
        }

        $cmd = wb14_cmd_quote($exe) . ' e -y -o' . wb14_cmd_quote($tempDir)
            . ' ' . wb14_cmd_quote($archive) . ' ' . wb14_cmd_quote($entry) . wb14_stderr_redirect();
        $out = array();
        $rc = 0;
        @exec($cmd, $out, $rc);

        $leaf = basename(str_replace('\\', '/', $entry));
        $extracted = $tempDir . DIRECTORY_SEPARATOR . $leaf;
        $ok = ($rc === 0 && is_file($extracted));

        if ($ok) {
            if (is_file($dest)) {
                @unlink($dest);
            }
            $ok = @rename($extracted, $dest);
        }

        if (is_file($extracted)) {
            @unlink($extracted);
        }
        @rmdir($tempDir);
        return $ok;
    }

    /**
     * Parse an INI-like text literally.
     *
     * info.ini uses quoted strings and the word null; parse_ini_string() would
     * evaluate the unquoted values, which is the same trap that mangled the
     * .ROBLOSECURITY cookie. Only the simple key = value shape is needed.
     */
    function wb14_ini_text($text)
    {
        $out = array();
        if (!is_string($text) || $text === '') {
            return $out;
        }
        foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === ';' || $line[0] === '#') {
                continue;
            }
            $eq = strpos($line, '=');
            if ($eq === false) {
                continue;
            }
            $key = strtolower(trim(substr($line, 0, $eq)));
            $value = trim(substr($line, $eq + 1));
            $len = strlen($value);
            if ($len >= 2) {
                $first = $value[0];
                $last = $value[$len - 1];
                if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                    $value = substr($value, 1, $len - 2);
                }
            }
            $out[$key] = $value;
        }
        return $out;
    }

    /** id/name/creator/... from an archive's info.ini. Empty when absent. */
    function wb14_7z_info($archive)
    {
        $entry = wb14_7z_find_entry($archive, 'info.ini');
        if ($entry === '') {
            return array();
        }
        $text = wb14_7z_read_text($archive, $entry);
        if ($text === false) {
            return array();
        }
        return wb14_ini_text($text);
    }
}
