<?php

// Add the Bangladesh factory and store database credentials here on the server.
$apibdDbConfig = array(
    'factory' => array(
        'host' => '13.215.65.99',
        'port' => 3307,
        'database' => 'factory',
        'username' => 'apiuser',
        'password' => 'Rem0t(-aP!usertoDbforApp)',
    ),
    'store' => array(
        'host' => '13.215.65.99',
        'port' => 3307,
        'database' => 'factory',
        'username' => 'apiuser',
        'password' => 'Rem0t(-aP!usertoDbforApp)',
    ),
);

if (function_exists('mysqli_report')) {
    mysqli_report(MYSQLI_REPORT_OFF);
}
date_default_timezone_set('Asia/Dhaka');
error_reporting(E_ERROR | E_PARSE);
ini_set('display_errors', '0');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$allowedOrigins = array(
    'http://localhost',
    'https://localhost',
    'capacitor://localhost',
);
$origin = isset($_SERVER['HTTP_ORIGIN']) ? $_SERVER['HTTP_ORIGIN'] : '';
if (in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
}

if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/pages/loginbd.php';

$rawRequestBody = file_get_contents('php://input');
$input = json_decode($rawRequestBody);
$post = (object) $_POST;
$get = (object) $_GET;
$action = isset($get->action) && is_string($get->action) ? trim($get->action) : '';

function apibdRespond($statusCode, array $response)
{
    if (isset($GLOBALS['action']) && $GLOBALS['action'] === 'push-login') {
        orderadminAuthLogPushRegistration(
            'bd',
            $statusCode,
            $response,
            isset($GLOBALS['input']) ? $GLOBALS['input'] : null,
            isset($GLOBALS['post']) ? $GLOBALS['post'] : null,
            isset($GLOBALS['database']) ? $GLOBALS['database'] : null
        );
    }

    http_response_code((int) $statusCode);
    $json = json_encode(
        $response,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );
    echo is_string($json) ? $json : '{"error":1,"message":"Response encoding failed"}';
    exit;
}

function apibdGetRequestType($input, $post)
{
    $type = orderadminAuthRequestValue($input, $post, 'type');
    if ($type === null) {
        $type = orderadminAuthRequestValue($input, $post, 'user_type');
    }
    return apibdNormalizePrincipalType($type);
}

function apibdNormalizePrincipalType($type)
{
    if (!is_string($type)) {
        return null;
    }

    switch (trim($type)) {
        case 'a':
        case 's':
            return 'a';
        case 'c':
        case 'b':
            return 'c';
        default:
            return null;
    }
}

function apibdGetLoginType($input, $post)
{
    $value = orderadminAuthRequestValue($input, $post, 'is_customer');
    if (is_bool($value)) {
        return $value ? 'c' : 'a';
    }
    if ($value === 1 || $value === '1' || $value === 'true') {
        return 'c';
    }
    if ($value === 0 || $value === '0' || $value === 'false') {
        return 'a';
    }

    return null;
}

function apibdOpenDatabase($source)
{
    global $apibdDbConfig;
    static $connections = array();

    if (isset($connections[$source])) {
        return $connections[$source];
    }
    if (!isset($apibdDbConfig[$source]) || !function_exists('mysqli_init')) {
        error_log('Bangladesh API database configuration is unavailable: ' . $source);
        return null;
    }

    $config = $apibdDbConfig[$source];
    foreach (array('host', 'database', 'username', 'password') as $key) {
        if (!isset($config[$key]) || !is_string($config[$key]) || $config[$key] === '') {
            error_log('Bangladesh API database credentials are incomplete: ' . $source);
            return null;
        }
    }

    $connection = mysqli_init();
    if (!$connection || !@mysqli_real_connect(
        $connection,
        $config['host'],
        $config['username'],
        $config['password'],
        $config['database'],
        isset($config['port']) ? (int) $config['port'] : 3306
    )) {
        error_log('Bangladesh API database connection failed: ' . $source);
        return null;
    }
    if (!@mysqli_set_charset($connection, 'utf8mb4')) {
        mysqli_close($connection);
        error_log('Bangladesh API database charset setup failed: ' . $source);
        return null;
    }

    $connections[$source] = $connection;
    return $connection;
}

function apibdAppendAdminLoginAudit($statusCode, array $response)
{
    $entry = array(
        'time' => date('Y-m-d H:i:s'),
        'country' => 'bd',
        'database' => 'factory',
        'event' => (int) $statusCode === 200 ? 'admin_login' : 'admin_login_failed',
        'admin_id' => isset($response['user_id']) ? (int) $response['user_id'] : null,
        'http_status' => (int) $statusCode,
        'ip' => isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '',
        'user_agent' => isset($_SERVER['HTTP_USER_AGENT'])
            ? substr($_SERVER['HTTP_USER_AGENT'], 0, 255)
            : '',
    );
    if (isset($response['message']) && is_string($response['message'])) {
        $entry['message'] = substr($response['message'], 0, 160);
    }

    $line = json_encode(
        $entry,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );
    if (!is_string($line)) {
        error_log('Bangladesh admin login audit encoding failed');
        return;
    }

    $logFile = __DIR__ . '/admin_login.log';
    $previousUmask = umask(0077);
    $stream = @fopen($logFile, 'ab');
    umask($previousUmask);
    if ($stream === false) {
        error_log('Bangladesh admin login audit log could not be opened');
        return;
    }
    @chmod($logFile, 0600);
    if (flock($stream, LOCK_EX)) {
        fwrite($stream, $line . PHP_EOL);
        fflush($stream);
        flock($stream, LOCK_UN);
    }
    fclose($stream);
}

