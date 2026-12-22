<?php
/**
 * Mobile/Logout.aspx - clears the mobile login cookie.
 */

require_once __DIR__ . '/../inc/mobile.php';

setcookie('ROBLOSECURITY', '', time() - 3600, '/');
header('Location: /Mobile/Login.aspx');
