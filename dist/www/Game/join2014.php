<?php
/**
 * game/join2014.php - the join script the 2014 client runs to enter a place.
 *
 * The Lua below is the payload from the original WayBack14 site, unchanged
 * except that the hardcoded http://wayback.ll host is rewritten to whatever
 * config.ini says before the script is signed (see wb14_finish_lua).
 */

require_once __DIR__ . '/../inc/site.php';

$playerToken = wb14_get('pt', '');
if (!is_string($playerToken) || $playerToken === '') {
    die('Invalid PlayerToken');
}

$user = wb14_token_user($playerToken);
if (!$user) {
    die('Invalid PlayerToken');
}

$userId  = (int)$user['id'];
$username = preg_replace('/[^A-Za-z0-9_]/', '', $user['username']);
if ($username === '') {
    $username = 'Player';
}

// The Games tab lets the player pick the name to appear under, so honour it
// when it is passed. The id still comes from the ticket, which is what the
// avatar and visits are keyed on.
$displayName = wb14_get('user', '');
if (is_string($displayName)) {
    $displayName = preg_replace('/[^A-Za-z0-9_]/', '', $displayName);
    if ($displayName !== '') {
        $username = substr($displayName, 0, 20);
    }
}
$svo = $user['MembershipType'];
$createdAt = strtotime($user['created_at']);
$days = $createdAt ? (int)floor((time() - $createdAt) / 86400) : 0;

$placeId = wb14_get('placeId', '');
if (!ctype_digit((string)$placeId) || (int)$placeId <= 0) {
    die('placeId missing');
}

$db = wb14_db();
$game = wb14_game_by_place_id($placeId);
if (!$game) {
    die('Game not found');
}

$stmt = $db->prepare('UPDATE games SET vis = vis + 1 WHERE row_id = :row');
$stmt->execute(array(':row' => $game['row_id']));
$stmt = $db->prepare('UPDATE users SET visits = visits + 1 WHERE id = :uid');
$stmt->execute(array(':uid' => $userId));

$gameId      = (int)$game['id'];
$gamename    = $game['name'];
$description = $game['gdesc'];
$port        = (int)$game['port'];

// A stored address other than loopback means the game server runs on another
// PC; use it as-is. Loopback (or an empty value) means "this machine", so use
// the address the client actually reached this page on: on a LAN every player
// has a different private address and 127.0.0.1 would send them to their own
// machine.
$storedIp = isset($game['ip']) ? trim($game['ip']) : '';
$isLocal = $storedIp === ''
    || $storedIp === '127.0.0.1'
    || $storedIp === '::1'
    || strcasecmp($storedIp, 'localhost') === 0;

if ($isLocal) {
    $ip = isset($_SERVER['SERVER_ADDR']) ? $_SERVER['SERVER_ADDR'] : '';
    if ($ip === '' || $ip === '::1' || $ip === null) {
        $ip = '127.0.0.1';
    }
} else {
    $ip = $storedIp;
}

// A mobile client hands in the address it was given on the Games tab, so the
// same place can be joined on another PC's server without editing it.
$queryIp = wb14_get('ip', '');
if (is_string($queryIp)) {
    $queryIp = trim($queryIp);
    if ($queryIp !== '' && preg_match('/^[A-Za-z0-9.\-]+$/', $queryIp)) {
        $ip = $queryIp;
    }
}
$queryPortRaw = wb14_get('port', 0);
$queryPort = is_scalar($queryPortRaw) ? (int)$queryPortRaw : 0;
if ($queryPort >= 1 && $queryPort <= 65535) {
    $port = $queryPort;
}

$settings = array(
    'username' => $username,
    'uid'      => $userId,
    'place'    => $gameId,
    'ip'       => $ip,
    'port'     => $port,
    'svo'      => $svo,
    'days'     => $days,
    'gamename' => $gamename,
);

header('Content-Type: text/plain');
ob_start();
?>





-- functions --------------------------
function onPlayerAdded(player)
	-- override
end



-- MultiplayerSharedScript.lua inserted here ------ Prepended to GroupBuild.lua and Join.lua --
pcall(function() game:SetPlaceID(<?= $settings['place'] ?>, true) end)

local startTime = tick()
local loadResolved = false
local joinResolved = false
local playResolved = true
local playStartTime = 0

local cdnSuccess = 0
local cdnFailure = 0

local HttpService = game:GetService("HttpService")
HttpService.HttpEnabled = false 
settings()["Game Options"].CollisionSoundEnabled = true
pcall(function() settings().Rendering.EnableFRM = true end)
pcall(function() settings().Physics.Is30FpsThrottleEnabled = true end)

