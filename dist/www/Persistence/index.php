<?php
/**
 * DataStores for the 2014 client.
 *
 * The client talks to https://<host>/persistence/<verb> and expects JSON back.
 * The store name arrives in the query string ("key"), the entry name in
 * "target", and the value itself is JSON text in the POST body, so a game can
 * save tables and dictionaries, not just numbers.
 *
 * Two different response shapes are involved, both pinned down against the
 * client itself:
 *
 *   getV2            {"data":[{Value,Scope,Key,Target}, ...]}
 *                    one entry per requested key; the client decodes Value.
 *   set / increment  {"data":<value text>}
 *                    the client decodes "data" and caches it as the value.
 *                    (An array here becomes a Lua table of the array, which
 *                    is why the set response must not wrap the value.)
 *   UpdateAsync      {"data":<new text>} when the write won,
 *                    {"currentValue":<old text>} when another writer won.
 *
 * DataStores belong to the machine hosting the place, exactly like the
 * original 2014 site, which refused every caller but 127.0.0.1. The launcher
 * publishes this endpoint over HTTPS on the loopback interface only, so a
 * phone or another PC on the LAN can join games but cannot read or write the
 * player's saved data.
 *
 * PHP 5.4 compatible: no ??, no type hints, no arrow functions.
 */

require_once __DIR__ . '/../inc/site.php';

if (!wb14_is_local_request()) {
    header('HTTP/1.1 403 Forbidden');
    header('Content-Type: application/json');
    echo json_encode(array('error' => 'DataStores are only available on this machine.'));
    exit;
}

$wb14_ds_verb = wb14_ds_verb();
$wb14_ds_method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper($_SERVER['REQUEST_METHOD']) : 'GET';

if ($wb14_ds_method !== 'POST') {
    header('HTTP/1.1 405 Method Not Allowed');
    header('Allow: POST');
    exit;
}

$wb14_ds_place = isset($_GET['placeId']) ? (int)$_GET['placeId'] : 0;
$wb14_ds_type = isset($_GET['type']) ? strtolower((string)$_GET['type']) : 'standard';
if ($wb14_ds_type !== 'sorted') {
    $wb14_ds_type = 'standard';
}
$wb14_ds_scope = isset($_GET['scope']) ? (string)$_GET['scope'] : 'global';
if ($wb14_ds_scope === '') {
    $wb14_ds_scope = 'global';
}

/** Last path segment: getV2, set, increment or getSortedValues. */
function wb14_ds_verb()
{
    $uri = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';
    $path = parse_url($uri, PHP_URL_PATH);
    if (!is_string($path)) {
        return '';
    }
    $path = trim($path, '/');
    $slash = strrpos($path, '/');
    return strtolower($slash === false ? $path : substr($path, $slash + 1));
}

/** Persistence responses use the same JSON settings as the original site. */
function wb14_ds_json($data)
{
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
}

/** One stored entry, in the shape getV2 uses. Value stays the raw text. */
function wb14_ds_entry($row)
{
    return array(
        'Value'  => $row['value'],
        'Scope'  => $row['scope'],
        'Key'    => $row['dkey'],
        'Target' => $row['target'],
    );
}

function wb14_ds_row($placeId, $store, $type, $scope, $target)
{
    $db = wb14_db();
    $stmt = $db->prepare(
        'SELECT * FROM datastores
         WHERE pid = :pid AND dkey = :dkey AND type = :type
           AND scope = :scope AND target = :target
         LIMIT 1'
    );
    $stmt->execute(array(
        ':pid'    => (int)$placeId,
        ':dkey'   => (string)$store,
        ':type'   => (string)$type,
        ':scope'  => (string)$scope,
        ':target' => (string)$target,
    ));
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ? $row : false;
}

