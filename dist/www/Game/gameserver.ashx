<?php
/**
 * game/gameserver.ashx - the script that turns a client into a game server.
 *
 * The launcher starts hosting by running the 2014 client with "-j" pointing
 * here. The client executes the Lua below, which loads the place, opens the
 * network server on the place's port and keeps pinging keep_alive.php.
 *
 * The Lua is the original WayBack14 payload, unchanged apart from the host
 * rewrite done by wb14_finish_lua.
 */

require_once __DIR__ . '/../inc/site.php';

if (!wb14_is_local_request()) {
    header('HTTP/1.1 403 Forbidden');
    exit;
}

if (wb14_get('dfregrege', '') !== 'fenwfyw21879341274424') {
    header('HTTP/1.1 404 Not Found');
    exit;
}

$placeid = wb14_get('placeid', '');
if (!ctype_digit((string)$placeid) || (int)$placeid <= 0) {
    header('HTTP/1.1 400 Bad Request');
    exit('placeid missing');
}

$db = wb14_db();
$game = wb14_game_by_place_id($placeid);
if (!$game) {
    header('HTTP/1.1 404 Not Found');
    exit('Game not found');
}

// The client loads /Asset/?id=<place id>; with every ordinary place using
// 1818, this is what tells the asset endpoint which map is being hosted.
wb14_set_active_place_path($game['source_path']);

$game_id = (int)$game['id'];
$port    = (int)$game['port'];

// Host pattern used by the asset-URL rewrite at the bottom of the script.
$host = isset($_SERVER['SERVER_NAME']) ? $_SERVER['SERVER_NAME'] : wb14_host();
$lua = str_replace('.', '%.', str_replace('www.', '', $host));

header('Content-Type: text/plain');
ob_start();
?>


-- Start Game Script Arguments
local placeId, port, gameId, sleeptime, access, url, killID, deathID, timeout, machineAddress, gsmInterval, gsmUrl, maxPlayers, maxSlotsUpperLimit, maxSlotsLowerLimit, maxGameInstances, injectScriptAssetID, apiKey, libraryRegistrationScriptAssetID = ...

if port == nil then
	placeId, sleeptime, port, url, timeout, access = <?php echo $game_id ; ?>, 0, <?php echo $port ; ?>, "http://wayback.ll", 0, "34be9335-b334-48a9-8373-26ccc7449180"
end


-- REQUIRES: StartGanmeSharedArgs.txt
-- REQUIRES: MonitorGameStatus.txt

------------------- UTILITY FUNCTIONS --------------------------

local cdnSuccess = 0
local cdnFailure = 0

function reportCdn(blocking)
	pcall(function()
		local newCdnSuccess = settings().Diagnostics.CdnSuccessCount
		local newCdnFailure = settings().Diagnostics.CdnFailureCount
		local successDelta = newCdnSuccess - cdnSuccess
		local failureDelta = newCdnFailure - cdnFailure
		cdnSuccess = newCdnSuccess
		cdnFailure = newCdnFailure
		if successDelta > 0 or failureDelta > 0 then
			game:HttpGet("{17}/Game/Cdn.ashx?source=server&success=" .. successDelta .. "&failure=" .. failureDelta, blocking)
		end
	end)
end

function waitForChild(parent, childName)
	while true do
		local child = parent:findFirstChild(childName)
		if child then
			return child
		end
		parent.ChildAdded:wait()
	end
end

-- returns the player object that killed this humanoid
-- returns nil if the killer is no longer in the game
function getKillerOfHumanoidIfStillInGame(humanoid)

	-- check for kill tag on humanoid - may be more than one - todo: deal with this
	local tag = humanoid:findFirstChild("creator")

	-- find player with name on tag
	if tag then
		local killer = tag.Value
		if killer.Parent then -- killer still in game
			return killer
		end
	end

	return nil
end

-- send kill and death stats when a player dies
function onDied(victim, humanoid)

local hoi4 = "http://wayback.ll/Game/HOI4Arbitter.ashx"
	local killer = getKillerOfHumanoidIfStillInGame(humanoid)
	local victorId = 0
	if killer then
		victorId = killer.userId
		print("STAT: kill by " .. victorId .. " of " .. victim.userId)
		game:HttpPost(hoi4 .. "?putin=" .. victorId .. "&access=" .. access, true)
	end
	print("STAT: death of " .. victim.userId .. " by " .. victorId)
	game:HttpPost(hoi4 .. "?zeleboba=" .. victim.userId .. "&access=" .. access, true)
end



-----------------------------------END UTILITY FUNCTIONS -------------------------

