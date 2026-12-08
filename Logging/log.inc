<?php
// log.inc - distributed error logging for SteamTrophies (Ahabab)
//
// Any of our PHP files can do:
//     require_once(__DIR__ . '/log.inc');
//     logError("DMZ", "Steam API returned HTTP 500");
//
// It does two things:
//   1. writes the line to this VM's own log file (local-<user>.log), always
//   2. sends it to the log exchange for THIS VM's environment (logs.dev, logs.qa or logs.prod)
//      so every VM in the same environment gets a copy through logListener.php.
// Dev errors only go to logs.dev, QA to logs.qa, Prod to logs.prod, so Dev never fills up Prod.
//
// Settings come from /etc/steamtrophies/logRabbitMQ.ini (one per VM, made by install-logListener.sh).
// It lives outside the repo on purpose: deployments and git pulls never change a VM's environment.
// Logging must never break the real program, so every failure here is caught and ignored.

function logSettings()
{
    static $settings = null;
    if ($settings !== null)
    {
        return $settings;
    }

    $settings = false;
    $file = "/etc/steamtrophies/logRabbitMQ.ini";
    if (!is_readable($file))
    {
        $file = __DIR__ . "/logRabbitMQ.ini"; // fallback, for testing
    }
    if (!is_readable($file))
    {
        return $settings;
    }
    $ini = parse_ini_file($file, true);
    $s = $ini['logServer'] ?? null;
    if (!is_array($s))
    {
        return $settings;
    }

    $env = strtolower(trim($s['ENVIRONMENT'] ?? ""));
    if (!in_array($env, array("dev", "qa", "prod", "release"), true))
    {
        return $settings; // no valid environment = do not send anything over the network
    }
    $s['ENVIRONMENT'] = $env;
    $s['EXCHANGE'] = "logs." . $env;
    $s['LOG_DIR'] = rtrim($s['LOG_DIR'] ?? defaultLogDir(), "/");
    $settings = $s;
    return $settings;
}

// /var/log/steamtrophies when the installer made it, otherwise a logs folder next to this file
function defaultLogDir()
{
    $dir = "/var/log/steamtrophies";
    return (is_dir($dir) && is_writable($dir)) ? $dir : (__DIR__ . "/logs");
}

// local file per user (the web server, the listener and the DMZ run as different users)
function localLogName()
{
    $user = function_exists("posix_geteuid") ? (posix_getpwuid(posix_geteuid())['name'] ?? "") : "";
    return $user !== "" ? "local-" . preg_replace('/[^a-zA-Z0-9_-]/', "", $user) . ".log" : "local.log";
}

// one formatted line, used by the local file and by logListener.php
function formatLogLine($entry)
{
    return sprintf("%s [%s] %s %s %s: %s",
        $entry['time'] ?? gmdate("c"),
        strtoupper($entry['env'] ?? "?"),
        $entry['host'] ?? "?",
        $entry['source'] ?? "?",
        strtoupper($entry['level'] ?? "error"),
        str_replace(array("\r", "\n"), " ", (string)($entry['message'] ?? "")));
}

function writeLogFile($fileName, $line)
{
    $s = logSettings();
    $dir = $s ? $s['LOG_DIR'] : defaultLogDir();
    if (!is_dir($dir))
    {
        @mkdir($dir, 0775, true);
    }
    @file_put_contents($dir . "/" . $fileName, $line . PHP_EOL, FILE_APPEND | LOCK_EX);
}

// $source: which part of the system found the error, like "DMZ" or "Database"
// $level:  "error" or "warning"
function logError($source, $message, $level = "error")
{
    try
    {
        $s = logSettings();
        $entry = array(
            "time"    => gmdate("Y-m-d\TH:i:s\Z"),
            "env"     => $s ? $s['ENVIRONMENT'] : "unset",
            "host"    => gethostname(),
            "source"  => (string)$source,
            "level"   => (string)$level,
            "message" => substr((string)$message, 0, 2000)
        );

        writeLogFile(localLogName(), formatLogLine($entry)); // 1. always keep a local copy

        if (!$s || !class_exists("AMQPConnection"))
        {
            return false;
        }

        // 2. send it to every VM in this environment
        $conn = new AMQPConnection(array(
            "host"            => $s['BROKER_HOST'],
            "port"            => $s['BROKER_PORT'] ?? 5672,
            "login"           => $s['USER'],
            "password"        => $s['PASSWORD'],
            "vhost"           => $s['VHOST'],
            "connect_timeout" => 2,  // a broker outage must not freeze the program that is logging
            "read_timeout"    => 2,
            "write_timeout"   => 2
        ));
        $conn->connect();
        $channel = new AMQPChannel($conn);
        $exchange = new AMQPExchange($channel);
        $exchange->setName($s['EXCHANGE']);
        $exchange->setType(AMQP_EX_TYPE_FANOUT);
        $exchange->setFlags(AMQP_DURABLE);
        $exchange->declareExchange();
        $exchange->publish(json_encode($entry), "", AMQP_NOPARAM,
            array("content_type" => "application/json", "delivery_mode" => 2));
        $conn->disconnect();
        return true;
    }
    catch (Throwable $e)
    {
        // the broker is down or the settings are wrong: the local copy is already written
        writeLogFile(localLogName(), gmdate("Y-m-d\TH:i:s\Z") . " [LOGGING] could not send log over the network: " . $e->getMessage());
        return false;
    }
}
?>
