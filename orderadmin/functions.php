<?php
require_once __DIR__ . '/f.inc.php';
require_once __DIR__ . '/push_delivery_log.php';

if (!function_exists('canEditPriceAndQuantity')) {
    function canEditPriceAndQuantity()
    {
        return function_exists('hasAccess')
            && (hasAccess('dcollect', 'edit_price') || hasAccess('dcollect', 'edit_quantity'));
    }
}

if (!function_exists('canEditAnything')) {
    function canEditAnything()
    {
        return function_exists('hasAccess')
            && (
                hasAccess('dcollect', 'edit_date')
                || hasAccess('dcollect', 'edit_price')
                || hasAccess('dcollect', 'edit_quantity')
            );
    }
}

function upload($files, $name = '', $dir = '', $_name = 'file')
{
    $dir = $dir == '' ? 'uploads_files' : $dir;
    if (!file_exists($dir)) {
        mkdir2($dir);
    }
    if ($name == '') {
        $name = $files[$_name]["name"];
        $filename = $name;
    } else {
        $filename = $name . ext($files[$_name]["name"]);
    }
    //print $filename;
    if ($files[$_name]["error"] > 0) {
        echo "Return Code: " . $files[$_name]["error"] . "<br />";
        $filename = false;
    } else {
        //if (file_exists("$dir/$filename")){
        //echo $files[$_name]["name"] . " already exists. ";
        //$filename=false;
        //} else {
        move_uploaded_file($files[$_name]["tmp_name"], "$dir/$filename");
        //$filename->name = $name.ext($files["file"]["name"]);
        //$filename->url = "uploads/".$name.ext($files["file"]["name"]);
        //echo "<img src='".$path.time().substr($files["file"]["name"],strlen($files["file"]["name"])-4)."' />";
        //}
    }
    return $filename;
}

function addLink($print = true)
{
    global $get;
    $page = isset($get->page) ? (string) $get->page : '';
    $link = '<div class="col-6 text-right right">'
        . mlink("<span class='btn btn-primary'>Add</span>", $page, 'add')
        . '</div>';
    if ($print) {
        print $link;
    } else {
        return $link;
    }
}

function orderadminSendPush(
    $subscriptionId,
    $message,
    $title = 'ORI : Customer Order',
    $recipientType = null,
    $recipientId = null
)
{
    $queueId = queuePushDelivery($recipientType, $recipientId, $subscriptionId, $title, $message);
    if ($queueId === false) {
        return false;
    }

    $runnerTriggered = triggerPushQueueRunner();
    return [
        'queued' => true,
        'queue_id' => $queueId,
        'runner_triggered' => $runnerTriggered,
    ];
}

function orderadminNotifyCustomer($customerId, $message, $title = 'ORI : Customer Order')
{
    $customerId = (int) $customerId;
    if ($customerId <= 0) {
        return false;
    }

    try {
        $subscriptions = R::getAll(
            'SELECT uuid FROM push_client WHERE `type` = ? AND id = ?',
            ['c', $customerId]
        );
        if (!$subscriptions) {
            error_log("No OneSignal subscription found for customer {$customerId}.");
            logPushDeliveryAttempt('c', $customerId, null, $title, $message, 'no_subscription');
            return false;
        }

        $results = [];
        foreach ($subscriptions as $subscription) {
            $results[] = orderadminSendPush(
                $subscription['uuid'],
                $message,
                $title,
                'c',
                $customerId
            );
        }
        return count($results) === 1 ? $results[0] : $results;
    } catch (Throwable $error) {
        error_log("Order-admin customer push failed for customer {$customerId}: " . $error->getMessage());
        logPushDeliveryAttempt('c', $customerId, null, $title, $message, 'lookup_error', null, null, $error->getMessage());
        return false;
    }
}

