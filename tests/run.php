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
$ea = "MVhd".pack('V', 8 + 24)."vp60".pack('v2V4', 4, 3, 1, 0, 30, 1)."MV0K".pack('V', 8 + strlen($basic)).$basic;
file_put_contents($proj.'/test.vp6', $ea);
list($status, $stdout, $stderr) = runPHP(array('-r', 'require "vendor/autoload.php"; $e = new IO_VP6_EA(); $e->parse(file_get_contents("test.vp6")); $f = $e->getFrames(); echo count($f), ":", strlen($f[0]["Data"]);'), '', '.', $proj);
check('composer: EA autoload', '1:'.strlen($basic), $stdout);
unlink($proj.'/test.vp6');
unlink($proj.'/vendor/autoload.php');
rmdir($proj.'/vendor');
rmdir($proj);

function checkThrows($name, $func) {
    global $failed, $passed;
    try {
        $func();
    } catch (Exception $e) {
        $passed++;
        return $e;
    }
    $failed++;
    echo "FAIL: $name (no exception)".PHP_EOL;
    return null;
}

/*
 * test data (tests/data/make.php): VP6 frames
 */
$datadir = $root.'/tests/data';
foreach (array(
    'key.vp6' => "frameType:0 quantizer:10 separated_coeff:0\n".
                 "sub_version:8 filter_header:3 interlace:0\n".
                 "rows:15 cols:20 disp_rows:15 disp_cols:20\n".
                 "range_decoder (code_word:0x123456)\n",
    'key_coeff.vp6' => "frameType:0 quantizer:63 separated_coeff:1\n".
                 "sub_version:6 filter_header:3 interlace:0\n".
                 "coeff_offset:14\n".
                 "rows:1 cols:1 disp_rows:1 disp_cols:1\n".
                 "range_decoder (code_word:0xffffff)\n",
    'key_nofilter.vp6' => "frameType:0 quantizer:0 separated_coeff:0\n".
                 "sub_version:0 filter_header:0 interlace:0\n".
                 "coeff_offset:256\n".
                 "rows:255 cols:255 disp_rows:2 disp_cols:1\n".
                 "range_decoder (code_word:0x000001)\n",
    'inter.vp6' => "frameType:1 quantizer:33 separated_coeff:1\n",
    ) as $file => $expect) {
    list($status, $stdout, $stderr) = parseVP6(file_get_contents("$datadir/$file"));
    check("$file: exit status", 0, $status);
    check("$file: no warnings", '', $stderr);
    check("$file: header", $expect."returned\n", $stdout);
}
list($status, $stdout, $stderr) = parseVP6(file_get_contents("$datadir/key_zero.vp6"));
check('key_zero.vp6: exit status', 0, $status);
check('key_zero.vp6: message', "(rows:0 === 0) || (cols:20 === 0)\n", $stderr);
check('key_zero.vp6: stops before the range decoder', "frameType:0 quantizer:10 separated_coeff:0\n".
      "sub_version:8 filter_header:3 interlace:0\n".
      "rows:0 cols:20 disp_rows:0 disp_cols:20\nreturned\n", $stdout);
// truncated input: IO_Bit_Exception
list($status, $stdout, $stderr) = runPHP(array('-r', 'require "IO/VP6.php"; $v = new IO_VP6(); '.
    'try { $v->parse(stream_get_contents(STDIN)); } catch (IO_Bit_Exception $e) { echo "IO_Bit_Exception\n"; }'),
    file_get_contents("$datadir/key_trunc.vp6"));
check('key_trunc.vp6: no warnings', '', $stderr);
check('key_trunc.vp6: IO_Bit_Exception', true, substr($stdout, -strlen("IO_Bit_Exception\n")) === "IO_Bit_Exception\n");
foreach (array('empty' => '', '1 byte key frame' => "\x14") as $name => $data) {
    list($status, $stdout, $stderr) = runPHP(array('-r', 'require "IO/VP6.php"; $v = new IO_VP6(); '.
        'try { $v->parse(stream_get_contents(STDIN)); } catch (IO_Bit_Exception $e) { echo "IO_Bit_Exception\n"; }'), $data);
    check("$name: no warnings", '', $stderr);
    check("$name: IO_Bit_Exception", true, substr($stdout, -strlen("IO_Bit_Exception\n")) === "IO_Bit_Exception\n");
}

