<?php
/**
 * asset-thumbnail/image.php - the picture json.php points at.
 *
 * Serves the bundled placeholder for any asset id; the launcher has no
 * renderer, and the client only needs the request to succeed so the loading
 * screen can move on.
 */

$file = __DIR__ . '/placeholder.png';

if (!is_file($file)) {
    header('HTTP/1.1 404 Not Found');
    exit;
}

header('Content-Type: image/png');
header('Cache-Control: max-age=86400');
header('Content-Length: ' . filesize($file));
readfile($file);
