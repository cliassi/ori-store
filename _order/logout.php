<?php
$__logoutSanitize = function ($value) use (&$__logoutSanitize) {
    if (is_object($value)) {
        $value = (array) $value;
    }
    if (!is_array($value)) {
        return is_scalar($value) || $value === null ? $value : '[UNSUPPORTED]';
    }

    $safe = [];
    foreach ($value as $key => $item) {
        if (is_string($key) && preg_match('/uuid|device_id|last_device|token|authorization|password|pin|secret|cookie/i', $key)) {
            $safe[$key] = '[REDACTED]';
        } else {
            $safe[$key] = $__logoutSanitize($item);
        }
    }
    return $safe;
};
$__logoutLog = [
    'time' => date('Y-m-d H:i:s'),
    'ip' => isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '',
    'ua' => isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '',
    'method' => isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : '',
    'get' => $__logoutSanitize(isset($_GET) ? $_GET : []),
    'post' => $__logoutSanitize(isset($_POST) ? $_POST : []),
    'input' => $__logoutSanitize(isset($input) ? $input : null),
];
@file_put_contents(
    __DIR__ . '/logout.log',
    json_encode($__logoutLog, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n",
    FILE_APPEND
);

require_once __DIR__ . '/env.php';
require_once __DIR__ . '/config.php';

$request = [];
foreach ([isset($_GET) ? $_GET : [], isset($_POST) ? $_POST : []] as $source) {
    if (is_array($source)) {
        $request = array_merge($request, $source);
    }
}
foreach (['get', 'input', 'post'] as $sourceName) {
    if (isset($$sourceName) && is_object($$sourceName)) {
        $request = array_merge($request, (array) $$sourceName);
    } elseif (isset($$sourceName) && is_array($$sourceName)) {
        $request = array_merge($request, $$sourceName);
    }
}

$userId = filter_var(
    isset($request['id']) ? $request['id'] : (isset($request['user_id']) ? $request['user_id'] : (isset($request['uid']) ? $request['uid'] : null)),
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);
$userType = isset($request['type']) && is_scalar($request['type'])
    ? trim((string) $request['type'])
    : (isset($request['user_type']) && is_scalar($request['user_type'])
        ? trim((string) $request['user_type'])
        : (isset($_COOKIE['push_device_type']) ? trim((string) $_COOKIE['push_device_type']) : ''));
$deviceUuid = isset($request['uuid']) && is_scalar($request['uuid'])
    ? trim((string) $request['uuid'])
    : (isset($request['device_id']) && is_scalar($request['device_id']) ? trim((string) $request['device_id']) : '');
$explicitPushUuid = isset($request['uuid']) && is_scalar($request['uuid'])
    ? trim((string) $request['uuid'])
    : '';
$lastDevice = isset($request['last_device']) && is_scalar($request['last_device'])
    ? trim((string) $request['last_device'])
    : '';
if (
    $explicitPushUuid === ''
    && in_array($userType, ['a', 'c'], true)
    && isset($_COOKIE['push_device_uuid_' . $userType])
) {
    $explicitPushUuid = trim((string) $_COOKIE['push_device_uuid_' . $userType]);
}
if (
    $explicitPushUuid === ''
    && isset($_COOKIE['push_device_uuid'], $_COOKIE['push_device_type'])
    && (string) $_COOKIE['push_device_type'] === $userType
) {
    $explicitPushUuid = trim((string) $_COOKIE['push_device_uuid']);
}
if (
    $deviceUuid === ''
    && in_array($userType, ['a', 'c'], true)
    && isset($_COOKIE['push_device_uuid_' . $userType])
) {
    $deviceUuid = trim((string) $_COOKIE['push_device_uuid_' . $userType]);
}
if (
    $deviceUuid === ''
    && isset($_COOKIE['push_device_uuid'], $_COOKIE['push_device_type'])
    && (string) $_COOKIE['push_device_type'] === $userType
) {
    $deviceUuid = trim((string) $_COOKIE['push_device_uuid']);
}

$respond = function ($statusCode, array $body) {
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};

if ($userId === false || !in_array($userType, ['a', 'c'], true)) {
    $respond(400, ['ok' => false, 'error' => 'User type and id are required.']);
}
if (strlen($deviceUuid) > 64) {
    $respond(400, ['ok' => false, 'error' => 'Device UUID is invalid.']);
}
if ($userType === 'a' && ($lastDevice === '' || strlen($lastDevice) > 128)) {
    $respond(400, ['ok' => false, 'error' => 'Admin device ID is required.']);
}

if (!isset($c) || !is_object($c) || !method_exists($c, 'prepare')) {
    $respond(500, ['ok' => false, 'error' => 'Database unavailable.']);
}

try {
    if ($userType === 'a') {
        $authorization = isset($_SERVER['HTTP_AUTHORIZATION'])
            ? $_SERVER['HTTP_AUTHORIZATION']
            : (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])
                ? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
                : '');
        if (function_exists('getallheaders')) {
            foreach (getallheaders() as $name => $value) {
                if (strcasecmp($name, 'Authorization') === 0) {
                    $authorization = $value;
                    break;
                }
            }
        }
        if (
            !is_string($authorization)
            || !preg_match('/^Bearer\s+([a-f0-9]{64})$/i', trim($authorization), $matches)
        ) {
            $respond(401, ['ok' => false, 'error' => 'Admin bearer token required.']);
        }
        $adminSessionToken = $matches[1];
        $statement = $c->prepare(
            'SELECT user_id, principal_type FROM sys_token WHERE token = ? LIMIT 1'
        );
        if (!$statement) {
            throw new RuntimeException('Could not prepare admin token check: ' . $c->error);
        }
        $statement->bind_param('s', $adminSessionToken);
        if (!$statement->execute()) {
            throw new RuntimeException('Could not check admin token: ' . $statement->error);
        }
        $result = $statement->get_result();
        $tokenSession = $result ? $result->fetch_assoc() : false;
        $statement->close();
        if (
            !$tokenSession
            || (int) $tokenSession['user_id'] !== (int) $userId
            || $tokenSession['principal_type'] !== 'a'
        ) {
            $respond(403, ['ok' => false, 'error' => 'Admin token mismatch.']);
        }

        if ((int) $userId !== 1) {
            $statement = $c->prepare(
                'SELECT last_device FROM sys_user WHERE id = ? AND last_login IS NOT NULL'
            );
            if (!$statement) {
                throw new RuntimeException('Could not prepare admin session check: ' . $c->error);
            }
            $statement->bind_param('i', $userId);
            if (!$statement->execute()) {
                throw new RuntimeException('Could not check admin session: ' . $statement->error);
            }
            $result = $statement->get_result();
            $activeSession = $result ? $result->fetch_assoc() : false;
            $statement->close();
            if (
                !$activeSession
                || !is_string($activeSession['last_device'])
                || !hash_equals($activeSession['last_device'], $lastDevice)
            ) {
                $respond(403, ['ok' => false, 'error' => 'Admin device session mismatch.']);
            }
        }
    }

    if ($userType !== 'a' || (int) $userId !== 1) {
        $logoutSql = $userType === 'c'
            ? 'UPDATE customer SET logout_time = NOW(), login_time = NULL WHERE id = ?'
            : 'UPDATE sys_user SET last_login = NULL WHERE id = ? AND last_device = ?';
        $statement = $c->prepare($logoutSql);
        if (!$statement) {
            throw new RuntimeException('Could not prepare user logout update: ' . $c->error);
        }
        if ($userType === 'c') {
            $statement->bind_param('i', $userId);
        } else {
            $statement->bind_param('is', $userId, $lastDevice);
        }
        $updated = $statement->execute();
        $affectedRows = $statement->affected_rows;
        if (!$updated) {
            throw new RuntimeException('Could not update user logout time: ' . $statement->error);
        }
        $statement->close();
        if ($userType === 'a' && $affectedRows < 1) {
            $respond(403, ['ok' => false, 'error' => 'Admin device session mismatch.']);
        }
    }

    if ($userType === 'a' && (int) $userId === 1) {
        if ($explicitPushUuid !== '') {
            $statement = $c->prepare(
                'DELETE FROM push_client WHERE `type` = ? AND id = ? AND uuid = ?'
            );
            if (!$statement) {
                throw new RuntimeException('Could not prepare push subscription cleanup: ' . $c->error);
            }
            $statement->bind_param('sis', $userType, $userId, $explicitPushUuid);
            if (!$statement->execute()) {
                throw new RuntimeException('Could not remove push subscription: ' . $statement->error);
            }
            $statement->close();
        }
    } else {
        $statement = $c->prepare(
            'DELETE FROM push_client WHERE `type` = ? AND id = ?'
        );
        if (!$statement) {
            throw new RuntimeException('Could not prepare push subscription cleanup: ' . $c->error);
        }
        $statement->bind_param('si', $userType, $userId);
        if (!$statement->execute()) {
            throw new RuntimeException('Could not remove push subscriptions: ' . $statement->error);
        }
        $statement->close();
    }

    if ($userType === 'a') {
        $statement = $c->prepare(
            'DELETE FROM sys_token WHERE token = ? AND user_id = ?'
        );
        if (!$statement) {
            throw new RuntimeException('Could not prepare admin token cleanup: ' . $c->error);
        }
        $statement->bind_param('si', $adminSessionToken, $userId);
        if (!$statement->execute()) {
            throw new RuntimeException('Could not revoke admin token: ' . $statement->error);
        }
        $statement->close();
    }
} catch (Throwable $error) {
    error_log('User device logout failed: ' . $error->getMessage());
    $respond(500, ['ok' => false, 'error' => 'Logout failed.']);
}

if (
    isset($_COOKIE['push_device_uuid_' . $userType])
    && hash_equals((string) $_COOKIE['push_device_uuid_' . $userType], $deviceUuid)
) {
    setcookie('push_device_uuid_' . $userType, '', [
        'expires' => time() - 3600,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}
if (
    isset($_COOKIE['push_device_uuid'])
    && hash_equals((string) $_COOKIE['push_device_uuid'], $deviceUuid)
    && isset($_COOKIE['push_device_type'])
    && (string) $_COOKIE['push_device_type'] === $userType
) {
    setcookie('push_device_uuid', '', [
        'expires' => time() - 3600,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    setcookie('push_device_type', '', [
        'expires' => time() - 3600,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

if (
    $userType === 'c'
    && session_status() === PHP_SESSION_ACTIVE
    && isset($_SESSION['UID'])
    && (int) $_SESSION['UID'] === (int) $userId
) {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $cookie = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $cookie['path'],
            $cookie['domain'],
            $cookie['secure'],
            $cookie['httponly']
        );
    }
    session_destroy();
}

if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] !== 'GET') {
    $respond(200, ['ok' => true, 'type' => $userType, 'id' => (int) $userId]);
}

header('Location: ?page=home');
exit;
