<?php
/**
 * games/start.php - fallback page for the iOS client's launch URL.
 *
 * The client watches for /games/start?... to stop its web view and start the
 * place (iOS reads placeId, Android reads lowercase placeid), so normal joins
 * never actually fetch this page. Serving it keeps browsers and clients that
 * do ask for the URL from getting a 404.
 */

require_once __DIR__ . '/../inc/mobile.php';

wb14_mobile_header('Starting');
?>
<h2>Starting game&hellip;</h2>
<div class="row">
  <div class="muted">Open this page in the WayBack app to join a place.</div>
</div>
<div class="row">
  <div class="name"><a href="/games/list">Back to Games</a></div>
</div>
<?php
wb14_mobile_footer();
