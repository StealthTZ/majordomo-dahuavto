<?php

chdir(dirname(__FILE__) . '/../');

include_once './config.php';
include_once './lib/loader.php';
include_once './lib/threads.php';

set_time_limit(0);

include_once("./load_settings.php");
include_once(DIR_MODULES . "control_modules/control_modules.class.php");

$ctl = new control_modules();

include_once(DIR_MODULES . 'dahuavto/dahuavto.class.php');

$dahuavto = new dahuavto();

setGlobal((str_replace('.php', '', basename(__FILE__))) . 'Run', time(), 1);

echo date("H:i:s") . " running " . basename(__FILE__) . PHP_EOL;

// returns only when a restart is requested
$dahuavto->runCycle();

echo date("H:i:s") . " stopping " . basename(__FILE__) . PHP_EOL;
