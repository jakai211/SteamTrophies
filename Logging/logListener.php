#!/usr/bin/php
<?php
// logListener.php - runs on every VM (as the steamLogListener systemd service).
// Listens on this VM's environment exchange (logs.dev, logs.qa or logs.prod)
// and writes every error that any VM in that environment sends to /var/log/steamtrophies/distributed.log.
// Each VM gets its own queue, so every VM keeps a full copy of the environment's errors.

chdir(__DIR__);
require_once(__DIR__ . '/log.inc');

$s = logSettings();
if (!$s)
{
    fwrite(STDERR, "/etc/steamtrophies/logRabbitMQ.ini is missing or ENVIRONMENT is not dev, qa or prod" . PHP_EOL);
    exit(1);
}

$queueName = $s['EXCHANGE'] . "." . gethostname();   // e.g. logs.dev.it490

$conn = new AMQPConnection(array(
    "host"     => $s['BROKER_HOST'],
    "port"     => $s['BROKER_PORT'] ?? 5672,
    "login"    => $s['USER'],
    "password" => $s['PASSWORD'],
    "vhost"    => $s['VHOST'],
    "heartbeat" => 0,
    "read_timeout" => 0      // wait forever for the next log message
));
$conn->connect();
$channel = new AMQPChannel($conn);

$exchange = new AMQPExchange($channel);
$exchange->setName($s['EXCHANGE']);
$exchange->setType(AMQP_EX_TYPE_FANOUT);
$exchange->setFlags(AMQP_DURABLE);
$exchange->declareExchange();

// durable queue: if this VM is off for a bit, its log messages wait for it
$queue = new AMQPQueue($channel);
$queue->setName($queueName);
$queue->setFlags(AMQP_DURABLE);
$queue->declareQueue();
$queue->bind($s['EXCHANGE']);

echo "logListener BEGIN: " . $s['EXCHANGE'] . " -> " . $s['LOG_DIR'] . "/distributed.log" . PHP_EOL;

$queue->consume(function ($message, $q) use ($s)
{
    $entry = json_decode($message->getBody(), true);
    // only keep well-formed entries from our own environment
    if (is_array($entry) && ($entry['env'] ?? "") === $s['ENVIRONMENT'])
    {
        $line = formatLogLine($entry);
        writeLogFile("distributed.log", $line);
        echo $line . PHP_EOL; // also shows in journalctl -u steamLogListener
    }
    $q->ack($message->getDeliveryTag());
    return true;
});
