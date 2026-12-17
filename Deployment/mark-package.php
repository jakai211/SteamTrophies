<?php

$roles = [
    'web' => 'Steamweb',
    'backend' => 'Backend',
    'dmz' => 'DMZ',
];

[, $role, $version, $status] = array_pad($argv, 4, '');
$package = $roles[$role] ?? null;

if (
    $argc !== 4 ||
    $package === null ||
    !preg_match('/\A[0-9]{1,10}\.[0-9]{1,10}\.[0-9]{1,10}\z/', $version) ||
    !in_array($status, ['good', 'bad'], true)
) {
    fwrite(STDERR, "Usage: php mark-package.php web|backend|dmz X.Y.Z good|bad\n");
    exit(1);
}

try {
    $config = parse_ini_file(__DIR__ . '/bundleDB.ini', false, INI_SCANNER_RAW);
    if ($config === false) {
        throw new RuntimeException('Cannot read bundleDB.ini.');
    }

    $db = new PDO(
        "mysql:host={$config['host']};dbname={$config['database']};charset=utf8mb4",
        $config['user'],
        $config['password'],
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::MYSQL_ATTR_FOUND_ROWS => true,
        ]
    );

    $update = $db->prepare(
        'UPDATE bundles SET status = ? WHERE vm_name = ? AND version = ?'
    );
    $update->execute([$status, $package, $version]);

    if ($update->rowCount() === 0) {
        throw new RuntimeException("Package $package $version was not found.");
    }

    printf("Marked %s %s as %s.\n", $package, $version, strtoupper($status));
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}