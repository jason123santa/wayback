<?php
/**
 * asset/CharacterFetch.ashx - avatar appearance list for the 2016+ clients.
 *
 * 2016 asks for /asset/characterfetch.ashx?userId=..&placeId=.. (the 2014
 * client used the misspelled CharecterFetch.ashx). The reply is a semicolon
 * separated list: the BodyColors model first, then worn body parts, clothing,
 * face and hats. URLs use the host the request arrived on so LAN clients keep
 * talking to the machine they reached.
 */

require_once __DIR__ . '/../inc/site.php';

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');

$userId = 1;
foreach (array('userId', 'userid', 'id', 'uid', 'UserId', 'UserID', 'ID') as $key) {
    if (isset($_GET[$key]) && is_numeric($_GET[$key])) {
        $userId = (int)$_GET[$key];
        break;
    }
}
if ($userId === 0) {
    $userId = 1;
}

$avatar = wb14_avatar_load($userId);
$site = wb14_request_site_url(true);

$parts = array($site . '/Asset/BodyColors.ashx?id=' . $userId . '&userId=' . $userId);
foreach (wb14_avatar_part_keys() as $part) {
    $id = $avatar['bodyParts'][$part];
    if (isset($id) && $id !== '0' && $id !== '') {
        $parts[] = $site . '/Asset/?id=' . $id;
    }
}
foreach (array('shirt', 'pants', 'tshirt', 'face') as $slot) {
    if (isset($avatar[$slot]) && $avatar[$slot] !== '0' && $avatar[$slot] !== '') {
        $parts[] = $site . '/Asset/?id=' . $avatar[$slot];
    }
}
foreach ($avatar['hats'] as $hat) {
    if ($hat !== '0' && $hat !== '') {
        $parts[] = $site . '/Asset/?id=' . $hat;
    }
}

echo implode(';', $parts);
