<?php
/**
 * Legacy moderation/filtertext fallback.
 *
 * Returns the same original text in both the age-bucket fields and the legacy
 * white/black whitelist policy keys expected by older WebChatFilter clients.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function wb2016_filter_input_text_v1()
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

$text = wb2016_filter_input_text_v1();

echo json_encode(array(
    'success' => true,
    'message' => '',
    'data' => array(
        'AgeUnder13' => $text,
        'Age13OrOver' => $text,
        'white' => $text,
        'black' => $text,
    ),
), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