/*
 * test data: EA VP6 containers
 */
require_once 'IO/VP6.php';
require_once 'IO/VP6/EA.php';

function parseEA($data) {
    $ea = new IO_VP6_EA();
    ob_start();
    $ret = $ea->parse($data);
    $out = ob_get_clean();
    return array($ea, $ret, $out);
}
function dumpEA($ea) {
    ob_start();
    $ea->dump();
    return ob_get_clean();
}
function chunkSummary($ea) {
    $list = array();
    foreach ($ea->chunks as $c) {
        $list []= $c['name'].':'.strlen($c['data']);
    }
    return $list;
}

$data = file_get_contents("$datadir/ea.vp6");
$key = file_get_contents("$datadir/key.vp6");
check('ea.vp6: is_ea', true, IO_VP6_EA::is_ea($data));
check('key.vp6: is_ea', false, IO_VP6_EA::is_ea($key));
list($ea, $ret, $out) = parseEA($data);
check('ea.vp6: parse returns true', true, $ret);
check('ea.vp6: parse prints nothing', '', $out);
check('ea.vp6: chunks', array('MVhd:24', 'MV0K:11', 'MVxx:7', 'MV0F:3', 'ZERO:0'), chunkSummary($ea));
check('ea.vp6: MVhd data', "vp60".pack('v2V4', 320, 240, 2, 19, 15, 1), $ea->chunks[0]['data']);
check('ea.vp6: unknown chunk data', "unknown", $ea->chunks[2]['data']);
$frames = $ea->getFrames();
check('ea.vp6: getFrames', array(array('Data' => $key), array('Data' => "\x94\xaa\xbb")), $frames);
check('ea.vp6: dump', "## name:MVhd len:24\n".
      "MVhd: width:320 height:240 numFrames:2 largest:19 rate=15/1\n".
      "## name:MV0K len:11\n## name:MVxx len:7\n## name:MV0F len:3\n## name:ZERO len:0\n", dumpEA($ea));
check('ea.vp6: has_alpha', false, $ea->has_alpha);

$data = file_get_contents("$datadir/ea_alpha.vp6");
check('ea_alpha.vp6: is_ea (AVP6)', true, IO_VP6_EA::is_ea($data));
list($ea, $ret, $out) = parseEA($data);
check('ea_alpha.vp6: chunks (trailing 3 bytes ignored)', array('AVP6:0', 'MVhd:24', 'AVhd:24', 'MV0K:9', 'AV0K:9'), chunkSummary($ea));
check('ea_alpha.vp6: getFrames (MV0K only)', 1, count($ea->getFrames()));
check('ea_alpha.vp6: dump', "## name:AVP6 len:0\n".
      "## name:MVhd len:24\nMVhd: width:32 height:16 numFrames:1 largest:17 rate=25/2\n".
      "## name:AVhd len:24\nAVhd: width:32 height:16 numFrames:1 largest:17 rate=25/2\n".
      "## name:MV0K len:9\n## name:AV0K len:9\n", dumpEA($ea));
check('ea_alpha.vp6: has_alpha after dump', true, $ea->has_alpha);

list($ea, $ret, $out) = parseEA(file_get_contents("$datadir/ea_toolong.vp6"));
check('ea_toolong.vp6: parse returns true', true, $ret);
check('ea_toolong.vp6: message', "Error: too long chunk size\nError: failed to parse chunk", $out);
check('ea_toolong.vp6: chunks before the error', array('MVhd:24', 'MV0K:11'), chunkSummary($ea));
check('ea_toolong.vp6: getFrames', array(array('Data' => $key)), $ea->getFrames());

list($ea, $ret, $out) = parseEA(file_get_contents("$datadir/ea_badcodec.vp6"));
check('ea_badcodec.vp6: chunks', array('MVhd:24'), chunkSummary($ea));
$e = checkThrows('ea_badcodec.vp6: dump throws', function () use ($ea) {
    try {
        dumpEA($ea);
    } catch (Exception $e) {
        ob_end_clean();
        throw $e;
    }
});
check('ea_badcodec.vp6: message', 'codec:vp61 != vp60', $e ? $e->getMessage() : null);