function orderadminNotifyAppUser($userId, $message, $title = 'ORI : Order Update')
{
    $userId = (int) $userId;
    if ($userId <= 0) {
        return false;
    }

    try {
        $subscriptions = R::getAll(
            'SELECT uuid FROM push_client WHERE `type` = ? AND id = ?',
            ['a', $userId]
        );
        if (!$subscriptions) {
            error_log("No push subscription found for app user {$userId}.");
            logPushDeliveryAttempt('a', $userId, null, $title, $message, 'no_subscription');
            return false;
        }

        $results = [];
        foreach ($subscriptions as $subscription) {
            $results[] = orderadminSendPush(
                $subscription['uuid'],
                $message,
                $title,
                'a',
                $userId
            );
        }
        return count($results) === 1 ? $results[0] : $results;
    } catch (Throwable $error) {
        error_log("Could not notify app user {$userId}: " . $error->getMessage());
        logPushDeliveryAttempt('a', $userId, null, $title, $message, 'lookup_error', null, null, $error->getMessage());
        return false;
    }
}

function orderadminNotifyDeliveryStaffUser($userId, $message, $title = 'ORI : Delivery Assignment')
{
    return orderadminNotifyAppUser($userId, $message, $title);
}

function orderadminNotifyUsersForTemplate(
    $templateName,
    $message,
    $title = 'ORI : Order Update',
    $excludedUserIds = []
)
{
    $templateName = trim((string) $templateName);
    if ($templateName === '') {
        return 0;
    }
    // Preserve event keys while matching the labels stored in notification_template.
    $templateNames = [
        'customer_pending_order' => 'Customer Order',
        'confirm_order' => 'Confirmed Order',
        'assigned_order' => 'Assigned Order',
        'collected_order' => 'Collected Order',
        'completed_delivery_order' => 'Completed Delivery Order',
    ];
    $databaseTemplateName = isset($templateNames[$templateName])
        ? $templateNames[$templateName]
        : $templateName;

    try {
        $users = R::getAll(
            'SELECT DISTINCT u.id
             FROM sys_user u
             INNER JOIN user_notification_setting uns
               ON uns.user_id = u.id
              AND uns.is_enabled = 1
             INNER JOIN notification_template nt
               ON nt.id = uns.template_id
              AND nt.name IN (?, ?)
             WHERE u.order_notification = 1',
            [$templateName, $databaseTemplateName]
        );

        if (!$users) {
            error_log("No order-admin app users have an enabled '{$templateName}' setting.");
            return 0;
        }

        $excludedUserIds = array_fill_keys(array_values(array_filter(
            array_map('intval', (array) $excludedUserIds),
            function ($userId) {
                return $userId > 0;
            }
        )), true);
        $notified = 0;
        foreach ($users as $user) {
            $userId = (int) $user['id'];
            if (isset($excludedUserIds[$userId])) {
                continue;
            }
            if (orderadminNotifyAppUser($userId, $message, $title) !== false) {
                $notified++;
            }
        }
        return $notified;
    } catch (Throwable $error) {
        error_log("Could not notify users for template '{$templateName}': " . $error->getMessage());
        return false;
    }
}

function orderadminGetInvoiceItemProductNames($invoiceItemIds)
{
    $invoiceItemIds = array_values(array_unique(array_filter(
        array_map('intval', (array) $invoiceItemIds),
        function ($id) {
            return $id > 0;
        }
    )));
    if (!$invoiceItemIds) {
        return [];
    }

    try {
        $placeholders = implode(',', array_fill(0, count($invoiceItemIds), '?'));
        $rows = R::getAll(
            "SELECT DISTINCT COALESCE(NULLIF(TRIM(ii.name), ''), p.name) AS product_name
             FROM invoice_item ii
             LEFT JOIN product_variance pv ON pv.id = ii.product_variance_id
             LEFT JOIN product p ON p.id = COALESCE(NULLIF(ii.product_id, 0), pv.product_id)
             WHERE ii.id IN ($placeholders)
             ORDER BY product_name",
            $invoiceItemIds
        );

        $names = [];
        foreach ($rows as $row) {
            $name = isset($row['product_name']) ? trim((string) $row['product_name']) : '';
            if ($name !== '') {
                $names[] = $name;
            }
        }
        return $names;
    } catch (Throwable $error) {
        error_log('Order-admin could not load invoice item product names: ' . $error->getMessage());
        return [];
    }
}

