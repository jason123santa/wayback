<?php
/**
 * WayBack14 launcher bundle - remote asset fetcher.
 *
 * The bundle ships no Roblox assets (they are megabytes of hats, faces and
 * textures). When the client asks for an asset we do not have, this fetches it
 * from Roblox's asset delivery API. When "cache" is enabled in config.ini the
 * result is stored under dist\data\asset\<id> for the next launch; when it is
 * disabled the bytes are streamed straight through.
 *
 * The .ROBLOSECURITY cookie from config.ini is only ever used for these
 * outgoing server-side requests. It is never echoed back to a client.
 *
 * PHP 5.4 compatible: no scalar type hints, no return types, no ??.
 */

if (!defined('WB14_ASSETFETCH_LOADED')) {
    define('WB14_ASSETFETCH_LOADED', true);

    require_once __DIR__ . '/../cfg/config.php';

    define('WB14_ASSET_MAX_BYTES', 67108864); // 64 MiB
    define('WB14_ASSET_MISS_TTL', 3600);

    /**
     * Canonical decimal asset id, or '' when it is not a positive number.
     *
     * Asset ids are kept as strings: modern clothing ids are past signed
     * 32-bit and this PHP is 32-bit, so (int) would wrap them.
     */
    function wb14_asset_normalize_id($id)
    {
        $id = trim((string)$id);
        if ($id === '' || !ctype_digit($id)) {
            return '';
        }
        $id = ltrim($id, '0');
        return $id === '' ? '' : $id;
    }

    function wb14_asset_path($id)
    {
        return wb14_asset_dir() . DIRECTORY_SEPARATOR . wb14_asset_normalize_id($id);
    }

    function wb14_asset_miss_dir()
    {
        $dir = wb14_data_path('asset-miss');
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        return $dir;
    }

    /**
     * A failed fetch is remembered for an hour so a missing hat does not make
     * every spawn wait on the network. The cookie is part of the stamp: if the
     * user adds one, the old failures are retried instead of being trusted.
     */
    function wb14_asset_miss_stamp()
    {
        $cookie = wb14_roblox_cookie();
        return $cookie === '' ? 'none' : substr(sha1($cookie), 0, 12);
    }

    function wb14_asset_recent_miss($id)
    {
        $id = wb14_asset_normalize_id($id);
        if ($id === '') {
            return false;
        }
        $path = wb14_asset_miss_dir() . DIRECTORY_SEPARATOR . $id;
        if (!is_file($path)) {
            return false;
        }
        $raw = trim((string)@file_get_contents($path));
        $parts = preg_split('/\s+/', $raw);
        $when = isset($parts[0]) ? (int)$parts[0] : 0;
        if ((time() - $when) >= WB14_ASSET_MISS_TTL) {
            return false;
        }
        $stamp = isset($parts[1]) ? $parts[1] : '';
        return $stamp === wb14_asset_miss_stamp();
    }

    function wb14_asset_mark_miss($id)
    {
        $id = wb14_asset_normalize_id($id);
        if ($id === '') {
            return;
        }
        @file_put_contents(
            wb14_asset_miss_dir() . DIRECTORY_SEPARATOR . $id,
            time() . ' ' . wb14_asset_miss_stamp()
        );
    }

    function wb14_asset_clear_miss($id)
    {
        $id = wb14_asset_normalize_id($id);
        if ($id === '') {
            return;
        }
        $path = wb14_asset_miss_dir() . DIRECTORY_SEPARATOR . $id;
        if (is_file($path)) {
            @unlink($path);
        }
    }

    /**
     * Locate a curl executable. PHP 5.4 on Windows links OpenSSL 0.9.8, which
     * cannot speak the TLS 1.2 that Roblox's CDN requires, so for HTTPS we
     * shell out to curl when one is available. A bundled copy wins, then the
     * one Microsoft ships with Windows 10+.
     */
    function wb14_curl_exe()
    {
        static $found = null;
        if ($found !== null) {
            return $found;
        }

        if (DIRECTORY_SEPARATOR === '/') {
            $candidates = array(
                WB14_DIST . '/server-linux/bin/curl',
                'curl',
            );
        } else {
            $candidates = array(
                WB14_DIST . DIRECTORY_SEPARATOR . 'server' . DIRECTORY_SEPARATOR . 'curl' . DIRECTORY_SEPARATOR . 'curl.exe',
                getenv('SystemRoot') . '\\System32\\curl.exe',
                'curl.exe',
            );
        }

        foreach ($candidates as $candidate) {
            if ($candidate !== 'curl.exe' && $candidate !== 'curl' && !is_file($candidate)) {
                continue;
            }
            $cmd = escapeshellarg($candidate) . ' --version';
            $out = array();
            $code = 1;
            @exec($cmd . (DIRECTORY_SEPARATOR === '\\' ? ' 2>NUL' : ' 2>/dev/null'), $out, $code);
            if ($code === 0) {
                $found = $candidate;
                return $found;
            }
        }

        $found = '';
        return $found;
    }

    /**
     * Download with curl.exe into a temp file. Returns array(status, body, error).
     */
    function wb14_curl_get($exe, $url, $cookie, $timeout)
    {
        $out = array('status' => 0, 'body' => '', 'error' => '');

        $tmpDir = wb14_data_path('tmp');
        if (!is_dir($tmpDir)) {
            @mkdir($tmpDir, 0777, true);
        }
        $file = $tmpDir . DIRECTORY_SEPARATOR . 'curl-' . getmypid() . '-' . mt_rand(1000, 9999) . '.bin';

        $cmd = escapeshellarg($exe)
            . ' -sS -L --fail --max-redirs 5 --connect-timeout 10 --max-time ' . (int)$timeout
            . ' -A ' . escapeshellarg('Mozilla/5.0 (Windows NT 6.1; WOW64) WB14Rehost/1.0')
            . ' -o ' . escapeshellarg($file);
        if ($cookie !== '') {
            $cmd .= ' -H ' . escapeshellarg('Cookie: .ROBLOSECURITY=' . $cookie);
        }
        $cmd .= ' ' . escapeshellarg($url) . (DIRECTORY_SEPARATOR === '\\' ? ' 2>NUL' : ' 2>/dev/null');

        $lines = array();
        $code = 1;
        @exec($cmd, $lines, $code);

        // --fail turns an HTTP error into a non-zero exit code, so a clean
        // exit means we have the asset.
        $status = ($code === 0) ? 200 : 0;

        if (is_file($file)) {
            $size = filesize($file);
            if ($size > 0 && $size <= WB14_ASSET_MAX_BYTES) {
                $out['body'] = (string)file_get_contents($file);
            }
            @unlink($file);
        }

        $out['status'] = $status;
        if ($code !== 0) {
            $out['error'] = 'curl exit ' . $code;
        }
        return $out;
    }

    /**
     * Small HTTP helper. Returns array(status, body, error).
     */
    function wb14_asset_http($url, $cookie, $timeout)
    {
        $out = array('status' => 0, 'body' => '', 'error' => '');
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_MAXREDIRS, 5);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
            curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
            curl_setopt($ch, CURLOPT_ENCODING, '');
            curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0 (Windows NT 6.1; WOW64) WB14Rehost/1.0');
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
            if ($cookie !== '') {
                curl_setopt($ch, CURLOPT_COOKIE, '.ROBLOSECURITY=' . $cookie);
            }

            $body = curl_exec($ch);
            $out['status'] = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $out['error'] = curl_error($ch);
            curl_close($ch);
            $out['body'] = is_string($body) ? $body : '';
            return $out;
        }

        // Fallback for old Windows PHP builds without the curl extension.
        $exe = wb14_curl_exe();
        if ($exe !== '') {
            return wb14_curl_get($exe, $url, $cookie, $timeout);
        }
        $out['error'] = 'curl extension missing';
        return $out;
    }

    function wb14_asset_looks_real($body)
    {
        if ($body === '') {
            return false;
        }
        if (strncmp($body, '{"errors"', 9) === 0 || strncmp($body, '{"message"', 10) === 0) {
            return false;
        }
        $head = ltrim(substr($body, 0, 32));
        if (stripos($head, '<!DOCTYPE') === 0 || stripos($head, '<html') === 0) {
            return false;
        }
        return true;
    }

    /**
     * Roblox's CDN sometimes returns a gzip stream without a Content-Encoding
     * header (the "?encoding=gzip" form), which curl will not decode for us.
     */
    function wb14_asset_decompress($body)
    {
        if (strlen($body) > 2 && strncmp($body, "\x1f\x8b", 2) === 0) {
            $decoded = @gzdecode($body);
            if ($decoded !== false && $decoded !== '') {
                return $decoded;
            }
        }
        return $body;
    }

    /**
     * Fetch an asset. Returns the bytes, or false.
     *
     * @param string $id    asset id as a decimal string (may be 64-bit)
     * @param bool   $force ignore the negative cache
     */
    function wb14_asset_fetch($id, $force)
    {
        $id = wb14_asset_normalize_id($id);
        if ($id === '') {
            return false;
        }

        $dest = wb14_asset_path($id);
        $cache = wb14_asset_cache_enabled();

        if ($cache && !$force && is_file($dest) && filesize($dest) > 0) {
            return file_get_contents($dest);
        }
        if (!$force && wb14_asset_recent_miss($id)) {
            return false;
        }

        $cookie = wb14_roblox_cookie();
        $body = '';

        $v2 = wb14_asset_http('https://assetdelivery.roblox.com/v2/assetId/' . $id, $cookie, 20);
        if ($v2['status'] === 200 && $v2['body'] !== '') {
            $json = json_decode($v2['body'], true);
            if (is_array($json) && !empty($json['locations'][0]['location'])) {
                $cdn = wb14_asset_http($json['locations'][0]['location'], '', 45);
                if ($cdn['status'] === 200 && wb14_asset_looks_real($cdn['body'])) {
                    $body = $cdn['body'];
                }
            }
        }

        if ($body === '') {
            $v1 = wb14_asset_http('https://assetdelivery.roblox.com/v1/asset/?id=' . $id, $cookie, 45);
            if ($v1['status'] === 200 && wb14_asset_looks_real($v1['body'])) {
                $body = $v1['body'];
            }
        }

        if ($body === '' || strlen($body) > WB14_ASSET_MAX_BYTES) {
            wb14_asset_mark_miss($id);
            error_log('[assetfetch] id=' . $id . ' failed (cookie=' . ($cookie === '' ? 'none' : 'present') . ')');
            return false;
        }

        $body = wb14_asset_decompress($body);

        if ($cache) {
            $tmp = $dest . '.part.' . getmypid();
            if (@file_put_contents($tmp, $body) !== false && @rename($tmp, $dest)) {
                wb14_asset_clear_miss($id);
            } else {
                @unlink($tmp);
            }
        } else {
            wb14_asset_clear_miss($id);
        }

        return $body;
    }

    /**
     * Rewrite absolute roblox.com asset links to this server.
     *
     * A shirt, pants, t-shirt, face or hat is a small XML wrapper whose <url>
     * points at www.roblox.com/asset/?id=... . A client on the LAN cannot
     * reach that, and even with internet it would fetch today's version of
     * the texture. Pointing the link at our own /Asset/ makes the client pull
     * the texture through the same cache (and the same cookie) as the rest.
     */
    function wb14_asset_rewrite($body, $base)
    {
        if ($body === '' || $body === null) {
            return $body;
        }
        // Only XML assets carry links; leave PNG/JPEG/place files untouched.
        if (strncmp($body, '<roblox', 7) !== 0 && strncmp($body, '<?xml', 5) !== 0) {
            return $body;
        }
        $base = rtrim((string)$base, '/');
        if ($base === '') {
            return $body;
        }
        return preg_replace(
            '#https?://(?:[a-z0-9-]+\.)*roblox\.com/(?:v1/)?asset/?\?id=([0-9]+)#i',
            $base . '/Asset/?id=$1',
            $body
        );
    }

    /** Best-effort content type from the first bytes of an asset. */
    function wb14_asset_type_from_bytes($body)
    {
        if ($body === '' || $body === null) {
            return 'application/octet-stream';
        }
        if (strncmp($body, "\x89PNG\r\n\x1a\n", 8) === 0) {
            return 'image/png';
        }
        if (strncmp($body, "\xFF\xD8\xFF", 3) === 0) {
            return 'image/jpeg';
        }
        if (strncmp($body, 'GIF8', 4) === 0) {
            return 'image/gif';
        }
        if (strncmp($body, '<roblox', 7) === 0 || strncmp($body, '<?xml', 5) === 0) {
            return 'text/plain';
        }
        return 'application/octet-stream';
    }

    /** Best-effort content type from the first bytes of an asset file. */
    function wb14_asset_content_type($path)
    {
        $fh = @fopen($path, 'rb');
        $magic = $fh ? (string)fread($fh, 8) : '';
        if ($fh) {
            fclose($fh);
        }
        return wb14_asset_type_from_bytes($magic);
    }
}
