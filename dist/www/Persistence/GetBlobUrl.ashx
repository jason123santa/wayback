<?php
/**
 * Persistence/GetBlobUrl.ashx - returns the place's saved player blob.
 * The client expects the raw (uncompressed) XML back.
 */

require_once __DIR__ . '/../inc/site.php';

header('Content-Type: text/plain');
header('Cache-Control: no-store');

$placeid = wb14_get('placeid', '');
$userid = wb14_get('userid', '');

if (!ctype_digit((string)$placeid) || (int)$placeid <= 0) {
    exit;
}
if (!ctype_digit((string)$userid) || (int)$userid <= 0) {
    exit;
}

$db = wb14_db();
$stmt = $db->prepare(
    'SELECT data FROM legacy_persistence WHERE placeid = :pid AND userid = :uid LIMIT 1'
);
$stmt->execute(array(':pid' => (int)$placeid, ':uid' => (int)$userid));
$row = $stmt->fetch(PDO::FETCH_ASSOC);

echo $row ? $row['data'] : '<Table></Table>';
