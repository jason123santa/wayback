<?php
/**
 * asset/BodyColors.ashx - the avatar's R6 body colours.
 * Values are BrickColor numbers, not the site's own palette ids.
 */

require_once __DIR__ . '/../inc/site.php';

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');

$userId = isset($_GET['id']) ? (int)$_GET['id'] : 1;
if ($userId === 0) {
    $userId = 1;
}

$avatar = wb14_avatar_load($userId);
$colors = $avatar['colors'];

echo '<?xml version="1.0" encoding="utf-8"?>' . "\n";
?>
<roblox xmlns:xmime="http://www.w3.org/2005/05/xmlmime" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="http://www.wayback.ll/roblox.xsd" version="4">
  <External>null</External>
  <External>nil</External>
  <Item class="BodyColors">
    <Properties>
      <int name="HeadColor"><?php echo (int)$colors['head']; ?></int>
      <int name="LeftArmColor"><?php echo (int)$colors['leftArm']; ?></int>
      <int name="LeftLegColor"><?php echo (int)$colors['leftLeg']; ?></int>
      <string name="Name">Body Colors</string>
      <int name="RightArmColor"><?php echo (int)$colors['rightArm']; ?></int>
      <int name="RightLegColor"><?php echo (int)$colors['rightLeg']; ?></int>
      <int name="TorsoColor"><?php echo (int)$colors['torso']; ?></int>
      <bool name="archivable">true</bool>
    </Properties>
  </Item>
</roblox>
