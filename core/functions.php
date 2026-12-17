<?php
require_once __DIR__ . '/customer_balance.php';
require_once __DIR__ . '/push_delivery_log.php';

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

if (!function_exists('ensureMysqlColumn')) {
    function ensureMysqlColumn($table, $column, $definition)
    {
        global $c;

        $table = preg_replace('/[^A-Za-z0-9_]/', '', $table);
        $column = preg_replace('/[^A-Za-z0-9_]/', '', $column);
        $definition = trim((string) $definition);
        if (!$table || !$column || !$definition || !isset($c)) {
            return false;
        }

        $check = $c->query("SHOW COLUMNS FROM `$table` LIKE '$column'");
        if ($check && $check->num_rows > 0) {
            return true;
        }

        return (bool) $c->query("ALTER TABLE `$table` ADD `$column` $definition");
    }
}


function notifyUsers($message, $title = "ORI : Customer Order")
{
    $users = R::find('sys_user', 'order_notification=1');
    foreach ($users as $user) {
        $subscriptions = R::getAll(
            'SELECT uuid FROM push_client WHERE `type` = ? AND id = ?',
            ['a', (int) $user->id]
        );
        if (!$subscriptions) {
            logPushDeliveryAttempt('a', (int) $user->id, null, $title, $message, 'no_subscription');
            continue;
        }

        foreach ($subscriptions as $subscription) {
            sendPush($subscription['uuid'], $message, $title, 'a', (int) $user->id);
        }
    }
}

function sendPush($tag, $message, $title = "ORI : Customer Order", $recipientType = null, $recipientId = null)
{
    $queueId = queuePushDelivery($recipientType, $recipientId, $tag, $title, $message);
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

function sendCustomerPush($customerId, $message, $title = "ORI : Order Update")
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
            $result = sendPush($subscription['uuid'], $message, $title, 'c', $customerId);
            $results[] = $result;
        }
        return count($results) === 1 ? $results[0] : $results;
    } catch (Throwable $error) {
        error_log("Customer push failed for customer {$customerId}: " . $error->getMessage());
        logPushDeliveryAttempt(
            'c',
            $customerId,
            null,
            $title,
            $message,
            'lookup_error',
            null,
            null,
            $error->getMessage()
        );
        return false;
    }
}

function sendPushToUser($userId, $message, $title = "ORI : Order Update")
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
            error_log("No OneSignal subscription found for user {$userId}.");
            logPushDeliveryAttempt('a', $userId, null, $title, $message, 'no_subscription');
            return false;
        }

        $results = [];
        foreach ($subscriptions as $subscription) {
            $results[] = sendPush($subscription['uuid'], $message, $title, 'a', $userId);
        }
        return count($results) === 1 ? $results[0] : $results;
    } catch (Throwable $error) {
        error_log("User push failed for user {$userId}: " . $error->getMessage());
        logPushDeliveryAttempt(
            'a',
            $userId,
            null,
            $title,
            $message,
            'lookup_error',
            null,
            null,
            $error->getMessage()
        );
        return false;
    }
}

function sendPushToUsersForTemplate(
    $templateName,
    $message,
    $title = "ORI : Order Update",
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
            logPushDeliveryAttempt(
                'a',
                null,
                null,
                $title,
                $message,
                'no_recipients',
                null,
                null,
                "No enabled user setting matched template '{$templateName}'."
            );
            error_log("No app users have an enabled '{$templateName}' setting.");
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
            if (sendPushToUser($userId, $message, $title) !== false) {
                $notified++;
            }
        }
        return $notified;
    } catch (Throwable $error) {
        logPushDeliveryAttempt(
            'a',
            null,
            null,
            $title,
            $message,
            'lookup_error',
            null,
            null,
            $error->getMessage()
        );
        error_log("Could not notify users for template '{$templateName}': " . $error->getMessage());
        return false;
    }
}

function getInvoiceItemProductNames($invoiceItemIds)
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
        error_log('Could not load product names for invoice items: ' . $error->getMessage());
        return [];
    }
}

function formatOrderNotificationProductNames($productNames, $limit = 12)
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

