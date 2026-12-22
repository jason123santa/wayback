<?php
/**
 * Legacy asset conversion for the 2014 client.
 *
 * Some assets were updated in-place on Roblox to newer formats (binary mesh
 * v3/v4/v5, newer binary RBXM) that the 2014 client cannot parse. This module
 * converts those assets to legacy-compatible forms before serving them.
 *
 * Conversion is best-effort and fail-safe: on any error the original bytes
 * are returned unchanged.
 */

if (!defined('WB14_ASSETCONVERT_LOADED')) {
    define('WB14_ASSETCONVERT_LOADED', true);

    function wb14_asset_convert_enabled()
    {
        // Enabled by default; can be turned off in config.ini [assets] convert_legacy=0
        if (function_exists('wb14_config')) {
            $v = wb14_config('assets', 'convert_legacy', '1');
            return $v === '1' || strtolower($v) === 'true' || $v === 'yes';
        }
        return true;
    }

    function wb14_legacy_convert_tool()
    {
        // Linux bundled helper
        $py = WB14_DIST . DIRECTORY_SEPARATOR . 'server' . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'legacy_asset_convert.py';
        if (is_file($py)) {
            return $py;
        }
        return '';
    }

    function wb14_find_python()
    {
        static $found = null;
        if ($found !== null) return $found;
        $candidates = array('python3', 'python');
        $null = (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') ? 'NUL' : '/dev/null';
        foreach ($candidates as $c) {
            $out = array();
            $code = 1;
            @exec(escapeshellarg($c) . ' --version 2>' . $null, $out, $code);
            if ($code === 0) { $found = $c; return $found; }
        }
        $found = '';
        return $found;
    }

    function wb14_mesh_v2_build($verts, $faces)
    {
        $out = "version 2.00\n";
        $hdrSize = 12;
        $vtxSize = 36;
        $faceSize = 12;
        $out .= pack('vCCVV', $hdrSize, $vtxSize, $faceSize, count($verts), count($faces));
        foreach ($verts as $v) {
            // px,py,pz,nx,ny,nz,tu,tv, rgba
            $out .= pack('ffffffffV', $v[0],$v[1],$v[2],$v[3],$v[4],$v[5],$v[6],$v[7], 0);
        }
        foreach ($faces as $f) {
            $out .= pack('VVV', $f[0], $f[1], $f[2]);
        }
        return $out;
    }

    function wb14_mesh_parse_v3v4v5($body)
    {
        $nl = strpos($body, "\n");
        if ($nl === false) return false;
        $headerLine = trim(substr($body, 0, $nl));
        $pos = $nl + 1;
        $len = strlen($body);

        if (strpos($headerLine, 'version 3.') === 0) {
            if ($pos + 16 > $len) return false;
            $h = unpack('vhdr/vvtx/Cface/Clod', substr($body, $pos, 6));
            $hdrSize = $h['hdr']; $vtxSize = $h['vtx']; $faceSize = $h['face']; $lodSize = $h['lod'];
            $base = $pos;
            $pos += 6;
            if ($hdrSize < 12) return false;
            $counts = unpack('VnLods/VnVerts/VnFaces', substr($body, $pos, 12));
            $numVerts = $counts['nVerts'];
            $numFaces = $counts['nFaces'];
            $pos = $base + $hdrSize;
        } elseif (strpos($headerLine, 'version 4.') === 0 || strpos($headerLine, 'version 5.') === 0) {
            if ($pos + 16 > $len) return false;
            $h = unpack('vhdr/vvtx/vface/vlod', substr($body, $pos, 8));
            $hdrSize = $h['hdr']; $vtxSize = $h['vtx']; $faceSize = $h['face']; $lodSize = $h['lod'];
            $base = $pos;
            $pos += 8;
            if ($hdrSize < 20) return false;
            $counts = unpack('VnLods/VnVerts/VnFaces', substr($body, $pos, 12));
            $numLods = $counts['nLods'];
            $numVerts = $counts['nVerts'];
            $numFaces = $counts['nFaces'];
            $pos = $base + $hdrSize;
        } else {
            return false;
        }

        if ($vtxSize < 32 || $faceSize < 12) return false;
        if ($numVerts < 0 || $numVerts > 500000 || $numFaces < 0 || $numFaces > 500000) return false;
        if ($pos + ($numVerts * $vtxSize) + ($numFaces * $faceSize) > $len) return false;

        $verts = array();
        for ($i = 0; $i < $numVerts; $i++) {
            $v = unpack('fpx/fpy/fpz/fnx/fny/fnz/ftu/ftv', substr($body, $pos, 32));
            $verts[] = array($v['px'],$v['py'],$v['pz'],$v['nx'],$v['ny'],$v['nz'],$v['tu'],$v['tv']);
            $pos += $vtxSize;
        }
        $faces = array();
        for ($i = 0; $i < $numFaces; $i++) {
            $f = unpack('Va/Vb/Vc', substr($body, $pos, 12));
            $faces[] = array($f['a'], $f['b'], $f['c']);
            $pos += $faceSize;
        }

        // v4/v5: use LOD0 face count if present
        if (isset($numLods) && $numLods > 0 && isset($lodSize) && $lodSize >= 2) {
            if ($pos + $lodSize <= $len) {
                if ($lodSize == 4) {
                    $lod0 = unpack('Vn', substr($body, $pos, 4));
                    $lod0 = $lod0['n'];
                } else {
                    $lod0 = unpack('vn', substr($body, $pos, 2));
                    $lod0 = $lod0['n'];
                }
                if ($lod0 > 0 && $lod0 <= count($faces)) {
                    $faces = array_slice($faces, 0, $lod0);
                }
            }
        }

        if (count($verts) === 0 || count($faces) === 0) return false;
        return array($verts, $faces);
    }

    function wb14_mesh_convert_php($body)
    {
        if (strncmp($body, 'version 3.', 10) !== 0 && strncmp($body, 'version 4.', 10) !== 0 && strncmp($body, 'version 5.', 10) !== 0) {
            return null;
        }
        $parsed = wb14_mesh_parse_v3v4v5($body);
        if ($parsed === false) return null;
        return wb14_mesh_v2_build($parsed[0], $parsed[1]);
    }

    /**
     * Convert asset bytes to a legacy-compatible format when needed.
     * Returns converted bytes, or the original bytes if no conversion applied.
     */
    function wb14_asset_convert_legacy($body, $id)
    {
        if ($body === '' || $body === null) return $body;
        if (!wb14_asset_convert_enabled()) return $body;

        // Quick checks: only attempt for mesh/binary-rbxm looking data.
        $isMesh = (strncmp($body, 'version ', 8) === 0);
        $isBinaryRbxm = (strncmp($body, '<roblox!', 8) === 0);
        if (!$isMesh && !$isBinaryRbxm) {
            return $body;
        }
        // Mesh v1/v2.00 already ok.
        if ($isMesh && (strncmp($body, 'version 1.', 10) === 0 || strncmp($body, 'version 2.00', 12) === 0)) {
            return $body;
        }

        // Pure-PHP mesh conversion first (portable, no deps).
        if ($isMesh) {
            $converted = wb14_mesh_convert_php($body);
            if ($converted !== null && $converted !== '') {
                error_log('[assetconvert] id=' . $id . ' mesh converted (php)');
                return $converted;
            }
        }

        $python = wb14_find_python();
        if ($python === '') return $body;

        $tmpDir = wb14_data_path('tmp');
        if (!is_dir($tmpDir)) { @mkdir($tmpDir, 0777, true); }
        $base = 'conv-' . getmypid() . '-' . mt_rand(1000, 999999);
        $in = $tmpDir . DIRECTORY_SEPARATOR . $base . '.in';
        $out = $tmpDir . DIRECTORY_SEPARATOR . $base . '.out';
        $null = (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') ? 'NUL' : '/dev/null';

        if (@file_put_contents($in, $body) === false) {
            return $body;
        }

        $result = $body;

        // Binary RBXM: convert to RBXMX (XML) so the 2014 client can read it.
        if ($isBinaryRbxm) {
            $rbxmTool = WB14_DIST . DIRECTORY_SEPARATOR . 'server' . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'rbxm_convert.py';
            if (is_file($rbxmTool)) {
                $cmd = escapeshellarg($python) . ' ' . escapeshellarg($rbxmTool) . ' ' . escapeshellarg($in) . ' ' . escapeshellarg($out) . ' 2>' . $null;
                $lines = array();
                $code = 1;
                @exec($cmd, $lines, $code);
                if ($code === 0 && is_file($out) && filesize($out) > 0) {
                    $converted = @file_get_contents($out);
                    if ($converted !== false && $converted !== '') {
                        error_log('[assetconvert] id=' . $id . ' rbxm->rbxmx converted');
                        @unlink($in);
                        @unlink($out);
                        return $converted;
                    }
                }
                @unlink($out);
            }
        }

        // External helper (python script) as fallback for meshes/other.
        $tool = wb14_legacy_convert_tool();
        if ($tool !== '') {
            $cmd = escapeshellarg($python) . ' ' . escapeshellarg($tool) . ' ' . escapeshellarg($in) . ' ' . escapeshellarg($out) . ' 2>' . $null;
            $lines = array();
            $code = 1;
            @exec($cmd, $lines, $code);
            if ($code === 0 && is_file($out) && filesize($out) > 0) {
                $converted = @file_get_contents($out);
                if ($converted !== false && $converted !== '') {
                    $result = $converted;
                    error_log('[assetconvert] id=' . $id . ' converted to legacy format (tool)');
                }
            }
        }

        @unlink($in);
        @unlink($out);
        return $result;
    }
}
