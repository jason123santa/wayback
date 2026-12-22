<?php
/**
 * Mobile/Games.ashx - the same list as Games.aspx, as JSON.
 * Used by native clients that fetch the games tab instead of rendering HTML.
 */

require_once __DIR__ . '/../inc/mobile.php';

$db = wb14_db();
$games = $db->query('SELECT * FROM games WHERE source_path IS NOT NULL ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);

$out = array();
foreach ($games as $g) {
    $out[] = array(
        'PlaceId'    => (int)$g['id'],
        'Name'       => $g['name'],
        'Creator'    => '',
        'PlayerCount'=> (int)$g['sonline'],
        'Port'       => (int)$g['port'],
        'ThumbnailUrl' => '',
    );
}

header('Content-Type: application/json');
header('Cache-Control: no-store');
echo json_encode(array('Games' => $out, 'Total' => count($out)), JSON_UNESCAPED_SLASHES);
