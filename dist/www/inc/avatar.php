<?php
/**
 * inc/avatar.php - avatar storage in INI files.
 *
 * Avatars are no longer kept in SQLite. The launcher edits one live avatar
 * (current.ini) and can save named copies next to it. Kanvas JSON exports are
 * read-only imports: loading one copies its values into current.ini.
 *
 * File layout, under the folder named by config.ini [avatars] folder:
 *
 *   current.ini   the avatar the site serves to the 2014 client
 *   *.ini         saved avatars, shown in the launcher and the phone page
 *   *.json        Kanvas exports, load-only
 *
 * Target runtime: PHP 5.4 on x86. Item ids are handled as decimal strings so a
 * 15-digit modern clothing id survives; never cast an item id to (int).
 */

require_once __DIR__ . '/../cfg/config.php';

/** The six body colours, in the order the launcher and client use. */
function wb14_avatar_color_keys()
{
    return array('head', 'torso', 'leftArm', 'rightArm', 'leftLeg', 'rightLeg');
}

/** The six body-part mesh slots. */
function wb14_avatar_part_keys()
{
    return array('head', 'torso', 'leftArm', 'rightArm', 'leftLeg', 'rightLeg');
}

/** A blank avatar: the mock-up colours and the default R6 meshes. */
function wb14_avatar_default()
{
    return array(
        'colors' => array(
            'head'     => 24,
            'torso'    => 194,
            'leftArm'  => 24,
            'rightArm' => 24,
            'leftLeg'  => 37,
            'rightLeg' => 37,
        ),
        'bodyParts' => array(
            'head'     => '0',
            'torso'    => '0',
            'leftArm'  => '0',
            'rightArm' => '0',
            'leftLeg'  => '0',
            'rightLeg' => '0',
        ),
        'hats'     => array(),
        'gear'     => '0',
        'face'     => '0',
        'shirt'    => '0',
        'pants'    => '0',
        'tshirt'   => '0',
        'warnings' => array(),
    );
}

/** Canonical decimal string for an optional asset id; '' and 0 mean "none". */
function wb14_avatar_normalize_id($value)
{
    if ($value === null || $value === false) {
        return '0';
    }
    if (is_int($value)) {
        return $value > 0 ? (string)$value : '0';
    }
    if (is_float($value)) {
        if ($value <= 0 || floor($value) != $value) {
            return '0';
        }
        return sprintf('%.0f', $value);
    }
    $value = trim((string)$value);
    if ($value === '' || $value === '0') {
        return '0';
    }
    if (!ctype_digit($value)) {
        return '0';
    }
    $value = ltrim($value, '0');
    return $value === '' ? '0' : $value;
}

/**
 * True when an id is past the signed 32-bit range.
 *
 * PHP on Windows is 32-bit here, so (int) would silently wrap. Compare the
 * decimal strings instead.
 */
function wb14_id_is_big($id)
{
    $id = wb14_avatar_normalize_id($id);
    if ($id === '0') {
        return false;
    }
    $limit = '2147483647';
    if (strlen($id) !== strlen($limit)) {
        return strlen($id) > strlen($limit);
    }
    return strcmp($id, $limit) > 0;
}

/** The wording the user asked for when a pre-2018 client cannot use an id. */
function wb14_avatar_new_format_error($label)
{
    return 'This ' . $label
        . " only comes in the new format which isn't supported by Roblox clients prior to 2018.";
}

/** Folder that holds current.ini, saved .ini files and Kanvas .json files. */
function wb14_avatar_dir()
{
    static $dir = null;
    if ($dir !== null) {
        return $dir;
    }

    $folder = trim((string)wb14_cfg('avatars', 'folder', 'avatars'));
    if ($folder === '') {
        $folder = 'avatars';
    }
    $folder = wb14_path_to_host($folder);

    // A drive letter, a leading slash or a UNC path is already absolute.
    $absolute = preg_match('/^(?:[A-Za-z]:[\\\\\/]|[\\\\\/])/', $folder) === 1;
    if (!$absolute) {
        $folder = WB14_DIST . DIRECTORY_SEPARATOR . $folder;
    }
    $folder = str_replace(array('/', '\\'), DIRECTORY_SEPARATOR, $folder);
    $folder = rtrim($folder, DIRECTORY_SEPARATOR);
    if ($folder === '') {
        $folder = WB14_DIST . DIRECTORY_SEPARATOR . 'avatars';
    }
    if (!is_dir($folder)) {
        @mkdir($folder, 0777, true);
    }

    $dir = $folder;
    return $dir;
}

function wb14_avatar_current_path()
{
    return wb14_avatar_dir() . DIRECTORY_SEPARATOR . 'current.ini';
}

