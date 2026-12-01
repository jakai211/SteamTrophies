<?php
chdir(__DIR__);
require_once 'path.inc';
require_once 'get_host_info.inc';
require_once 'rabbitMQLib.inc';

$confirmed = false;
// The shared RabbitMQ library can exit without reporting failure.
register_shutdown_function(function () use (&$confirmed) {
    if (!$confirmed) {
        exit(1);
    }
});

try {
    $action = $argv[1] ?? '';
    $vm = $argv[2] ?? '';
    $request = ['vm' => $vm];
    if ($action === 'upload' && $argc === 6) {
        [,,,$patch,$archive,$uploadId] = $argv;
        if (!is_file($archive) || filesize($archive) > 8 * 1024 * 1024) {
            throw new RuntimeException('Archive missing or larger than 8 MiB.');
        }
        $bytes = file_get_contents($archive);
        if ($bytes === false) {
            throw new RuntimeException('Cannot read archive.');
        }
        $request += [
            'type' => 'upload_bundle', 'patch' => $patch, 'uploadId' => $uploadId,
            'sha256' => hash('sha256', $bytes), 'archive' => base64_encode($bytes)
        ];
    } elseif ($action === 'download' && $argc === 5) {
        $request += ['type' => 'get_bundle', 'version' => $argv[3]];
    } else {
        throw new RuntimeException('Run through bundle.sh or deploy.sh.');
    }

    $client = new rabbitMQClient('deployRabbitMQ.ini', 'testServer');
    $response = $client->send_request($request);
    if (!is_array($response) || ($response['success'] ?? false) !== true) {
        throw new RuntimeException(is_array($response)
            ? ($response['message'] ?? 'Deployment request failed.')
            : 'Invalid Deployment response.');
    }

    if ($action === 'download') {
        if (($response['vm'] ?? null) !== $vm || ($response['version'] ?? null) !== $argv[3]) {
            throw new RuntimeException('Deployment returned the wrong bundle.');
        }
        $bytes = base64_decode($response['archive'] ?? '', true);
        if ($bytes === false || $bytes === '' ||
            hash('sha256', $bytes) !== ($response['sha256'] ?? '') ||
            file_put_contents($argv[4], $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Cannot verify or save the downloaded archive.');
        }
    }
    echo $response['vm'] . ' ' . $response['version'] . PHP_EOL;
    $confirmed = true;
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
