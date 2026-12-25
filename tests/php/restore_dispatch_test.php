<?php
// Exercise the CLI adapter only. The restore engine must never run in this test.
class API {}
function load_lib($name) {}
function load_conf($name) {}
function apicall($module, $method, $args) {
    $GLOBALS['calls'][] = array($module, $method, $args);
    return $GLOBALS['reply'];
}
require_once dirname(__DIR__, 2) . '/data/kangle/nodewww/webftp/framework/api/shell.api.php';
set_error_handler(function ($level, $message) { throw new ErrorException($message, 0, $level); });
$cli = new ShellAPI();
$dir = '2026-12-26';
$cases = array(
    array(array($dir), array($dir, null), true),
    array(array($dir, 'shop'), array($dir, 'shop'), true),
    array(array($dir, 'shop'), array($dir, 'shop'), false),
    array(array(), null, false), array(null, null, false),
    array(array(''), null, false), array(array(array()), null, false),
    array(array($dir, ''), null, false), array(array($dir, '0'), null, false),
    array(array($dir, null), null, false), array(array($dir, array()), null, false),
    array(array($dir, '   '), null, false), array(array(0 => $dir, 2 => 'shop'), null, false),
    array(array($dir, 'shop', 'extra'), null, false),
);
foreach ($cases as $i => list($args, $forward, $reply)) {
    $calls = array();
    $result = $cli->restore($args);
    $expected = $forward === null ? array() : array(array('restore', 'restore', $forward));
    if ($result !== $reply || $calls !== $expected) {
        throw new RuntimeException('restore dispatch case ' . $i . ' failed');
    }
}
restore_error_handler();
echo 'restore dispatch: ', count($cases), " passed\n";
