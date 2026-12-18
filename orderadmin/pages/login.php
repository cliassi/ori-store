<?php

function orderadminAuthRequestValue($input, $post, $key)
{
    if (is_object($input) && isset($input->$key)) {
        return $input->$key;
    }

    if (is_object($post) && isset($post->$key)) {
        return $post->$key;
    }

    return null;
}

function orderadminAuthDeleteLoginToken($connection, $userId, $token)
{
    try {
        $delete = $connection->prepare(
            'DELETE FROM sys_token WHERE token = ? AND user_id = ?'
        );
        if (!$delete) {
            return;
        }
        $delete->bind_param('si', $token, $userId);
        $delete->execute();
        $delete->close();
    } catch (Throwable $error) {
        error_log('Unissued login token cleanup failed: ' . $error->getMessage());
    }
}

function orderadminAuthCreateSession(
    $connection,
    $userId,
    $principalType,
    $deviceId = null,
    $ipAddress = ''
)
{
    try {
        $token = bin2hex(random_bytes(32));
    } catch (Throwable $error) {
        return array(500, null);
    }

    try {
        $insert = $connection->prepare(
            'INSERT INTO sys_token (user_id, principal_type, token) VALUES (?, ?, ?)'
        );
        if (!$insert) {
            error_log('Orderadmin login token prepare failed: ' . $connection->error);
            return array(500, null);
        }
        $insert->bind_param('iss', $userId, $principalType, $token);
        $saved = $insert->execute();
        if (!$saved) {
            error_log('Orderadmin login token insert failed: ' . $insert->error);
        }
        $insert->close();
        if (!$saved) {
            return array(500, null);
        }

        $stableMobileDeviceId = $principalType === 'a'
            && is_string($deviceId)
            && preg_match(
                '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i',
                $deviceId
            ) === 1;
        $multiDeviceAdmin = $principalType === 'a'
            && (int) $userId === 1
            && is_string($deviceId)
            && $deviceId !== '';
        if ($principalType === 'c') {
            $claimSql = 'UPDATE customer
               SET login_time = NOW(), logout_time = NULL
               WHERE id = ? AND can_login = 1 AND login_time IS NULL';
        } elseif ($multiDeviceAdmin) {
            // ID 1's typed tokens track sessions; these columns are login metadata only.
            $claimSql = 'UPDATE sys_user
               SET last_login = NOW(), last_ip = ?, last_device = ?,
                   u_last_login_time = NOW()
               WHERE id = ? AND u_status = 1';
        } elseif ($stableMobileDeviceId) {
            $claimSql = 'UPDATE sys_user
               SET last_login = NOW(), last_ip = ?, last_device = ?,
                   u_last_login_time = NOW()
               WHERE id = ? AND u_status = 1
                 AND (last_login IS NULL OR last_device = ?)';
        } elseif (is_string($deviceId) && $deviceId !== '') {
            $claimSql = 'UPDATE sys_user
               SET last_login = NOW(), last_ip = ?, last_device = ?,
                   u_last_login_time = NOW()
               WHERE id = ? AND u_status = 1 AND last_login IS NULL';
        } else {
            $claimSql = 'UPDATE sys_user
               SET u_loggedin = 1, u_last_login_time = NOW()
               WHERE id = ? AND u_status = 1 AND u_loggedin = 0';
        }
        $claim = $connection->prepare($claimSql);
        if (!$claim) {
            error_log('Orderadmin login claim prepare failed: ' . $connection->error);
            throw new RuntimeException('Could not prepare login claim.');
        }
        if ($multiDeviceAdmin) {
            $claim->bind_param('ssi', $ipAddress, $deviceId, $userId);
        } elseif ($stableMobileDeviceId) {
            $claim->bind_param('ssis', $ipAddress, $deviceId, $userId, $deviceId);
        } elseif ($principalType === 'a' && is_string($deviceId) && $deviceId !== '') {
            $claim->bind_param('ssi', $ipAddress, $deviceId, $userId);
        } else {
            $claim->bind_param('i', $userId);
        }
        $claimed = $claim->execute();
        $affectedRows = $claim->affected_rows;
        $claimError = $claim->error;
        $claim->close();
        if (!$claimed) {
            throw new RuntimeException('Could not claim account login: ' . $claimError);
        }
        if ($affectedRows < 1) {
            $sameDeviceSession = false;
            if ($multiDeviceAdmin) {
                $check = $connection->prepare(
                    'SELECT id FROM sys_user WHERE id = 1 AND u_status = 1 LIMIT 1'
                );
                if (!$check) {
                    throw new RuntimeException('Could not prepare ID 1 login verification.');
                }
                if (!$check->execute()) {
                    $checkError = $check->error;
                    $check->close();
                    throw new RuntimeException('Could not verify ID 1 login: ' . $checkError);
                }
                $result = $check->get_result();
                $sameDeviceSession = $result && $result->fetch_assoc();
                $check->close();
            } elseif ($stableMobileDeviceId) {
                $check = $connection->prepare(
                    'SELECT id FROM sys_user WHERE id = ? AND u_status = 1 '
                    . 'AND last_login IS NOT NULL AND last_device = ? LIMIT 1'
                );
                if ($check) {
                    $check->bind_param('is', $userId, $deviceId);
                    $check->execute();
                    $result = $check->get_result();
                    $sameDeviceSession = $result && $result->fetch_assoc();
                    $check->close();
                }
            }
            if (!$sameDeviceSession) {
                orderadminAuthDeleteLoginToken($connection, $userId, $token);
                return array(409, null);
            }
        }

        if (
            $principalType === 'a'
            && (int) $userId !== 1
            && is_string($deviceId)
            && $deviceId !== ''
        ) {
            $revoke = $connection->prepare(
                "DELETE FROM sys_token WHERE user_id = ? AND principal_type = 'a' AND token <> ?"
            );
            if ($revoke) {
                $revoke->bind_param('is', $userId, $token);
                if (!$revoke->execute()) {
                    error_log('Older admin login token revocation failed: ' . $revoke->error);
                }
                $revoke->close();
            } else {
                error_log('Older admin login token revocation prepare failed: ' . $connection->error);
            }
        }
    } catch (Throwable $error) {
        error_log('Orderadmin login session creation failed: ' . $error->getMessage());
        orderadminAuthDeleteLoginToken($connection, $userId, $token);
        return array(500, null);
    }

    return array(200, $token);
}

