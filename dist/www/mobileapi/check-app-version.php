<?php
/**
 * mobileapi/check-app-version - the iOS client asks this on launch.
 *
 * Answering "None" tells it to keep running the installed build. Without this
 * the request is a 404, which the client logs as a failed version check.
 */

header('Content-Type: application/json');
header('Cache-Control: no-store');
echo '{"data":{"UpgradeAction":"None"}}';
