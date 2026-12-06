<?php

if (is_readable('vendor/autoload.php')) {
    require 'vendor/autoload.php';
} else {
    require_once 'IO/VP6.php';
    require_once 'IO/VP6/EA.php';
}

$options = getopt("f:h");

if ((isset($options['f']) === false) || (($options['f'] !== "-") && is_readable($options['f']) === false)) {
    fprintf(STDERR, "Usage: php vp6dump.php [-h] -f <vp6_file>\n");
    fprintf(STDERR, "ex) php vp6dump.php -f test.vp6 -t \n");
    exit(1);
}

$filename = $options['f'];
if ($filename === "-") {
    $filename = "php://stdin";
}
$vp6data = file_get_contents($filename);

$opts = [];
if (isset($options['h'])) {
    $opts['hexdump'] = true;
}

$vp6dataArr = [];

echo "--- EA container\n";

if (IO_VP6_EA::is_ea($vp6data)) {
    $ea = new IO_VP6_EA();
    $ea->parse($vp6data);
    $ea->dump($opts);
    foreach ($ea->getFrames() as $frame) {
        $vp6dataArr []= $frame["Data"];
    }
} else {
    $vp6dataArr []= $vp6data;
}

echo "--- VP6 code\n";

foreach ($vp6dataArr as $idx => $vp6data) {
    echo "[$idx]\n";
    $vp6 = new IO_VP6();
    try {
        $vp6->parse($vp6data, $opts);
    } catch (Exception $e) {
        echo "ERROR: vp6dump: $filename:".PHP_EOL;
        echo $e->getMessage()." file:".$e->getFile()." line:".$e->getLine().PHP_EOL;
        echo $e->getTraceAsString().PHP_EOL;
        exit (1);
    }
    $vp6->dump($opts);
}

