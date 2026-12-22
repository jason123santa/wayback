<?php
/**
 * GET /users/account-info for the 2016 Android shell.
 *
 * SessionManager.onAccountInfoReceived reads UserId, AgeBracket (2 = 13+)
 * and the optional Email.Value object.
 */

require_once __DIR__ . '/../inc/android2016.php';

$user = wb14_mobile_user_2016();
if (!$user) {
    wb14_json_2016(array('message' => 'Unauthorized'), 401);
    exit;
}

wb14_json_2016(array(
    'UserId'     => (int)$user['id'],
    'AgeBracket' => 2,
    'Email'      => array('Value' => ''),
));
