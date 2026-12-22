<?php
/**
 * keep_alive.php - the game server pings this every 30 seconds.
 *
 * The full site proxies the ping to a Python arbiter that reaps dead servers.
 * The launcher bundle has no arbiter: the server process is a child of the
 * launcher, so the launcher itself notices when it exits. We only need to
 * answer so the ping does not fail and spam the client log.
 */

require_once __DIR__ . '/inc/site.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');
echo json_encode(array('status' => 'ok', 'placeid' => wb14_get('placeid', '')));
