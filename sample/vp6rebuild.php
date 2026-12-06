<?php

if (is_readable('vendor/autoload.php')) {
    require 'vendor/autoload.php';
} else {
    require_once 'IO/VP6.php';
    require_once 'IO/VP6/EA.php';
}

$options = getopt("f:");

function usage() {
    echo "Usage: php vp6rebuild.php -f <vp6_file>".PHP_EOL;
    echo "Usage: php vp6rebuild.php -f test.vp6 > out.vp6".PHP_EOL;
}

if (isset($options['f']) === false) {
    usage();
    exit(1);
}
$filename = $options['f'];

if ($filename === "-") {
    $filename = "php://stdin";
} else if (is_readable($filename) === false) {
    usage();
    exit(1);
}

$vp6data = file_get_contents($filename);

// IO_VP6::parse() and IO_VP6_EA::parse() print what they read: keep it off the output
ob_start();
try {
    if (IO_VP6_EA::is_ea($vp6data)) {
        $ea = new IO_VP6_EA();
        $ea->parse($vp6data);
        $output = $ea->build();
    } else {
        $vp6 = new IO_VP6();
        $vp6->parse($vp6data);
        $output = $vp6->build();
    }
} catch (Exception $e) {
    ob_end_clean();
    fprintf(STDERR, "%s".PHP_EOL, $e->getMessage());
    exit(1);
}
ob_end_clean();
echo $output;

exit(0);
