<?php
/**
 * IDE/Toolbox/GetTotalNumberOfResults/index.php - result count for the
 * toolbox's paging controls.
 */

require_once __DIR__ . '/../../../inc/site.php';
require_once __DIR__ . '/../../../inc/toolbox.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$keyword = isset($_GET['keyword']) ? trim($_GET['keyword']) : '';
$type = isset($_GET['type']) ? $_GET['type'] : 'FreeModels';

$count = 0;
if ($type !== 'FreeDecals') {
    foreach (wb14_toolbox_models() as $model) {
        $name = preg_replace('/\.rbxmx?$/i', '', $model['name']);
        if ($keyword !== '' && stripos($name, $keyword) === false) {
            continue;
        }
        $count++;
    }
}

echo json_encode(array(array('TotalNumberOfResults' => $count)));
