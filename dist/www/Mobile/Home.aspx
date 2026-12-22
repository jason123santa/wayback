<?php
/**
 * Mobile/Home.aspx - the mobile client's landing page.
 */

require_once __DIR__ . '/../inc/mobile.php';

$user = wb14_mobile_user();
wb14_mobile_header('Home');
?>
<h2>Hello, <?php echo htmlspecialchars($user ? $user['username'] : 'Player'); ?></h2>
<div class="row">
  <div class="name"><a href="/games/list">Games</a></div>
  <div class="muted">Enter the game server's IP and port.</div>
</div>
<div class="row">
  <div class="name"><a href="/Mobile/Logout.aspx">Log Out</a></div>
</div>
<?php
wb14_mobile_footer();
