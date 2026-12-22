<?php
/**
 * GET /my/balance for the 2016 Android shell.
 *
 * SessionManager.onLoginAfterApiLogin reads lowercase "robux" and "tickets".
 */

require_once __DIR__ . '/../inc/android2016.php';

wb14_json_2016(array(
    'robux'   => 0,
    'tickets' => 0,
));
