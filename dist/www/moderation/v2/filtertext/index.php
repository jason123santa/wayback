<?php
/**
 * Local 2016 moderation/v2/filtertext endpoint.
 *
 * The 2016 Android/desktop client and RCC send every Lua chat message through
 * Chat:FilterStringAsync, which POSTs here. Offline WayBack has no Community
 * Sift backend, so echo the submitted text unfiltered in both age buckets and
 * report success in the shape the engine expects.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function wb2016_filter_input_text()
{
    $raw = file_get_contents('php://input');
    if (is_string($raw) && $raw !== '') {
        parse_str($raw, $params);
        if (isset($params['text']) && is_string($params['text'])) {
            return $params['text'];
        }
        $json = json_decode($raw, true);
        if (is_array($json) && isset($json['text']) && is_string($json['text'])) {
            return $json['text'];
        }
    }
    if (isset($_POST['text']) && is_string($_POST['text'])) {
        return $_POST['text'];
    }
    return '';
}

$text = wb2016_filter_input_text();

echo json_encode(array(
    'success' => true,
    'message' => '',
    'data' => array(
        'AgeUnder13' => $text,
        'Age13OrOver' => $text,
    ),
), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
