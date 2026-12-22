<?php
/**
 * mobileapi/userinfo - the account details the iOS client shows in its bar.
 *
 * Read from the sign-in cookie; with no cookie the bundle's single account is
 * used, because the server is passwordless and there is nobody else to be.
 */

require_once __DIR__ . '/../inc/mobile.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

$user = wb14_mobile_user();
if (!$user) {
    echo json_encode(array('message' => 'NoAuth'), JSON_UNESCAPED_SLASHES);
    exit;
}

$site = wb14_request_site_url();

echo json_encode(array(
    'UserName'                => $user['username'],
    'RobuxBalance'            => 0,
    'TicketsBalance'          => 0,
    'IsAnyBuildersClubMember' => false,
    'ThumbnailUrl'            => $site . '/images/Icons/roblox-icon-round-tiny.jpg',
    'UserID'                  => (int)$user['id'],
), JSON_UNESCAPED_SLASHES);