/** Write a file through a temp name so a reader never sees half an INI. */
function wb14_avatar_write_file($path, $text)
{
    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }

    $temp = $path . '.tmp' . getmypid();
    if (@file_put_contents($temp, $text, LOCK_EX) === false) {
        return false;
    }
    if (@rename($temp, $path)) {
        return true;
    }
    // Windows refuses to rename over an existing file.
    @unlink($path);
    if (@rename($temp, $path)) {
        return true;
    }
    @unlink($temp);
    return false;
}

/** Split a "a|b|c" hat list, dropping anything a 2014 client cannot use. */
function wb14_avatar_hat_list($raw, &$warnings)
{
    $hats = array();
    $parts = preg_split('/[|,;\s]+/', trim((string)$raw));
    if (!is_array($parts)) {
        return $hats;
    }
    foreach ($parts as $part) {
        if ($part === '') {
            continue;
        }
        $id = wb14_avatar_normalize_id($part);
        if ($id === '0') {
            continue;
        }
        if (wb14_id_is_big($id)) {
            $warnings[] = 'Skipped hat ' . $id . ': ' . wb14_avatar_new_format_error('hat');
            continue;
        }
        if (!in_array($id, $hats, true)) {
            $hats[] = $id;
        }
    }
    if (count($hats) > 16) {
        $warnings[] = 'Only the first 16 hats are worn.';
        $hats = array_slice($hats, 0, 16);
    }
    return $hats;
}

/** Read one of our INI avatars. Missing or malformed values fall back. */
function wb14_avatar_read_ini($path)
{
    $avatar = wb14_avatar_default();
    if (!is_file($path)) {
        return $avatar;
    }
    $lines = @file($path, FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        return $avatar;
    }

    $colors = array(
        'head' => 'head', 'torso' => 'torso',
        'leftarm' => 'leftArm', 'rightarm' => 'rightArm',
        'leftleg' => 'leftLeg', 'rightleg' => 'rightLeg',
    );
    $parts = $colors;

    $section = '';
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === ';' || $line[0] === '#') {
            continue;
        }
        if ($line[0] === '[' && substr($line, -1) === ']') {
            $section = strtolower(trim(substr($line, 1, -1)));
            continue;
        }
        $eq = strpos($line, '=');
        if ($eq === false) {
            continue;
        }
        $key = strtolower(trim(substr($line, 0, $eq)));
        $value = trim(substr($line, $eq + 1));

        if ($section === 'bodycolors' && isset($colors[$key])) {
            $color = (int)$value;
            if ($color > 0 && $color <= 1100) {
                $avatar['colors'][$colors[$key]] = $color;
            }
            continue;
        }
        if ($section === 'bodyparts' && isset($parts[$key])) {
            $id = wb14_avatar_normalize_id($value);
            if (wb14_id_is_big($id)) {
                $avatar['warnings'][] = 'Skipped body part ' . $id . ': '
                    . wb14_avatar_new_format_error('body part');
                continue;
            }
            $avatar['bodyParts'][$parts[$key]] = $id;
            continue;
        }
        if ($section === 'items') {
            if ($key === 'hats') {
                $avatar['hats'] = wb14_avatar_hat_list($value, $avatar['warnings']);
                continue;
            }
            if ($key === 'gear' || $key === 'face') {
                $id = wb14_avatar_normalize_id($value);
                if (wb14_id_is_big($id)) {
                    $avatar['warnings'][] = 'Skipped ' . $key . ' ' . $id . ': '
                        . wb14_avatar_new_format_error($key);
                    continue;
                }
                $avatar[$key] = $id;
                continue;
            }
            if ($key === 'shirt' || $key === 'pants' || $key === 'tshirt') {
                // Clothing is the one category the 2014 client accepts in the
                // new long format, so keep the id as a string.
                $avatar[$key] = wb14_avatar_normalize_id($value);
                continue;
            }
        }
    }

    return $avatar;
}

/** Serialise an avatar in the format wb14_avatar_read_ini understands. */
function wb14_avatar_ini_text($avatar)
{
    $lines = array();
    $lines[] = '; WayBack avatar file.';
    $lines[] = '; Load this in the launcher, or copy it over current.ini to make it live.';
    $lines[] = '';
    $lines[] = '[bodycolors]';
    foreach (wb14_avatar_color_keys() as $key) {
        $color = isset($avatar['colors'][$key]) ? (int)$avatar['colors'][$key] : 0;
        $lines[] = $key . ' = ' . $color;
    }
    $lines[] = '';
    $lines[] = '[bodyparts]';
    foreach (wb14_avatar_part_keys() as $key) {
        $id = isset($avatar['bodyParts'][$key]) ? $avatar['bodyParts'][$key] : '0';
        $lines[] = $key . ' = ' . $id;
    }
    $lines[] = '';
    $lines[] = '[items]';
    $lines[] = 'hats = ' . implode('|', $avatar['hats']);
    foreach (array('gear', 'face', 'shirt', 'pants', 'tshirt') as $key) {
        $lines[] = $key . ' = ' . $avatar[$key];
    }
    $lines[] = '';
    return implode("\r\n", $lines);
}

