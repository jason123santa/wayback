<?php
/**
 * v1.1/avatar-fetch/ - the avatar description the 2019 client asks for.
 *
 * The join script points CharacterAppearance at this URL. The client reads
 * the JSON, then loads bodyColorsUrl (an R6 BodyColors model) and every id in
 * accessoryVersionIds as a normal asset. Our avatars live in INI files, so
 * this is a straight translation of wb14_avatar_load().
 *
 * accessoryVersionIds really wants asset *version* ids; the client accepts
 * plain asset ids for user-made items and this is what the 2019 rehost sites
 * send, so the distinction does not matter here.
 */

require_once __DIR__ . '/../../inc/site.php';

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');

$userId = 0;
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

// Only positive ids belong in the accessory list; 0 means "not worn".
$accessories = array();
foreach (array('shirt', 'pants', 'tshirt', 'face') as $slot) {
    $id = wb14_avatar_normalize_id($avatar[$slot]);
    if ($id !== '0') {
        $accessories[] = $id;
    }
}
foreach ($avatar['hats'] as $hat) {
    $id = wb14_avatar_normalize_id($hat);
    if ($id !== '0') {
        $accessories[] = $id;
    }
}

// Gear rides in the backpack rather than on the body.
$gear = wb14_avatar_normalize_id($avatar['gear']);
$backpack = $gear !== '0' ? array($gear) : array();

$colors = $avatar['colors'];
$site = wb14_request_site_url();

$payload = array(
    'resolvedAvatarType'    => 'R6',
    'accessoryVersionIds'   => array_map('intval', $accessories),
    'equippedGearVersionIds'=> array(),
    'backpackGearVersionIds'=> array_map('intval', $backpack),
    'bodyColorsUrl'         => $site . '/Asset/BodyColors.ashx?id=' . $userId
                               . '&head=' . (int)$colors['head']
                               . '&torso=' . (int)$colors['torso']
                               . '&leftarm=' . (int)$colors['leftArm']
                               . '&rightarm=' . (int)$colors['rightArm']
                               . '&leftleg=' . (int)$colors['leftLeg']
                               . '&rightleg=' . (int)$colors['rightLeg'],
    'animations'            => array(
        'Run' => 969731563,
    ),
    'scales'                => array(
        'Width'      => 1,
        'Height'     => 1,
        'Head'       => 1,
        'Depth'      => 1,
        'Proportion' => 0,
        'BodyType'   => 0,
    ),
);

echo json_encode($payload, JSON_UNESCAPED_SLASHES);