function orderadminAuthLogin($connection, $input, $post)
{
    if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
        return array(405, array('error' => 1, 'message' => 'POST required'));
    }

    $pin = orderadminAuthRequestValue($input, $post, 'password');
    $customerValue = orderadminAuthRequestValue($input, $post, 'is_customer');

    if (!is_string($pin) || trim($pin) === '' || strlen($pin) > 32) {
        return array(400, array('error' => 1, 'message' => 'Invalid request'));
    }

    if (is_bool($customerValue)) {
        $isCustomer = $customerValue;
    } elseif ($customerValue === 1 || $customerValue === '1' || $customerValue === 'true') {
        $isCustomer = true;
    } elseif ($customerValue === 0 || $customerValue === '0' || $customerValue === 'false') {
        $isCustomer = false;
    } else {
        return array(400, array('error' => 1, 'message' => 'Invalid request'));
    }

    if ($isCustomer) {
        $query = "SELECT id
                  FROM customer
                  WHERE password = ?
                    AND can_login = 1
                  LIMIT 1";
    } else {
        $query = "SELECT u.id
                  FROM sys_user u
                  INNER JOIN sys_user_role ur ON ur.ur_user_id = u.id
                  INNER JOIN sys_role r ON r.id = ur.ur_role_id
                  WHERE u.u_pin = ?
                    AND u.u_status = 1
                    AND r.r_active = 1
                    AND LOWER(r.r_name) <> 'customer'
                  LIMIT 1";
    }

    // var_dump($query);
    // die();
    $pin = trim($pin);
    try {
        $lookup = $connection->prepare($query);
        if (!$lookup) {
            error_log('Orderadmin login lookup prepare failed: ' . $connection->error);
            return array(500, array('error' => 1, 'message' => 'Authentication unavailable'));
        }
        $lookup->bind_param('s', $pin);
        if (!$lookup->execute()) {
            error_log('Orderadmin login lookup failed: ' . $lookup->error);
            $lookup->close();
            return array(500, array('error' => 1, 'message' => 'Authentication unavailable'));
        }

        $result = $lookup->get_result();
        $user = $result ? $result->fetch_assoc() : false;
        $lookup->close();
    } catch (Throwable $error) {
        error_log('Orderadmin login lookup error: ' . $error->getMessage());
        return array(500, array('error' => 1, 'message' => 'Authentication unavailable'));
    }

    if (!$user) {
        return array(401, array('error' => 1, 'message' => 'Invalid PIN'));
    }

    $userId = (int) $user['id'];
    $principalType = $isCustomer ? 'c' : 'a';
    $deviceId = null;
    $ipAddress = '';
    if ($principalType === 'a') {
        $deviceValue = orderadminAuthRequestValue($input, $post, 'device_id');
        $deviceId = is_string($deviceValue) ? trim($deviceValue) : '';
        if ($deviceId === '' || strlen($deviceId) > 128) {
            return array(400, array('error' => 1, 'message' => 'Device ID required'));
        }

        $remoteAddress = isset($_SERVER['REMOTE_ADDR']) ? trim($_SERVER['REMOTE_ADDR']) : '';
        if (filter_var($remoteAddress, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $ipAddress = $remoteAddress;
        }
    }
    list($sessionStatus, $token) = orderadminAuthCreateSession(
        $connection,
        $userId,
        $principalType,
        $deviceId,
        $ipAddress
    );
    if ($sessionStatus !== 200) {
        $message = $sessionStatus === 409
            ? 'This user is already logged in on another device. Log out there first.'
            : 'Authentication unavailable';
        return array($sessionStatus, array('error' => 1, 'message' => $message));
    }

    return array(200, array(
        'error' => 0,
        'message' => 'ok',
        'token' => $token,
        'user_id' => $userId,
    ));
}