function getDeliveryStaffAppUserId($staffName)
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
        error_log("Could not look up app user for delivery staff '{$staffName}': " . $error->getMessage());
        return 0;
    }
}

function sendPushToDeliveryStaff(
    $staffName,
    $message,
    $title = "ORI : Delivery Assignment",
    $userId = null
)
{
    $staffName = trim((string) $staffName);
    if ($staffName === '') {
        return false;
    }

    try {
        $userId = $userId === null ? getDeliveryStaffAppUserId($staffName) : (int) $userId;
        if ($userId <= 0) {
            error_log("No app user is linked to delivery staff '{$staffName}'.");
            return false;
        }

        return sendPushToUser($userId, $message, $title);
    } catch (Throwable $error) {
        error_log("Could not notify delivery staff '{$staffName}': " . $error->getMessage());
        return false;
    }
}

function sendPushToAssignedDeliveryStaffForInvoiceItems(
    $invoiceItemIds,
    $message,
    $title = "ORI : Delivery Update",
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
                error_log('Could not load assigned product names for delivery staff: ' . $error->getMessage());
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
                $productList = formatOrderNotificationProductNames($productNamesByUser[$userId]);
                if ($productList !== '') {
                    $staffMessage = rtrim(rtrim($staffMessage), '.') . ' Products: ' . $productList . '.';
                }
            }
            if (sendPushToUser($userId, $staffMessage, $title) !== false) {
                $sent++;
            }
        }
        return $sent;
    } catch (Throwable $error) {
        error_log('Could not notify assigned delivery staff: ' . $error->getMessage());
        return false;
    }
}

function sendCustomerPushForInvoiceItems(
    $invoiceItemIds,
    $message,
    $title = "ORI : Order Update",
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
                error_log('Could not load customer invoice item product names: ' . $error->getMessage());
            }
        }

        $sent = 0;
        foreach ($customers as $customer) {
            $customerMessage = $message;
            $customerId = (int) $customer['customer_id'];
            if (isset($productNamesByCustomer[$customerId])) {
                $productList = formatOrderNotificationProductNames($productNamesByCustomer[$customerId]);
                if ($productList !== '') {
                    $customerMessage = rtrim(rtrim($customerMessage), '.') . ' Products: ' . $productList . '.';
                }
            }
            if (sendCustomerPush($customerId, $customerMessage, $title) !== false) {
                $sent++;
            }
        }
        return $sent;
    } catch (Throwable $error) {
        error_log("Could not notify invoice customers: " . $error->getMessage());
        return false;
    }
}


function convertPdfToImages(string $pdfFilename, string $outputName)
{
    $pdfPath = __DIR__ . '/' . $pdfFilename;
    $outputBase = __DIR__ . '/' . $outputName;
    $pdftoppm = 'C:\\poppler\\Library\\bin\\pdftoppm.exe'; // Use your actual path

    if (!file_exists($pdfPath)) {
        throw new Exception("PDF file not found: $pdfPath");
    }

    $cmd = "\"$pdftoppm\" -jpeg \"$pdfPath\" \"$outputBase\" 2>&1";
    $output = shell_exec($cmd);

    // Output files will be: outputName-1.jpg, outputName-2.jpg, etc.
    $generatedFiles = glob($outputBase . '-*.jpg');

    // Optionally rename them to remove the -1/-2 suffix if only one page
    if (count($generatedFiles) === 1) {
        $finalName = __DIR__ . '/' . $outputName . '.jpg';
        rename($generatedFiles[0], $finalName);
        return [$finalName];
    }

    return $generatedFiles;
}



