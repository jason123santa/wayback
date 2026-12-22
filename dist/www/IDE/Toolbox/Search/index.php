<?php
/**
 * IDE/Toolbox/Search/index.php - the JSON list Studio's toolbox shows.
 *
 * The 2014 toolbox asked Roblox for free models. This bundle has no asset
 * service, so the list is the local model folder (config.ini [toolbox] folder)
 * and every id is the 1-based position used by IDE/model.php.
 */

require_once __DIR__ . '/../../../inc/site.php';
require_once __DIR__ . '/../../../inc/toolbox.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$keyword = isset($_GET['keyword']) ? trim($_GET['keyword']) : '';
$type = isset($_GET['type']) ? $_GET['type'] : 'FreeModels';
$start = isset($_GET['startOffset']) ? (int)$_GET['startOffset'] : 0;
$size = isset($_GET['resultSize']) ? (int)$_GET['resultSize'] : 26;

if ($size <= 0) {
    $size = 26;
}
if ($start < 0) {
    $start = 0;
}

$items = array();
if ($type !== 'FreeDecals') {
    foreach (wb14_toolbox_models() as $model) {
        $name = preg_replace('/\.rbxmx?$/i', '', $model['name']);
        if ($keyword !== '' && stripos($name, $keyword) === false) {
            continue;
        }
        $items[] = array(
            'ID'         => $model['id'],
            'Name'       => $name,
            'IsVoteable' => false,
            'IsEndorsed' => false,
        );
    }
}

echo json_encode(array_slice($items, $start, $size));