function orderadminAuthLogPushRegistration($source, $statusCode, array $response, $input, $post, $databaseAlias = null)
{
    $source = $source === 'bd' ? 'bd' : 'my';
    $type = orderadminAuthRequestValue($input, $post, 'type');
    if ($type === null) {
        $type = orderadminAuthRequestValue($input, $post, 'user_type');
    }
    $userId = orderadminAuthRequestValue($input, $post, 'id');
    if ($userId === null) {
        $userId = orderadminAuthRequestValue($input, $post, 'user_id');
    }
    $uuid = orderadminAuthRequestValue($input, $post, 'uuid');
    if ($uuid === null) {
        $uuid = orderadminAuthRequestValue($input, $post, 'push_uuid');
    }
    $error = isset($response['error']) ? $response['error'] : null;
    if ($error === null && isset($response['message'])) {
        $error = $response['message'];
    }
    if (is_scalar($error)) {
        $error = substr((string) $error, 0, 160);
    } else {
        $error = null;
    }
    $success = (int) $statusCode >= 200
        && (int) $statusCode < 300
        && (!array_key_exists('ok', $response) || $response['ok'] === true);

    $entry = array(
        'time' => date('Y-m-d H:i:s'),
        'event' => 'push_client_registration',
        'source' => $source,
        'database_alias' => is_scalar($databaseAlias) ? (string) $databaseAlias : null,
        'type' => is_scalar($type) ? substr(trim((string) $type), 0, 16) : null,
        'user_id' => is_scalar($userId) ? substr((string) $userId, 0, 32) : null,
        'uuid_present' => is_string($uuid) && trim($uuid) !== '',
        'method' => isset($_SERVER['REQUEST_METHOD']) ? (string) $_SERVER['REQUEST_METHOD'] : '',
        'http_status' => (int) $statusCode,
        'result' => $success ? 'registered' : 'failed',
        'error' => $success ? null : $error,
    );
    $line = json_encode(
        $entry,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );
    if (!is_string($line)) {
        error_log('Push client registration log encoding failed for source ' . $source);
        return;
    }

    $logFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . $source . '_push_client.log';
    $previousUmask = umask(0077);
    $written = @file_put_contents($logFile, $line . PHP_EOL, FILE_APPEND | LOCK_EX);
    umask($previousUmask);
    if ($written === false) {
        error_log('Push client registration log could not be written for source ' . $source);
    } else {
        @chmod($logFile, 0600);
    }
}

