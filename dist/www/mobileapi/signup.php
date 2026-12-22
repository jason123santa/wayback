<?php
/**
 * mobileapi/signup - account creation is not offered by the bundle.
 */

header('Content-Type: application/json');
header('Cache-Control: no-store');
echo json_encode(array(
    'Status' => 'Account registration is only available on the website and with a license key.',
), JSON_UNESCAPED_SLASHES);