function orderadminFormatNotificationProductNames($productNames, $limit = 12)
{
    $names = [];
    foreach ((array) $productNames as $productName) {
        if (!is_scalar($productName)) {
            continue;
        }
        $productName = trim((string) $productName);
        if ($productName !== '') {
            $names[] = $productName;
        }
    }
    $names = array_values(array_unique($names));
    if (!$names) {
        return '';
    }

    $visibleNames = array_slice($names, 0, max(1, (int) $limit));
    $formattedNames = implode(', ', $visibleNames);
    $remainingCount = count($names) - count($visibleNames);
    if ($remainingCount > 0) {
        $formattedNames .= ' and ' . $remainingCount . ' more';
    }
    return $formattedNames;
}

function orderadminGetDeliveryStaffUserId($staffName)
{
    $staffName = trim((string) $staffName);
    if ($staffName === '') {
        return 0;
    }

    try {
        return (int) R::getCell(
            "SELECT user_id
             FROM staff_salary
             WHERE category = 'Delivery Staff' AND name = ? AND user_id IS NOT NULL
             ORDER BY id DESC
             LIMIT 1",
            [$staffName]
        );
    } catch (Throwable $error) {
        error_log("Could not look up order-admin app user for delivery staff '{$staffName}': " . $error->getMessage());
        return 0;
    }
}

function orderadminNotifyDeliveryStaff(
    $staffName,
    $message,
    $title = 'ORI : Delivery Assignment',
    $userId = null
)
{
    $staffName = trim((string) $staffName);
    if ($staffName === '') {
        return false;
    }

    try {
        $userId = $userId === null ? orderadminGetDeliveryStaffUserId($staffName) : (int) $userId;
        if ($userId <= 0) {
            error_log("No app user is linked to delivery staff '{$staffName}'.");
            return false;
        }

        return orderadminNotifyDeliveryStaffUser($userId, $message, $title);
    } catch (Throwable $error) {
        error_log("Could not notify delivery staff '{$staffName}': " . $error->getMessage());
        logPushDeliveryAttempt('a', null, null, $title, $message, 'lookup_error', null, null, $error->getMessage());
        return false;
    }
}