list($ea, $ret, $out) = parseEA('');
check('empty EA: no chunks', array(), $ea->chunks);
check('empty EA: is_ea', false, IO_VP6_EA::is_ea(''));

/*
 * sample/vp6dump.php on the test data
 */
foreach (array('key.vp6' => "range_decoder (code_word:0x123456)\n",
               'key_coeff.vp6' => "coeff_offset:14\n",
               'inter.vp6' => "frameType:1 quantizer:33 separated_coeff:1\n",
               'ea.vp6' => "[1]\nframeType:1 quantizer:10 separated_coeff:0\n",
               'ea_alpha.vp6' => "AVhd: width:32 height:16",
               'ea_toolong.vp6' => "[0]\nframeType:0 quantizer:10") as $file => $expect) {
    list($status, $stdout, $stderr) = runPHP(array($root.'/sample/vp6dump.php', '-f', "$datadir/$file"), '');
    check("vp6dump $file: exit status", 0, $status);
    check("vp6dump $file: no warnings", '', $stderr);
    check("vp6dump $file: output", true, strpos($stdout, $expect) !== false);
}
list($status, $stdout, $stderr) = runPHP(array($root.'/sample/vp6dump.php', '-f', '-'), file_get_contents("$datadir/ea.vp6"));
check('vp6dump stdin: exit status', 0, $status);
check('vp6dump stdin: output', true, strpos($stdout, "--- EA container\n## name:MVhd len:24\n") === 0);
list($status, $stdout, $stderr) = runPHP(array($root.'/sample/vp6dump.php', '-f', "$datadir/key_trunc.vp6"), '');
check('vp6dump key_trunc.vp6: exit status', 1, $status);
check('vp6dump key_trunc.vp6: error', true, strpos($stdout, "ERROR: vp6dump: ") !== false);
list($status, $stdout, $stderr) = runPHP(array($root.'/sample/vp6dump.php'), '');
check('vp6dump without -f: exit status', 1, $status);
check('vp6dump without -f: usage', true, strpos($stderr, "Usage: php vp6dump.php") === 0);

/*
 * build(): round trip of every valid file
 */
function parseVP6InProcess($data) {
    $vp6 = new IO_VP6();
    ob_start();
    try {
        $vp6->parse($data);
    } catch (Exception $e) {
        ob_end_clean();
        throw $e;
    }
    ob_end_clean();
    return $vp6;
}
foreach (array('key.vp6', 'key_coeff.vp6', 'key_nofilter.vp6', 'inter.vp6') as $file) {
    $data = file_get_contents("$datadir/$file");
    check("build round trip $file", bin2hex($data), bin2hex(parseVP6InProcess($data)->build()));
}
// frames where parse() stops early (key_zero.vp6, sub_version > 8 in the middle of a byte, interlace):
// checked in a child process because parse() writes to STDERR
foreach (array('key_zero.vp6' => file_get_contents("$datadir/key_zero.vp6"),
               'sub_version 9' => keyframe(60, 9, 3, 0, "\x02\x03\x02\x03\xab\xcd\xef"),
               'sub_version 31, low bits set' => keyframe(60, 31, 3, 1, "\x99"),
               'interlace' => keyframe(60, 8, 3, 1, "\x02\x03\x02\x03\xab\xcd\xef")) as $name => $data) {
    list($status, $stdout, $stderr) = runPHP(array('-r', 'require "IO/VP6.php"; $v = new IO_VP6(); ob_start(); '.
        '$v->parse(stream_get_contents(STDIN)); ob_end_clean(); echo bin2hex($v->build());'), $data);
    check("build round trip $name", bin2hex($data), $stdout);
}
foreach (array('ea.vp6', 'ea_alpha.vp6', 'ea_badcodec.vp6') as $file) {
    $data = file_get_contents("$datadir/$file");
    list($ea, $ret, $out) = parseEA($data);
    check("build round trip $file", bin2hex($data), bin2hex($ea->build()));
}
list($ea, $ret, $out) = parseEA(file_get_contents("$datadir/ea_alpha.vp6"));
check('ea_alpha.vp6: trailing bytes kept', "\x01\x02\x03", $ea->_trailing);