-----------------------------------"CUSTOM" SHARED CODE----------------------------------

pcall(function() settings().Network.UseInstancePacketCache = true end)
pcall(function() settings().Network.UsePhysicsPacketCache = true end)
--pcall(function() settings()["Task Scheduler"].PriorityMethod = Enum.PriorityMethod.FIFO end)
pcall(function() settings()["Task Scheduler"].PriorityMethod = Enum.PriorityMethod.AccumulatedError end)

--settings().Network.PhysicsSend = 1 -- 1==RoundRobin
--settings().Network.PhysicsSend = Enum.PhysicsSendMethod.ErrorComputation2
settings().Network.PhysicsSend = Enum.PhysicsSendMethod.TopNErrors
settings().Network.ExperimentalPhysicsEnabled = true
settings().Network.WaitingForCharacterLogRate = 100
pcall(function() settings().Diagnostics:LegacyScriptMode() end)

-----------------------------------START GAME SHARED SCRIPT------------------------------

local assetId = placeId -- might be able to remove this now

local scriptContext = game:GetService('ScriptContext')
pcall(function() scriptContext:AddStarterScript(libraryRegistrationScriptAssetID) end)
scriptContext.ScriptsDisabled = true

game:SetPlaceID(assetId, true)
game:GetService("ChangeHistoryService"):SetEnabled(false)

-- establish this peer as the Server
local ns = game:GetService("NetworkServer")

if url~=nil then
	pcall(function() game:GetService("Players"):SetAbuseReportUrl(url .. "/AbuseReport/InGameChatHandler.ashx") end)
	pcall(function() game:GetService("ScriptInformationProvider"):SetAssetUrl(url .. "/Asset/") end)
	pcall(function() game:GetService("ContentProvider"):SetBaseUrl(url .. "/") end)
	--pcall(function() game:GetService("Players"):SetChatFilterUrl(url .. "/Game/ChatFilter.ashx") end)

	game:GetService("BadgeService"):SetPlaceId(placeId)
	if access~=nil then
		game:GetService("BadgeService"):SetAwardBadgeUrl(url .. "/Game/Badge/AwardBadge.ashx?UserID=%d&BadgeID=%d&PlaceID=%d&" .. access)
		game:GetService("BadgeService"):SetHasBadgeUrl(url .. "/Game/Badge/HasBadge.ashx?UserID=%d&BadgeID=%d&" .. access)
		game:GetService("BadgeService"):SetIsBadgeDisabledUrl(url .. "/Game/Badge/IsBadgeDisabled.ashx?BadgeID=%d&PlaceID=%d&" .. access)

		game:GetService("FriendService"):SetMakeFriendUrl(url .. "/Game/CreateFriend?firstUserId=%d&secondUserId=%d")
		game:GetService("FriendService"):SetBreakFriendUrl(url .. "/Game/BreakFriend?firstUserId=%d&secondUserId=%d")
		game:GetService("FriendService"):SetGetFriendsUrl(url .. "/Game/AreFriends?userId=%d")
	end
	game:GetService("BadgeService"):SetIsBadgeLegalUrl("")
	game:GetService("InsertService"):SetBaseSetsUrl(url .. "/Game/Tools/InsertAsset.ashx?nsets=10&type=base")
	game:GetService("InsertService"):SetUserSetsUrl(url .. "/Game/Tools/InsertAsset.ashx?nsets=20&type=user&userid=%d")
	game:GetService("InsertService"):SetCollectionUrl(url .. "/Game/Tools/InsertAsset.ashx?sid=%d")
	game:GetService("InsertService"):SetAssetUrl(url .. "/Asset/?id=%d")
	game:GetService("InsertService"):SetAssetVersionUrl(url .. "/Asset/?assetversionid=%d")
	game:GetService("InsertService"):SetTrustLevel(0) -- i dont know what this does... it just works...
	game:GetService("Players"):SetSaveDataUrl("http://wayback.ll/Persistence/SetBlob.ashx?placeid=" .. placeId .. "&userid=%d")
	game:GetService("Players"):SetLoadDataUrl("http://wayback.ll/Persistence/GetBlobUrl.ashx?placeid=" .. placeId .. "&userid=%d")
	pcall(function() loadfile(url .. "/Game/LoadPlaceInfo.ashx?PlaceId=" .. placeId)() end)
	pcall(function() game:GetService("MarketplaceService"):SetProductInfoUrl("https://wayback.ll/marketplace/productinfo?assetId=%d") end)
	pcall(function() game:GetService("MarketplaceService"):SetDevProductInfoUrl("https://wayback.ll/marketplace/productDetails?productId=%d") end)
	pcall(function() game:GetService("MarketplaceService"):SetPlayerOwnsAssetUrl("https://wayback.ll/ownership/hasasset?userId=%d&assetId=%d") end)

	
	
	
	
	pcall(function() 
				if true then
					loadfile(url .. "/Game/PlaceSpecificScript.ashx?PlaceId=" .. placeId .. "&" .. access)()
				end
			end)
