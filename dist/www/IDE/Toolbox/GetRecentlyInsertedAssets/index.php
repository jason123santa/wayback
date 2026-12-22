<?php
/**
 * IDE/Toolbox/GetRecentlyInsertedAssets/index.php - the "recently inserted"
 * list. The bundle does not track it, so the list is always empty. The page
 * also disables the feature through data-isrecentlyinsertedassetenabled.
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

echo '[]';