function orderadminNotifyAssignedDeliveryStaffForInvoiceItems(
    $invoiceItemIds,
    $message,
    $title = 'ORI : Delivery Update',
    $includeProductNames = false
)
{
    $invoiceItemIds = array_values(array_unique(array_filter(
        array_map('intval', (array) $invoiceItemIds),
        function ($id) {
            return $id > 0;
        }
    )));
    if (!$invoiceItemIds) {
        return 0;
    }

    try {
        $placeholders = implode(',', array_fill(0, count($invoiceItemIds), '?'));
        $staffRows = R::getAll(
            "SELECT DISTINCT
                ii.assigned_to AS staff_name,
                (
                    SELECT ss.user_id
                    FROM staff_salary ss
                    WHERE ss.category = 'Delivery Staff'
                      AND ss.name = TRIM(ii.assigned_to)
                      AND ss.user_id IS NOT NULL
                    ORDER BY ss.id DESC
                    LIMIT 1
                ) AS user_id
             FROM invoice_item ii
             WHERE ii.id IN ($placeholders)
               AND ii.assigned_to IS NOT NULL
               AND TRIM(ii.assigned_to) <> ''",
            $invoiceItemIds
        );

        $productNamesByUser = [];
        if ($includeProductNames) {
            try {
                $productRows = R::getAll(
                    "SELECT
                        (
                            SELECT ss.user_id
                            FROM staff_salary ss
                            WHERE ss.category = 'Delivery Staff'
                              AND ss.name = TRIM(ii.assigned_to)
                              AND ss.user_id IS NOT NULL
                            ORDER BY ss.id DESC
                            LIMIT 1
                        ) AS user_id,
                        COALESCE(NULLIF(TRIM(ii.name), ''), p.name) AS product_name
                     FROM invoice_item ii
                     LEFT JOIN product_variance pv ON pv.id = ii.product_variance_id
                     LEFT JOIN product p ON p.id = COALESCE(NULLIF(ii.product_id, 0), pv.product_id)
                     WHERE ii.id IN ($placeholders)
                       AND ii.assigned_to IS NOT NULL
                       AND TRIM(ii.assigned_to) <> ''",
                    $invoiceItemIds
                );
                foreach ($productRows as $productRow) {
                    $userId = (int) $productRow['user_id'];
                    $productName = isset($productRow['product_name'])
                        ? trim((string) $productRow['product_name'])
                        : '';
                    if ($userId > 0 && $productName !== '') {
                        $productNamesByUser[$userId][] = $productName;
                    }
                }
            } catch (Throwable $error) {
                error_log('Order-admin could not load assigned product names for delivery staff: ' . $error->getMessage());
            }
        }

        $sent = 0;
        $notifiedUserIds = [];
        foreach ($staffRows as $staffRow) {
            $userId = (int) $staffRow['user_id'];
            if ($userId <= 0) {
                error_log("No app user is linked to assigned delivery staff '{$staffRow['staff_name']}'.");
                continue;
            }
            if (isset($notifiedUserIds[$userId])) {
                continue;
            }
            $notifiedUserIds[$userId] = true;

            $staffMessage = $message;
            if ($includeProductNames && isset($productNamesByUser[$userId])) {
                $productList = orderadminFormatNotificationProductNames($productNamesByUser[$userId]);
                if ($productList !== '') {
                    $staffMessage = rtrim(rtrim($staffMessage), '.') . ' Products: ' . $productList . '.';
                }
            }
            if (orderadminNotifyDeliveryStaffUser($userId, $staffMessage, $title) !== false) {
                $sent++;
            }
        }
        return $sent;
    } catch (Throwable $error) {
        error_log('Could not notify assigned delivery staff: ' . $error->getMessage());
        logPushDeliveryAttempt('a', null, null, $title, $message, 'lookup_error', null, null, $error->getMessage());
        return false;
    }
}

function orderadminNotifyInvoiceItemCustomers(
    $invoiceItemIds,
    $message,
    $title = 'ORI : Order Update',
    $includeProductNames = false
)
{
    $invoiceItemIds = array_values(array_unique(array_filter(
        array_map('intval', (array) $invoiceItemIds),
        function ($id) {
            return $id > 0;
        }
    )));
    if (!$invoiceItemIds) {
        return 0;
    }

    try {
        $placeholders = implode(',', array_fill(0, count($invoiceItemIds), '?'));
        $customers = R::getAll(
            "SELECT DISTINCT i.customer_id
             FROM invoice_item ii
             INNER JOIN invoice i ON i.id = ii.invoice_id
             WHERE ii.id IN ($placeholders)",
            $invoiceItemIds
        );
        $productNamesByCustomer = [];
        if ($includeProductNames) {
            try {
                $productRows = R::getAll(
                    "SELECT i.customer_id,
                            COALESCE(NULLIF(TRIM(ii.name), ''), p.name) AS product_name
                     FROM invoice_item ii
                     INNER JOIN invoice i ON i.id = ii.invoice_id
                     LEFT JOIN product_variance pv ON pv.id = ii.product_variance_id
                     LEFT JOIN product p ON p.id = COALESCE(NULLIF(ii.product_id, 0), pv.product_id)
                     WHERE ii.id IN ($placeholders)",
                    $invoiceItemIds
                );
                foreach ($productRows as $productRow) {
                    $customerId = (int) $productRow['customer_id'];
                    $productName = isset($productRow['product_name'])
                        ? trim((string) $productRow['product_name'])
                        : '';
                    if ($customerId > 0 && $productName !== '') {
                        $productNamesByCustomer[$customerId][] = $productName;
                    }
                }
            } catch (Throwable $error) {
                error_log('Order-admin could not load customer invoice item product names: ' . $error->getMessage());
            }
        }

        $sent = 0;
        foreach ($customers as $customer) {
            $customerMessage = $message;
            $customerId = (int) $customer['customer_id'];
            if (isset($productNamesByCustomer[$customerId])) {
                $productList = orderadminFormatNotificationProductNames($productNamesByCustomer[$customerId]);
                if ($productList !== '') {
                    $customerMessage = rtrim(rtrim($customerMessage), '.') . ' Products: ' . $productList . '.';
                }
            }
            if (orderadminNotifyCustomer($customerId, $customerMessage, $title) !== false) {
                $sent++;
            }
        }
        return $sent;
    } catch (Throwable $error) {
        error_log('Order-admin invoice-customer push failed: ' . $error->getMessage());
        return false;
    }
}

