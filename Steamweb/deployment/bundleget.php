<?php

chdir(__DIR__);
require_once __DIR__ . '/path.inc';
require_once __DIR__ . '/get_host_info.inc';
require_once __DIR__ . '/rabbitMQLib.inc';

function rpcConfig(string $file, string $section): array
{
    $ini = parse_ini_file($file, true, INI_SCANNER_RAW);
    if ($ini === false) {
        throw new RuntimeException("Cannot read $file.");
    }
    $account = $ini[$section] ?? [];
    if (empty($account['USER']) || empty($account['PASSWORD'])) {
        throw new RuntimeException("Set the dedicated [$section] account in $file.");
    }
    $commandDefaults = strpos($section, 'command') === 0
        ? ['VHOST' => 'deployment-commands', 'EXCHANGE' => 'deployment.commands'] : [];
    $config = $account + $commandDefaults + (getHostInfo([$file])['testServer'] ?? []);
    foreach (['BROKER_HOST', 'BROKER_PORT', 'USER', 'PASSWORD', 'VHOST', 'EXCHANGE'] as $key) {
        if (empty($config[$key])) {
            throw new RuntimeException("Missing $key in [$section] of $file.");
        }
    }
    return $config;
}

function rpcOpen(array $config): array
{
    $connection = new AMQPConnection([
        'host' => $config['BROKER_HOST'],
        'port' => (int) $config['BROKER_PORT'],
        'login' => $config['USER'],
        'password' => $config['PASSWORD'],
        'vhost' => $config['VHOST'],
        'connect_timeout' => 5,
        'rpc_timeout' => 5,
    ]);
    $connection->connect();
    $channel = new AMQPChannel($connection);
    $exchange = new AMQPExchange($channel);
    $exchange->setName($config['EXCHANGE']);
    return [$connection, $channel, $exchange];
}

function rpcToken($value, string $pattern): bool
{
    return is_string($value) && preg_match($pattern, $value) === 1;
}

function rpcVersion($value): bool
{
    return rpcToken($value, '/\A[0-9]{1,10}\.[0-9]{1,10}\.[0-9]{1,10}\z/');
}

function rpcId($value): bool
{
    return rpcToken($value, '/\A[a-f0-9]{32}\z/');
}

function rpcTarget($environment, $role): bool
{
    return in_array($environment, ['prod', 'qa', 'release'], true)
        && in_array($role, ['web', 'backend', 'dmz'], true);
}

function rpcRole(string $role): string
{
    return ['web' => 'Steamweb', 'backend' => 'Backend', 'dmz' => 'DMZ'][$role];
}

function rpcRequest(array $config, string $route, string $scope, array $request, int $seconds): array
{
    [$connection, $channel, $exchange] = rpcOpen($config);
    try {
        $id = bin2hex(random_bytes(16));
        $reply = "reply.$scope.$id";
        $queue = new AMQPQueue($channel);
        $queue->setName($reply);
        $queue->setFlags(AMQP_EXCLUSIVE | AMQP_AUTODELETE);
        $queue->declareQueue();
        $queue->bind($exchange->getName(), $reply);
        $exchange->publish(json_encode($request, JSON_THROW_ON_ERROR), $route, AMQP_NOPARAM, [
            'content_type' => 'application/json',
            'correlation_id' => $id,
            'reply_to' => $reply,
            'delivery_mode' => 2,
            'expiration' => (string) ($seconds * 1000),
        ]);
        $deadline = hrtime(true) + $seconds * 1000000000;
        do {
            $message = $queue->get();
            if ($message) {
                $queue->ack($message->getDeliveryTag());
                if ($message->getCorrelationId() === $id && $message->getRoutingKey() === $reply) {
                    $result = json_decode($message->getBody(), true, 16, JSON_THROW_ON_ERROR);
                    if (is_array($result) && is_bool($result['success'] ?? null)
                        && ($result['success'] || is_string($result['message'] ?? null))) {
                        return $result;
                    }
                    throw new RuntimeException('Malformed RabbitMQ result.');
                }
            }
            usleep(200000);
        } while (hrtime(true) < $deadline);
        throw new RuntimeException("No result received for $route before the deadline.");
    } finally {
        $connection->disconnect();
    }
}

