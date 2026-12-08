#!/usr/bin/php
<?php
// Sends a test error so you can watch it show up on every VM in the same environment.
//   php logTest.php                       sends "test error from <this VM>"
//   php logTest.php "something broke"     sends your own message
require_once(__DIR__ . '/log.inc');

$s = logSettings();
if (!$s)
{
    echo "/etc/steamtrophies/logRabbitMQ.ini is missing or ENVIRONMENT is not dev, qa or prod" . PHP_EOL;
    exit(1);
}
$message = $argv[1] ?? ("test error from " . gethostname());
$sent = logError("logTest", $message);
echo ($sent ? "sent to " . $s['EXCHANGE'] : "NOT sent over the network (see the local-*.log file)") . ": " . $message . PHP_EOL;
