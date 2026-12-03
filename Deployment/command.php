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

if (realpath($argv[0] ?? '') !== __FILE__) {
    return;
}

try {
    [$script, $operation, $environment, $role, $argument] = array_pad($argv, 5, '');
    $id = $argv[5] ?? bin2hex(random_bytes(16));
    $validOperation = $operation === 'bundle'
        ? $environment === 'prod' && in_array($argument, ['major', 'minor', 'patch'], true)
        : $operation === 'deploy' && rpcVersion($argument);
    if (($argc !== 5 && $argc !== 6) || !$validOperation || !rpcTarget($environment, $role) || !rpcId($id)) {
        throw new InvalidArgumentException(
            'Usage: ./bundle.sh prod web|backend|dmz major|minor|patch [request-id]' . PHP_EOL .
            '       ./deploy.sh prod|qa|release web|backend|dmz X.Y.Z [request-id]'
        );
    }
    $scope = "command.$environment.$role";
    $request = compact('id', 'operation', 'environment', 'role', 'argument');
    fwrite(STDERR, "Request ID: $id. Retry with the same arguments and this ID.\n");
    $result = rpcRequest(rpcConfig(__DIR__ . '/deployRabbitMQ.ini', 'commandClient'), $scope, $scope, $request, 600);
    if (($result['request'] ?? null) !== $request) {
        throw new RuntimeException('Result does not match the submitted request.');
    }
    if (!$result['success']) {
        throw new RuntimeException($result['message']);
    }
    $version = $result['version'] ?? null;
    if (!rpcVersion($version) || ($operation === 'deploy' && $version !== $argument)) {
        throw new RuntimeException('Result contains an invalid version.');
    }
    $verb = $operation === 'bundle' ? 'Published' : 'Installed';
    printf("%s %s %s (%s).\n", $verb, rpcRole($role), $version, $environment);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
