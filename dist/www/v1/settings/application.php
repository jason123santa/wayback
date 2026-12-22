<?php
// 2019 client / RCCService settings.
//
// Both the 2019 game client and RCCService ask for
//   /v1/settings/application?applicationName=<name>
// and expect {"applicationSettings": { ... }}. RCCService sends
// "RCCService<settings key>" and needs the server-side flag table; the
// player sends its own application name and gets the client table.
//
// The tables live next to this file so they can be replaced without
// touching code. They are the ones RBLXHub ships for this era.

header('Content-Type: application/json');
header('Cache-Control: no-store');

$name = isset($_GET['applicationName']) ? $_GET['applicationName'] : '';
$file = (strpos($name, 'RCCService') === 0) ? 'rcc.json' : 'application.json';

$path = dirname(__FILE__) . DIRECTORY_SEPARATOR . $file;
if (is_file($path)) {
    readfile($path);
} else {
    echo '{"applicationSettings":{}}';
}