function apibdAppendLogoutAudit($statusCode, $input, $post, array $response)
{
    $type = apibdGetRequestType($input, $post);
    $userId = orderadminAuthRequestValue($input, $post, 'id');
    if ($userId === null) {
        $userId = orderadminAuthRequestValue($input, $post, 'user_id');
    }
    $uuid = orderadminAuthRequestValue($input, $post, 'uuid');
    if ($uuid === null) {
        $uuid = orderadminAuthRequestValue($input, $post, 'push_uuid');
    }

    $entry = array(
        'time' => date('Y-m-d H:i:s'),
        'country' => 'bd',
        'event' => 'api_logout',
        'user_id' => is_scalar($userId) ? (string) $userId : null,
        'type' => $type,
        'device_uuid_present' => is_string($uuid) && trim($uuid) !== '',
        'bearer_present' => !empty($_SERVER['HTTP_AUTHORIZATION'])
            || !empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION']),
        'ip' => isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '',
        'user_agent' => isset($_SERVER['HTTP_USER_AGENT'])
            ? substr($_SERVER['HTTP_USER_AGENT'], 0, 255)
            : '',
        'http_status' => (int) $statusCode,
        'result' => isset($response['message']) && is_string($response['message'])
            ? substr($response['message'], 0, 160)
            : '',
    );
    $line = json_encode(
        $entry,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );
    if (is_string($line)) {
        $logFile = __DIR__ . '/logout.log';
        $previousUmask = umask(0077);
        $written = @file_put_contents($logFile, $line . PHP_EOL, FILE_APPEND | LOCK_EX);
        umask($previousUmask);
        if ($written === false) {
            error_log('Bangladesh logout audit log could not be written');
        } else {
            @chmod($logFile, 0600);
        }
    }
}

$supportedActions = array(
    'login',
    'push-login',
    'customer-session',
    'mobile-session',
    'logout',
);
if (!in_array($action, $supportedActions, true)) {
    apibdRespond(404, array('error' => 1, 'message' => 'Unknown action'));
}

$requiredMethod = in_array($action, array('customer-session', 'mobile-session'), true)
    ? 'GET'
    : 'POST';
if (
    isset($_SERVER['REQUEST_METHOD'])
    && $_SERVER['REQUEST_METHOD'] !== $requiredMethod
) {
    if ($action === 'push-login') {
        apibdRespond(405, array('ok' => false, 'error' => $requiredMethod . ' required'));
    }
    if ($action === 'customer-session' || $action === 'mobile-session') {
        apibdRespond(405, array(
            'error' => 1,
            'active' => false,
            'message' => $requiredMethod . ' required',
        ));
    }
    apibdRespond(405, array('error' => 1, 'message' => $requiredMethod . ' required'));
}

if ($action === 'login') {
    $principalType = apibdGetLoginType($input, $post);
    if ($principalType === null) {
        apibdRespond(400, array('error' => 1, 'message' => 'Invalid request'));
    }
    $database = $principalType === 'c' ? 'store' : 'factory';
} elseif ($action === 'customer-session') {
    $principalType = 'c';
    $database = 'store';
} elseif ($action === 'mobile-session') {
    $principalType = apibdNormalizePrincipalType(
        isset($get->type) ? $get->type : null
    );
    if ($principalType === null) {
        apibdRespond(400, array('error' => 1, 'active' => false, 'message' => 'User type required'));
    }
    $get->type = $principalType;
    $database = $principalType === 'c' ? 'store' : 'factory';
} else {
    $principalType = apibdGetRequestType($input, $post);
    if ($principalType === null) {
        $response = $action === 'push-login'
            ? array('ok' => false, 'error' => 'User type required')
            : array('error' => 1, 'message' => 'User type required');
        apibdRespond(400, $response);
    }
    if (is_object($input)) {
        $input->type = $principalType;
    } elseif (is_object($post)) {
        $post->type = $principalType;
    }
    $database = $principalType === 'c' ? 'store' : 'factory';
}

$connection = apibdOpenDatabase($database);
if (!$connection) {
    $statusCode = 503;
    if ($action === 'push-login') {
        $response = array('ok' => false, 'error' => 'Push registration unavailable');
    } elseif ($action === 'mobile-session' || $action === 'customer-session') {
        $response = array('error' => 1, 'active' => false, 'message' => 'Session check unavailable');
    } elseif ($action === 'logout') {
        $response = array('error' => 1, 'message' => 'Logout unavailable');
    } else {
        $response = array('error' => 1, 'message' => 'Authentication unavailable');
    }
    if ($action === 'login' && $principalType === 'a') {
        apibdAppendAdminLoginAudit($statusCode, $response);
    }
    if ($action === 'logout') {
        apibdAppendLogoutAudit($statusCode, $input, $post, $response);
    }
    apibdRespond($statusCode, $response);
}

switch ($action) {
    case 'login':
        list($statusCode, $response) = orderadminAuthLogin($connection, $input, $post);
        if ($principalType === 'a') {
            apibdAppendAdminLoginAudit($statusCode, $response);
        }
        break;

    case 'push-login':
        list($statusCode, $response) = orderadminAuthRegisterPushBd($connection, $input, $post);
        break;

    case 'customer-session':
        list($statusCode, $response) = orderadminAuthCheckCustomerSession($connection);
        break;

    case 'mobile-session':
        list($statusCode, $response) = orderadminAuthCheckMobileSession($connection, $get);
        break;

    case 'logout':
        list($statusCode, $response) = orderadminAuthLogout(
            $connection,
            $input,
            $post,
            true
        );
        apibdAppendLogoutAudit($statusCode, $input, $post, $response);
        break;

    default:
        $statusCode = 404;
        $response = array('error' => 1, 'message' => 'Unknown action');
        break;
}

apibdRespond($statusCode, $response);
