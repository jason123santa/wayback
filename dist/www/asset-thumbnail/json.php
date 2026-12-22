<?php
/**
 * asset-thumbnail/json.php - place thumbnail lookup for the 2019 client.
 *
 * While the loading screen comes up the client asks for a 576x324 picture of
 * the place and keeps retrying until it gets an answer in this shape:
 *
 *   {"Url":"<image url>","Final":true,"SubstitutionType":0}
 *
 * The game server is local and there is no thumbnail renderer, so every place
 * gets the same bundled placeholder. "Final": true tells the client to stop
 * asking for a better one.
 */

require_once __DIR__ . '/../inc/site.php';

$assetId = wb14_get('assetId', wb14_get('assetid', ''));
if (!ctype_digit((string)$assetId) || (int)$assetId <= 0) {
    header('HTTP/1.1 400 Bad Request');
    header('Content-Type: application/json');
    echo '{"Url":"","Final":true,"SubstitutionType":0}';
    exit;
}

wb14_json(array(
    'Url'              => wb14_request_scheme() . '://' . wb14_request_host()
        . '/asset-thumbnail/image?assetId=' . (int)$assetId,
    'Final'            => true,
    'SubstitutionType' => 0,
));