function editDeleteLink($id, $print = false)
{
    return editLink($id, $print) . deleteLink($id, $print);
}

function editLink($id, $print = false)
{
    global $get;
    $page = isset($get->page) ? (string) $get->page : '';
    $link = mlink("<span class='btn btn-primary btn-sm'>Edit</span>", $page, 'edit', (int) $id);
    if ($print) {
        print $link;
    } else {
        return $link;
    }
}

function deleteLink($id, $print = false)
{
    $link = "<a class='btn btn-danger btn-sm' data-bs-toggle='modal' data-bs-target='#delMoal' onclick='del($id)'>Delete</a>";
    if ($print) {
        print $link;
    } else {
        return $link;
    }
}
// function mlink($link)
// {
//     return PAGE . "/$link";
// }
function banner(){
    
}
function p_image($section, $default = '', $options = [])
{
    print ROOT . getContent($section, $default, 'image', $options);
}
function p_text($section, $default = '', $options = [])
{
    print getContent($section, $default, 'text', $options);
}
function p_largetext($section, $default = '', $options = [])
{
    print getContent($section, $default, 'largetext', $options);
}
function getContent($section, $default = '', $type = '', $options = [])
{
    $options = (object) $options;
    if (!h($options, 'page')) {
        $options->page = PAGE;
    }
    $content = R::findOne("content", "page=? AND section=? AND content_type=?", [$options->page, $section, $type]);
    if ($content == null && !empty($default)) {
        $content = R::dispense("content");
        $content->page = $options->page;
        $content->section = $section;
        $content->content = $default;
        $content->content_type = $type;
        R::store($content);
    }
    return $content->content;
}
function h($options, $key)
{
    return isset($options->$key) && !empty($options->$key);
}
function mkdir3($path)
{
    $dirs = explode("/", $path);
    $cur_path = "";
    foreach ($dirs as $dir) {
        $cur_path = $cur_path == "" ? "$dir" : "$cur_path/$dir";
        if (!file_exists($cur_path)) {
            mkdir($cur_path);
        }
    }
}

function ext2($filename)
{
    $filename = trim($filename);
    $ext = '';
    $len = 2;
    while (!strpos("a" . $ext, ".")) {
        $ext = substr($filename, strlen($filename) - $len++);
        if ($len > 12) {
            $ext = '';
            break;
        }
    }
    return $ext;
}

/*
    <div class="col-md-6">
      <div class="form-floating mb-0">
        <input type="email" class="form-control" id="floatingInput" placeholder="Email address" />
        <label for="floatingInput">Email address</label>
      </div>
    </div>
    <div class="col-md-6">
      <div class="form-floating mb-0">
        <input type="password" class="form-control" id="floatingPassword" placeholder="Password" />
        <label for="floatingPassword">Password</label>
      </div>
    </div>
*/

