<?php
/**
 * game/host2016.php - Lua job script for a 2016 RCCService host.
 *
 * The launcher starts RCCService.exe, then sends this script in an OpenJob
 * SOAP call. It configures the RCC's service URLs, loads the active place,
 * opens the game port and runs the engine loop, mirroring the legacy host
 * script used by 2016-era RCC builds.
 */

require_once __DIR__ . '/../inc/site.php';

$placeId = wb14_get('placeId', '');
if (!ctype_digit((string)$placeId) || (int)$placeId <= 0) {
    header('HTTP/1.1 400 Bad Request');
    die('placeId missing');
}

$db = wb14_db();
$game = wb14_game_by_place_id($placeId);
if (!$game) {
    header('HTTP/1.1 404 Not Found');
    die('Game not found');
}

$port = (int)wb14_get('port', 0);
if ($port < 1 || $port > 65535) {
    $port = (int)$game['port'];
}
if ($port < 1 || $port > 65535) {
    $port = 53640;
}

$maxPlayers = (int)wb14_get('maxPlayers', 0);
if ($maxPlayers < 1 || $maxPlayers > 100) {
    $maxPlayers = 12;
}

$id = (int)$game['id'];
$ownerId = isset($game['creator_id']) ? (int)$game['creator_id'] : 1;
if ($ownerId <= 0) {
    $ownerId = 1;
}

$site = WB14_SITE;
$base = str_replace(array('\\', '"'), array('\\\\', '\\"'), $site);

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');

echo '-- WayBack 2016 RCC host job' . "\n";
echo 'local config = {port=' . $port . ', placeId=' . $id . ', ownerId=' . $ownerId
    . ', ownerType="User", maxPlayers=' . $maxPlayers . ', base="' . $base . '"}' . "\n";
?>
local url = config.base
local placeId = config.placeId
local players = game:GetService("Players")
local context = game:GetService("ScriptContext")
local network = game:GetService("NetworkServer")

pcall(function() game:SetPlaceID(placeId, false) end)
pcall(function() game:SetCreatorID(config.ownerId, Enum.CreatorType[config.ownerType]) end)
pcall(function() game:GetService("ContentProvider"):SetBaseUrl(url .. "/") end)
pcall(function() game:GetService("Players"):SetChatStyle(Enum.ChatStyle["ClassicAndBubble"]) end)

context.ScriptsDisabled = true
network:SetIsPlayerAuthenticationRequired(false)

local inserts = game:GetService("InsertService")
pcall(function() inserts:SetAssetUrl(url .. "/asset?id=%d") end)
pcall(function() inserts:SetAssetVersionUrl(url .. "/asset?assetversionid=%d") end)
pcall(function() inserts:SetBaseSetsUrl(url .. "/Game/Tools/InsertAsset.ashx?nsets=10&type=base") end)
pcall(function() inserts:SetUserSetsUrl(url .. "/Game/Tools/InsertAsset.ashx?nsets=20&type=user&userid=%d") end)
pcall(function() inserts:SetCollectionUrl(url .. "/Game/Tools/InsertAsset.ashx?sid=%d") end)

local badges = game:GetService("BadgeService")
pcall(function() badges:SetPlaceId(placeId) end)
pcall(function() badges:SetAwardBadgeUrl(url .. "/Game/Badge/AwardBadge.ashx?UserID=%d&BadgeID=%d&PlaceID=%d") end)
pcall(function() badges:SetHasBadgeUrl(url .. "/Game/Badge/HasBadge.ashx?UserID=%d&BadgeID=%d") end)
pcall(function() badges:SetIsBadgeDisabledUrl(url .. "/Game/Badge/IsBadgeDisabled.ashx?BadgeID=%d&PlaceID=%d") end)
pcall(function() badges:SetIsBadgeLegalUrl("") end)

pcall(function() players:SetLoadDataUrl(url .. "/Persistence/GetBlobUrl.ashx?userID=%d") end)
pcall(function() players:SetSaveDataUrl(url .. "/Persistence/SetBlob.ashx?userID=%d") end)

local loaded, problem = pcall(function() game:Load(url .. "/asset?id=" .. tostring(placeId)) end)
if not loaded then
    warn("WayBack host: game:Load failed: " .. tostring(problem))
end

-- Many old maps bundle a legacy "LagRemover" character-animation script that
-- watches Workspace.ChildAdded and deletes the engine's Animate/Sound/Health
-- scripts from every new Player character. That old Motor6D.DesiredAngle
-- animation path no longer works on 2016 clients, leaving characters frozen
-- in their spawn pose. Disable such scripts while map scripts are still
-- paused so the engine's default Animate LocalScript stays attached.
local function disableLegacyCharacterReplacers(root)
    for _, child in ipairs(root:GetChildren()) do
        local ok, isScript = pcall(function()
            return child:IsA("Script") or child:IsA("LocalScript") or child:IsA("ModuleScript")
        end)
        if ok and isScript then
            local okSrc, src = pcall(function() return child.Source end)
            if okSrc and type(src) == "string"
                and string.find(src, 'Instance.new("ObjectValue")', 1, true)
                and string.find(src, '"Animate"', 1, true)
                and string.find(src, '"Health"', 1, true)
                and string.find(src, '"Sound"', 1, true) then
                pcall(function() child.Disabled = true end)
                print("WayBack host: disabled legacy character script " .. child:GetFullName())
            end
        end
        disableLegacyCharacterReplacers(child)
    end
end
pcall(function() disableLegacyCharacterReplacers(game) end)

local limitSet = pcall(function() players.MaxPlayers = config.maxPlayers end)
if not limitSet then
    pcall(function() players.MaxPlayersInternal = config.maxPlayers end)
end

network:Start(config.port, 10)
context:SetTimeout(10)
context.ScriptsDisabled = false
-- Run() only starts the RunService scheduler and returns immediately. Do not
-- spin in a Lua loop here: the script runs under a DataModel write lock, so a
-- tight loop starves packet processing and OpenJob never finishes, leaving
-- clients stuck after the RakNet handshake with no character ever spawned.
game:GetService("RunService"):Run()
