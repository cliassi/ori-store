<?php
ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');
error_reporting(E_ALL);
session_start();

$__pushLoginLog =  'push_login.log';
try {
    $logGet = $_GET;
    $logPost = $_POST;
    foreach (['uuid', 'device_id'] as $sensitiveKey) {
        if (isset($logGet[$sensitiveKey])) {
            $logGet[$sensitiveKey] = '[REDACTED]';
        }
        if (isset($logPost[$sensitiveKey])) {
            $logPost[$sensitiveKey] = '[REDACTED]';
        }
    }
    $logEntry = [
        'time' => date('Y-m-d H:i:s'),
        'ip' => isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '',
        'ua' => isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '',
        'get' => $logGet,
        'post' => $logPost,
    ];
    @file_put_contents($__pushLoginLog, json_encode($logEntry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND);
} catch (Throwable $e) {
    // ignore logging failures
}

date_default_timezone_set('Asia/Kuala_Lumpur');
require_once ('env.php');
require_once ('config.php');
require_once ('functions.php');
require_once ('f.inc.php');
$get = array();
foreach ($_GET as $key => $value) {
    $get[$key] = $value;
}
unset($_GET);
$get = (object) $get;
$post = array();
foreach ($_POST as $key => $value) {
    $post[$key] = $value;
}
unset($_POST);
$post = (object) $post;

$respond = function ($statusCode, array $body) {
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};

$type = isset($post->type) && is_scalar($post->type)
    ? trim((string) $post->type)
    : '';
$id = filter_var(
    isset($post->id) && is_scalar($post->id) ? $post->id : null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);
$uuid = isset($post->uuid) && is_scalar($post->uuid)
    ? trim((string) $post->uuid)
    : '';

if (
    !in_array($type, ['a', 'c'], true)
    || $id === false
    || $uuid === ''
    || strlen($uuid) > 64
) {
    $respond(400, [
        'ok' => false,
        'error' => 'User type, id, and valid UUID are required.',
    ]);
}
if (!isset($c) || !is_object($c) || !method_exists($c, 'prepare')) {
    $respond(500, ['ok' => false, 'error' => 'Database unavailable.']);
}

$id = (int) $id;
$ipValue = isset($post->last_ip) && is_scalar($post->last_ip)
    ? trim((string) $post->last_ip)
    : '';
$lastIp = $ipValue !== '' && filter_var($ipValue, FILTER_VALIDATE_IP)
    ? $ipValue
    : null;
$deviceValue = isset($post->last_device) && is_scalar($post->last_device)
    ? trim((string) $post->last_device)
    : '';
$lastDevice = $deviceValue !== '' ? substr($deviceValue, 0, 255) : null;

try {
    $statement = $c->prepare(
        'INSERT INTO push_client '
        . '(`type`, id, uuid, last_ip, last_device) '
        . 'VALUES (?, ?, ?, ?, ?) '
        . 'ON DUPLICATE KEY UPDATE '
        . '`type` = VALUES(`type`), id = VALUES(id), uuid = VALUES(uuid), '
        . 'last_ip = COALESCE(VALUES(last_ip), last_ip), '
        . 'last_device = COALESCE(VALUES(last_device), last_device)'
    );
    if (!$statement) {
        throw new RuntimeException('Could not prepare push registration: ' . $c->error);
    }
    if (!$statement->bind_param(
        'sisss',
        $type,
        $id,
        $uuid,
        $lastIp,
        $lastDevice
    )) {
        throw new RuntimeException('Could not bind push registration values.');
    }
    if (!$statement->execute()) {
        throw new RuntimeException('Could not save push registration: ' . $statement->error);
    }
    $statement->close();

    setcookie('push_device_uuid_' . $type, $uuid, [
        'expires' => time() + 31536000,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    $respond(200, ['ok' => true]);
} catch (Throwable $error) {
    error_log('Push subscription registration failed: ' . $error->getMessage());
    $respond(500, ['ok' => false, 'error' => 'Push subscription registration failed.']);
}