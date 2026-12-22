<?php
/**
 * inc/toolbox.php - the local model library behind Studio's toolbox.
 *
 * The toolbox used to talk to Roblox's asset service. In this bundle it lists
 * .rbxm/.rbxmx files from a folder named in config.ini instead, and Studio
 * inserts them through the same window.external.Insert URL the original
 * toolbox used.
 */

/**
 * Absolute path of the configured model folder. Relative names are resolved
 * against the bundle root (the folder that holds config.ini), absolute paths
 * are used as-is so a model library elsewhere on the disk works too.
 */
function wb14_toolbox_folder()
{
    $folder = trim((string)wb14_cfg('toolbox', 'folder', 'models'));
    if ($folder === '') {
        $folder = 'models';
    }
    $folder = wb14_path_to_host($folder);

    $absolute = preg_match('/^(?:[A-Za-z]:[\\\\\\/]|[\\\\\\/]{2}|[\\\\\\/])/', $folder);
    if (!$absolute) {
        // __DIR__ is dist/www/inc; two levels up is dist.
        $folder = dirname(dirname(__DIR__)) . DIRECTORY_SEPARATOR . $folder;
    }

    return rtrim($folder, '\\/');
}

/**
 * Every model in the folder, sorted by name, numbered from 1. The number is
 * the id the toolbox page and model.php pass around.
 */
function wb14_toolbox_models()
{
    $dir = wb14_toolbox_folder();
    $models = array();
    if (!is_dir($dir)) {
        return $models;
    }

    $names = array();
    $entries = scandir($dir);
    if ($entries === false) {
        return $models;
    }
    foreach ($entries as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $name;
        if (!is_file($path)) {
            continue;
        }
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($ext !== 'rbxm' && $ext !== 'rbxmx') {
            continue;
        }
        $names[] = $name;
    }

    natcasesort($names);

    $id = 0;
    foreach ($names as $name) {
        $path = $dir . DIRECTORY_SEPARATOR . $name;
        $id++;
        $models[] = array(
            'id'       => $id,
            'name'     => $name,
            'path'     => $path,
            'size'     => filesize($path),
            'modified' => filemtime($path),
        );
    }

    return $models;
}

/** One model row, or null when the id is not in the current listing. */
function wb14_toolbox_model($id)
{
    $id = (int)$id;
    foreach (wb14_toolbox_models() as $model) {
        if ($model['id'] === $id) {
            return $model;
        }
    }
    return null;
}

/** "12 KB" style size for the toolbox list. */
function wb14_toolbox_size($bytes)
{
    if ($bytes >= 1024 * 1024) {
        return sprintf('%.1f MB', $bytes / (1024 * 1024));
    }
    if ($bytes >= 1024) {
        return sprintf('%.0f KB', $bytes / 1024);
    }
    return $bytes . ' B';
}
