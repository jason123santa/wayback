<?php
/**
 * WayBack14 launcher bundle - landing page.
 * Mostly a health check: if you can read this, the bundled server is up.
 */

require_once __DIR__ . '/inc/site.php';

// A phone or tablet on the LAN reaches the server by IP, because wayback.ll
// only resolves on this PC. Send those requests to the small mobile site so
// the device gets a log-in page and the Games tab instead of this status page.
$requestedHost = isset($_SERVER['HTTP_HOST']) ? strtolower($_SERVER['HTTP_HOST']) : '';
$requestedHost = preg_replace('/:\d+$/', '', $requestedHost);
if ($requestedHost !== '' && $requestedHost !== strtolower(wb14_host())) {
    header('Location: /Mobile/Login.aspx');
    exit;
}

$db = wb14_db();
$games = $db->query('SELECT * FROM games WHERE source_path IS NOT NULL ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
$user = wb14_default_user();
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>WayBack</title>
<style>
  body { font-family: Tahoma, Arial, sans-serif; background: #f4f4f4; margin: 0; color: #222; }
  .header { background: #3F48CC; color: #fff; padding: 14px 20px; }
  .header h1 { margin: 0; font-size: 26px; letter-spacing: 1px; }
  .wrap { padding: 20px; max-width: 720px; }
  h2 { font-size: 17px; margin: 22px 0 8px; }
  table { border-collapse: collapse; width: 100%; background: #fff; }
  th, td { border: 1px solid #ccc; padding: 6px 9px; text-align: left; font-size: 13px; }
  th { background: #e9e9e9; }
  .ok { color: #1c7a2f; font-weight: bold; }
  .muted { color: #666; font-size: 12px; }
  code { background: #eee; padding: 1px 4px; }
</style>
</head>
<body>
<div class="header"><h1>WayBack</h1></div>
<div class="wrap">
  <p class="ok">Server is running.</p>
  <p class="muted">
    Site: <code><?php echo htmlspecialchars(WB14_SITE); ?></code><br>
    PHP <?php echo htmlspecialchars(PHP_VERSION); ?> &middot;
    Asset cache: <?php echo wb14_asset_cache_enabled() ? 'on' : 'off'; ?> &middot;
    Roblox cookie: <?php echo wb14_roblox_cookie() !== '' ? 'set' : 'not set'; ?><br>
    Account: <?php echo htmlspecialchars($user ? $user['username'] : '(none)'); ?>
  </p>

  <h2>Places</h2>
  <?php if ($games): ?>
  <table>
    <tr><th>ID</th><th>Name</th><th>Port</th><th>Players</th><th>File</th></tr>
    <?php foreach ($games as $g): ?>
    <tr>
      <td><?php echo (int)$g['id']; ?></td>
      <td><?php echo htmlspecialchars($g['name']); ?></td>
      <td><?php echo (int)$g['port']; ?></td>
      <td><?php echo (int)$g['sonline']; ?></td>
      <td class="muted"><?php echo htmlspecialchars(basename($g['asset_file'])); ?></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <?php else: ?>
  <p class="muted">No places yet. Add maps with the launcher.</p>
  <?php endif; ?>

  <h2>Mobile</h2>
  <p class="muted">
    Point the iOS client at <code><?php echo htmlspecialchars(wb14_lan_ip()); ?>:<?php echo wb14_port(); ?></code>.
    The Games tab has a page for entering a game server's IP and port.
  </p>
</div>
</body>
</html>