/** The live avatar. Guests (negative ids) always get the default. */
function wb14_avatar_load($userId)
{
    if ((int)$userId < 0) {
        return wb14_avatar_default();
    }
    $path = wb14_avatar_current_path();
    if (!is_file($path)) {
        $avatar = wb14_avatar_default();
        wb14_avatar_save_current($avatar);
        return $avatar;
    }
    return wb14_avatar_read_ini($path);
}

function wb14_avatar_save_current($avatar)
{
    return wb14_avatar_write_file(wb14_avatar_current_path(), wb14_avatar_ini_text($avatar));
}

/** Saved .ini and .json files, without current.ini. */
function wb14_avatar_list()
{
    $files = array();
    $dir = wb14_avatar_dir();
    if (!is_dir($dir)) {
        return $files;
    }
    $handle = @opendir($dir);
    if (!$handle) {
        return $files;
    }
    while (($entry = readdir($handle)) !== false) {
        if ($entry === '.' || $entry === '..' || strcasecmp($entry, 'current.ini') === 0) {
            continue;
        }
        $lower = strtolower($entry);
        if (substr($lower, -4) !== '.ini' && substr($lower, -5) !== '.json') {
            continue;
        }
        if (!is_file($dir . DIRECTORY_SEPARATOR . $entry)) {
            continue;
        }
        $files[] = $entry;
    }
    closedir($handle);
    natcasesort($files);
    return array_values($files);
}

/** A safe base name for a saved avatar, or '' when the name is unusable. */
function wb14_avatar_safe_name($name)
{
    $name = trim((string)$name);
    $name = preg_replace('/\.(ini|json)$/i', '', $name);
    $name = preg_replace('/[^A-Za-z0-9 _.-]/', '', $name);
    $name = trim($name, " .\t");
    if ($name === '' || $name === '.' || $name === '..') {
        return '';
    }
    if (strcasecmp($name, 'current') === 0) {
        return '';
    }
    if (strlen($name) > 64) {
        $name = substr($name, 0, 64);
        $name = rtrim($name, " .\t");
    }
    return $name;
}

/** Copy the live avatar to a named .ini file. */
function wb14_avatar_save_named($name)
{
    $safe = wb14_avatar_safe_name($name);
    if ($safe === '') {
        return array(
            'ok' => false,
            'error' => 'Enter a name using letters, numbers, spaces, - or _.',
        );
    }
    $file = $safe . '.ini';
    $avatar = wb14_avatar_load(wb14_active_user_id());
    $path = wb14_avatar_dir() . DIRECTORY_SEPARATOR . $file;
    if (!wb14_avatar_write_file($path, wb14_avatar_ini_text($avatar))) {
        return array('ok' => false, 'error' => 'Could not write ' . $file . '.');
    }
    return array('ok' => true, 'file' => $file);
}

/** Load a saved .ini or a Kanvas .json and make it the live avatar. */
function wb14_avatar_load_named($file)
{
    $base = basename(str_replace('\\', '/', (string)$file));
    $base = preg_replace('/[^A-Za-z0-9 _.-]/', '', $base);
    if ($base === '' || $base === '.' || $base === '..') {
        return array('ok' => false, 'error' => 'Pick an avatar file.');
    }

    $lower = strtolower($base);
    $isJson = substr($lower, -5) === '.json';
    $isIni = substr($lower, -4) === '.ini';
    if (!$isJson && !$isIni) {
        return array('ok' => false, 'error' => 'Only .ini and .json avatars can be loaded.');
    }
    if (strcasecmp($base, 'current.ini') === 0) {
        return array('ok' => false, 'error' => 'current.ini is the live avatar, not a saved one.');
    }

    $path = wb14_avatar_dir() . DIRECTORY_SEPARATOR . $base;
    if (!is_file($path)) {
        return array('ok' => false, 'error' => 'Avatar file not found: ' . $base);
    }

    if ($isJson) {
        $result = wb14_avatar_import_json_file($path);
        if (!$result['ok']) {
            return $result;
        }
        $avatar = $result['avatar'];
        $warnings = $result['warnings'];
    } else {
        $avatar = wb14_avatar_read_ini($path);
        $warnings = $avatar['warnings'];
    }

    if (!wb14_avatar_save_current($avatar)) {
        return array('ok' => false, 'error' => 'Could not write current.ini.');
    }
    return array('ok' => true, 'file' => $base, 'avatar' => $avatar, 'warnings' => $warnings);
}

