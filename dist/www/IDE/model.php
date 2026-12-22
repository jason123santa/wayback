<?php
/**
 * IDE/model.php - serves one model from the toolbox folder.
 *
 * Studio's toolbox calls window.external.Insert() with this URL, so the
 * response is the raw .rbxm/.rbxmx file.
 */

require_once __DIR__ . '/../inc/site.php';
require_once __DIR__ . '/../inc/toolbox.php';

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$model = wb14_toolbox_model($id);

if (!$model || !is_file($model['path'])) {
    header('HTTP/1.1 404 Not Found');
    header('Content-Type: text/plain');
    echo 'Model not found.';
    exit;
}

header('Content-Type: application/octet-stream');
header('Content-Length: ' . filesize($model['path']));
header('Cache-Control: no-store');
readfile($model['path']);