function accountEntry($accountid, $particulars, $amount, $type, $data = [])
{
    global $branch_id;
    $data = (object) $data;
    $entry = R::dispense("expense_account_entry");
    $accountpath = $accountid ? getFieldValue("expense_account", "path", "id=$accountid") : '';
    $entry->accountid = $accountid;
    $entry->amount = $amount;
    $entry->branch_id = $branch_id;
    $entry->particulars = $particulars;
    $entry->tran_type = $type;
    if (isset($data->remarks))
        $entry->remarks = $data->remarks;
    if (isset($data->entry_type))
        $entry->entry_type = $data->entry_type;
    if (isset($data->entry_id))
        $entry->entry_id = $data->entry_id;
    if (isset($data->url))
        $entry->url = $data->url;
    if (isset($data->month))
        $entry->month = $data->month;
    if (isset($data->hotel))
        $entry->hotel = $data->hotel;
    if (isset($data->bank) && nn($data->bank))
        $entry->bank = $data->bank;
    if (isset($data->expense_date))
        $entry->expense_date = $data->expense_date;
    if (isset($data->payment_method))
        $entry->payment_method = $data->payment_method;
    $entry->entry_by = uid();
    $entry->entry_time = now();
    $entry->accountpath = $accountpath;

    R::store($entry);
    return $entry;
}

function addLink($print = true)
{
    $link = '<div class="col-6 text-right right">' . mbutton('Add', PAGE, 'add', false, 'primary') . '</div>';
    if ($print) {
        print $link;
    } else {
        return $link;
    }
}

function editDeleteLink($id, $print = false)
{
    return editLink($id, $print) . deleteLink($id, $print);
}