pcall(function() settings()["Task Scheduler"].PriorityMethod = Enum.PriorityMethod.AccumulatedError end)
pcall(function() settings().Physics.PhysicsEnvironmentalThrottle = Enum.EnviromentalPhysicsThrottle.DefaultAuto end)

function reportContentProvider(time, queueLength, blocking)
	pcall(function()
		--game:HttpGet("http://wayback.ll/Analytics/ContentProvider.ashx?t=" .. time .. "&ql=" .. queueLength, blocking)
	end)
end
function reportCdn(blocking)
	pcall(function()
		local newCdnSuccess = settings().Diagnostics.CdnSuccessCount
		local newCdnFailure = settings().Diagnostics.CdnFailureCount
		local successDelta = newCdnSuccess - cdnSuccess
		local failureDelta = newCdnFailure - cdnFailure
		cdnSuccess = newCdnSuccess
		cdnFailure = newCdnFailure
		if successDelta > 0 or failureDelta > 0 then
			--game:HttpGet("http://wayback.ll/Game/Cdn.ashx?source=client&success=" .. successDelta .. "&failure=" .. failureDelta, blocking)
		end
	end)
end

function reportDuration(category, result, duration, blocking,errorType)
	--if not errorType then
	--	errorType = ''
	--end
	--local platform = settings().Diagnostics.OsPlatform
	--pcall(function() game:HttpGet("http://wayback.ll/Game/JoinRate.ashx?st=0&i=0&p=-1&c=" .. category .. "&r=" .. result .. "&d=" .. (math.floor(duration*1000)) .. "&ip=localhost&errorType=" .. errorType .. "&platform=" .. platform, blocking) end)
end
-- arguments ---------------------------------------
local threadSleepTime = ...

if threadSleepTime==nil then
	threadSleepTime = 15
end

local test = true




print("! Joining !")

local closeConnection = game.Close:connect(function() 
	if 0 then
		reportCdn(true)
		if (not loadResolved) or (not joinResolved) then
			local duration = tick() - startTime;
			if not loadResolved then
				loadResolved = true
				reportDuration("GameLoad","Cancel", duration, true)
			end
			if not joinResolved then
				joinResolved = true
				reportDuration("GameJoin","Cancel", duration, true)
			end
		elseif not playResolved then
			local duration = tick() - playStartTime;
			playResolved = true
			reportDuration("GameDuration","Success", duration, true)
		end
	end
end)

game:GetService("ChangeHistoryService"):SetEnabled(false)
game:GetService("ContentProvider"):SetThreadPool(16)
game:GetService("InsertService"):SetBaseSetsUrl("http://wayback.ll/Game/Tools/InsertAsset.ashx?nsets=10&type=base")
game:GetService("InsertService"):SetUserSetsUrl("http://wayback.ll/Game/Tools/InsertAsset.ashx?nsets=20&type=user&userid=%d")
game:GetService("InsertService"):SetCollectionUrl("http://wayback.ll/Game/Tools/InsertAsset.ashx?sid=%d")
game:GetService("InsertService"):SetAssetUrl("http://wayback.ll/Asset/?id=%d")
game:GetService("InsertService"):SetAssetVersionUrl("http://wayback.ll/Asset/?assetversionid=%d")

pcall(function() game:GetService("SocialService"):SetFriendUrl("http://wayback.ll/Game/LuaWebService/HandleSocialRequest.ashx?method=IsFriendsWith&playerid=%d&userid=%d") end)
pcall(function() game:GetService("SocialService"):SetBestFriendUrl("http://wayback.ll/Game/LuaWebService/HandleSocialRequest.ashx?method=IsBestFriendsWith&playerid=%d&userid=%d") end)
pcall(function() game:GetService("SocialService"):SetGroupUrl("http://wayback.ll/Game/LuaWebService/HandleSocialRequest.ashx?method=IsInGroup&playerid=%d&groupid=%d") end)
pcall(function() game:GetService("SocialService"):SetGroupRankUrl("http://wayback.ll/Game/LuaWebService/HandleSocialRequest.ashx?method=GetGroupRank&playerid=%d&groupid=%d") end)
pcall(function() game:GetService("SocialService"):SetGroupRoleUrl("http://wayback.ll/Game/LuaWebService/HandleSocialRequest.ashx?method=GetGroupRole&playerid=%d&groupid=%d") end)
pcall(function() game:GetService("GamePassService"):SetPlayerHasPassUrl("http://wayback.ll/Game/GamePass/GamePassHandler.ashx?Action=HasPass&UserID=%d&PassID=%d") end)


pcall(function() game:SetCreatorID(1, Enum.CreatorType.User) end)

-- Bubble chat.  This is all-encapsulated to allow us to turn it off with a config setting
pcall(function() game:GetService("Players"):SetChatStyle(Enum.ChatStyle.ClassicAndBubble) end)