end





pcall(function() game:GetService("NetworkServer"):SetIsPlayerAuthenticationRequired(false) end)
settings().Diagnostics.LuaRamLimit = 0
--settings().Network:SetThroughputSensitivity(0.08, 0.01)
--settings().Network.SendRate = 35
--settings().Network.PhysicsSend = 0  -- 1==RoundRobin

local Players = game:GetService("Players")
local ScriptContext = game:GetService("ScriptContext")




--shared["__time"] = 0
--game:GetService("RunService").Stepped:connect(function (time) shared["__time"] = time end)




if placeId~=nil and killID~=nil and deathID~=nil and url~=nil then
	-- listen for the death of a Player
	function createDeathMonitor(player)
		-- we don't need to clean up old monitors or connections since the Character will be destroyed soon
		if player.Character then
			local humanoid = waitForChild(player.Character, "Humanoid")
			humanoid.Died:connect(
				function ()
					onDied(player, humanoid)
				end
			)
		end
	end

	-- listen to all Players' Characters
	game:GetService("Players").ChildAdded:connect(
		function (player)
			createDeathMonitor(player)
			player.Changed:connect(
				function (property)
					if property=="Character" then
						createDeathMonitor(player)
					end
				end
			)
		end
	)
end





local ticketurl = "http://wayback.ll/Authenticate/TicketTools.ashx"
local onlineurl = "http://wayback.ll/Game/Players.ashx"

game:GetService("Players").PlayerAdded:connect(function(player)
    print("Player " .. player.userId .. " attempting to connect")

		
    local authTicket = player:WaitForChild("AuthTicket", 5) 
    if not authTicket then
        print("No AuthTicket found for player " .. player.userId)
        player:Kick("No AuthTicket provided")
        
    end

    if authTicket.Value == "" then
        print("AuthTicket is empty for player " .. player.userId)
        player:Kick("Empty AuthTicket")
        
    end

    local response = game:HttpGet(ticketurl .. "?action=validate&userId=" .. player.userId .. "&ticket=" .. authTicket.Value, true)
    if response ~= "VALID" then
        print("Invalid ticket for player " .. player.userId)
        player:Kick("Invalid AuthTicket")
    end

    game:HttpGet(ticketurl .. "?action=invalidate&userId=" .. player.userId .. "&ticket=" .. authTicket.Value, true)
	game:HttpGet(onlineurl .. "?putin=" .. placeId ..  "&access=" .. access, true)

player.CharacterAppearance = "http://wayback.ll/asset/CharecterFetch.ashx?id=" .. player.userId

-- The place ships with Players.CharacterAutoLoads = false, so the engine never
-- spawns a character on its own and joining clients wait forever on
-- "Waiting for character". Spawn it explicitly once the appearance is set.
pcall(function()
    if not player.Character then
        player:LoadCharacter()
    end
end)

-- Gear is not worn like a hat: the server has to load the tool and put it in
-- the Backpack. InsertService uses the /Asset/?id= URL configured above.
local function giveGear(plr)
    pcall(function()
        local list = game:HttpGet(url .. "/asset/Gear.ashx?userId=" .. plr.userId, true)
        if not list or list == "" then
            return
        end
        local backpack = plr:FindFirstChild("Backpack") or plr:WaitForChild("Backpack", 5)
        if not backpack then
            return
        end
        local insert = game:GetService("InsertService")
        for gearId in string.gmatch(list, "%d+") do
            pcall(function()
                local model = insert:LoadAsset(tonumber(gearId))
                if model then
                    for _, item in ipairs(model:GetChildren()) do
                        item.Parent = backpack
                    end
                    model:Destroy()
                end
            end)
        end
    end)
end

player.CharacterAdded:connect(giveGear)
if player.Character then
    giveGear(player)
end

    print("Player " .. player.userId .. " successfully connected.")

 
	
	if url and access and placeId and player and player.userId then
			
	player:LoadData()	
	
		--game:HttpGet(url .. "/Game/ClientPresence.ashx?action=connect&" .. access .. "&PlaceID=" .. placeId .. "&UserID=" .. player.userId)
		--game:HttpGet(url .. "/Game/PlayerTracking.ashx?m=r&" .. access .. "&i=" .. player.userId .. "&n=" .. player.Name)
	end
	
	  coroutine.wrap(function()
        while true do
            wait(180)
            if player.Parent == nil then break end
            player:SaveData()
        end
    end)()
end)