function editLink($id, $print = false)
{
    $link = str_replace(
        "class='btn btn-primary'",
        "class='btn btn-primary btn-sm'",
        mbutton('Edit', PAGE, 'edit', $id, 'primary')
    );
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
function banner()
{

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
function buildForm($formItems = [], $_class = 'form-group')
{
    $form = "";
    foreach ($formItems as $key => $fi) {
        $class = isset($fi['class']) ? $fi['class'] : $_class;
        $required = !empty($fi['required']) ? " required" : "";
        $requiredFile = (!empty($fi['required']) && empty($fi['value'])) ? " required" : "";
        if ($fi['type'] == 'text') {
            $form .= "<div class='col-{$fi['col']}'>
                <div class='$class'>
                    <label for='$key'>{$fi['label']}</label>
                    <input type='text' id='$key' class='form-control' name='$key' value='{$fi['value']}'{$required}>
                </div>
            </div>";
        } elseif ($fi['type'] == 'textarea') {
            $form .= "<div class='col-{$fi['col']}'>
                <div class='$class'>
                    <label for='$key'>{$fi['label']}</label>
                    <textarea id='$key' type='text' class='form-control' name='$key'{$required}>{$fi['value']}</textarea>
                </div>
            </div>";
        } elseif ($fi['type'] == 'dropdown') {
            $form .= "<div class='col-{$fi['col']}'>
                <div class='$class'>
                    <label for='$key'>{$fi['label']}</label>
                    ";
            $form .= "<select name='$key' id='$key' class='form-control'{$required}>";
            if (isset($fi['table'])) {
                $valueField = isset($fi['valueField']) ? $fi['valueField'] : 'id';
                $textField = isset($fi['textField']) ? $fi['textField'] : 'name';
                $filter = isset($fi['filter']) ? $fi['filter'] : '';
                $sort = isset($fi['sort']) ? $fi['sort'] : '';
                if ($filter) {
                    $opts = R::find($fi['table'], $filter . ($sort ? " ORDER BY $sort" : ""));
                } else {
                    $opts = R::find($fi['table'] . ($sort ? "1 = 1 ORDER BY $sort" : ""));
                }
                foreach ($opts as $key => $op) {
                    $form .= "<option value='" . $op->$valueField . "'";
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
                    <label for='$key'>{$fi['label']}</label>
                    <input id='$key' type='file' accept='image/*' name='$key'{$requiredFile}>";
            if ($fi['value']) {
                $form .= "<img src='" . ROOT . "/{$fi['value']}' height='200px'>";
            }
            $form .= "</div>
            </div>";
        } elseif ($fi['type'] == 'buttons') {
            $form .= "<div class='col-{$fi['col']}'>";
            foreach ($fi['options'] as $opt)
                $form .= "<button class='$class' type='button'>{$opt}</button>";
            $form .= "</div>";
        } elseif ($fi['type'] == 'radios') {
            $form .= "<div class='col-{$fi['col']}'>";
            foreach ($fi['options'] as $opt)
                $form .= "<div class='radio-label'><input name='$key' class='$class' type='radio' value='$opt'{$required}><span>{$opt}</span></div>";
            $form .= "</div>";
        } elseif ($fi['type'] == 'radio') {
            $form .= "<div class='col-{$fi['col']}'>";
            foreach ($fi['options'] as $opt)
                $form .= "<input name='$key' class='$class' type='radio' value='$opt'{$required}>{$opt}" . space(3);
            $form .= "</div>";
        } elseif ($fi['type'] == 'date2') {
            $form .= "<div class='col-{$fi['col']}'>
                <label for='$key'>{$fi['label']}</label><br>
                " . dateSelector($key) . "
            </div>";
        } elseif ($fi['type'] == 'html') {
            $form .= "<div class='col-{$fi['col']}'>{$fi['html']}</div>";
        } else {
            $inputAttributes = '';
            foreach (['step', 'min', 'max'] as $attribute) {
                if (isset($fi[$attribute])) {
                    $inputAttributes .= " $attribute='" . htmlspecialchars((string) $fi[$attribute], ENT_QUOTES, 'UTF-8') . "'";
                }
            }
            $form .= "<div class='col-{$fi['col']}'>
                <div class='$class'>
                    <label for='$key'>{$fi['label']}</label>
                    <input type='{$fi['type']}' class='form-control' name='$key' id='$key' value='{$fi['value']}'{$required}{$inputAttributes}>
                </div>
            </div>";
        }
    }
    return $form;
}


function nf2($number, $decimals = 2)
{
    // If the number is a whole number, don't display decimal places
    if (is_float($number) && floor($number) == $number) {
        return number_format($number, 0); // No decimals
    }
    return number_format($number, $decimals);
}
function dp($name = 'date', $date = false, $min = false)
{
    return "<input type='date' name='$name' class='form-control form-control-fluid dp w120' value='$date' " . ($min ? "min='$min'" : "") . ">";
}
function mf($month)
{
    return date("M Y", strtotime("{$month}-01"));
}

function dp2($name = 'date', $date = false)
{
    return "<input type='date' name='$name' class='datepicker form-control form-control-fluid' value='$date'>";
}

function isUserIn($users = [])
{//return true;
    if (uid() == 1)
        return true;
    return in_array(strtolower(username()), $users);
    // return in_array('lemon', $users);
}

function canEditPrice() {
    return hasAccess('dcollect', 'edit_price');
}

function canEditQuantity() {
    return hasAccess('dcollect', 'edit_quantity');
}

function canEditPriceAndQuantity() {
    return canEditPrice() || canEditQuantity();
}

function canEditDateOnly() {
    return hasAccess('dcollect', 'edit_date');
}

function canEditAnything() {
    return canEditDateOnly() || canEditPrice() || canEditQuantity();
}

function ensureDcollectPrivileges() {
    $parent = R::findOne("sys_privilege", "link='dcollect' AND root=0");
    if (!$parent) {
        R::freeze(false);
        $parent = R::dispense("sys_privilege");
        $parent->app = APP;
        $parent->module = "Order";
        $parent->link = "dcollect";
        $parent->name = "dcollect";
        $parent->title = "D-Collect";
        $parent->root = 0;
        $parent->position = 50;
        $parent->active = 1;
        $parent->controller = 0;
        R::store($parent);
        R::freeze(true);
    }

    $privileges = [
        ['link' => 'dcollect', 'option' => 'edit_date', 'name' => 'Edit Date', 'title' => 'Edit Delivery Date'],
        ['link' => 'dcollect', 'option' => 'edit_price', 'name' => 'Edit Price', 'title' => 'Edit Price'],
        ['link' => 'dcollect', 'option' => 'edit_quantity', 'name' => 'Edit Quantity', 'title' => 'Edit Quantity'],
    ];

    foreach ($privileges as $p) {
        $exists = R::findOne("sys_privilege", "link=? AND `option`=?", [$p['link'], $p['option']]);
        if (!$exists) {
            R::freeze(false);
            $priv = R::dispense("sys_privilege");
            $priv->app = APP;
            $priv->module = "Order";
            $priv->link = $p['link'];
            $priv->option = $p['option'];
            $priv->name = $p['name'];
            $priv->title = $p['title'];
            $priv->root = $parent->id;
            $priv->position = 0;
            $priv->active = 1;
            $priv->controller = 0;
            R::store($priv);
            R::freeze(true);
        }
    }
}

function isUserIn2($users = [])
{
    return in_array(username(), $users);
    // return in_array('lemon', $users);
}


function getAccountsWithChild($select = '', $parent = 0, $depth = 0, $group = false, $account_selection_only = false)
{
    if (!$parent) {
        $filter = "parent IS NULL";
    } else {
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
                if ($account_selection_only) {
                    if ($category->has_child) {
                        $options .= " disabled";
                    }
                }
                $options .= ">" . space($depth * 3) . "$category->name</option>" . $subOptions;
            }
        }
    }
    return $options;
}


function invest($data = [])
{
    $post = (object) $data;
    $id = (int) (isset($post->investment_id) ? $post->investment_id : 0);

    $bean = $id > 0 ? R::load('investment', $id) : R::dispense('investment');
    $bean->amount = (float) (isset($post->amount) ? $post->amount : 0);
    $bean->particulars = (string) (isset($post->particulars) ? $post->particulars : '');
    $bean->payment_method = (string) (isset($post->payment_method) ? $post->payment_method : 'Bank');
    $bean->status = (string) (isset($post->status) ? $post->status : 'Pending');
    $bean->date = (string) (isset($post->date) ? $post->date : today());

    $bean->trans_type = 'Invset';
    if (isset($post->payment_id)) {
        $bean->payment_id = $post->payment_id;
    }
    if (isset($post->expense_entry_id)) {
        $bean->expense_entry_id = $post->expense_entry_id;
    }

    if ($id == 0) {
        // New record
        $bean->created_by = uid();
        $bean->created_at = now();
        $bean->trash = 0;
    } else {
        // Update record
        $bean->updated_by = uid();
        $bean->updated_at = now();
    }

    R::store($bean);
    return $bean->id;
}

/**
 * Calculate Petty Cash and Bank Balance as of a specific date
 * Used by both dashboard and cash report to ensure consistency
 * 
 * @param string $date Date in Y-m-d format (balance will be calculated for records BEFORE this date)
 * @param int $companyId Company ID for filtering
 * @return object Object with cash_balance and bank_balance properties
 */
if (!function_exists('calculatePettyCashBalance')) {
    function calculatePettyCashBalance($date, $companyId = null)
    {
        // Sanitize date
        $date = preg_replace('/[^0-9-]/', '', $date);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $date = date('Y-m-d');
        }

        $companyId = intval($companyId);
        $companyFilter = $companyId > 0 ? " AND company=$companyId" : "";

        // Cash components
        $cw_cash = (float) R::getCell("SELECT COALESCE(SUM(amount), 0) FROM cw_cash WHERE date<'$date'$companyFilter");
        $handover_cash = (float) R::getCell("SELECT COALESCE(SUM(amount), 0) FROM bd_handover WHERE date<'$date'$companyFilter");
        $withdraw = (float) R::getCell("SELECT COALESCE(SUM(amount), 0) FROM cw_cash_withdraw WHERE date<'$date'$companyFilter");
        $expense_cash = (float) R::getCell("SELECT COALESCE(SUM(amount), 0) FROM expense_account_entry WHERE payment_method='Cash' AND tran_type='Debit' AND COALESCE(expense_date, DATE(entry_time))<'$date'");

        // Bank components
        $cw_bank = (float) R::getCell("SELECT COALESCE(SUM(amount), 0) FROM cw_bank WHERE date<'$date'$companyFilter");
        $handover_bank = (float) R::getCell("SELECT COALESCE(SUM(bank_amount), 0) FROM bd_handover WHERE date<'$date'$companyFilter");
        $cw_payment = (float) R::getCell("SELECT COALESCE(SUM(amount), 0) FROM cw_payment WHERE amount>0 AND particulars NOT LIKE '%cash%' AND date<'$date'$companyFilter");
        $expense_bank = (float) R::getCell("SELECT COALESCE(SUM(amount), 0) FROM expense_account_entry WHERE payment_method<>'Cash' AND tran_type='Debit' AND COALESCE(expense_date, DATE(entry_time))<'$date'");

        $cash_balance = $cw_cash + $handover_cash - $withdraw - $expense_cash;
        $bank_balance = $cw_bank + $handover_bank + $cw_payment - $expense_bank;

        return (object) [
            'cash_balance' => $cash_balance,
            'bank_balance' => $bank_balance,
            // Components for debugging
            'components' => (object) [
                'cw_cash' => $cw_cash,
                'handover_cash' => $handover_cash,
                'withdraw' => $withdraw,
                'expense_cash' => $expense_cash,
                'cw_bank' => $cw_bank,
                'handover_bank' => $handover_bank,
                'cw_payment' => $cw_payment,
                'expense_bank' => $expense_bank
            ]
        ];
    }
}
if (!function_exists('ensureMysqlTableWithColumn')) {
    function ensureMysqlTableWithColumn($table, $columnDef)
    {
        global $c;
        $c->query("CREATE TABLE IF NOT EXISTS `$table` ($columnDef) ENGINE=InnoDB DEFAULT CHARSET=utf8");
        $cols = $c->query("SHOW COLUMNS FROM `$table`")->fetch_all(MYSQLI_ASSOC);
        $existing = array_column($cols, 'Field');
        preg_match_all('/`(\w+)`\s+(\w[\w\s(),]*)/', $columnDef, $matches);
        for ($i = 0; $i < count($matches[1]); $i++) {
            $col = $matches[1][$i];
            $def = $matches[2][$i];
            if (!in_array($col, $existing) && $col !== 'PRIMARY') {
                $c->query("ALTER TABLE `$table` ADD COLUMN `$col` $def");
            }
        }
    }
}

if (!function_exists('ensurePettyCashCurrencyTables')) {
    function ensurePettyCashCurrencyTables()
    {
        ensureMysqlTableWithColumn('petty_cash_currency_data', "
		`id` int(10) unsigned NOT NULL AUTO_INCREMENT,
		`month` int(2) NOT NULL,
		`year` int(4) NOT NULL,
		`label` varchar(50) NOT NULL,
		`denomination` decimal(10,2) NOT NULL DEFAULT 0,
		`count` decimal(10,2) NOT NULL DEFAULT 0,
		`entry_by` int(10) unsigned NOT NULL,
		`entry_time` datetime NOT NULL,
		`modify_by` int(10) unsigned DEFAULT NULL,
		`modify_time` datetime DEFAULT NULL,
		PRIMARY KEY (`id`),
		UNIQUE KEY `month_year_label` (`month`, `year`, `label`)
	");
        ensureMysqlTableWithColumn('petty_cash_currency_notes', "
		`id` int(10) unsigned NOT NULL AUTO_INCREMENT,
		`month` int(2) NOT NULL,
		`year` int(4) NOT NULL,
		`note_text` text NOT NULL,
		`note_amount` decimal(12,2) NOT NULL DEFAULT 0,
		`sort_order` int(3) NOT NULL DEFAULT 0,
		`entry_by` int(10) unsigned NOT NULL,
		`entry_time` datetime NOT NULL,
		`trash` tinyint(1) unsigned NOT NULL DEFAULT 0,
		PRIMARY KEY (`id`),
		KEY `month_year` (`month`, `year`)
	");
    }
}

if (!function_exists('accMan')) {
    function accMan($parent, $name, $data = [])
    {
        $data = (object) $data;
        $parent_object = R::load("expense_account", $parent);
        if ($parent_object && $parent_object->id) {
            $object = R::dispense("expense_account");
            $object->name = $name;
            $object->parent = $parent;
            if (isset($data->contexttype))
                $object->contexttype = $data->contexttype;
            if (isset($data->contextid))
                $object->contextid = $data->contextid;
            $object->entry_by = uid();
            $object->entry_time = now();
            R::store($object);
            $object->path = $parent_object->path . $object->id . "/";
            $object->depth = substr_count($object->path, "/") - 1;
            $object->sortorder = $object->id;
            $object->breadcrumbs = $parent_object->breadcrumbs . ' > ' . $object->name;
            R::store($object);
            return $object;
        }
    }
}