function orderadminAuthRegisterPush($connection, $input, $post)
{
    if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
        return array(405, array('ok' => false, 'error' => 'POST required'));
    }

    $token = orderadminAuthGetBearerToken();
    if ($token === null) {
        return array(401, array('ok' => false, 'error' => 'Bearer token required'));
    }

    $type = orderadminAuthRequestValue($input, $post, 'type');
    $type = is_string($type) ? trim($type) : '';
    $userId = filter_var(
        orderadminAuthRequestValue($input, $post, 'id'),
        FILTER_VALIDATE_INT,
        array('options' => array('min_range' => 1))
    );
    $uuid = orderadminAuthRequestValue($input, $post, 'uuid');
    $uuid = is_string($uuid) ? trim($uuid) : '';
    if (!in_array($type, array('a', 'c'), true) || $userId === false
        || $uuid === '' || strlen($uuid) > 64
    ) {
        return array(400, array('ok' => false, 'error' => 'Invalid push registration'));
    }

    try {
        $lookup = $connection->prepare(
            'SELECT user_id, principal_type FROM sys_token WHERE token = ? LIMIT 1'
        );
        if (!$lookup) {
            return array(500, array('ok' => false, 'error' => 'Push registration unavailable'));
        }
        $lookup->bind_param('s', $token);
        if (!$lookup->execute()) {
            $lookup->close();
            return array(500, array('ok' => false, 'error' => 'Push registration unavailable'));
        }
        $result = $lookup->get_result();
        $session = $result ? $result->fetch_assoc() : false;
        $lookup->close();
        if (
            !$session
            || (int) $session['user_id'] !== (int) $userId
            || $session['principal_type'] !== $type
        ) {
            return array(403, array('ok' => false, 'error' => 'Token user mismatch'));
        }

        $ipValue = orderadminAuthRequestValue($input, $post, 'last_ip');
        $lastIp = is_string($ipValue) && filter_var(trim($ipValue), FILTER_VALIDATE_IP)
            ? trim($ipValue)
            : null;
        $deviceValue = orderadminAuthRequestValue($input, $post, 'last_device');
        $lastDevice = is_string($deviceValue) && trim($deviceValue) !== ''
            ? substr(trim($deviceValue), 0, 255)
            : null;

        $statement = $connection->prepare(
            'INSERT INTO push_client (`type`, id, uuid, last_ip, last_device) '
            . 'VALUES (?, ?, ?, ?, ?) '
            . 'ON DUPLICATE KEY UPDATE '
            . 'last_ip = COALESCE(VALUES(last_ip), last_ip), '
            . 'last_device = COALESCE(VALUES(last_device), last_device)'
        );
        if (!$statement) {
            return array(500, array('ok' => false, 'error' => 'Push registration unavailable'));
        }
        $statement->bind_param('sisss', $type, $userId, $uuid, $lastIp, $lastDevice);
        $saved = $statement->execute();
        $statement->close();
        if (!$saved) {
            return array(500, array('ok' => false, 'error' => 'Push registration failed'));
        }
    } catch (Throwable $error) {
        error_log('API push registration failed: ' . $error->getMessage());
        return array(500, array('ok' => false, 'error' => 'Push registration failed'));
    }

    return array(200, array('ok' => true));
}

function orderadminAuthGetBearerToken()
{
    $authorization = isset($_SERVER['HTTP_AUTHORIZATION'])
        ? $_SERVER['HTTP_AUTHORIZATION']
        : (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) ? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] : '');
    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $name => $value) {
            if (strcasecmp($name, 'Authorization') === 0) {
                $authorization = $value;
                break;
            }
        }
    }

    return is_string($authorization)
        && preg_match('/^Bearer\s+([a-f0-9]{64})$/i', trim($authorization), $matches)
        ? $matches[1]
        : null;
}

