<?php

require_once __DIR__ . '/login.php';

function orderadminAuthRegisterPushBd($connection, $input, $post)
{
    if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
        return array(405, array('ok' => false, 'error' => 'POST required'));
    }

    $token = orderadminAuthGetBearerToken();
    if ($token === null) {
        return array(401, array('ok' => false, 'error' => 'Bearer token required'));
    }

    $requestedType = orderadminAuthRequestValue($input, $post, 'type');
    $requestedType = is_string($requestedType) ? trim($requestedType) : '';
    if ($requestedType === '') {
        $requestedType = orderadminAuthRequestValue($input, $post, 'user_type');
        $requestedType = is_string($requestedType) ? trim($requestedType) : '';
    }

    if (in_array($requestedType, array('a', 's'), true)) {
        $principalType = 'a';
        $pushClientType = 's';
    } elseif (in_array($requestedType, array('c', 'b'), true)) {
        $principalType = 'c';
        $pushClientType = 'b';
    } else {
        return array(400, array('ok' => false, 'error' => 'Invalid push registration'));
    }

    $userId = filter_var(
        orderadminAuthRequestValue($input, $post, 'id'),
        FILTER_VALIDATE_INT,
        array('options' => array('min_range' => 1))
    );
    $uuid = orderadminAuthRequestValue($input, $post, 'uuid');
    $uuid = is_string($uuid) ? trim($uuid) : '';
    if ($userId === false || $uuid === '' || strlen($uuid) > 64) {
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
            || $session['principal_type'] !== $principalType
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

        $insertSql =
            'INSERT INTO push_client (`type`, id, uuid, last_ip, last_device) '
            . 'VALUES (?, ?, ?, ?, ?) '
            . 'ON DUPLICATE KEY UPDATE '
            . '`type` = VALUES(`type`), '
            . 'last_ip = COALESCE(VALUES(last_ip), last_ip), '
            . 'last_device = COALESCE(VALUES(last_device), last_device)';
        error_log('[apibd push-login] ' . json_encode(array(
            'event' => 'insert_attempt',
            'sql' => $insertSql,
            'stored_type' => $pushClientType,
            'user_id' => (int) $userId,
            'uuid_present' => $uuid !== '',
            'last_ip_present' => $lastIp !== null,
            'last_device_present' => $lastDevice !== null,
        ), JSON_UNESCAPED_SLASHES));

        $statement = $connection->prepare($insertSql);
        if (!$statement) {
            error_log('[apibd push-login] ' . json_encode(array(
                'event' => 'insert_prepare_failed',
                'stored_type' => $pushClientType,
                'user_id' => (int) $userId,
                'error' => $connection->error,
            ), JSON_UNESCAPED_SLASHES));
            return array(500, array('ok' => false, 'error' => 'Push registration unavailable'));
        }
        $statement->bind_param('sisss', $pushClientType, $userId, $uuid, $lastIp, $lastDevice);
        $saved = $statement->execute();
        $affectedRows = $statement->affected_rows;
        $statementError = $statement->error;
        $statement->close();
        if (!$saved) {
            error_log('[apibd push-login] ' . json_encode(array(
                'event' => 'insert_failed',
                'stored_type' => $pushClientType,
                'user_id' => (int) $userId,
                'error' => $statementError,
            ), JSON_UNESCAPED_SLASHES));
            return array(500, array('ok' => false, 'error' => 'Push registration failed'));
        }

        error_log('[apibd push-login] ' . json_encode(array(
            'event' => 'insert_success',
            'stored_type' => $pushClientType,
            'user_id' => (int) $userId,
            'affected_rows' => $affectedRows,
        ), JSON_UNESCAPED_SLASHES));
    } catch (Throwable $error) {
        error_log('[apibd push-login] Registration failed: ' . $error->getMessage());
        return array(500, array('ok' => false, 'error' => 'Push registration failed'));
    }

    return array(200, array('ok' => true));
}
