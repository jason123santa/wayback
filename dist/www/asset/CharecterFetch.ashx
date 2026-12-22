<?php
/**
 * asset/CharecterFetch.ashx - the avatar appearance list.
 *
 * The client asks for this when spawning a character. It answers with the
 * BodyColors URL followed by every worn item, separated by semicolons.
 * Both ?userId= and ?id= are accepted: join2014.php and gameserver.ashx use
 * different spellings.
 *
 * Custom body-part assets are part of this list too: the 2014 client reads the
 * asset XML and replaces the matching default mesh. Shirts, pants, t-shirts
 * and faces are applied the same way, by asset type. Gears are excluded on
 * purpose - they belong in the backpack, which gameserver.ashx fills.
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

// Guests (negative ids) get the default avatar; wb14_avatar_load handles that.
$avatar = wb14_avatar_load($userId);

// Body parts replace the default R6 meshes, so they come first. Clothing and
// faces follow in the order the client applies them, and hats last.
$parts = array(WB14_SITE . '/Asset/BodyColors.ashx?id=' . $userId);
foreach (wb14_avatar_part_keys() as $part) {
    $id = $avatar['bodyParts'][$part];
    if ($id !== '0') {
        $parts[] = WB14_SITE . '/Asset/?id=' . $id;
    }
}
foreach (array('shirt', 'pants', 'tshirt', 'face') as $slot) {
    if ($avatar[$slot] !== '0') {
        $parts[] = WB14_SITE . '/Asset/?id=' . $avatar[$slot];
    }
}
foreach ($avatar['hats'] as $hat) {
    $parts[] = WB14_SITE . '/Asset/?id=' . $hat;
}

echo implode(';', $parts);