function orderadminAuthCheckCustomerSession($connection)
{
    if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] !== 'GET') {
        return array(405, array('error' => 1, 'active' => false, 'message' => 'GET required'));
    }

    $token = orderadminAuthGetBearerToken();
    if ($token === null) {
        return array(401, array('error' => 1, 'active' => false, 'message' => 'Invalid session'));
    }

    try {
        $check = $connection->prepare(
            "SELECT c.logout_time
             FROM sys_token t
             INNER JOIN customer c ON c.id = t.user_id
             WHERE t.token = ?
               AND (t.principal_type = 'c' OR t.principal_type IS NULL)
             LIMIT 1"
        );
        if (!$check) {
            return array(500, array('error' => 1, 'message' => 'Session check unavailable'));
        }
        $check->bind_param('s', $token);
        if (!$check->execute()) {
            $check->close();
            return array(500, array('error' => 1, 'message' => 'Session check unavailable'));
        }
        $result = $check->get_result();
        $session = $result ? $result->fetch_assoc() : false;
        $check->close();
    } catch (Throwable $error) {
        return array(500, array('error' => 1, 'message' => 'Session check unavailable'));
    }

    if (!$session) {
        return array(401, array('error' => 1, 'active' => false, 'message' => 'Invalid session'));
    }

    $logoutTime = isset($session['logout_time']) ? trim((string) $session['logout_time']) : '';
    if ($logoutTime !== '') {
        return array(401, array('error' => 1, 'active' => false, 'message' => 'Session logged out'));
    }

    return array(200, array('error' => 0, 'active' => true));
}

function orderadminAuthCheckMobileSession($connection, $get)
{
    if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] !== 'GET') {
        return array(405, array('error' => 1, 'active' => false, 'message' => 'GET required'));
    }

    $token = orderadminAuthGetBearerToken();
    if ($token === null) {
        return array(401, array('error' => 1, 'active' => false, 'message' => 'Invalid session'));
    }

    $userType = is_object($get) && isset($get->type) && is_string($get->type)
        ? trim($get->type)
        : '';
    if (!in_array($userType, array('a', 'c'), true)) {
        return array(400, array('error' => 1, 'active' => false, 'message' => 'User type required'));
    }

    if ($userType === 'c') {
        $sql = "SELECT c.id
                FROM sys_token t
                INNER JOIN customer c ON c.id = t.user_id
                WHERE t.token = ?
                  AND (t.principal_type = 'c' OR t.principal_type IS NULL)
                  AND c.can_login = 1
                  AND c.login_time IS NOT NULL
                  AND c.logout_time IS NULL
                LIMIT 1";
    } else {
        $sql = "SELECT u.id
                FROM sys_token t
                INNER JOIN sys_user u ON u.id = t.user_id
                WHERE t.token = ?
                  AND t.principal_type = 'a'
                  AND u.u_status = 1
                  AND (u.id = 1 OR (
                      u.last_login IS NOT NULL
                      AND u.last_device IS NOT NULL
                  ))
                LIMIT 1";
    }

    try {
        $check = $connection->prepare($sql);
        if (!$check) {
            return array(500, array('error' => 1, 'active' => false, 'message' => 'Session check unavailable'));
        }
        $check->bind_param('s', $token);
        if (!$check->execute()) {
            $check->close();
            return array(500, array('error' => 1, 'active' => false, 'message' => 'Session check unavailable'));
        }
        $result = $check->get_result();
        $session = $result ? $result->fetch_assoc() : false;
        $check->close();
    } catch (Throwable $error) {
        error_log('Mobile session check failed: ' . $error->getMessage());
        return array(500, array('error' => 1, 'active' => false, 'message' => 'Session check unavailable'));
    }

    if (!$session) {
        return array(401, array('error' => 1, 'active' => false, 'message' => 'Session is no longer active'));
    }

    return array(200, array('error' => 0, 'active' => true));
}

