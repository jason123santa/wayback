<?php
/**
 * asset/Gear.ashx - the gear a player owns, one asset id per line.
 *
 * Gear is not part of the character appearance list: the server has to load
 * the tool and put it in the player's Backpack. gameserver.ashx asks for this
 * list after spawning a character.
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
if ($avatar['gear'] !== '0') {
    echo $avatar['gear'];
}
