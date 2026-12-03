<?php
chdir(__DIR__);
const MAX_BUNDLE_BYTES = 8 * 1024 * 1024;

function deploymentDb()
{
    $config = parse_ini_file('bundleDB.ini', false, INI_SCANNER_RAW);
    if ($config === false) {
        throw new RuntimeException('Cannot read bundleDB.ini.');
    }
    return new PDO(
        'mysql:host=' . $config['host'] . ';dbname=' . $config['database'] . ';charset=utf8mb4',
        $config['user'],
        $config['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
}

function storeBundle($db, $vm, $request)
{
    $patch = $request['patch'] ?? '';
    $uploadId = $request['uploadId'] ?? '';
    if (!in_array($patch, ['major', 'minor', 'patch'], true) ||
        !preg_match('/^[a-f0-9]{32}$/D', $uploadId)) {
        throw new InvalidArgumentException('Invalid upload information.');
    }
    $encoded = $request['archive'] ?? '';
    if (strlen($encoded) > 4 * ceil(MAX_BUNDLE_BYTES / 3)) {
        throw new InvalidArgumentException('Bundle exceeds 8 MiB.');
    }
    $bytes = base64_decode($encoded, true);
    $sha = $request['sha256'] ?? '';
    if ($bytes === false || $bytes === '' || strlen($bytes) > MAX_BUNDLE_BYTES ||
        hash('sha256', $bytes) !== $sha) {
        throw new InvalidArgumentException('Bundle size or checksum is invalid.');
    }

    $dir = __DIR__ . '/Releases';
    if (!is_dir($dir) && !mkdir($dir, 0700) && !is_dir($dir)) {
        throw new RuntimeException('Cannot create Releases.');
    }
    $lock = fopen($dir . '/.upload.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        throw new RuntimeException('Cannot lock Releases.');
    }

    try {
        $query = $db->prepare('SELECT * FROM bundles WHERE upload_id = ?');
        $query->execute([$uploadId]);
        $existing = $query->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            if ($existing['vm_name'] !== $vm || $existing['patch_type'] !== $patch ||
                $existing['sha256'] !== $sha ||
                !is_file($existing['archive_path']) ||
                hash_file('sha256', $existing['archive_path']) !== $sha) {
                throw new InvalidArgumentException('Upload ID already exists with different or missing data.');
            }
            return ['version' => $existing['version']];
        }

        $query = $db->prepare('SELECT major_version, minor_version, patch_version FROM bundles
            WHERE vm_name = ? ORDER BY major_version DESC, minor_version DESC, patch_version DESC LIMIT 1');
        $query->execute([$vm]);
        [$major, $minor, $point] = $query->fetch(PDO::FETCH_NUM) ?: [0, 0, 0];
        if ($patch === 'major') {
            ++$major;
            $minor = $point = 0;
        } elseif ($patch === 'minor') {
            ++$minor;
            $point = 0;
        } else {
            ++$point;
        }
        $version = "$major.$minor.$point";
        $path = "$dir/$vm-$version.tar.gz";
        $temp = tempnam($dir, '.bundle-');
        if ($temp === false) {
            throw new RuntimeException('Cannot create temporary archive.');
        }
        try {
            if (file_put_contents($temp, $bytes) !== strlen($bytes) || !rename($temp, $path)) {
                throw new RuntimeException('Cannot save bundle.');
            }
        } finally {
            if (is_file($temp)) {
                unlink($temp);
            }
        }

        $query = $db->prepare('INSERT INTO bundles
            (upload_id, vm_name, version, major_version, minor_version, patch_version,
             patch_type, uploaded_at, sha256, archive_path)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $query->execute([$uploadId, $vm, $version, $major, $minor, $point, $patch, time(), $sha, $path]);
        return ['version' => $version];
    } finally {
        fclose($lock);
    }
}

function deploymentRequest($request)
{
    try {
        $vm = $request['vm'] ?? '';
        if (!in_array($vm, ['Steamweb', 'Backend', 'DMZ'], true)) {
            throw new InvalidArgumentException('Invalid VM role.');
        }
        $db = deploymentDb();
        switch ($request['type'] ?? '') {
            case 'upload_bundle':
                $response = storeBundle($db, $vm, $request);
                break;
            case 'get_bundle':
                $version = $request['version'] ?? '';
                $query = $db->prepare('SELECT * FROM bundles WHERE vm_name = ? AND version = ?');
                $query->execute([$vm, $version]);
                $row = $query->fetch(PDO::FETCH_ASSOC);
                if (!$row) {
                    throw new InvalidArgumentException('Bundle version not found.');
                }
                $bytes = is_file($row['archive_path']) ? file_get_contents($row['archive_path']) : false;
                if ($bytes === false || hash('sha256', $bytes) !== $row['sha256']) {
                    throw new RuntimeException('Saved bundle is missing or damaged.');
                }
                $response = ['version' => $row['version'], 'sha256' => $row['sha256'],
                    'archive' => base64_encode($bytes), 'status' => $row['status']];
                break;
            default:
                throw new InvalidArgumentException('Unknown deployment request.');
        }
        return ['success' => true, 'vm' => $vm] + $response;
    } catch (InvalidArgumentException $error) {
        return ['success' => false, 'message' => $error->getMessage()];
    } catch (Throwable $error) {
        error_log($error->getMessage());
        return ['success' => false, 'message' => 'Deployment error. Check the processor log.'];
    }
}

require_once __DIR__ . '/command.php';

$config = rpcConfig(__DIR__ . '/deployRabbitMQ.ini', 'transferProcessor');
rpcServe($config, $config['QUEUE'], static function ($route) {
    if (!preg_match('/\Atransfer\.(prod|qa|release)\.(web|backend|dmz)\.(upload|download)\z/', $route, $parts)
        || ($parts[3] === 'upload' && $parts[1] !== 'prod')) {
        return null;
    }
    return "transfer.$parts[1].$parts[2]";
}, static function ($request, $route) {
    [, , $role, $action] = explode('.', $route);
    $type = $action === 'upload' ? 'upload_bundle' : 'get_bundle';
    if (($request['type'] ?? null) !== $type || ($request['vm'] ?? null) !== rpcRole($role)) {
        return ['success' => false, 'message' => 'Transfer does not match its route.'];
    }
    if ($action === 'download' && !rpcVersion($request['version'] ?? null)) {
        return ['success' => false, 'message' => 'Invalid requested version.'];
    }
    return deploymentRequest($request);
});
