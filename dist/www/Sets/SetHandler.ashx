<?php
/**
 * Sets/SetHandler.ashx - the small subset of the original set API the 2014
 * toolbox needs.
 *
 * The toolbox's Inventory dropdown is filled from "getrobloxsets". Instead of
 * Roblox's published sets it gets one pseudo-set, "Models", which points the
 * item list at IDE/Toolbox/Search and therefore at the local model folder.
 */

require_once __DIR__ . '/../inc/site.php';
require_once __DIR__ . '/../inc/toolbox.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$rqtype = isset($_GET['rqtype']) ? $_GET['rqtype'] : '';

if ($rqtype === 'getrobloxsets') {
    echo json_encode(array(
        array('ID' => 'FreeModels', 'Name' => 'Models'),
    ));
    exit;
}

if ($rqtype === 'getsetinfo') {
    // toolbox.js reads the count from the third element.
    echo json_encode(array(
        array(),
        array(),
        array('TotalNumAssetsInSet' => count(wb14_toolbox_models())),
    ));
    exit;
}

if ($rqtype === 'getothersetinfo') {
    echo json_encode(array(
        array('TotalNumAssetsInSet' => count(wb14_toolbox_models())),
    ));
    exit;
}

// getsets, getsubscribedsets, getmymodels, getmydecals and anything else: the
// bundle has no per-user sets, so the lists are empty.
echo '[]';