game:GetService("Players").PlayerRemoving:connect(function(player)

	print("Player " .. player.userId .. " leaving")	

	if url and access and placeId and player and player.userId then
		--game:HttpGet(url .. "/Game/ClientPresence.ashx?action=disconnect&" .. access .. "&PlaceID=" .. placeId .. "&UserID=" .. player.userId)
		--game:HttpGet(url .. "/Game/PlayerTracking.ashx?m=u&" .. access .. "&i=" .. player.userId)
	end
   game:HttpGet(onlineurl .. "?zeleboba=" .. placeId ..  "&access=" .. access, true)
    pcall(function() player:SaveData() end)
wait(10)

-- The host stays up after the last player leaves. Keeping the place warm
-- means the next friend who joins does not wait for a fresh server, and it
-- matches how a real Roblox server behaves. Stop it from the launcher.

end)

if placeId~=nil and url~=nil then
	-- yield so that file load happens in the heartbeat thread
	wait()
	
	-- load the game
	game:Load(url .. "/asset/?id=" .. placeId)

	-- Some places (the 2014 avatar editor, for one) ship with
	-- Players.CharacterAutoLoads = false so the client can build the character
	-- itself. Hosted here that means nobody ever gets a character and the
	-- client sits on "Waiting for character", so turn normal spawning back on.
	pcall(function()
		game:GetService("Players").CharacterAutoLoads = true
	end)
end


local assetPropertyNames = {"Texture", "TextureId", "SoundId", "MeshId", "SkyboxUp", "SkyboxLf", "SkyboxBk", "SkyboxRt", "SkyboxFt", "SkyboxDn", "PantsTemplate", "ShirtTemplate", "Graphic", "Image", "LinkedSource", "AnimationId"}
local variations = {"http://www%.roblox%.com/asset/%?id=", "http://www%.roblox%.com/asset%?id=", "http://%.roblox%.com/asset/%?id=", "http://%.roblox%.com/asset%?id=", "http://%roblox%.com/asset/%?id=", "http://%roblox%.com/asset%?id=", "http://%nounblx%.cf/asset%?id=", "http://%xdiscuss%.net/asset%?id=", "http://%api%.xdiscuss%.net/asset%?id="}
local converturl = "http://%<?=$lua;?>/asset/%?id="

function GetDescendants(o)
    local allObjects = {}
    function FindChildren(Object)
       for _,v in pairs(Object:GetChildren()) do
            table.insert(allObjects,v)
            FindChildren(v)
        end
    end
    FindChildren(o)
    return allObjects
end

local replacedProperties = 0--Amount of properties changed

for i, v in pairs(GetDescendants(game)) do
  for _, property in pairs(assetPropertyNames) do
    pcall(function()
      if v[property] and not v:FindFirstChild(property) then --Check for property, make sure we're not getting a child instead of a property
        assetText = string.lower(v[property])
        for _, variation in pairs(variations) do
          v[property], matches = string.gsub(assetText, variation, converturl)
          if matches > 0 then
            replacedProperties = replacedProperties + 1
            print("Replaced " .. property .. " asset link for " .. v.Name)
            break
          end
        end
      end
    end)
  end
end

print("DONE! Replaced " .. replacedProperties .. " properties")

wait(1)
-- Now start the connection
ns:Start(<?php echo $port ; ?>, sleeptime) 

if timeout then
	scriptContext:SetTimeout(timeout)
end
scriptContext.ScriptsDisabled = false



-- Keep a reference to the heartbeat thread. An unreferenced coroutine.wrap
-- thread can be collected while it is parked in wait(), which silently stops
-- the heartbeat and makes the arbitter kill a perfectly healthy server.
-- The tick() nonce stops WinINet from answering repeat pings out of its cache
-- (the URL is otherwise identical every 30 seconds).
keepAliveThread = coroutine.wrap(function()
    while true do
        pcall(function()
            game:HttpGet(url .. "/keep_alive.php?placeid=" .. placeId .. "&t=" .. tick(), false)
        end)
		wait(30)
    end
end)
keepAliveThread()

------------------------------END START GAME SHARED SCRIPT--------------------------
Game:GetService("RunService"):Run()
<?php
wb14_finish_lua(ob_get_clean());