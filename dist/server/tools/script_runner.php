<?php
// Runs a target PHP/ASHX/ASPX script in a web-like context and returns
// headers+status as JSON on stdout, body written to an output file.
// Used by router.php so scripts that call exit() don't kill the router process.
if ($argc < 4) { fwrite(STDOUT, json_encode(array('s'=>500,'h'=>array(),'f'=>'','e'=>'bad args'))); exit(1); }
$target = $argv[1];
$ctxFile = $argv[2];
$outFile = $argv[3];
$ctx = json_decode(@file_get_contents($ctxFile), true);
if (!is_array($ctx)) $ctx = array();
$_GET = isset($ctx['get']) && is_array($ctx['get']) ? $ctx['get'] : array();
$_POST = isset($ctx['post']) && is_array($ctx['post']) ? $ctx['post'] : array();
$_REQUEST = array_merge($_GET, $_POST);
$_COOKIE = isset($ctx['cookie']) && is_array($ctx['cookie']) ? $ctx['cookie'] : array();
$_SERVER = array_merge($_SERVER, isset($ctx['server']) && is_array($ctx['server']) ? $ctx['server'] : array());
$_FILES = array();
$GLOBALS['HTTP_RAW_POST_DATA'] = isset($ctx['raw']) ? $ctx['raw'] : '';
// Parse body for POST
if (isset($ctx['raw']) && $ctx['raw'] !== '' && strtoupper(isset($_SERVER['REQUEST_METHOD'])?$_SERVER['REQUEST_METHOD']:'GET') === 'POST') {
    $ct = isset($_SERVER['CONTENT_TYPE']) ? $_SERVER['CONTENT_TYPE'] : (isset($_SERVER['HTTP_CONTENT_TYPE']) ? $_SERVER['HTTP_CONTENT_TYPE'] : '');
    if (strpos($ct, 'application/x-www-form-urlencoded') !== false) {
        $parsed = array();
        parse_str($ctx['raw'], $parsed);
        if (is_array($parsed)) { $_POST = array_merge($_POST, $parsed); $_REQUEST = array_merge($_GET, $_POST); }
    }
}

$__wb_runner_done = false;
$__wb_out = $outFile;
// Open output file as the body sink.
$__wb_fp = @fopen($__wb_out, 'wb');
if ($__wb_fp === false) { $__wb_fp = false; }

function __wb_runner_emit($outFile) {
    global $__wb_runner_done, $__wb_fp;
    if ($__wb_runner_done) return;
    $__wb_runner_done = true;
    // Flush buffers to the file sink.
    while (ob_get_level() > 0) { ob_end_flush(); }
    if ($__wb_fp) { @fflush($__wb_fp); @fclose($__wb_fp); $__wb_fp = false; }
    $headers = function_exists('headers_list') ? headers_list() : array();
    $status = function_exists('http_response_code') ? http_response_code() : 200;
    if ($status === false || $status < 100) $status = 200;
    fwrite(STDOUT, json_encode(array('s'=>(int)$status,'h'=>array_values($headers),'f'=>$outFile)));
}

ob_start(function($buf) use (&$__wb_fp) {
    if ($__wb_fp) { @fwrite($__wb_fp, $buf); return ''; }
    return $buf;
}, 65536);

register_shutdown_function(function() use ($__wb_out) {
    __wb_runner_emit($__wb_out);
});

try {
    chdir(dirname($target));
    include $target;
} catch (Throwable $e) {
    echo 'Runner error: ' . $e->getMessage();
}
__wb_runner_emit($__wb_out);