//form-floating mb-0
function buildForm($formItems = [], $_class='form-group')
{
    $form = "";
    foreach ($formItems as $key => $fi) {
        $class = isset($fi['class']) ? $fi['class'] : $_class;
        if ($fi['type'] == 'text') {
            $form .= "<div class='col-{$fi['col']}'>
                <div class='$class'>
                    <label for='$key'>{$fi['label']}</label>
                    <input type='text' id='$key' class='form-control' name='$key' value='{$fi['value']}'>
                </div>
            </div>";
        } elseif ($fi['type'] == 'textarea') {
            $form .= "<div class='col-{$fi['col']}'>
                <div class='$class'>
                    <label for='$key'>{$fi['label']}</label>
                    <textarea id='$key' type='text' class='form-control' name='$key'>{$fi['value']}</textarea>
                </div>
            </div>";
        } elseif ($fi['type'] == 'dropdown') {
            $form .= "<div class='col-{$fi['col']}'>
                <div class='$class'>
                    <label for='$key'>{$fi['label']}</label>
                    ";
                    $form .= "<select name='$key' id='$key' class='form-control'>";
            if (isset($fi['table'])) {
                $valueField = isset($fi['valueField']) ? $fi['valueField'] : 'id';
                $textField = isset($fi['textField']) ? $fi['textField'] : 'name';
                $opts = R::find($fi['table']);
                foreach ($opts as $key => $op) {
                    $form .= "<option value='". $op->$valueField . "'";
                    if ($fi['value'] == $op->$valueField) {
                        $form .= " selected ";
                    }
                    $form .= ">{$op->$textField}</option>";
                }
            } else {
                foreach ($fi['options'] as $key => $op) {
                    $form .= "<option value='$op'";
                    if ($fi['value'] == $op) {
                        $form .= " selected ";
                    }
                    $form .= ">$op</option>";
                }
            }
            $form .= "</select>";
            $form .= "
                </div>
            </div>";
        } elseif ($fi['type'] == 'image') {
            $form .= "<div class='col-{$fi['col']}'>
                <div class='text-center'>
                    <label>{$fi['label']}</label><br>
                    <button type='button' id='pickImageBtn' class='btn btn-outline-primary mb-3'>Choose Photo</button>
                    <input id='$key' type='file' accept='image/*' name='$key' style='display:none;'>";
            if ($fi['value']) {
                $form .= "<br><img src='" . ROOT . "/{$fi['value']}' height='200px' style='margin-top:10px;'>";
            }
            $form .= "</div>
            </div>";
        } elseif ($fi['type'] == 'buttons') {
            $form .= "<div class='col-{$fi['col']}'>";
            foreach($fi['options'] as $opt) $form .=  "<button class='$class' type='button'>{$opt}</button>";
            $form .= "</div>";
        } elseif ($fi['type'] == 'radios') {
            $form .= "<div class='col-{$fi['col']}'>";
            foreach($fi['options'] as $opt) $form .=  "<div class='radio-label'><input name='$key' class='$class' type='radio' value='$opt'><span>{$opt}</span></div>";
            $form .= "</div>";
        } elseif ($fi['type'] == 'radio') {
            $form .= "<div class='col-{$fi['col']}'>";
            foreach($fi['options'] as $opt) $form .=  "<input name='$key' class='$class' type='radio' value='$opt'>{$opt}".space(3);
            $form .= "</div>";
        } elseif ($fi['type'] == 'date2') {
            $form .= "<div class='col-{$fi['col']}'>
                <label for='$key'>{$fi['label']}</label><br>
                ".dateSelector($key)."
            </div>";
        } else{
            $form .= "<div class='col-{$fi['col']}'>
                <div class='$class'>
                    <label for='$key'>{$fi['label']}</label>
                    <input type='{$fi['type']}' class='form-control' name='$key' id='$key' value='{$fi['value']}'>
                </div>
            </div>";
        }
    }
    return $form;
}


function nf2($amount){
    // if($amount)
}
function dp($name='date', $date = false, $min = false){
    return "<input type='date' name='$name' class='form-control form-control-fluid dp w120' value='$date' ".($min? "min='$min'":"").">";
}
function mf($month){
    return date("M Y", strtotime("{$month}-01"));
}

function dp2($name='date', $date = false){
    return "<input type='date' name='$name' class='datepicker form-control form-control-fluid' value='$date'>";
}

function isUserIn($users = []){
    if(uid() == 1) return true;
    return in_array(strtolower(username()), $users);
}

function isUserIn2($users = []){
    return in_array(username(), $users);
    // return in_array('lemon', $users);
}


