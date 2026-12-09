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

function orderadminAuthCreateSession($connection, $userId, $principalType)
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
            return array(500, null);
        }
        $insert->bind_param('iss', $userId, $principalType, $token);
        $saved = $insert->execute();
        $insert->close();
        if (!$saved) {
            return array(500, null);
        }

        $claimSql = $principalType === 'c'
            ? 'UPDATE customer
               SET login_time = NOW(), logout_time = NULL
               WHERE id = ? AND can_login = 1 AND login_time IS NULL'
            : 'UPDATE sys_user
               SET u_loggedin = 1, u_last_login_time = NOW()
               WHERE id = ? AND u_status = 1 AND u_loggedin = 0';
        $claim = $connection->prepare($claimSql);
        if (!$claim) {
            throw new RuntimeException('Could not prepare login claim.');
        }
        $claim->bind_param('i', $userId);
        $claimed = $claim->execute();
        $affectedRows = $claim->affected_rows;
        $claim->close();
        if (!$claimed) {
            throw new RuntimeException('Could not claim account login.');
        }
        if ($affectedRows < 1) {
            orderadminAuthDeleteLoginToken($connection, $userId, $token);
            return array(409, null);
        }
    } catch (Throwable $error) {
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
            return array(500, array('error' => 1, 'message' => 'Authentication unavailable'));
        }
        $lookup->bind_param('s', $pin);
        if (!$lookup->execute()) {
            $lookup->close();
            return array(500, array('error' => 1, 'message' => 'Authentication unavailable'));
        }

        $result = $lookup->get_result();
        $user = $result ? $result->fetch_assoc() : false;
        $lookup->close();
    } catch (Throwable $error) {
        return array(500, array('error' => 1, 'message' => 'Authentication unavailable'));
    }

    if (!$user) {
        return array(401, array('error' => 1, 'message' => 'Invalid PIN'));
    }

    $userId = (int) $user['id'];
    $principalType = $isCustomer ? 'c' : 'a';
    list($sessionStatus, $token) = orderadminAuthCreateSession(
        $connection,
        $userId,
        $principalType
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

function orderadminAuthLogout($connection, $input, $post)
{
    if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
        return array(405, array('error' => 1, 'message' => 'POST required'));
    }

    $token = orderadminAuthGetBearerToken();
    if ($token === null) {
        return array(401, array('error' => 1, 'message' => 'Bearer token required'));
    }

    $deviceUuid = orderadminAuthRequestValue($input, $post, 'device_id');
    if (!is_string($deviceUuid) || trim($deviceUuid) === '') {
        $deviceUuid = orderadminAuthRequestValue($input, $post, 'uuid');
    }
    $deviceUuid = is_string($deviceUuid) ? trim($deviceUuid) : '';
    if ($deviceUuid === '' || strlen($deviceUuid) > 64) {
        return array(400, array('error' => 1, 'message' => 'Device UUID required'));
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

    try {
        $removeDeviceSql = $principalType === 'c'
            ? 'DELETE FROM push_client WHERE `type` = ? AND id = ?'
            : 'DELETE FROM push_client WHERE `type` = ? AND id = ? AND uuid = ?';
        $removeDevice = $connection->prepare($removeDeviceSql);
        if (!$removeDevice) {
            return array(500, array('error' => 1, 'message' => 'Logout unavailable'));
        }
        if ($principalType === 'c') {
            $removeDevice->bind_param('si', $principalType, $userId);
        } else {
            $removeDevice->bind_param('sis', $principalType, $userId, $deviceUuid);
        }
        $deviceRemoved = $removeDevice->execute();
        $removeDevice->close();
        if (!$deviceRemoved) {
            return array(500, array('error' => 1, 'message' => 'Logout unavailable'));
        }

        $statusSql = $principalType === 'c'
            ? 'UPDATE customer SET logout_time = NOW(), login_time = NULL WHERE id = ?'
            : 'UPDATE sys_user SET u_loggedin = 0, u_last_logout_time = NOW() WHERE id = ?';
        $status = $connection->prepare($statusSql);
        if (!$status) {
            return array(500, array('error' => 1, 'message' => 'Logout unavailable'));
        }
        $status->bind_param('i', $userId);
        $updated = $status->execute();
        $status->close();
        if (!$updated) {
            return array(500, array('error' => 1, 'message' => 'Logout unavailable'));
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