local waitingForCharacter = false
local waitingForCharacterGuid = "8b2f9e4f-d1a4-4284-9b07-25dcb72bedfd";
pcall( function()
	if settings().Network.MtuOverride == 0 then
	  settings().Network.MtuOverride = 1400
	end
end)


-- globals -----------------------------------------

client = game:GetService("NetworkClient")
visit = game:GetService("Visit")

-- functions ---------------------------------------
function ifSeleniumThenSetCookie(key, value)
	if false then
		game:GetService("CookiesService"):SetCookieValue(key, value)
	end
end

function setMessage(message)
	-- todo: animated "..."
	if not false then
		game:SetMessage(message)
	else
		-- hack, good enought for now
		game:SetMessage("Teleporting ...")
	end
end

function showErrorWindow(message, errorType, errorCategory)
	if 0 then
		if (not loadResolved) or (not joinResolved) then
			local duration = tick() - startTime;
			if not loadResolved then
				loadResolved = true
				reportDuration("GameLoad","Failure", duration, false,errorType)
			end
			if not joinResolved then
				joinResolved = true
				reportDuration("GameJoin",errorCategory, duration, false,errorType)
			end
			
			--pcall(function() game:HttpGet("?FilterName=Type&FilterValue=" .. errorType .. "&Type=JoinFailure", false) end)
		elseif not playResolved then
			local duration = tick() - playStartTime;
			playResolved = true
			reportDuration("GameDuration",errorCategory, duration, false,errorType)

			--pcall(function() game:HttpGet("?FilterName=Type&FilterValue=" .. errorType .. "&Type=GameDisconnect", false) end)
		end
	end
	
	game:SetMessage(message)
end

function registerPlay(key)
	if true and game:GetService("CookiesService"):GetCookieValue(key) == "" then
		game:GetService("CookiesService"):SetCookieValue(key, "{ \"userId\" : <?= $settings['uid'] ?>, \"placeId\" : <?= $settings['place'] ?>, \"os\" : \"" .. settings().Diagnostics.OsPlatform .. "\"}")
	end
end

function analytics(name)
	print(name)
end

function analyticsGuid(name, guid)
	if not test and false then 
	
	end
end

function reportError(err, message)
	print("***ERROR*** " .. err)
	if not test then visit:SetUploadUrl("") end
	client:Disconnect()
	wait(4)
	showErrorWindow("Error: " .. err, message, "Other")
end

-- called when the client connection closes
function onDisconnection(peer, lostConnection)
	if lostConnection then
	    if waitingForCharacter then analyticsGuid("Waiting for Character Lost Connection",waitingForCharacterGuid) end
		showErrorWindow("You have lost the connection to the game", "LostConnection", "LostConnection")
	else
	    if waitingForCharacter then analyticsGuid("Waiting for Character Game Shutdown",waitingForCharacterGuid) end
		showErrorWindow("This game has shut down", "Kick", "Kick")
	end
end

function requestCharacter(replicator)
	
	-- prepare code for when the Character appears
	local connection
	connection = player.Changed:connect(function (property)
		if property=="Character" then
			game:ClearMessage()
			waitingForCharacter = false
			analyticsGuid("Waiting for Character Success", waitingForCharacterGuid)
			
			connection:disconnect()
		
			if 0 then
				if not joinResolved then
					local duration = tick() - startTime;
					joinResolved = true
					reportDuration("GameJoin","Success", duration, false)
					
					playStartTime = tick()
					playResolved = false
				end
			end
		end
	end)
	
	setMessage("Requesting character")
	
	if 0 and not loadResolved then
		local duration = tick() - startTime;
		loadResolved = true
		reportDuration("GameLoad","Success", duration, false)
	end

	local success, err = pcall(function()	
		replicator:RequestCharacter()
		setMessage("Waiting for character")
		waitingForCharacter = true
		analyticsGuid("Waiting for Character Begin",waitingForCharacterGuid);
	end)
	if not success then
		reportError(err,"W4C")
		return
	end
end

-- called when the client connection is established
function onConnectionAccepted(url, replicator)

	local waitingForMarker = true
	
	local success, err = pcall(function()	
		if not test then 
		    visit:SetPing("", 300) 
		end
		
		if not false then
			game:SetMessageBrickCount()
		else
			setMessage("Teleporting ...")
		end

		replicator.Disconnection:connect(onDisconnection)
		
		-- Wait for a marker to return before creating the Player
		local marker = replicator:SendMarker()
		
		marker.Received:connect(function()
			waitingForMarker = false
			requestCharacter(replicator)
		end)
	end)
	
	if not success then
		reportError(err,"ConnectionAccepted")
		return
	end
	
	-- TODO: report marker progress
	
	while waitingForMarker do
		workspace:ZoomToExtents()
		wait(0.5)
	end
