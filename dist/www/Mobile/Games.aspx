<?php
/**
 * Mobile/Games.aspx - old address for the Games tab.
 *
 * The 2014 iOS client asks for /games/list, so that is where the page lives
 * now. Keep this file as a redirect for links and bookmarks that still use the
 * old name.
 */

require_once __DIR__ . '/../inc/site.php';

header('Location: /games/list', true, 302);
exit;
