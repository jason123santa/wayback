<?php
/**
 * Persistence/SetBlob.ashx - stores the place's saved player blob.
 * The body arrives gzip-compressed; we keep the decompressed XML.
 */

require_once __DIR__ . '/../inc/site.php';

if (!wb14_is_local_request()) {
    header('HTTP/1.1 403 Forbidden');
    exit;
}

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

$raw = file_get_contents('php://input');
$data = @gzdecode($raw);
if ($data === false) {
    // Some clients post the XML uncompressed.
    $data = $raw;
}
if ($data === false || $data === '') {
    exit;
}

$db = wb14_db();
$stmt = $db->prepare(
    'SELECT 1 FROM legacy_persistence WHERE placeid = :pid AND userid = :uid LIMIT 1'
);
$stmt->execute(array(':pid' => (int)$placeid, ':uid' => (int)$userid));

if ($stmt->fetchColumn()) {
    $stmt = $db->prepare(
        'UPDATE legacy_persistence SET data = :d WHERE placeid = :pid AND userid = :uid'
    );
    $stmt->execute(array(':d' => $data, ':pid' => (int)$placeid, ':uid' => (int)$userid));
} else {
    $stmt = $db->prepare(
        'INSERT INTO legacy_persistence (placeid, userid, data) VALUES (:pid, :uid, :d)'
    );
    $stmt->execute(array(':pid' => (int)$placeid, ':uid' => (int)$userid, ':d' => $data));
}
