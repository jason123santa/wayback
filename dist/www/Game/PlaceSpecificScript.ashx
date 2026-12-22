<?php
/**
 * Game/PlaceSpecificScript.ashx - per-place server script.
 *
 * Runs on the hosting client after gameserver.ashx. Wires up save data.
 */

require_once __DIR__ . '/../inc/site.php';

ob_start();
?>
local placeId = game.PlaceId

game:GetService("Players"):SetSaveDataUrl("http://wayback.ll/Persistence/SetBlob.ashx?&placeid=" .. placeId .. "&userid=%d")
game:GetService("Players"):SetLoadDataUrl("http://wayback.ll/Persistence/GetBlobUrl.ashx?&placeid=" .. placeId .. "&userid=%d")
pcall(function()
    game:GetService("Players"):SetSysStatsUrl("http://wayback.ll/AbuseReport/Client.ashx&placeid=" .. placeId .. "&jobid=" .. game.JobId)
end)

game:GetService("Players").PlayerAdded:connectFirst(function(player)
    player:LoadData()
end)

game:GetService("Players").PlayerRemoving:connectLast(function(player)
    player:SaveData()
end)
<?php
wb14_finish_lua(ob_get_clean());