end

-- called when the client connection fails
function onConnectionFailed(_, error)
	showErrorWindow("Failed to connect to the Game. (ID=" .. error .. ")", "ID" .. error, "Other")
end

-- called when the client connection is rejected
function onConnectionRejected()
	connectionFailed:disconnect()
	showErrorWindow("This game is not available. Please try another", "WrongVersion", "WrongVersion")
end

idled = false
function onPlayerIdled(time)
	if time > 20*60 then
		showErrorWindow(string.format("You were disconnected for being idle %d minutes", time/60), "Idle", "Idle")
		client:Disconnect()	
		if not idled then
			idled = true
		end
	end
end


-- main ------------------------------------------------------------

analytics("Start Join Script")
print("Start Join Script")

ifSeleniumThenSetCookie("SeleniumTest1", "Started join script")

pcall(function() settings().Diagnostics:LegacyScriptMode() end)
local success, err = pcall(function()	

	game:SetRemoteBuildMode(false)
	
	setMessage("Connecting to Server")
	client.ConnectionAccepted:connect(onConnectionAccepted)
	client.ConnectionRejected:connect(onConnectionRejected)
	connectionFailed = client.ConnectionFailed:connect(onConnectionFailed)
	client.Ticket = ""	
	ifSeleniumThenSetCookie("SeleniumTest2", "Successfully connected to server")
	
	playerConnectSucces, player = pcall(function() return client:PlayerConnect(<?= $settings['uid'] ?>, "<?= $settings['ip'] ?>", <?= $settings['port'] ?>, 0, threadSleepTime) end)
	if not playerConnectSucces then
		--Old player connection scheme
		player = game:GetService("Players"):CreateLocalPlayer(<?= $settings['uid'] ?>)
		analytics("Created Player")
		print("Created player")
		client:Connect("<?= $settings['ip'] ?>", <?= $settings['port'] ?>, 0, threadSleepTime)
	else
		analytics("Created Player")
	print("Created player")
	end

	pcall(function()
		registerPlay("rbx_evt_ftp")
		delay(60*5, function() registerPlay("rbx_evt_fmp") end)
	end)


	player:SetSuperSafeChat(false)
	pcall(function() player:SetMembershipType(Enum.MembershipType.<?= $settings['svo'] ?>) end)
	pcall(function() player:SetAccountAge(<?= $settings['days'] ?>) end)
	player.Idled:connect(onPlayerIdled)
	
	-- Overriden
	onPlayerAdded(player)



    	
	pcall(function() player.Name = [========[<?= $settings['username'] ?>]========] end)
	player.CharacterAppearance = "http://wayback.ll/Asset/CharecterFetch.ashx?userId=<?= $settings['uid'] ?>"	
	if not test then visit:SetUploadUrl("")end

local tokenValue = Instance.new("StringValue")
tokenValue.Name = "AuthTicket" 
tokenValue.Value = "<?= $playerToken ?>" 
tokenValue.Parent = player

print("AuthTicket created for player " .. player.Name)

	
	
	analytics("Connect Client")
end)




if not success then
	reportError(err,"CreatePlayer")
end

ifSeleniumThenSetCookie("SeleniumTest3", "Successfully created player")

if not test then
	-- TODO: Async get?
	loadfile("")("", -1, 0)
end

if 0 then
 delay(60*5, function()
	while true do
		reportCdn(false)
		wait(60*5)
	end
 end)
 local cpTime = 30
 delay(cpTime, function()
 end) 
end


-- use single quotes here because the video info string may have unescaped double quotes

analytics("Join Finished")
ifSeleniumThenSetCookie("SeleniumTest4", "Finished join")




-- credit to KeyboardCombination
local succ = pcall(function() --check if the metatables are already read only lol
    local canChange = getmetatable(game.Close);
    canChange.__metatable = canChange.__metatable
end)

if not succ then
    return;
end

function readonlytable(table)
    return setmetatable({}, {
        __index = table,
        __newindex = function(table, key, value)
        error("Attempt to modify read-only table")
    end,
        __metatable = false
    });
end

function readonlytablechildren(table)
    for i,v in pairs(table) do
        if type(v)=="table" and table[i]~=_G._G then
            readonlytablechildren(table[i])
            table[i] = readonlytable(table[i])
        end
        if type(v)=="userdata" then
            local mt = getmetatable(table[i])
            if mt~=nil and mt~=false then
                mt.__metatable=false
            end
        end
    end
end
_G.rawset=nil
readonlytablechildren(_G)
_G._G = readonlytable(_G)
mt = getmetatable(game.Changed)
mt.__metatable=false
mt = getmetatable("curse you roblox")
mt.__metatable=false
<?php
wb14_finish_lua(ob_get_clean());