function wb14_avatar_import_json_file($path)
{
    $raw = @file_get_contents($path);
    if ($raw === false) {
        return array('ok' => false, 'error' => 'Could not read ' . basename($path) . '.');
    }
    $data = json_decode($raw, true, 512, JSON_BIGINT_AS_STRING);
    if (!is_array($data)) {
        return array('ok' => false, 'error' => basename($path) . ' is not valid Kanvas JSON.');
    }
    return wb14_avatar_from_kanvas($data);
}

/**
 * Convert a Kanvas export into our avatar shape.
 *
 * Kanvas stores hats, hair and every accessory as separate slots. The 2014
 * client has no accessory attachments, so they all become hats. Body-part
 * meshes are imported; R15 scaling is ignored.
 */
function wb14_avatar_from_kanvas($data)
{
    $avatar = wb14_avatar_default();
    $warnings = array();

    if (isset($data['ClientToUse']) && $data['ClientToUse'] !== null
        && $data['ClientToUse'] !== '' && $data['ClientToUse'] !== false) {
        $client = is_scalar($data['ClientToUse']) ? (string)$data['ClientToUse'] : 'set';
        return array(
            'ok' => false,
            'error' => 'This avatar was saved with ClientToUse = "' . $client
                . '". That feature is not supported (and never will be).',
        );
    }

    $colors = isset($data['BodyColors']) && is_array($data['BodyColors'])
        ? $data['BodyColors'] : array();
    $colorMap = array(
        'Head' => 'head', 'Torso' => 'torso',
        'LeftArm' => 'leftArm', 'RightArm' => 'rightArm',
        'LeftLeg' => 'leftLeg', 'RightLeg' => 'rightLeg',
    );
    foreach ($colorMap as $source => $target) {
        if (!isset($colors[$source])) {
            continue;
        }
        $value = $colors[$source];
        if (!is_numeric($value)) {
            $warnings[] = 'Body colour ' . $source . ' is not a number; using the default.';
            continue;
        }
        $color = (int)$value;
        if ($color < 1 || $color > 1100) {
            $warnings[] = 'Body colour ' . $source . ' (' . $color
                . ') is not a BrickColor; using the default.';
            continue;
        }
        $avatar['colors'][$target] = $color;
    }

    $custom = isset($data['Customization']) && is_array($data['Customization'])
        ? $data['Customization'] : array();

    $hatKeys = array(
        'Hat1', 'Hat2', 'Hat3',
        'Hair1', 'Hair2',
        'FaceAccessory1', 'FaceAccessory2',
        'NeckAccessory', 'ShoulderAccessory',
        'FrontAccessory', 'BackAccessory', 'WaistAccessory',
    );
    foreach ($hatKeys as $key) {
        if (!isset($custom[$key])) {
            continue;
        }
        $id = wb14_avatar_normalize_id($custom[$key]);
        if ($id === '0') {
            continue;
        }
        if (wb14_id_is_big($id)) {
            $warnings[] = 'Skipped ' . $key . ' ' . $id . ': '
                . wb14_avatar_new_format_error('hat');
            continue;
        }
        if (!in_array($id, $avatar['hats'], true)) {
            $avatar['hats'][] = $id;
        }
    }
    if (count($avatar['hats']) > 16) {
        $warnings[] = 'Only the first 16 hats are worn.';
        $avatar['hats'] = array_slice($avatar['hats'], 0, 16);
    }

    $face = isset($custom['Face']) ? wb14_avatar_normalize_id($custom['Face']) : '0';
    if ($face !== '0') {
        if (wb14_id_is_big($face)) {
            return array('ok' => false, 'error' => wb14_avatar_new_format_error('face'));
        }
        $avatar['face'] = $face;
    }

    $clothing = array('Shirt' => 'shirt', 'Pants' => 'pants', 'TShirt' => 'tshirt');
    foreach ($clothing as $source => $target) {
        if (!isset($custom[$source])) {
            continue;
        }
        $avatar[$target] = wb14_avatar_normalize_id($custom[$source]);
    }

    $bodyMap = array(
        'Head' => 'head', 'Torso' => 'torso',
        'LeftArm' => 'leftArm', 'RightArm' => 'rightArm',
        'LeftLeg' => 'leftLeg', 'RightLeg' => 'rightLeg',
    );
    foreach ($bodyMap as $source => $target) {
        if (!isset($custom[$source])) {
            continue;
        }
        $id = wb14_avatar_normalize_id($custom[$source]);
        if ($id === '0') {
            continue;
        }
        if (wb14_id_is_big($id)) {
            return array('ok' => false, 'error' => wb14_avatar_new_format_error('body part'));
        }
        $avatar['bodyParts'][$target] = $id;
    }

    if (isset($data['R15']) && $data['R15']) {
        $warnings[] = 'R15 scaling is not supported; the avatar uses the classic R6 body.';
    }

    return array('ok' => true, 'avatar' => $avatar, 'warnings' => $warnings);
}
