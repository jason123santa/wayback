<?php
/**
 * Thumbs/thumb.php - every /Thumbs/<name>.ashx picture.
 *
 * The 2019 client preloads the game icon as
 *   /Thumbs/GameIcon.ashx?assetId=<place>&width=..&height=..
 * and treats a failed preload as a fatal error, so this has to answer with
 * image bytes. There is no renderer here, so all of them get the same bundled
 * placeholder. The client may also ask for /Thumbs/Avatar.ashx and
 * /Thumbs/Asset.ashx; those are placeholders too.
 */

$file = __DIR__ . '/../asset-thumbnail/placeholder.png';

if (!is_file($file)) {
    header('HTTP/1.1 404 Not Found');
    exit;
}

header('Content-Type: image/png');
header('Cache-Control: max-age=86400');
header('Content-Length: ' . filesize($file));
readfile($file);