function getAccountsWithChild($select = '', $parent = 0, $depth = 0, $group = false, $account_selection_only = false) {
    if(!$parent){
        $filter = "parent IS NULL";
    } else{
        $filter = "parent = $parent";
    }
    $options = "";
    $categories = select("*", "expense_account", $filter);
    if ($categories->num_rows) {
        while ($category = mysqli_fetch_object($categories)) {
            $subOptions = getAccountsWithChild($select, $category->id, $depth + 1, $group, $account_selection_only);
            if ($group && $subOptions != "") {
                $options .= "<optgroup label='" . space($depth * 3) . "$category->name' disabled></optgroup>" . $subOptions;
            } else {
                $options .= "<option value='$category->id' data-code='$category->fullcode'";
                if ($select == $category->id) {
                    $options .= " selected";
                }
                if($account_selection_only){
                    if($category->has_child){
                        $options .= " disabled";        
                    }
                }
                $options .= ">" . space($depth * 3) . "$category->name</option>" . $subOptions;
            }
        }
    }
    return $options;
}
function getImageOrPlaceholder($imagePath, $productName = '')
    {
        $imagePath = "http://43.216.235.55/store/{$imagePath}";

        return str_replace('http://43.216.235.55/store/http://43.216.235.55/store/uploads/', 'http://43.216.235.55/store/uploads/', $imagePath);
        if (file_exists($imagePath)) {
            return $imagePath;
        }
        // Return a placeholder image URL or data URI
        return 'data:image/svg+xml;base64,' . base64_encode('
            <svg width="100" height="100" xmlns="http://www.w3.org/2000/svg">
                <rect width="100" height="100" fill="#e5e7eb"/>
                <text x="50" y="45" font-family="Arial" font-size="10" fill="#6b7280" text-anchor="middle">No Image</text>
                <text x="50" y="60" font-family="Arial" font-size="8" fill="#9ca3af" text-anchor="middle">' . htmlspecialchars(substr($productName, 0, 12)) . '</text>
            </svg>
        ');
    }

function orderadminDashboardItems()
{
    return [
        // Row 1
        ['label' => 'Petty Cash', 'icon' => 'currency-dollar', 'page' => 'petty_cash'],
        ['label' => 'Supplier', 'icon' => 'user-add', 'page' => 'supplier_add'],
        ['label' => 'Cus Due', 'icon' => 'cash', 'page' => 'customer_due'],
        ['label' => 'Customer', 'icon' => 'shopping-cart', 'page' => 'customer'],
        // Row 2
        ['label' => 'Expenses', 'icon' => 'receipt-tax', 'page' => 'expenses'],
        ['label' => 'Product +', 'icon' => 'plus-circle', 'page' => 'product_add'],
        ['label' => 'Pending Order', 'icon' => 'clipboard', 'page' => 'customer_order'],
        ['label' => 'Confirmed Order', 'icon' => 'view-list', 'page' => 'order'],
        // Row 3
        ['label' => 'Daily Sales', 'icon' => 'chart-bar', 'page' => 'daily_sales'],
        ['label' => 'File Manager', 'icon' => 'credit-card', 'page' => 'file'],
        ['label' => 'Supplier Due', 'icon' => 'user-circle', 'page' => 'supplier_due'],
        ['label' => 'Assigned Order', 'icon' => 'view-list', 'page' => 'collect'],
        // Row 4
        ['label' => 'Daily Order', 'icon' => 'document-text', 'page' => 'daily_order'],
        ['label' => 'CnR Report', 'icon' => 'clipboard-list', 'page' => 'cnr'],
        ['label' => 'Pending Order', 'icon' => 'clipboard', 'page' => 'pending_order'],
        ['label' => 'Out for Delivery', 'icon' => 'clipboard', 'page' => 'delivery_status'],
        ['label' => 'Permission', 'icon' => 'admin_panel_settings', 'page' => 'permission', 'admin_only' => true],
    ];
}

function orderadminDashboardIcon($alias)
{
    $map = [
        'view-grid' => 'dashboard', 'currency-dollar' => 'payments', 'document-text' => 'assignment',
        'chart-bar' => 'attach_money', 'archive' => 'inventory_2', 'shopping-bag' => 'shopping_bag',
        'user-add' => 'person_add', 'plus-circle' => 'add_box', 'user-circle' => 'account_balance_wallet',
        'clipboard-list' => 'bar_chart', 'clipboard' => 'pending_actions', 'receipt-tax' => 'money_off',
        'cash' => 'receipt_long', 'credit-card' => 'payments', 'users' => 'shopping_cart',
        'shopping-cart' => 'group', 'view-list' => 'format_list_bulleted',
        'admin_panel_settings' => 'admin_panel_settings',
    ];
    return isset($map[$alias]) ? $map[$alias] : 'apps';
}

function orderadminIsAdministrator($userId = null)
{
    $userId = $userId === null ? (int) uid() : (int) $userId;
    if ($userId === 1) {
        return true;
    }

    $user = R::load('sys_user', $userId);
    $username = isset($user->u_username) ? strtolower(trim($user->u_username)) : '';
    if ($username === 'superadmin' || (function_exists('isUserIn') && isUserIn(['superadmin']))) {
        return true;
    }

    $role = R::findOne('sys_role', 'id = (SELECT ur_role_id FROM sys_user_role WHERE ur_user_id = ? LIMIT 1)', [$userId]);
    if (!$role) {
        return false;
    }

    $roleName = strtolower(trim(isset($role->r_name) ? $role->r_name : ''));
    $roleCode = strtolower(trim(isset($role->code) ? $role->code : ''));
    return in_array($roleName, ['admin', 'administrator', 'super admin', 'superadmin'], true)
        || in_array($roleCode, ['admin', 'administrator', 'superadmin'], true);
}

function orderadminEnsureDashboardPermissionTable()
{
    global $c;
    static $ensured = false;
    if ($ensured || !isset($c)) {
        return $ensured;
    }

    $sql = "CREATE TABLE IF NOT EXISTS `sys_user_dashboard_permission` (
        `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
        `user_id` int(10) unsigned NOT NULL,
        `dashboard_page` varchar(64) NOT NULL,
        `enabled` tinyint(1) unsigned NOT NULL DEFAULT 0,
        PRIMARY KEY (`id`),
        UNIQUE KEY `user_dashboard_page` (`user_id`, `dashboard_page`),
        KEY `dashboard_permission_user` (`user_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=latin1";
    $ensured = (bool) $c->query($sql);
    return $ensured;
}

function orderadminSeedAdminDashboardPermissions()
{
    global $c;
    if (!orderadminEnsureDashboardPermissionTable() || !isset($c)) {
        return;
    }

    if (num_rows('id', 'sys_user_dashboard_permission', 'user_id=1') !== 0) {
        return;
    }

    foreach (orderadminDashboardItems() as $item) {
        $page = mysqli_real_escape_string($c, $item['page']);
        $c->query("INSERT IGNORE INTO `sys_user_dashboard_permission` (`user_id`, `dashboard_page`, `enabled`) VALUES (1, '$page', 1)");
    }
}

function orderadminDashboardPermissions($userId)
{
    global $c;
    $permissions = [];
    if (!orderadminEnsureDashboardPermissionTable() || !isset($c)) {
        return $permissions;
    }

    $userId = (int) $userId;
    $result = $c->query("SELECT dashboard_page, enabled FROM `sys_user_dashboard_permission` WHERE user_id=$userId");
    if ($result) {
        while ($row = mysqli_fetch_assoc($result)) {
            $permissions[$row['dashboard_page']] = (int) $row['enabled'] === 1;
        }
    }
    return $permissions;
}

function orderadminVisibleDashboardItems($userId)
{
    $permissions = orderadminDashboardPermissions($userId);
    $hasConfiguration = count($permissions) > 0;
    $items = [];
    foreach (orderadminDashboardItems() as $item) {
        if (!empty($item['admin_only']) && !orderadminIsAdministrator($userId)) {
            continue;
        }
        if ($hasConfiguration && (!isset($permissions[$item['page']]) || !$permissions[$item['page']])) {
            continue;
        }
        $items[] = $item;
    }
    return $items;
}
