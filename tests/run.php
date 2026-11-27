<?php
/*
 * regression tests (no dependency)
 * usage: php tests/run.php
 *   IO_Bit is loaded from vendor/ (composer install) or include_path.
 */

$root = dirname(dirname(__FILE__));
if (is_readable($root.'/vendor/autoload.php')) {
    require_once $root.'/vendor/autoload.php';
}
set_include_path($root.PATH_SEPARATOR.get_include_path());

$failed = 0;
$passed = 0;

function check($name, $expect, $actual) {
    global $failed, $passed;
    if ($expect === $actual) {
        $passed++;
        return;
    }
    $failed++;
    echo "FAIL: $name".PHP_EOL;
    echo "  expect: ".var_export($expect, true).PHP_EOL;
    echo "  actual: ".var_export($actual, true).PHP_EOL;
}

// run php in a child process (for warnings, exit status and STDOUT/STDERR)
function runPHP($args, $stdin, $include_path = null, $cwd = null) {
    global $root;
    $cmd = array(PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-d', 'error_reporting='.E_ALL,
                 '-d', 'include_path='.(is_null($include_path) ? get_include_path() : $include_path));
    $cmd = implode(' ', array_map('escapeshellarg', array_merge($cmd, $args)));
    $proc = proc_open($cmd, array(array('pipe', 'r'), array('pipe', 'w'), array('pipe', 'w')), $pipes, is_null($cwd) ? $root : $cwd);
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($proc);
    return array($status, $stdout, $stderr);
}

// parse a VP6 frame in a child process (parse() prints the header)
function parseVP6($data) {
    return runPHP(array('-r', 'require "IO/VP6.php"; $v = new IO_VP6(); $v->parse(stream_get_contents(STDIN)); echo "returned\n";'), $data);
}

// synthetic VP6 key frame header
// byte 0: frame type (0: key frame), quantizer (6 bits), separated coeff
// byte 1: sub version (5 bits), filter header (2 bits), interlace
function keyframe($quantizer, $sub_version, $filter_header, $interlace, $rest) {
    return chr($quantizer << 1).chr(($sub_version << 3) | ($filter_header << 1) | $interlace).$rest;
}

// rows:2 cols:3 disp_rows:2 disp_cols:3, range coder code word 0xabcdef
$basic = keyframe(60, 8, 3, 0, "\x02\x03\x02\x03\xab\xcd\xef");

/*
 * key frame header
 */
list($status, $stdout, $stderr) = parseVP6($basic);
check('key frame: exit status', 0, $status);
check('key frame: no warnings', '', $stderr);
check('key frame: header', "frameType:0 quantizer:60 separated_coeff:0\n".
      "sub_version:8 filter_header:3 interlace:0\n".
      "rows:2 cols:3 disp_rows:2 disp_cols:3\n".
      "range_decoder (code_word:0xabcdef)\n".
      "returned\n", $stdout);

/*
 * unsupported sub version and interlace are reported on STDERR (was fprintf(stderr, ...): undefined constant)
 */
list($status, $stdout, $stderr) = parseVP6(keyframe(60, 9, 3, 0, "\x02\x03\x02\x03\xab\xcd\xef"));
check('sub_version 9: exit status', 0, $status);
check('sub_version 9: message', "sub_version:9 > 8.\n", $stderr);
check('sub_version 9: returned', true, strpos($stdout, "returned\n") !== false);
list($status, $stdout, $stderr) = parseVP6(keyframe(60, 8, 3, 1, "\x02\x03\x02\x03\xab\xcd\xef"));
check('interlace: exit status', 0, $status);
check('interlace: message', "interlace no support\n", $stderr);
check('interlace: returned', true, strpos($stdout, "returned\n") !== false);

/*
 * Composer install: IO_Bit from vendor/autoload.php, repo not on include_path
 */
$proj = sys_get_temp_dir().'/iovp6_'.getmypid();
@mkdir($proj.'/vendor', 0777, true);
$bitdir = dirname(dirname(stream_resolve_include_path('IO/Bit.php')));
file_put_contents($proj.'/vendor/autoload.php', '<?php
spl_autoload_register(function ($class) {
    foreach ('.var_export(array($bitdir, $root), true).' as $dir) {
        $file = $dir."/".str_replace("_", "/", $class).".php";
        if (is_readable($file)) { require_once $file; return; }
    }
});
');
file_put_contents($proj.'/test.vp6', $basic);
list($status, $stdout, $stderr) = runPHP(array($root.'/sample/vp6dump.php', '-f', 'test.vp6'), '', '.', $proj);
check('composer: sample exit status', 0, $status);
check('composer: sample output', true, strpos($stdout, "range_decoder (code_word:0xabcdef)\n") !== false);
list($status, $stdout, $stderr) = runPHP(array('-r', 'require "vendor/autoload.php"; $v = new IO_VP6(); $v->parse(file_get_contents("test.vp6"));'), '', '.', $proj);
check('composer: autoload', true, strpos($stdout, "rows:2 cols:3 disp_rows:2 disp_cols:3\n") !== false);
check('composer: autoload no warnings', '', $stderr);
// EA container: IO_VP6_EA and IO_Bit both come from the autoloader
$ea = "MVhd".pack('V', 8 + 24)."vp60".pack('v2V4', 4, 3, 1, 0, 1, 30)."MV0K".pack('V', 8 + strlen($basic)).$basic;
file_put_contents($proj.'/test.vp6', $ea);
list($status, $stdout, $stderr) = runPHP(array('-r', 'require "vendor/autoload.php"; $e = new IO_VP6_EA(); $e->parse(file_get_contents("test.vp6")); $f = $e->getFrames(); echo count($f), ":", strlen($f[0]["Data"]);'), '', '.', $proj);
check('composer: EA autoload', '1:'.strlen($basic), $stdout);
unlink($proj.'/test.vp6');
unlink($proj.'/vendor/autoload.php');
rmdir($proj.'/vendor');
rmdir($proj);

echo "passed: $passed, failed: $failed".PHP_EOL;
exit($failed ? 1 : 0);