/*
 * build(): parsed values are written back, sizes are recomputed
 */
$vp6 = parseVP6InProcess(file_get_contents("$datadir/key.vp6"));
check('key.vp6: parsed values', array(0, 10, 0, 8, 3, 0, null, 15, 20, 15, 20, 0x123456),
      array($vp6->frameType, $vp6->quantizer, $vp6->separated_coeff, $vp6->sub_version, $vp6->filter_header,
            $vp6->interlace, $vp6->coeff_offset, $vp6->rows, $vp6->cols, $vp6->disp_rows, $vp6->disp_cols, $vp6->code_word));
$vp6->quantizer = 33;
$vp6->separated_coeff = 1;  // coeff_offset is written from now
$vp6->coeff_offset = 14;
$vp6->rows = 16;
$vp6->code_word = 0xabcdef;
check('edit: key frame', bin2hex(keyframe(33, 8, 3, 0, "\x00\x10\x10\x14\x0f\x14\xab\xcd\xef\x78\x9a") | "\x01"),
      bin2hex($vp6->build()));
$vp6->coeff_offset = null;
$e = checkThrows('edit: coeff_offset not set throws', function () use ($vp6) { $vp6->build(); });
check('edit: coeff_offset not set message', 'build: coeff_offset is not set', $e ? $e->getMessage() : null);

list($ea, $ret, $out) = parseEA(file_get_contents("$datadir/ea.vp6"));
$ea->chunks[1]['data'] = $vp6data = keyframe(10, 8, 3, 0, "\x0f\x14\x0f\x14\x12\x34\x56\x78\x9a\xbc\xde");
$ea->chunks[2]['data'] = "";
list($ea2, $ret, $out) = parseEA($ea->build());
check('edit EA: chunks', array('MVhd:24', 'MV0K:13', 'MVxx:0', 'MV0F:3', 'ZERO:0'), chunkSummary($ea2));
check('edit EA: chunk size', pack('V', 8 + 13), substr($ea->build(), 32 + 4, 4));
check('edit EA: frame', $vp6data, $ea2->chunks[1]['data']);

/*
 * build(): throws what it cannot carry over
 */
checkThrows('key_trunc.vp6: build after a failed parse throws', function () use ($datadir) {
    $vp6 = new IO_VP6();
    ob_start();
    try {
        $vp6->parse(file_get_contents("$datadir/key_trunc.vp6"));
    } catch (IO_Bit_Exception $e) {
    }
    ob_end_clean();
    $vp6->build();
});
list($ea, $ret, $out) = parseEA(file_get_contents("$datadir/ea_toolong.vp6"));
$e = checkThrows('ea_toolong.vp6: build throws', function () use ($ea) { $ea->build(); });
check('ea_toolong.vp6: build message', 'build: parse stopped at chunk 2: too long chunk size', $e ? $e->getMessage() : null);
list($ea, $ret, $out) = parseEA("MV0K".pack('V', 4)."\x01\x02\x03\x04");
checkThrows('EA chunk size < 8: build throws', function () use ($ea) { $ea->build(); });
$ea = new IO_VP6_EA();
$ea->chunks = array(array('name' => 'MV0', 'data' => ''));
checkThrows('EA chunk name not 4 bytes: build throws', function () use ($ea) { $ea->build(); });

/*
 * dump -h: hexdump of each EA chunk and of the frame header bytes parse() read
 */
$hexHeader = "             0  1  2  3  4  5  6  7   8  9  a  b  c  d  e  f  0123456789abcdef\n";
$vp6 = parseVP6InProcess(file_get_contents("$datadir/key_coeff.vp6"));
ob_start();
$vp6->dump();
check('dump without -h prints nothing', '', ob_get_clean());
ob_start();
$vp6->dump(array('hexdump' => true));
check('dump -h: frame header', $hexHeader."0x00000000  7f 36 00 10 01 01 01 01  ff ff ff                  6         \n", ob_get_clean());
list($ea, $ret, $out) = parseEA(file_get_contents("$datadir/ea.vp6"));
$plain = dumpEA($ea);
ob_start();
$ea->dump(file_get_contents("$datadir/ea.vp6"));  // the old sample passed the data: no hexdump
check('EA dump(string) = dump()', $plain, ob_get_clean());
ob_start();
$ea->dump(array('hexdump' => true));
$hex = ob_get_clean();
check('EA dump -h: a hexdump per chunk', 5, substr_count($hex, $hexHeader));
check('EA dump -h: MVhd chunk from its header', true,
      strpos($hex, "rate=15/1\n".$hexHeader."0x00000000  4d 56 68 64 20 00 00 00  76 70 36 30 40 01 f0 00") !== false);