function orderadminAuthLogout($connection, $input, $post, $allowCustomerWithoutPushUuid = false)
{
    if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
        return array(405, array('error' => 1, 'message' => 'POST required'));
    }

    $token = orderadminAuthGetBearerToken();
    if ($token === null) {
        return array(401, array('error' => 1, 'message' => 'Bearer token required'));
    }

    $explicitPushUuid = orderadminAuthRequestValue($input, $post, 'uuid');
    if (!is_string($explicitPushUuid) || trim($explicitPushUuid) === '') {
        $explicitPushUuid = orderadminAuthRequestValue($input, $post, 'push_uuid');
    }
    $explicitPushUuid = is_string($explicitPushUuid) ? trim($explicitPushUuid) : '';
    $deviceUuid = $explicitPushUuid;
    if (!is_string($deviceUuid) || trim($deviceUuid) === '') {
        $deviceUuid = orderadminAuthRequestValue($input, $post, 'device_id');
    }
    $deviceUuid = is_string($deviceUuid) ? trim($deviceUuid) : '';
    if (strlen($deviceUuid) > 64) {
        return array(400, array('error' => 1, 'message' => 'Invalid device UUID'));
    }
    $lastDevice = orderadminAuthRequestValue($input, $post, 'last_device');
    $lastDevice = is_string($lastDevice) ? trim($lastDevice) : '';
    if (strlen($lastDevice) > 128) {
        return array(400, array('error' => 1, 'message' => 'Invalid device ID'));
    }

    $requestedType = orderadminAuthRequestValue($input, $post, 'type');
    if ($requestedType === null) {
        $requestedType = orderadminAuthRequestValue($input, $post, 'user_type');
    }
    if (!is_string($requestedType) || !in_array($requestedType, array('a', 'c'), true)) {
        $requestedType = null;
    }

    $requestedUserId = orderadminAuthRequestValue($input, $post, 'id');
    if ($requestedUserId === null) {
        $requestedUserId = orderadminAuthRequestValue($input, $post, 'user_id');
    }
    if ($requestedUserId !== null) {
        $requestedUserId = filter_var(
            $requestedUserId,
            FILTER_VALIDATE_INT,
            array('options' => array('min_range' => 1))
        );
        if ($requestedUserId === false) {
            return array(400, array('error' => 1, 'message' => 'Invalid user id'));
        }
    }

    try {
        $lookup = $connection->prepare(
            'SELECT user_id, principal_type FROM sys_token WHERE token = ? LIMIT 1'
        );
        if (!$lookup) {
            return array(500, array('error' => 1, 'message' => 'Logout unavailable'));
        }
        $lookup->bind_param('s', $token);
        if (!$lookup->execute()) {
            $lookup->close();
            return array(500, array('error' => 1, 'message' => 'Logout unavailable'));
        }
        $result = $lookup->get_result();
        $tokenRow = $result ? $result->fetch_assoc() : false;
        $lookup->close();
    } catch (Throwable $error) {
        return array(500, array('error' => 1, 'message' => 'Logout unavailable'));
    }
    if (!$tokenRow) {
        return array(401, array('error' => 1, 'message' => 'Invalid token'));
    }

    $userId = (int) $tokenRow['user_id'];
    if ($requestedUserId !== null && (int) $requestedUserId !== $userId) {
        return array(403, array('error' => 1, 'message' => 'Token user mismatch'));
    }

    $principalType = isset($tokenRow['principal_type']) ? $tokenRow['principal_type'] : null;
    if (!in_array($principalType, array('a', 'c'), true)) {
        try {
            $lookup = $connection->prepare(
                'SELECT `type` FROM push_client WHERE id = ? AND uuid = ? LIMIT 1'
            );
            if (!$lookup) {
                return array(500, array('error' => 1, 'message' => 'Logout unavailable'));
            }
            $lookup->bind_param('is', $userId, $deviceUuid);
            if (!$lookup->execute()) {
                $lookup->close();
                return array(500, array('error' => 1, 'message' => 'Logout unavailable'));
            }
            $result = $lookup->get_result();
            $subscription = $result ? $result->fetch_assoc() : false;
            $lookup->close();
            // Legacy checkpin tokens were staff-only and did not store principal_type.
            $principalType = $subscription ? $subscription['type'] : 'a';
        } catch (Throwable $error) {
            return array(500, array('error' => 1, 'message' => 'Logout unavailable'));
        }

        if ($requestedType !== null && $requestedType !== $principalType) {
            return array(403, array('error' => 1, 'message' => 'Token type mismatch'));
        }
    } elseif ($requestedType !== null && $requestedType !== $principalType) {
        return array(403, array('error' => 1, 'message' => 'Token type mismatch'));
    }

    if (!in_array($principalType, array('a', 'c'), true)) {
        return array(400, array('error' => 1, 'message' => 'User type required'));
    }
    if ($principalType === 'c' && $deviceUuid === '' && !$allowCustomerWithoutPushUuid) {
        return array(400, array('error' => 1, 'message' => 'Device UUID required'));
    }
    if ($principalType === 'a' && $lastDevice === '') {
        return array(400, array('error' => 1, 'message' => 'Admin device ID required'));
    }

    try {
        if ($principalType === 'a' && $userId !== 1) {
            $activeCheck = $connection->prepare(
                'SELECT last_device FROM sys_user '
                . 'WHERE id = ? AND u_status = 1 AND last_login IS NOT NULL LIMIT 1'
            );
            if (!$activeCheck) {
                return array(500, array('error' => 1, 'message' => 'Logout unavailable'));
            }
            $activeCheck->bind_param('i', $userId);
            if (!$activeCheck->execute()) {
                $activeCheck->close();
                return array(500, array('error' => 1, 'message' => 'Logout unavailable'));
            }
            $result = $activeCheck->get_result();
            $activeSession = $result ? $result->fetch_assoc() : false;
            $activeCheck->close();
            if (
                !$activeSession
                || !is_string($activeSession['last_device'])
                || !hash_equals($activeSession['last_device'], $lastDevice)
            ) {
                return array(403, array('error' => 1, 'message' => 'Admin device session mismatch'));
            }
        }

        if ($principalType !== 'a' || $userId !== 1) {
            if ($principalType === 'c') {
                $statusSql = 'UPDATE customer SET logout_time = NOW(), login_time = NULL WHERE id = ?';
            } elseif ($lastDevice !== '') {
                $statusSql = 'UPDATE sys_user SET last_login = NULL WHERE id = ? AND last_device = ?';
            } else {
                $statusSql = 'UPDATE sys_user SET u_loggedin = 0, u_last_logout_time = NOW() WHERE id = ?';
            }
            $status = $connection->prepare($statusSql);
            if (!$status) {
                return array(500, array('error' => 1, 'message' => 'Logout unavailable'));
            }
            if ($principalType === 'a' && $lastDevice !== '') {
                $status->bind_param('is', $userId, $lastDevice);
            } else {
                $status->bind_param('i', $userId);
            }
            $updated = $status->execute();
            $affectedRows = $status->affected_rows;
            $status->close();
            if (!$updated) {
                return array(500, array('error' => 1, 'message' => 'Logout unavailable'));
            }
            if ($principalType === 'a' && $lastDevice !== '' && $affectedRows < 1) {
                return array(403, array('error' => 1, 'message' => 'Admin device session mismatch'));
            }
        }

        if ($principalType === 'a' && $userId === 1) {
            if ($explicitPushUuid !== '') {
                $removeSubscriptions = $connection->prepare(
                    'DELETE FROM push_client WHERE `type` = ? AND id = ? AND uuid = ?'
                );
                if (!$removeSubscriptions) {
                    return array(500, array('error' => 1, 'message' => 'Logout unavailable'));
                }
                $removeSubscriptions->bind_param('sis', $principalType, $userId, $explicitPushUuid);
                $subscriptionsRemoved = $removeSubscriptions->execute();
                $removeSubscriptions->close();
                if (!$subscriptionsRemoved) {
                    return array(500, array('error' => 1, 'message' => 'Logout unavailable'));
                }
            }
        } else {
            $removeSubscriptions = $connection->prepare(
                'DELETE FROM push_client WHERE `type` = ? AND id = ?'
            );
            if (!$removeSubscriptions) {
                return array(500, array('error' => 1, 'message' => 'Logout unavailable'));
            }
            $removeSubscriptions->bind_param('si', $principalType, $userId);
            $subscriptionsRemoved = $removeSubscriptions->execute();
            $removeSubscriptions->close();
            if (!$subscriptionsRemoved) {
                return array(500, array('error' => 1, 'message' => 'Logout unavailable'));
            }
        }

        $delete = $connection->prepare('DELETE FROM sys_token WHERE token = ? AND user_id = ?');
        if (!$delete) {
            return array(500, array('error' => 1, 'message' => 'Logout unavailable'));
        }
        $delete->bind_param('si', $token, $userId);
        $deleted = $delete->execute();
        $affectedRows = $delete->affected_rows;
        $delete->close();
    } catch (Throwable $error) {
        return array(500, array('error' => 1, 'message' => 'Logout unavailable'));
    }
    if (!$deleted) {
        return array(500, array('error' => 1, 'message' => 'Logout unavailable'));
    }
    if ($affectedRows < 1) {
        return array(401, array('error' => 1, 'message' => 'Invalid token'));
    }

    return array(200, array(
        'error' => 0,
        'message' => 'logged out',
        'type' => $principalType,
        'user_id' => $userId,
    ));
}