function rpcServe(array $config, string $name, callable $identify, callable $handle): void
{
    [$connection, $channel, $exchange] = rpcOpen($config);
    $queue = new AMQPQueue($channel);
    $queue->setName($name);
    while (true) {
        $message = $queue->get();
        if (!$message) {
            usleep(200000);
            continue;
        }
        $tag = $message->getDeliveryTag();
        $id = $message->getCorrelationId();
        $scope = $identify($message->getRoutingKey());
        if (!$scope || !rpcId($id) || $message->getReplyTo() !== "reply.$scope.$id") {
            $queue->reject($tag);
            continue;
        }
        $body = $message->getBody();
        $limit = strpos($scope, 'command.') === 0 ? 2048 : 12 * 1024 * 1024;
        if (strlen($body) > $limit) {
            $queue->reject($tag);
            continue;
        }
        $request = json_decode($body, true, 16);
        $result = $handle(is_array($request) ? $request : [], $message->getRoutingKey());
        $exchange->publish(json_encode($result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
            $message->getReplyTo(), AMQP_NOPARAM, [
                'content_type' => 'application/json',
                'correlation_id' => $id,
            ]);
        $queue->ack($tag);
    }
}

const BUNDLE_LIMIT = 8 * 1024 * 1024;

function runTool(array $arguments, ?string $output = null): void
{
    $process = proc_open(
        array_merge(['/usr/bin/timeout', '--kill-after=10s', '120s'], $arguments),
        [0 => ['file', '/dev/null', 'r'], 1 => $output === null ? STDERR : ['file', $output, 'w'], 2 => STDERR],
        $pipes,
        null,
        ['PATH' => '/usr/bin:/bin', 'LC_ALL' => 'C']
    );
    if (!is_resource($process) || proc_close($process) !== 0) {
        throw new RuntimeException(basename($arguments[0]) . ' failed. See the deployment service log.');
    }
}

function saveState(string $path, string $data): void
{
    $temp = tempnam(dirname($path), '.write-');
    if ($temp === false) {
        throw new RuntimeException('Cannot create state file.');
    }
    try {
        if (file_put_contents($temp, $data) !== strlen($data) || !rename($temp, $path)) {
            throw new RuntimeException('Cannot save deployment state.');
        }
    } finally {
        if (is_file($temp)) {
            unlink($temp);
        }
    }
}

function readRecord(string $path): array
{
    return json_decode(file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
}

function saveRecord(string $path, array $record): void
{
    saveState($path, json_encode($record, JSON_THROW_ON_ERROR));
}

function transfer(array $context, string $action, array $request): array
{
    $scope = 'transfer.' . $context['environment'] . '.' . $context['role'];
    $result = rpcRequest(
        rpcConfig(__DIR__ . '/deployRabbitMQ.ini', 'transferClient'),
        "$scope.$action", $scope, ['vm' => $context['vm']] + $request, 120
    );
    if (!$result['success']) {
        throw new RuntimeException($result['message']);
    }
    if (($result['vm'] ?? null) !== $context['vm'] || !rpcVersion($result['version'] ?? null)) {
        throw new RuntimeException('Invalid transfer result.');
    }
    return $result;
}

function uploadBundle(array $context, string $patch, string $archive, string $id): string
{
    if ($context['environment'] !== 'prod') {
        throw new RuntimeException('Only prod can upload.');
    }
    $bytes = file_get_contents($archive, false, null, 0, BUNDLE_LIMIT + 1);
    if ($bytes === false || $bytes === '' || strlen($bytes) > BUNDLE_LIMIT) {
        throw new RuntimeException('Archive is unreadable, empty, or exceeds 8 MiB.');
    }
    return transfer($context, 'upload', [
        'type' => 'upload_bundle', 'patch' => $patch, 'uploadId' => $id,
        'sha256' => hash('sha256', $bytes), 'archive' => base64_encode($bytes),
    ])['version'];
}

function downloadBundle(array $context, string $version, string $path): void
{
    $result = transfer($context, 'download', ['type' => 'get_bundle', 'version' => $version]);
    $encoded = $result['archive'] ?? null;
    $bytes = is_string($encoded) && strlen($encoded) <= 4 * ceil(BUNDLE_LIMIT / 3)
        ? base64_decode($encoded, true) : false;
    if ($result['version'] !== $version || $bytes === false || $bytes === ''
        || strlen($bytes) > BUNDLE_LIMIT || hash('sha256', $bytes) !== ($result['sha256'] ?? null)) {
        throw new RuntimeException('Bundle version, size, or checksum is invalid.');
    }
    saveState($path, $bytes);
}

function syncApp(string $from, string $to, bool $replace): void
{
    $args = ['/usr/bin/rsync', '-a', '--no-owner', '--no-group', '--exclude-from=' . __DIR__ . '/bundle-excludes.txt'];
    if ($replace) {
        $args[] = '--delete';
    }
    runTool(array_merge($args, ['--', "$from/", "$to/"]));
}

function restartServices(array $services): void
{
    foreach ($services as $unit) {
        runTool(['/usr/bin/sudo', '-n', '/usr/bin/systemctl', 'restart', $unit]);
    }
}

function cleanStage(string $stage): void
{
    try {
        runTool(['/usr/bin/rm', '-rf', '--', $stage]);
    } catch (Throwable $error) {
        error_log("Could not remove staging directory $stage: " . $error->getMessage());
    }
}

function recoverInstall(array $context): void
{
    $state = $context['state'];
    $journal = "$state/install.json";
    if (!is_file($journal)) {
        return;
    }
    $record = readRecord($journal);
    $id = $record['id'] ?? null;
    if (!rpcId($id)) {
        throw new RuntimeException('Invalid deployment recovery journal.');
    }
    $stage = "$state/stage-$id";
    if (!is_file("$state/$id.result.json")) {
        if ($record['app'] !== $context['app'] || !is_dir("$stage/backup")) {
            throw new RuntimeException("Cannot recover interrupted installation. Backup expected at $stage/backup.");
        }
        try {
            syncApp("$stage/backup", $context['app'], true);
            restartServices($context['services']);
            $marker = "$state/.deployed-version";
            if ($record['previous'] !== null) {
                saveState($marker, $record['previous']);
            } elseif (is_file($marker) && !unlink($marker)) {
                throw new RuntimeException('Cannot restore version marker.');
            }
        } catch (Throwable $error) {
            throw new RuntimeException("Restore failed. Backup retained at $stage/backup.", 0, $error);
        }
    }
    if (!unlink($journal)) {
        throw new RuntimeException('Cannot clear deployment recovery journal.');
    }
    cleanStage($stage);
}

function installBundle(array $context, array $request, string $receipt): string
{
    $state = $context['state'];
    $app = $context['app'];
    $version = $request['argument'];
    $id = $request['id'];
    $stage = "$state/stage-$id";
    if (is_dir($stage)) {
        cleanStage($stage);
    }
    if (!mkdir($stage, 0700)) {
        throw new RuntimeException('Cannot create staging directory.');
    }
    $journal = "$state/install.json";
    try {
        if (!mkdir("$stage/app", 0700) || !mkdir("$stage/backup", 0700)) {
            throw new RuntimeException('Cannot create installation staging directories.');
        }
        $archive = "$stage/bundle.tar.gz";
        downloadBundle($context, $version, $archive);
        runTool(['/usr/bin/tar', '--numeric-owner', '-tzvf', $archive], "$stage/list");
        $list = fopen("$stage/list", 'r');
        if ($list === false) {
            throw new RuntimeException('Cannot open archive listing.');
        }
        try {
            while (($line = fgets($list)) !== false) {
                if (!in_array($line[0], ['-', 'd'], true)) {
                    throw new RuntimeException('Bundle contains an unsupported file type.');
                }
            }
        } finally {
            fclose($list);
        }
        $mask = umask(0022);
        try {
            runTool(['/usr/bin/tar', '-xzf', $archive, '--no-same-owner', '--no-same-permissions',
                '--delay-directory-restore', '-C', "$stage/app"]);
        } finally {
            umask($mask);
        }
        // Older DMZ releases included the former entry point at the app root.
        if ($context['role'] === 'dmz' && is_file("$stage/app/deploy.sh") && !unlink("$stage/app/deploy.sh")) {
            throw new RuntimeException('Cannot remove obsolete local deploy entry point from staging.');
        }
        runTool(['/usr/bin/chmod', "--reference=$app", "$stage/app"]);
        syncApp($app, "$stage/backup", false);
        $marker = "$state/.deployed-version";
        $previous = is_file($marker) ? file_get_contents($marker) : null;
        if ($previous === false) {
            throw new RuntimeException('Cannot read deployed version marker.');
        }
        saveRecord($journal, compact('id', 'app', 'previous'));

        syncApp("$stage/app", $app, true);
        restartServices($context['services']);
        saveState($marker, "$version\n");
        saveRecord($receipt, compact('request', 'version'));
        return $version;
    } finally {
        if (is_file($journal)) {
            recoverInstall($context);
        } else {
            cleanStage($stage);
        }
    }
}

function executeCommand(array $context, array $request): string
{
    $operation = $request['operation'] ?? null;
    $arg = $request['argument'] ?? null;
    $id = $request['id'] ?? null;
    $env = $context['environment'];
    $role = $context['role'];
    if (count($request) !== 5 || !rpcId($id) || ($request['environment'] ?? null) !== $env
        || ($request['role'] ?? null) !== $role
        || !(($operation === 'bundle' && $env === 'prod' && in_array($arg, ['major', 'minor', 'patch'], true))
            || ($operation === 'deploy' && rpcVersion($arg)))) {
        throw new InvalidArgumentException('Invalid command for this target.');
    }

    $state = $context['state'];
    $lock = fopen("$state/.deploy.lock", 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('Cannot acquire the deployment lock.');
    }
    try {
        recoverInstall($context);
        $identity = "$state/$id.request.json";
        $receipt = "$state/$id.result.json";
        $archive = "$state/$id.tar.gz";
        if (is_file($identity)) {
            if (readRecord($identity) !== $request) {
                throw new InvalidArgumentException('Request ID already used with different arguments.');
            }
        } else {
            saveRecord($identity, $request);
        }
        if (is_file($receipt)) {
            return readRecord($receipt)['version'];
        }
        if ($operation === 'deploy') {
            return installBundle($context, $request, $receipt);
        }
        if (!is_file($archive)) {
            try {
                runTool(['/usr/bin/tar', '--exclude-from=' . __DIR__ . '/bundle-excludes.txt',
                    '-czf', "$archive.tmp", '-C', $context['app'], '.']);
                if (!rename("$archive.tmp", $archive)) {
                    throw new RuntimeException('Cannot finalize archive.');
                }
            } finally {
                if (is_file("$archive.tmp")) {
                    unlink("$archive.tmp");
                }
            }
        }
        $version = uploadBundle($context, $arg, $archive, $id);
        saveRecord($receipt, compact('request', 'version'));
        if (!unlink($archive)) {
            error_log("Could not remove confirmed archive $archive");
        }
        return $version;
    } finally {
        fclose($lock);
    }
}

function targetContext(): array
{
    $settings = parse_ini_file(__DIR__ . '/deploy-settings.ini', false, INI_SCANNER_RAW);
    $environment = $settings['environment'] ?? '';
    $vm = $settings['role'] ?? '';
    $role = array_search($vm, ['web' => 'Steamweb', 'backend' => 'Backend', 'dmz' => 'DMZ'], true);
    $app = realpath($settings['app_dir'] ?? '/');
    $state = realpath(getenv('STATE_DIRECTORY') ?: '/var/lib/steamtrophies-deployment');
    if (!rpcTarget($environment, $role) || !$app || !$state || $app === '/' || $state === '/'
        || !is_dir($app) || !is_dir($state) || !is_writable($state)
        || strpos(__DIR__ . '/', "$app/") === 0 || strpos("$app/", __DIR__ . '/') === 0
        || strpos("$state/", "$app/") === 0 || strpos("$app/", "$state/") === 0
        || !is_readable(__DIR__ . '/bundle-excludes.txt')) {
        throw new RuntimeException('Configure a valid target, a dedicated app directory, and a separate writable state directory.');
    }
    $services = preg_split('/\s+/', trim($settings['services'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
    foreach ($services as $service) {
        if (!rpcToken($service, '/\A[a-zA-Z0-9][a-zA-Z0-9_.@-]*\.service\z/') || $service === 'deployment-agent.service') {
            throw new RuntimeException('Invalid restart service in deploy-settings.ini.');
        }
    }
    return compact('environment', 'vm', 'role', 'app', 'state', 'services');
}

function runTarget(array $argv): void
{
    umask(0077);
    $context = targetContext();
    $scope = 'command.' . $context['environment'] . '.' . $context['role'];
    if (count($argv) === 2 && $argv[1] === 'listen') {
        rpcServe(rpcConfig(__DIR__ . '/deployRabbitMQ.ini', 'commandAgent'), $scope,
            static function ($route) use ($scope) {
                return $route === $scope ? $scope : null;
            },
            static function ($request) use ($context) {
                try {
                    $version = executeCommand($context, $request);
                    return ['success' => true, 'request' => $request, 'version' => $version];
                } catch (Throwable $error) {
                    error_log($error->getMessage());
                    return ['success' => false, 'request' => $request, 'message' => $error->getMessage()];
                }
            }
        );
    } elseif (count($argv) === 6 && $argv[1] === 'upload' && $argv[2] === $context['vm']
        && in_array($argv[3], ['major', 'minor', 'patch'], true) && rpcId($argv[5])) {
        echo $context['vm'] . ' ' . uploadBundle($context, $argv[3], $argv[4], $argv[5]) . PHP_EOL;
    } elseif (count($argv) === 5 && $argv[1] === 'download' && $argv[2] === $context['vm'] && rpcVersion($argv[3])) {
        downloadBundle($context, $argv[3], $argv[4]);
        echo $context['vm'] . ' ' . $argv[3] . PHP_EOL;
    } else {
        throw new InvalidArgumentException('Use listen, upload ROLE PATCH ARCHIVE ID, or download ROLE VERSION FILE.');
    }
}

if (PHP_SAPI === 'cli' && realpath($argv[0]) === __FILE__) {
    try {
        runTarget($argv);
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . PHP_EOL);
        exit(1);
    }
}
