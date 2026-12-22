<?php
/**
 * UploadMedia/PostImage.aspx - Roblox's screenshot upload page.
 *
 * The 2016 desktop client opens this URL in a browser window after taking a
 * screenshot. WayBack keeps screenshots on the local disk, so answer with a
 * small success page instead of letting the request 404 and show an error
 * dialog over the game.
 */

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');

$file = isset($_GET['filename']) ? trim((string)$_GET['filename']) : '';
$name = basename(str_replace('\\', '/', $file));
if ($name === '') {
    $name = 'Roblox screenshot';
}
?><!DOCTYPE html>
<html><head><meta charset="utf-8"><title>Screenshot Saved</title>
<style>
body{font-family:Arial,sans-serif;background:#f4f4f4;color:#222;margin:24px}
.box{max-width:560px;margin:40px auto;background:#fff;border:1px solid #ccc;padding:24px}
h2{margin-top:0;color:#3F48CC}
</style></head>
<body><div class="box">
<h2>Screenshot saved</h2>
<p><?php echo htmlspecialchars($name); ?> was saved on this computer.</p>
<p>WayBack does not upload screenshots to Roblox; you can close this window
and return to the game.</p>
</div></body></html>