function stripHexdump($out) {
    return preg_replace('/^( {13}0  1  2 .*|0x[0-9a-f]{8} .*)\n/m', '', $out);
}
check('EA dump -h = dump + hexdump blocks', $plain, stripHexdump($hex));
list($status, $stdout, $stderr) = runPHP(array($root.'/sample/vp6dump.php', '-h', '-f', "$datadir/ea.vp6"), '');
check('vp6dump -h: exit status', 0, $status);
check('vp6dump -h: no warnings', '', $stderr);
check('vp6dump -h: 5 chunks + 2 frames', 7, substr_count($stdout, $hexHeader));
check('vp6dump -h: frame header', true, strpos($stdout, "[1]\nframeType:1 quantizer:10 separated_coeff:0\n".$hexHeader."0x00000000  94 ") !== false);
list($status, $stdout2, $stderr) = runPHP(array($root.'/sample/vp6dump.php', '-f', "$datadir/ea.vp6"), '');
check('vp6dump without -h: no hexdump', 0, substr_count($stdout2, $hexHeader));
check('vp6dump -h = vp6dump + hexdump blocks', $stdout2, stripHexdump($stdout));

/*
 * sample/vp6rebuild.php
 */
foreach (array('key.vp6', 'ea_alpha.vp6') as $file) {
    list($status, $stdout, $stderr) = runPHP(array($root.'/sample/vp6rebuild.php', '-f', "$datadir/$file"), '');
    check("vp6rebuild $file: exit status", 0, $status);
    check("vp6rebuild $file: output", bin2hex(file_get_contents("$datadir/$file")), bin2hex($stdout));
    check("vp6rebuild $file: no STDERR", '', $stderr);
}
list($status, $stdout, $stderr) = runPHP(array($root.'/sample/vp6rebuild.php', '-f', '-'), file_get_contents("$datadir/ea.vp6"));
check('vp6rebuild stdin: output', bin2hex(file_get_contents("$datadir/ea.vp6")), bin2hex($stdout));
list($status, $stdout, $stderr) = runPHP(array($root.'/sample/vp6rebuild.php', '-f', "$datadir/ea_toolong.vp6"), '');
check('vp6rebuild ea_toolong.vp6: exit status', 1, $status);
check('vp6rebuild ea_toolong.vp6: no output', '', $stdout);
check('vp6rebuild ea_toolong.vp6: message', "build: parse stopped at chunk 2: too long chunk size\n", $stderr);
list($status, $stdout, $stderr) = runPHP(array($root.'/sample/vp6rebuild.php', '-f', "$datadir/key_trunc.vp6"), '');
check('vp6rebuild key_trunc.vp6: exit status', 1, $status);
check('vp6rebuild key_trunc.vp6: no output', '', $stdout);
list($status, $stdout, $stderr) = runPHP(array($root.'/sample/vp6rebuild.php'), '');
check('vp6rebuild without -f: exit status', 1, $status);
check('vp6rebuild without -f: usage', true, strpos($stdout, "Usage: php vp6rebuild.php") === 0);

list($ea, $ret, $out) = parseEA(file_get_contents("$datadir/ea_alpha.vp6"));
check('alpha known before dump', true, $ea->has_alpha);
check('alpha only', [['Data' => $ea->chunks[4]['data']]], $ea->getFrames(true));
$ea->parse(file_get_contents("$datadir/ea.vp6"));
check('no stale alpha', [false, []], [$ea->has_alpha, $ea->getFrames(true)]);
list($ea, $ret, $out) = parseEA('MV0K'.pack('V', 4).'AV0F'.pack('V', 8));
check('short header stops parsing', [], $ea->chunks);

echo "passed: $passed, failed: $failed".PHP_EOL;
exit($failed ? 1 : 0);
