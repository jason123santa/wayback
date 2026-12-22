<?php
/**
 * marketplace/productinfo.php - the place's product record.
 *
 * The 2019 client asks MarketplaceService:getProductInfo(placeId) while the
 * loading screen comes up, to put the game's name and creator on it. The 2014
 * client got the same data from its join script instead.
 *
 * Field names follow the 2019 marketplace API; the client reads AssetId,
 * Name, AssetTypeId and Creator.Name, and tolerates nulls elsewhere.
 */

require_once __DIR__ . '/../inc/site.php';

$assetId = wb14_get('assetId', wb14_get('assetid', ''));
if (!ctype_digit((string)$assetId) || (int)$assetId <= 0) {
    header('HTTP/1.1 400 Bad Request');
    header('Content-Type: application/json');
    echo '{"errors":[{"code":0,"message":"Invalid assetId"}]}';
    exit;
}

$game = wb14_game_by_place_id($assetId);
if (!$game) {
    header('HTTP/1.1 404 Not Found');
    header('Content-Type: application/json');
    echo '{"errors":[{"code":3,"message":"Asset not found"}]}';
    exit;
}

$creatorId = (int)$game['creator_id'];
$creator = wb14_user($creatorId);
$creatorName = $creator ? $creator['username'] : 'WayBack';

$created = $game['created_at'] !== '' ? $game['created_at'] : '2019-01-01T00:00:00Z';
$updated = $game['updated_at'] !== '' ? $game['updated_at'] : $created;

wb14_json(array(
    'TargetId'              => (int)$game['id'],
    'ProductType'           => 'Asset',
    'AssetId'               => (int)$game['id'],
    'ProductId'             => (int)$game['id'],
    'Name'                  => $game['name'],
    'Description'           => $game['gdesc'],
    'AssetTypeId'           => 9,
    'Creator'               => array(
        'Id'               => $creatorId,
        'Name'             => $creatorName,
        'CreatorType'      => 'User',
        'CreatorTargetId'  => $creatorId,
    ),
    'IconImageAssetId'      => 0,
    'Created'               => $created,
    'Updated'               => $updated,
    'PriceInRobux'          => null,
    'PriceInTickets'        => null,
    'Sales'                 => 0,
    'IsNew'                 => false,
    'IsForSale'             => false,
    'IsPublicDomain'        => false,
    'IsLimited'             => false,
    'IsLimitedUnique'       => false,
    'Remaining'             => null,
    'MinimumMembershipLevel'=> 0,
    'ContentRatingTypeId'   => 0,
));
