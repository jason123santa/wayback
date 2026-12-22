<?php
/**
 * /games - minimal games tab for the 2016 Android WebView.
 *
 * RobloxWebFragment intercepts any navigation whose URL contains
 * "/games/start?" and reads the lowercase "placeid" query parameter. Tapping
 * Play here therefore hands the place directly to native PlaceLauncher, which
 * asks /Game/PlaceLauncher.ashx for the join script.
 */

require_once __DIR__ . '/../inc/mobile.php';
require_once __DIR__ . '/../inc/android2016.php';

$db = wb14_db();
$games = $db->query('SELECT * FROM games WHERE source_path IS NOT NULL ORDER BY updated_at DESC, row_id DESC')
    ->fetchAll(PDO::FETCH_ASSOC);
$user = wb14_mobile_user_2016();

wb14_mobile_header('Games');
?>
<div class="row">
  <div class="muted">Signed in as <strong><?php echo htmlspecialchars($user ? $user['username'] : 'Player'); ?></strong></div>
</div>
<h2>Games</h2>
<?php if (!$games): ?>
  <div class="row"><div class="muted">Start hosting a map in WayBack first.</div></div>
<?php endif; ?>
<?php foreach ($games as $g): ?>
  <div class="row">
    <div class="name"><?php echo htmlspecialchars($g['name']); ?></div>
    <div class="muted" style="margin:6px 0">Place <?php echo (int)$g['id']; ?></div>
    <a class="btn" href="/games/start?placeid=<?php echo (int)$g['id']; ?>&amp;placeId=<?php echo (int)$g['id']; ?>">Play</a>
  </div>
<?php endforeach; ?>
<?php
wb14_mobile_footer();