function wb14_ds_rows($placeId, $store, $type, $scope)
{
    $db = wb14_db();
    $stmt = $db->prepare(
        'SELECT * FROM datastores
         WHERE pid = :pid AND dkey = :dkey AND type = :type AND scope = :scope
         ORDER BY target'
    );
    $stmt->execute(array(
        ':pid'   => (int)$placeId,
        ':dkey'  => (string)$store,
        ':type'  => (string)$type,
        ':scope' => (string)$scope,
    ));
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function wb14_ds_store($placeId, $store, $type, $scope, $target, $value)
{
    $db = wb14_db();
    $stmt = $db->prepare(
        'REPLACE INTO datastores
            (pid, dkey, type, scope, target, length, value, updated_at)
         VALUES
            (:pid, :dkey, :type, :scope, :target, :length, :value, :updated)'
    );
    $stmt->execute(array(
        ':pid'     => (int)$placeId,
        ':dkey'    => (string)$store,
        ':type'    => (string)$type,
        ':scope'   => (string)$scope,
        ':target'  => (string)$target,
        ':length'  => $value === null ? 0 : strlen($value),
        ':value'   => $value,
        ':updated' => date('Y-m-d H:i:s'),
    ));
}

/**
 * getV2 and OnUpdate ask for several keys at once:
 *   &qkeys[0].scope=global&qkeys[0].target=coins&qkeys[0].key=PlayerData
 * parse_str() mangles names with dots and brackets, so read them by hand.
 */
function wb14_ds_parse_qkeys($body)
{
    $out = array();
    $pairs = explode('&', (string)$body);
    foreach ($pairs as $pair) {
        if ($pair === '') {
            continue;
        }
        $eq = strpos($pair, '=');
        $name = $eq === false ? $pair : substr($pair, 0, $eq);
        $value = $eq === false ? '' : urldecode(substr($pair, $eq + 1));
        if (preg_match('/^qkeys\[(\d+)\]\.(scope|target|key)$/', $name, $m)) {
            $index = (int)$m[1];
            if (!isset($out[$index])) {
                $out[$index] = array('scope' => 'global', 'target' => '', 'key' => '');
            }
            $out[$index][$m[2]] = $value;
        }
    }
    ksort($out);
    return array_values($out);
}

// ---------------------------------------------------------------------------
// getV2: read one key, several keys, or a whole store.
// ---------------------------------------------------------------------------
if ($wb14_ds_verb === 'getv2') {
    $keys = wb14_ds_parse_qkeys(file_get_contents('php://input'));
    $data = array();

    foreach ($keys as $q) {
        if ($q['key'] === '') {
            continue;
        }
        $scope = $q['scope'] === '' ? 'global' : $q['scope'];

        if ($q['target'] === '') {
            // No entry name: the caller wants every key in the store.
            foreach (wb14_ds_rows($wb14_ds_place, $q['key'], $wb14_ds_type, $scope) as $row) {
                if ($row['value'] !== null) {
                    $data[] = wb14_ds_entry($row);
                }
            }
            continue;
        }

        $row = wb14_ds_row($wb14_ds_place, $q['key'], $wb14_ds_type, $scope, $q['target']);
        if ($row && $row['value'] !== null) {
            $data[] = wb14_ds_entry($row);
        }
    }

    wb14_ds_json(array('data' => $data));
    exit;
}

// ---------------------------------------------------------------------------
// set: store a value, optionally only when the old one still has the length
// the caller saw (that is how UpdateAsync's transform avoids lost writes).
// ---------------------------------------------------------------------------
if ($wb14_ds_verb === 'set') {
    $store = isset($_GET['key']) ? (string)$_GET['key'] : '';
    $target = isset($_GET['target']) ? (string)$_GET['target'] : '';
    $value = isset($_POST['value']) ? (string)$_POST['value'] : null;
    $expected = isset($_GET['expectedValueLength']) ? (int)$_GET['expectedValueLength'] : -1;

    if ($store === '') {
        header('HTTP/1.1 400 Bad Request');
        header('Content-Type: application/json');
        echo json_encode(array('error' => 'Missing key'));
        exit;
    }

    // An empty body is how SetAsync(key, nil) arrives.
    if ($value === '') {
        $value = null;
    }

    $row = wb14_ds_row($wb14_ds_place, $store, $wb14_ds_type, $wb14_ds_scope, $target);
    $current = ($row && $row['value'] !== null) ? (string)$row['value'] : null;

    if ($expected >= 0) {
        $currentLength = $current === null ? 0 : strlen($current);
        if ($currentLength !== $expected) {
            // Somebody wrote between the transform's read and this write. Hand
            // back the stored text; the client reports the update as rejected
            // and re-runs the transform with this value.
            wb14_ds_json(array('currentValue' => $current));
            exit;
        }
    }

    wb14_ds_store($wb14_ds_place, $store, $wb14_ds_type, $wb14_ds_scope, $target, $value);
    $row = wb14_ds_row($wb14_ds_place, $store, $wb14_ds_type, $wb14_ds_scope, $target);

    // The client decodes "data" as the new value and caches it, so this has to
    // be the value text itself, not an entry that wraps it.
    wb14_ds_json(array('data' => $row ? $row['value'] : $value));
    exit;
}

// ---------------------------------------------------------------------------
// increment: add to a counter, used by OrderedDataStores.
// ---------------------------------------------------------------------------
if ($wb14_ds_verb === 'increment') {
    $store = isset($_GET['key']) ? (string)$_GET['key'] : '';
    $target = isset($_GET['target']) ? (string)$_GET['target'] : '';
    $delta = isset($_GET['value']) ? (int)$_GET['value'] : 0;

    if ($store === '') {
        header('HTTP/1.1 400 Bad Request');
        header('Content-Type: application/json');
        echo json_encode(array('error' => 'Missing key'));
        exit;
    }

    $row = wb14_ds_row($wb14_ds_place, $store, $wb14_ds_type, $wb14_ds_scope, $target);
    $current = ($row && is_numeric($row['value'])) ? (int)$row['value'] : 0;
    $newValue = $current + $delta;

    wb14_ds_store($wb14_ds_place, $store, $wb14_ds_type, $wb14_ds_scope, $target,
        (string)$newValue);

    // IncrementAsync returns the new value: the client decodes "data" the same
    // way it does for set.
    wb14_ds_json(array('data' => (string)$newValue));
    exit;
}

// ---------------------------------------------------------------------------
// getSortedValues: a page of an ordered DataStore, highest or lowest first.
// ---------------------------------------------------------------------------
if ($wb14_ds_verb === 'getsortedvalues') {
    $store = isset($_GET['key']) ? (string)$_GET['key'] : '';
    $pageSize = isset($_GET['pageSize']) ? (int)$_GET['pageSize'] : 50;
    if ($pageSize <= 0) {
        $pageSize = 50;
    }
    if ($pageSize > 100) {
        $pageSize = 100;
    }

    $ascending = true;
    if (isset($_GET['ascending']) && strtolower((string)$_GET['ascending']) === 'false') {
        $ascending = false;
    }

    $min = (isset($_GET['inclusiveMinValue']) && $_GET['inclusiveMinValue'] !== '')
        ? (int)$_GET['inclusiveMinValue'] : null;
    $max = (isset($_GET['inclusiveMaxValue']) && $_GET['inclusiveMaxValue'] !== '')
        ? (int)$_GET['inclusiveMaxValue'] : null;

    $startKey = isset($_GET['exclusiveStartKey']) ? (string)$_GET['exclusiveStartKey'] : '';
    $dollar = strpos($startKey, '$');
    if ($dollar !== false) {
        $startKey = substr($startKey, 0, $dollar);
    }

    $rows = array();
    foreach (wb14_ds_rows($wb14_ds_place, $store, $wb14_ds_type, $wb14_ds_scope) as $row) {
        $number = (int)$row['value'];
        if ($min !== null && $number < $min) {
            continue;
        }
        if ($max !== null && $number > $max) {
            continue;
        }
        $rows[] = array('Target' => $row['target'], 'Value' => $number, 'Sort' => $number);
    }

    usort($rows, $ascending ? 'wb14_ds_compare_asc' : 'wb14_ds_compare_desc');

    if ($startKey !== '') {
        foreach ($rows as $index => $row) {
            if ($row['Target'] === $startKey) {
                $rows = array_slice($rows, $index + 1);
                break;
            }
        }
    }

    $more = count($rows) > $pageSize;
    $page = array_slice($rows, 0, $pageSize);

    $entries = array();
    foreach ($page as $row) {
        $entries[] = array('Target' => $row['Target'], 'Value' => $row['Value']);
    }

    $data = array('Entries' => $entries);
    if ($more && $entries) {
        $last = end($entries);
        $data['ExclusiveStartKey'] = $last['Target'] . '$' . $last['Value'];
    }

    wb14_ds_json(array('data' => $data));
    exit;
}

function wb14_ds_compare_asc($a, $b)
{
    if ($a['Sort'] === $b['Sort']) {
        return strcmp($a['Target'], $b['Target']);
    }
    return $a['Sort'] < $b['Sort'] ? -1 : 1;
}

function wb14_ds_compare_desc($a, $b)
{
    if ($a['Sort'] === $b['Sort']) {
        return strcmp($b['Target'], $a['Target']);
    }
    return $a['Sort'] > $b['Sort'] ? -1 : 1;
}

header('HTTP/1.1 404 Not Found');
header('Content-Type: application/json');
echo json_encode(array('error' => 'Unknown persistence request'));
