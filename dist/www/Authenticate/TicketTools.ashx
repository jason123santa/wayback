<?php
/**
 * Authenticate/TicketTools.ashx - the game server validates a joining player's
 * AuthTicket against the one-shot token the site issued.
 */

require_once __DIR__ . '/../inc/site.php';

header('Content-Type: text/plain');
header('Cache-Control: no-store');

$action = wb14_get('action', '');
$userId = (int)wb14_get('userId', 0);
$ticket = wb14_get('ticket', '');

// Negative ids are guests: they have a token but no users row.
if ($action === '' || $userId === 0 || $ticket === '') {
    echo 'INVALID';
    exit;
}

$db = wb14_db();

if ($action === 'validate') {
    $stmt = $db->prepare('SELECT 1 FROM player_tokens WHERE user_id = :uid AND token = :t LIMIT 1');
    $stmt->execute(array(':uid' => $userId, ':t' => $ticket));
    echo $stmt->fetchColumn() ? 'VALID' : 'INVALID';
    exit;
}

if ($action === 'invalidate') {
    $stmt = $db->prepare('DELETE FROM player_tokens WHERE user_id = :uid AND token = :t');
    $stmt->execute(array(':uid' => $userId, ':t' => $ticket));
    echo 'INVALIDATED';
    exit;
}

echo 'INVALID';
