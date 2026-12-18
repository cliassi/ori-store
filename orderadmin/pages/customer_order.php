<?php
require_once __DIR__ . '/../functions.php';

global $c;

$quantityUpdateMessage = '';
$quantityUpdateSuccess = false;
if (isset($post) && !empty($post->update_item_quantity)) {
    $rawItemId = isset($post->item_id) && is_scalar($post->item_id) ? trim((string)$post->item_id) : '';
    $rawQuantity = isset($post->quantity) && is_scalar($post->quantity) ? trim((string)$post->quantity) : '';
    $itemId = ctype_digit($rawItemId) ? filter_var($rawItemId, FILTER_VALIDATE_INT) : false;
    $quantity = ctype_digit($rawQuantity) ? filter_var($rawQuantity, FILTER_VALIDATE_INT) : false;

    if ($itemId === false || $itemId < 1 || $quantity === false || $quantity < 1) {
        $quantityUpdateMessage = 'Enter a positive whole-number quantity.';
    } else {
        $item = R::load('customer_order_item', (int)$itemId);
        if (!$item || !$item->id) {
            $quantityUpdateMessage = 'Pending item not found.';
        } else {
            $order = R::load('customer_order', (int)$item->customer_order_id);
            if (!$order || !$order->id || in_array(strtolower((string)$order->status), ['approved', 'ordered'], true)) {
                $quantityUpdateMessage = 'This item is no longer pending.';
            } else {
                $item->quantity = (int)$quantity;
                if (R::store($item)) {
                    $quantityUpdateSuccess = true;
                    $quantityUpdateMessage = 'Quantity updated.';
                } else {
                    $quantityUpdateMessage = 'Quantity could not be saved.';
                }
            }
        }
    }
}

$createOrderItemInvoice = function ($orderId, $customerId, $invoiceDate, $item) {
    $creatorId = isset($_SESSION['UID']) ? (int)$_SESSION['UID'] : 0;
    if ($creatorId < 1 && function_exists('uid')) {
        $creatorId = (int)uid();
    }
    if ($creatorId < 1) {
        error_log('Customer order invoice creation skipped: no authenticated creator ID.');
        return 0;
    }

    $variance = R::load('product_variance', (int)$item['product_variance_id']);
    if (!$variance || !$variance->id) {
        return 0;
    }
    $product = R::load('product', (int)$variance->product_id);
    if (!$product || !$product->id) {
        return 0;
    }

    $invoice = R::dispense('invoice');
    $invoice->customer_id = (int)$customerId;
    $invoice->customer_order_id = (int)$orderId;
    $invoice->invoice_date = $invoiceDate ?: today();
    $invoice->delivery_date = $invoice->invoice_date;
    $invoice->status = 'approved';
    $invoice->created_by = $creatorId;
    $invoice->branch_id = isset($_SESSION['branch_id']) ? (int)$_SESSION['branch_id'] : 1;
    $invoiceId = R::store($invoice);
    if (!$invoiceId) {
        return 0;
    }

    $invoiceItem = R::dispense('invoice_item');
    $invoiceItem->invoice_id = (int)$invoiceId;
    $invoiceItem->product_id = (int)$product->id;
    $invoiceItem->product_variance_id = (int)$variance->id;
    $invoiceItem->quantity = (float)$item['quantity'];
    $invoiceItem->price = (float)$item['price'];
    $invoiceItem->cost = isset($item['cost']) && is_numeric($item['cost'])
        ? (float)$item['cost']
        : (float)$variance->cost;
    $invoiceItem->name = isset($item['product_name']) && trim((string)$item['product_name']) !== ''
        ? trim((string)$item['product_name'])
        : (string)$product->name;
    $invoiceItem->description = isset($item['description']) && trim((string)$item['description']) !== ''
        ? trim((string)$item['description'])
        : (string)$variance->particulars;
    $invoiceItem->delivery_date = $invoice->invoice_date;
    $invoiceItem->branch_id = isset($_SESSION['branch_id']) ? (int)$_SESSION['branch_id'] : 1;
    R::store($invoiceItem);

    return (int)$invoiceId;
};

// Approve checked items, creating one single-item invoice per line.
if (isset($post) && !empty($post->bulk_approve)) {
    $submittedItemIds = isset($post->bulk_item_ids) ? (array)$post->bulk_item_ids : [];
    $itemIds = [];
    foreach ($submittedItemIds as $submittedItemId) {
        if (is_scalar($submittedItemId) && ctype_digit((string)$submittedItemId)) {
            $itemIds[] = (int)$submittedItemId;
        }
    }
    $itemIds = array_values(array_unique(array_filter($itemIds)));
    $bulkApprovedOrders = 0;
    $bulkApprovedItems = 0;
    $bulkConfirmedOrderIds = [];
    $bulkConfirmedProductNames = [];
    $bulkCustomerNotifications = [];

    if ($itemIds) {
        $itemIdList = implode(',', $itemIds);
        $itemsSql = "SELECT i.id, i.customer_order_id, i.product_id, i.product_variance_id, i.quantity, i.price,
                            i.cost, i.description,
                            i.name AS product_name,
                            co.customer_id, co.invoice_date
                       FROM customer_order_item i
                       INNER JOIN customer_order co ON co.id = i.customer_order_id
                      WHERE i.id IN ($itemIdList)
                        AND i.product_variance_id IS NOT NULL
                        AND i.product_variance_id > 0
                        AND LOWER(COALESCE(co.status, '')) NOT IN ('approved', 'ordered')
                      ORDER BY i.customer_order_id, i.id";
        $itemsResult = mysqli_query($c, $itemsSql);
        $ordersToApprove = [];
        while ($itemsResult && ($item = mysqli_fetch_assoc($itemsResult))) {
            $orderId = (int)$item['customer_order_id'];
            if (!isset($ordersToApprove[$orderId])) {
                $ordersToApprove[$orderId] = [
                    'customer_id' => (int)$item['customer_id'],
                    'invoice_date' => $item['invoice_date'],
                    'items' => [],
                ];
            }
            $ordersToApprove[$orderId]['items'][] = $item;
        }

        foreach ($ordersToApprove as $orderId => $orderData) {
            $approvedItemIds = [];
            $orderProductNames = [];
            $lastInvoiceId = 0;
            foreach ($orderData['items'] as $item) {
                $invoiceId = $createOrderItemInvoice(
                    $orderId,
                    $orderData['customer_id'],
                    $orderData['invoice_date'],
                    $item
                );
                if ($invoiceId) {
                    $approvedItemIds[] = (int)$item['id'];
                    $lastInvoiceId = (int)$invoiceId;
                    $bulkApprovedItems++;
                    $productName = isset($item['product_name']) ? trim((string)$item['product_name']) : '';
                    if ($productName === '' && !empty($item['product_id'])) {
                        $product = R::load('product', (int)$item['product_id']);
                        $productName = ($product && $product->id) ? trim((string)$product->name) : '';
                    }
                    if ($productName !== '') {
                        $bulkConfirmedProductNames[] = $productName;
                        $orderProductNames[] = $productName;
                    }
                }
            }

            if ($approvedItemIds) {
                $remainingResult = mysqli_query($c, "SELECT COUNT(*) AS remaining FROM customer_order_item WHERE customer_order_id = " . (int)$orderId);
                $remainingRow = $remainingResult ? mysqli_fetch_assoc($remainingResult) : null;
                $remaining = $remainingRow ? (int)$remainingRow['remaining'] : 0;
                if ($remaining > 0 && $remaining === count($approvedItemIds)) {
                    mysqli_query(
                        $c,
                        "UPDATE customer_order SET status='ordered', invoice_id=" . (int)$lastInvoiceId
                        . " WHERE id=" . (int)$orderId
                    );
                } else {
                    $approvedItemIdList = implode(',', $approvedItemIds);
                    mysqli_query($c, "DELETE FROM customer_order_item WHERE customer_order_id = " . (int)$orderId . " AND id IN ($approvedItemIdList)");
                }

                $customerId = (int)$orderData['customer_id'];
                if (!isset($bulkCustomerNotifications[$customerId])) {
                    $bulkCustomerNotifications[$customerId] = [
                        'order_ids' => [],
                        'product_names' => [],
                    ];
                }
                $bulkCustomerNotifications[$customerId]['order_ids'][] = (int)$orderId;
                $bulkCustomerNotifications[$customerId]['product_names'] = array_merge(
                    $bulkCustomerNotifications[$customerId]['product_names'],
                    $orderProductNames
                );
                $bulkConfirmedOrderIds[] = (int)$orderId;
                $bulkApprovedOrders++;
            }
        }

        foreach ($bulkCustomerNotifications as $customerId => $customerData) {
            if (!function_exists('orderadminNotifyCustomer')) {
                break;
            }
            $productList = orderadminFormatNotificationProductNames($customerData['product_names']);
            $confirmedDescription = $productList !== ''
                ? $productList
                : '#' . implode(', #', $customerData['order_ids']);
            $customerOrderCount = count($customerData['order_ids']);
            $customerMessage = $customerOrderCount === 1
                ? 'Your order has been confirmed: ' . $confirmedDescription . '.'
                : $customerOrderCount . ' of your orders have been confirmed: ' . $confirmedDescription . '.';
            try {
                orderadminNotifyCustomer(
                    $customerId,
                    $customerMessage,
                    $customerOrderCount === 1 ? 'Order Confirmed' : 'Orders Confirmed'
                );
            } catch (Throwable $error) {
                error_log('Bulk order approval push failed: ' . $error->getMessage());
            }
        }

        if ($bulkConfirmedOrderIds && function_exists('orderadminNotifyUsersForTemplate')) {
            $productList = orderadminFormatNotificationProductNames($bulkConfirmedProductNames);
            $confirmedDescription = $productList !== ''
                ? $productList
                : '#' . implode(', #', $bulkConfirmedOrderIds);
            $confirmedCount = count($bulkConfirmedOrderIds);
            $confirmationMessage = $confirmedCount . ' customer order'
                . ($confirmedCount === 1 ? '' : 's')
                . ' confirmed: ' . $confirmedDescription . '.';
            orderadminNotifyUsersForTemplate(
                'confirm_order',
                $confirmationMessage,
                $confirmedCount === 1 ? 'Order Confirmed' : 'Orders Confirmed'
            );
        }
    }

    $bulkApprovalMessage = $bulkApprovedItems
        ? "Approved {$bulkApprovedItems} item" . ($bulkApprovedItems === 1 ? '' : 's') . " across {$bulkApprovedOrders} order" . ($bulkApprovedOrders === 1 ? '' : 's') . '.'
        : 'Select at least one eligible order item to approve.';
}

// Delete only the selected items, keeping any unselected items in their orders.
if (isset($post) && !empty($post->bulk_delete)) {
    $submittedItemIds = isset($post->bulk_item_ids) ? (array)$post->bulk_item_ids : [];
    $itemIds = [];
    foreach ($submittedItemIds as $submittedItemId) {
        if (is_scalar($submittedItemId) && ctype_digit((string)$submittedItemId)) {
            $itemIds[] = (int)$submittedItemId;
        }
    }
    $itemIds = array_values(array_unique(array_filter($itemIds)));
    $deletedItemCount = 0;
    $affectedOrderCount = 0;

    if ($itemIds) {
        $itemIdList = implode(',', $itemIds);
        $itemsResult = mysqli_query(
            $c,
            "SELECT i.id, i.customer_order_id
               FROM customer_order_item i
               INNER JOIN customer_order co ON co.id = i.customer_order_id
              WHERE i.id IN ($itemIdList)
                AND LOWER(COALESCE(co.status, '')) NOT IN ('approved', 'ordered')"
        );
        $itemsByOrder = [];
        while ($itemsResult && ($item = mysqli_fetch_assoc($itemsResult))) {
            $orderId = (int)$item['customer_order_id'];
            $itemsByOrder[$orderId][] = (int)$item['id'];
        }

        foreach ($itemsByOrder as $orderId => $orderItemIds) {
            $orderItemIdList = implode(',', $orderItemIds);
            $deleteResult = mysqli_query(
                $c,
                "DELETE FROM customer_order_item
                  WHERE customer_order_id = " . (int)$orderId . " AND id IN ($orderItemIdList)"
            );
            if (!$deleteResult) {
                continue;
            }
            $deletedCountForOrder = mysqli_affected_rows($c);
            if ($deletedCountForOrder < 1) {
                continue;
            }
            $deletedItemCount += $deletedCountForOrder;
            $affectedOrderCount++;

            $remainingResult = mysqli_query($c, "SELECT COUNT(*) AS remaining FROM customer_order_item WHERE customer_order_id = " . (int)$orderId);
            $remainingRow = $remainingResult ? mysqli_fetch_assoc($remainingResult) : null;
            if ($remainingRow && (int)$remainingRow['remaining'] === 0) {
                mysqli_query($c, "DELETE FROM customer_order WHERE id = " . (int)$orderId);
            }
        }
    }

    $bulkApprovalMessage = $deletedItemCount
        ? "Deleted {$deletedItemCount} item" . ($deletedItemCount === 1 ? '' : 's') . " across {$affectedOrderCount} order" . ($affectedOrderCount === 1 ? '' : 's') . '.'
        : 'Select at least one eligible item to delete.';
}

// Handle approve action - redirect to invoice form with selected order items
$approveId = 0;
if (isset($post) && isset($post->approve_form)) {
    $approveId = (int)$post->approve_form;
} elseif (isset($get) && isset($get->approve_form) && $get->approve_form) {
    $approveId = (int)$get->approve_form;
}

if ($approveId) {
    $id = $approveId;
    
    // Load order and items
    $orderSql = "SELECT * FROM customer_order WHERE id = $id LIMIT 1";
    $orderResult = mysqli_query($c, $orderSql);
    $order = mysqli_fetch_object($orderResult);
    
    if (!$order || !$order->id) {
        echo '<div class="alert alert-danger">Order not found.</div>';
        exit;
    }
    if (in_array(strtolower((string)$order->status), ['approved', 'ordered'], true)) {
        echo '<div class="alert alert-info">This order has already been approved.</div>';
        exit;
    }
    
    $selectedIds = [];
    if (isset($post) && isset($post->coi) && is_array($post->coi)) {
        $selectedIds = $post->coi;
    }

    $selectedIds = array_values(array_filter(array_map('intval', (array)$selectedIds)));
    if (empty($selectedIds)) {
        $allItemsResult = mysqli_query($c, "SELECT id FROM customer_order_item WHERE customer_order_id = $id");
        while ($item = $allItemsResult ? mysqli_fetch_object($allItemsResult) : null) {
            $selectedIds[] = (int)$item->id;
        }
    }
    if (empty($selectedIds)) {
        echo "<script>alert('This order has no items to approve.');window.history.back();</script>";
        exit;
    }

    $idList = implode(',', $selectedIds);
    $itemsSql = "SELECT * FROM customer_order_item WHERE customer_order_id = $id AND id IN ($idList)";
    $itemsResult = mysqli_query($c, $itemsSql);

    $approvedItemIds = [];
    $lastInvoiceId = 0;
    while ($item = mysqli_fetch_assoc($itemsResult)) {
        $varianceId = isset($item['product_variance_id']) ? (int)$item['product_variance_id'] : 0;
        if ($varianceId <= 0) continue;

        $invoiceId = $createOrderItemInvoice(
            (int)$order->id,
            (int)$order->customer_id,
            isset($order->invoice_date) ? $order->invoice_date : null,
            $item
        );
        if ($invoiceId && isset($item['id'])) {
            $approvedItemIds[] = (int)$item['id'];
            $lastInvoiceId = (int)$invoiceId;
        }
    }

    if (!empty($approvedItemIds)) {
        $itemCountRes = mysqli_query($c, "SELECT COUNT(*) c FROM customer_order_item WHERE customer_order_id = $id");
        $itemCount = $itemCountRes ? (int)mysqli_fetch_object($itemCountRes)->c : 0;
        if ($itemCount > 0 && $itemCount === count($approvedItemIds)) {
            mysqli_query(
                $c,
                "UPDATE customer_order SET status='ordered', invoice_id=" . (int)$lastInvoiceId . " WHERE id=$id"
            );
        } else {
            $approvedList = implode(',', array_values(array_filter(array_map('intval', $approvedItemIds))));
            mysqli_query($c, "DELETE FROM customer_order_item WHERE customer_order_id = $id AND id IN ($approvedList)");
        }
    }

    if (!empty($approvedItemIds)) {
        $approvalMessage = "Items from your order #{$id} have been approved.";
        if (function_exists('orderadminNotifyCustomer')) {
            try {
                orderadminNotifyCustomer($order->customer_id, $approvalMessage, 'Order Approved');
            } catch (Throwable $error) {
                error_log('Order approval push failed: ' . $error->getMessage());
            }
        } else {
            error_log('Order approved, but no customer push sender is loaded.');
        }
        if (function_exists('orderadminNotifyUsersForTemplate')) {
            orderadminNotifyUsersForTemplate(
                'confirm_order',
                "Customer order #{$id} has been confirmed.",
                'Order Confirmed'
            );
        }
    }

    if (isset($order->customer_id)) {
        // redir("?page=customer_details&id=" . (int)$order->customer_id);
    }
    // redir("?page=customer_order");
}

// Handle delete action
if (isset($post) && ((isset($post->delete_id) && $post->delete_id) || (isset($post->action) && $post->action === 'delete' && isset($post->order_id)))) {
    $orderId = isset($post->delete_id) ? (int)$post->delete_id : (int)$post->order_id;
    $fromRaw = isset($post->from) ? (string)$post->from : '';
    $toRaw = isset($post->to) ? (string)$post->to : '';
    $from = $fromRaw !== '' ? preg_replace('/[^0-9\-]/', '', $fromRaw) : '';
    $to = $toRaw !== '' ? preg_replace('/[^0-9\-]/', '', $toRaw) : '';
    $orderResult = mysqli_query($c, "SELECT status FROM customer_order WHERE id = $orderId LIMIT 1");
    $order = $orderResult ? mysqli_fetch_object($orderResult) : null;
    $deleteMessage = 'Could not delete this order. Please try again.';
    if ($order && !in_array(strtolower((string)$order->status), ['approved', 'ordered'], true)) {
        $deleteItemsResult = mysqli_query($c, "DELETE FROM customer_order_item WHERE customer_order_id = $orderId");
        if ($deleteItemsResult) {
            $deleteOrderResult = mysqli_query($c, "DELETE FROM customer_order WHERE id = $orderId");
            if ($deleteOrderResult && mysqli_affected_rows($c) > 0) {
                $deleteMessage = '';
            }
        }
    } elseif ($order) {
        $deleteMessage = 'Approved orders cannot be deleted.';
    } else {
        $deleteMessage = 'Order not found.';
    }
    
    $redirectUrl = '?page=customer_order';
    if ($from !== '') {
        $redirectUrl .= '&from=' . urlencode($from);
    }
    if ($to !== '') {
        $redirectUrl .= '&to=' . urlencode($to);
    }
    if ($deleteMessage === '') {
        echo '<script>window.location.replace(' . json_encode($redirectUrl) . ');</script>';
    } else {
        echo '<script>alert(' . json_encode($deleteMessage) . ');window.location.replace(' . json_encode($redirectUrl) . ');</script>';
    }
    exit;
}

// Fetch all customer orders without a date range or row cap.
$customerOrderColumns = [];
try {
    $customerOrderColumns = R::getColumns('customer_order');
} catch (Throwable $error) {
    $customerOrderColumns = [];
}
$hasCreatedAt = is_array($customerOrderColumns) && array_key_exists('created_at', $customerOrderColumns);
$createdAtSelect = $hasCreatedAt ? 'co.created_at AS created_at' : 'NULL AS created_at';
$sql = "SELECT co.id, co.customer_id, co.invoice_date, co.status, c.company, c.contact, c.mobile, $createdAtSelect,
               i.id AS item_id, i.quantity, i.price, pv.particulars
          FROM customer_order co
          LEFT JOIN customer c ON c.id=co.customer_id
          LEFT JOIN customer_order_item i ON i.customer_order_id=co.id
          LEFT JOIN product_variance pv ON pv.id=i.product_variance_id
         WHERE LOWER(COALESCE(co.status, '')) NOT IN ('approved', 'ordered')
         ORDER BY COALESCE(c.company, '') ASC, DATE(co.invoice_date) DESC, co.customer_id ASC, co.id DESC, i.id ASC";
$res = mysqli_query($c, $sql);

?>
<style>
  @import url('https://fonts.googleapis.com/icon?family=Material+Icons');

  * { box-sizing: border-box; }
  th { text-align: center; }
  .btn { margin-right: 15px; border-radius: 15px; width: 80px; }
  .orders {
    width: 100%;
    max-width: 920px;
    margin: 0 auto;
    padding: 0 14px;
  }
  .customer-order-card {
    width: 100%;
    margin: 0 auto 14px;
    overflow: hidden;
    border: 1px solid #111;
    border-radius: 24px;
    background: #fff;
    box-shadow: 0 5px 16px rgba(31, 45, 61, .08);
  }
  .orders-table {
    width: 100%;
    margin-bottom: 0;
    font-size: .8rem;
    table-layout: auto;
    border: 0 !important;
    border-collapse: collapse !important;
  }
  .orders-table th,
  .orders-table td {
    border-left: 0 !important;
    border-right: 0 !important;
    vertical-align: middle;
    overflow: hidden;
    padding: 8px 10px !important;
    word-wrap: break-word;
  }
  .orders-table td:nth-child(1),
  .orders-table th:nth-child(1) {
    width: 35px;
    text-align: center;
  }
  input[type=checkbox] { width: 15px; height: 15px; }
  a.customer-link { text-decoration: none !important; color: #333 !important; }
  .order-header-row th {
    border: 0 !important;
    border-bottom: 1px solid #d7dee7 !important;
    background: #f8fafc;
    text-transform: uppercase;
    position: relative;
    text-align: center;
  }
  .order-items-heading th {
    border: 0 !important;
    border-bottom: 1px solid #d7dee7 !important;
    background: #fff;
  }
  .order-item-row td { border: 0 !important; background: #fff; }
  .order-item-row + .order-item-row td { border-top: 1px solid #e6eaf0 !important; }
  .group-action-row th {
    border: 0 !important;
    border-top: 1px solid #d7dee7 !important;
    background: #fff;
    padding: 10px 12px !important;
  }
  .group-action-row[hidden] { display: none !important; }
  .order-meta { font-weight: 700; }
  .order-serial {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 22px;
    height: 22px;
    border-radius: 50%;
    background: #eee;
    color: #333;
    font-weight: 600;
    border: 1px solid #ccc;
    margin-top: 6px;
  }
  .order-toggle {
    cursor: pointer;
    vertical-align: middle;
    font-size: 18px;
    float: left;
    margin: 4px 0 0 -12px;
    padding: 5px;
  }
  .order-item-row.is-selected td { background: #e7f1ff; }
  .order-actions { text-align: center; }
  .order-actions .approve-group-button,
  .order-actions .delete-group-button {
    position: static;
    width: auto;
    min-width: 82px;
    margin: 0 4px;
    transform: none;
  }
  .order-actions .delete-group-button {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 40px;
    min-width: 40px;
    height: 31px;
    padding: 0;
    border-radius: 50%;
    background-color: #f4bbc2;
    border-color: #f4bbc2;
    color: #7a1f2b;
    font-size: 1.35rem;
    font-weight: 700;
    line-height: 1;
  }
  .order-actions .delete-group-button:hover {
    background-color: #eda7b0;
    border-color: #eda7b0;
    color: #671923;
  }
  .order-qty-edit {
    border: 0;
    border-radius: 8px;
    padding: 3px 8px;
    background: transparent;
    color: inherit;
    font: inherit;
    cursor: pointer;
    text-decoration: underline dotted #7b8794;
    text-underline-offset: 3px;
  }
  .order-qty-edit:hover,
  .order-qty-edit:focus-visible {
    background: #edf5ff;
    outline: 2px solid #9ec5fe;
    outline-offset: 1px;
  }
  @media (max-width: 575px) {
    .orders-table { font-size: .7rem; }
    .orders { padding: 0 10px; }
  }
</style>

<div class="text-center mb-3-3"
  style="background: linear-gradient(135deg, #1e90ff 0%, #00bfff 100%); padding: 20px 15px; margin: -8px -8px 0px -8px; border-radius: 0 0 20px 20px; box-shadow: 0 4px 12px rgba(30, 144, 255, 0.3);">
  <h1 class="h3 mb-0" style="color: white; font-weight: 600; text-shadow: 0 2px 4px rgba(0,0,0,0.2);">Pending Order</h1>
</div>

<?php if ($quantityUpdateMessage !== ''): ?>
  <div class="alert alert-<?php echo $quantityUpdateSuccess ? 'success' : 'danger'; ?> py-2" role="status"><?php echo htmlspecialchars($quantityUpdateMessage); ?></div>
<?php endif; ?>
<?php if (!empty($bulkApprovalMessage)): ?>
  <div class="alert alert-info py-2" role="status"><?php echo htmlspecialchars($bulkApprovalMessage); ?></div>
<?php endif; ?>

<div class="orders">
  <?php
          if ($res && mysqli_num_rows($res) > 0) {
            $groupSerial = 0;
            $lastGroupKey = null;
            $lastGroupToken = null;
            $groupItemSerial = 0;
            while ($row = mysqli_fetch_assoc($res)) {
              $timePassed = '—';
              $hasTimestamp = false;
              $createdAtStr = isset($row['created_at']) ? trim((string)$row['created_at']) : '';
              if ($createdAtStr !== '' && strpos($createdAtStr, '0000-00-00') !== 0) {
                try {
                  $createdAt = new DateTime($createdAtStr);
                  $now = new DateTime();
                  if ($createdAt <= $now) {
                    $interval = $createdAt->diff($now);
                    $timePassed = (int)$interval->days . 'd ' . (int)$interval->h . 'h';
                  } else {
                    $timePassed = '0d 0h';
                  }
                  $hasTimestamp = true;
                } catch (Exception $error) {
                  $hasTimestamp = false;
                }
              }
              if (!$hasTimestamp && !empty($row['invoice_date'])) {
                try {
                  $orderDay = new DateTime(substr((string)$row['invoice_date'], 0, 10));
                  $today = new DateTime('today');
                  $daysPassed = $orderDay <= $today ? (int)$orderDay->diff($today)->days : 0;
                  $timePassed = $daysPassed === 0 ? 'Today' : $daysPassed . 'd';
                } catch (Exception $error) {
                  $timePassed = '—';
                }
              }
              $orderId = (int)$row['id'];
              $custId = (int)$row['customer_id'];
              $isPending = !in_array(strtolower((string)$row['status']), ['approved', 'ordered'], true);
              $groupKey = date('Y-m-d', strtotime($row['invoice_date'])) . ':' . $custId;

              if ($groupKey !== $lastGroupKey) {
                if ($lastGroupToken !== null) {
                  echo '<tr class="group-action-row" data-group="' . $lastGroupToken . '" hidden><th colspan="4" class="order-actions"><button type="button" class="btn btn-success btn-sm approve-group-button" data-group="' . $lastGroupToken . '" disabled>Approve</button><button type="button" class="btn btn-danger btn-sm delete-group-button" data-group="' . $lastGroupToken . '" aria-label="Delete selected items" title="Delete selected items" disabled><span aria-hidden="true">&times;</span></button></th></tr>';
                  echo '</tbody></table></div></div>';
                }
                $groupSerial++;
                $groupToken = 'group-' . $groupSerial;
                $groupItemSerial = 1;
                echo '<div class="customer-order-card" data-group="' . $groupToken . '"><div class="table-responsive"><table class="table orders-table"><tbody>';
                echo '<tr class="order-header-row" data-group="' . $groupToken . '"><th colspan="4" style="text-align:center; text-transform:uppercase; position:relative">';
                echo '<span id="group-chevron-' . $groupSerial . '" class="material-icons group-toggle" data-group="' . $groupToken . '" aria-expanded="true" style="cursor:pointer; font-size:18px; vertical-align:middle; margin-top:4px; float:left; margin-left:-12px; padding:5px;">expand_more</span>';
                $whatsappIcon = '<a href="https://wa.me/' . $row['mobile'] . '" target="_blank" style="position:absolute;right: 30px;margin-top: 0px;"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 640 640" style="width:18px; height:18px;"><path fill="rgb(34, 181, 94)" d="M476.9 161.1C435 119.1 379.2 96 319.9 96C197.5 96 97.9 195.6 97.9 318C97.9 357.1 108.1 395.3 127.5 429L96 544L213.7 513.1C246.1 530.8 282.6 540.1 319.8 540.1L319.9 540.1C442.2 540.1 544 440.5 544 318.1C544 258.8 518.8 203.1 476.9 161.1zM319.9 502.7C286.7 502.7 254.2 493.8 225.9 477L219.2 473L149.4 491.3L168 423.2L163.6 416.2C145.1 386.8 135.4 352.9 135.4 318C135.4 216.3 218.2 133.5 320 133.5C369.3 133.5 415.6 152.7 450.4 187.6C485.2 222.5 506.6 268.8 506.5 318.1C506.5 419.9 421.6 502.7 319.9 502.7zM421.1 364.5C415.6 361.7 388.3 348.3 383.2 346.5C378.1 344.6 374.4 343.7 370.7 349.3C367 354.9 356.4 367.3 353.1 371.1C349.9 374.8 346.6 375.3 341.1 372.5C308.5 356.2 287.1 343.4 265.6 306.5C259.9 296.7 271.3 297.4 281.9 276.2C283.7 272.5 282.8 269.3 281.4 266.5C280 263.7 268.9 236.4 264.3 225.3C259.8 214.5 255.2 216 251.8 215.8C248.6 215.6 244.9 215.6 241.2 215.6C237.5 215.6 231.5 217 226.4 222.5C221.3 228.1 207 241.5 207 268.8C207 296.1 226.9 322.5 229.6 326.2C232.4 329.9 268.7 385.9 324.4 410C359.6 425.2 373.4 426.5 391 423.9C401.7 422.3 423.8 410.5 428.4 397.5C433 384.5 433 373.4 431.6 371.1C430.3 368.6 426.6 367.2 421.1 364.5z"/></svg></a>';
                echo '<a class="customer-link" href="?page=customer_details&id=' . $custId . '" style="cursor:pointer">' . htmlspecialchars(($row['company'] ?: 'Unknown')) . ' - <strong>' . htmlspecialchars(($row['contact'] ?: 'Unknown')) . '</strong></a>' . $whatsappIcon;
                echo '<input type="checkbox" class="group-checkall" data-group="' . $groupToken . '" style="float:right; margin-top:2px;" aria-label="select all">';
                echo '<div class="order-meta">';
                echo 'ORDER DATE: ' . htmlspecialchars(date('d/m/Y', strtotime($row['invoice_date']))) . '<br>';
                echo 'TIME PASSED: ' . htmlspecialchars($timePassed) . '</div>';
                echo '<div class="order-serial">' . $groupSerial . '</div>';
                echo '</th></tr>';
                echo '<tr class="order-detail-row order-items-heading" data-group="' . $groupToken . '"><th style="width:50px;"></th><th>Drinks</th><th style="width:70px;" class="text-center">Price</th><th style="width:60px;" class="text-center">Qty</th></tr>';
                $lastGroupKey = $groupKey;
                $lastGroupToken = $groupToken;
              }

              $itemId = isset($row['item_id']) ? (int)$row['item_id'] : 0;
              if ($itemId > 0) {
                $particulars = isset($row['particulars']) ? (string)$row['particulars'] : '';
                $qty = isset($row['quantity']) ? (float)$row['quantity'] : 0;
                $price = isset($row['price']) ? (float)$row['price'] : 0;
                echo '<tr class="order-detail-row order-item-row" data-order="' . $orderId . '" data-group="' . $lastGroupToken . '">';
                echo '<td><div><input type="checkbox" class="order-item-check" name="bulk_item_ids[]" value="' . $itemId . '" data-order="' . $orderId . '" data-group="' . $lastGroupToken . '"' . (!$isPending ? ' disabled' : '') . '> <a href="#" class="has-checkbox">' . (int)$groupItemSerial++ . '</a></div></td>';
                echo '<td>' . htmlspecialchars($particulars ?: '—') . '</td>';
                echo '<td class="text-center"><a href="#">' . number_format($price, 2) . '</a></td>';
                if ($isPending) {
                  echo '<td class="text-center"><button type="button" class="order-qty-edit" data-item-id="' . $itemId . '" data-quantity="' . (int)$qty . '" aria-label="Edit quantity for item ' . $itemId . '" title="Click to edit quantity">' . (int)$qty . '</button></td>';
                } else {
                  echo '<td class="text-center">' . number_format($qty) . '</td>';
                }
                echo '</tr>';
              }
            }
            if ($lastGroupToken !== null) {
              echo '<tr class="group-action-row" data-group="' . $lastGroupToken . '" hidden><th colspan="4" class="order-actions"><button type="button" class="btn btn-success btn-sm approve-group-button" data-group="' . $lastGroupToken . '" disabled>Approve</button><button type="button" class="btn btn-danger btn-sm delete-group-button" data-group="' . $lastGroupToken . '" aria-label="Delete selected items" title="Delete selected items" disabled><span aria-hidden="true">&times;</span></button></th></tr>';
              echo '</tbody></table></div></div>';
            }
          } else {
            echo '<div class="text-center text-muted py-3">No orders found</div>';
          }
          ?>
</div>

  <form id="groupApprovalForm" method="post" action="?page=customer_order" style="display:none">
  <input type="hidden" name="bulk_approve" value="1">
</form>
<form id="groupDeletionForm" method="post" action="?page=customer_order" style="display:none">
  <input type="hidden" name="bulk_delete" value="1">
</form>
<form id="quantityEditForm" method="post" action="?page=customer_order" hidden>
  <input type="hidden" name="update_item_quantity" value="1">
  <input type="hidden" name="item_id" value="">
  <input type="hidden" name="quantity" value="">
</form>

<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
  (function () {
    var groupApprovalForm = document.getElementById('groupApprovalForm');
    var groupDeletionForm = document.getElementById('groupDeletionForm');
    var quantityEditForm = document.getElementById('quantityEditForm');

    function getSelectedGroupItems(groupToken) {
      return Array.prototype.slice.call(document.querySelectorAll(
        '.order-item-check[data-group="' + groupToken + '"]:checked:not(:disabled)'
      ));
    }

    function updateGroupButtons() {
      document.querySelectorAll('.group-action-row').forEach(function (row) {
        var groupToken = row.getAttribute('data-group');
        var hasSelection = groupToken && getSelectedGroupItems(groupToken).length > 0;
        row.hidden = !hasSelection;
        row.querySelectorAll('button').forEach(function (button) {
          button.disabled = !hasSelection;
        });
      });
    }

    function editItemQuantity(button) {
      if (typeof Swal === 'undefined' || !quantityEditForm) return;

      var currentQuantity = Number(button.getAttribute('data-quantity'));
      Swal.fire({
        title: 'Edit quantity',
        input: 'number',
        inputValue: Number.isSafeInteger(currentQuantity) && currentQuantity > 0 ? currentQuantity : 1,
        inputAttributes: { min: '1', step: '1', inputmode: 'numeric', pattern: '[0-9]*' },
        showCancelButton: true,
        confirmButtonText: 'Save',
        cancelButtonText: 'Cancel',
        inputValidator: function (value) {
          var rawQuantity = String(value == null ? '' : value).trim();
          var quantity = Number(rawQuantity);
          if (!/^[0-9]+$/.test(rawQuantity) || !Number.isSafeInteger(quantity) || quantity < 1) {
            return 'Enter a positive whole-number quantity.';
          }
        }
      }).then(function (result) {
        if (!result.isConfirmed) return;
        var rawQuantity = String(result.value == null ? '' : result.value).trim();
        var quantity = Number(rawQuantity);
        if (!/^[0-9]+$/.test(rawQuantity) || !Number.isSafeInteger(quantity) || quantity < 1) return;

        quantityEditForm.elements.item_id.value = button.getAttribute('data-item-id');
        quantityEditForm.elements.quantity.value = String(quantity);
        HTMLFormElement.prototype.submit.call(quantityEditForm);
      });
    }

    document.addEventListener('click', function (event) {
      var quantityButton = event.target.closest('.order-qty-edit');
      if (!quantityButton) return;
      event.preventDefault();
      editItemQuantity(quantityButton);
    });

    function submitGroupItems(form, groupToken, confirmTitle, confirmText, confirmButtonText, confirmButtonColor) {
      if (!form) return;
      var selectedItems = getSelectedGroupItems(groupToken);
      if (!selectedItems.length) return;

      form.querySelectorAll('.group-action-item').forEach(function (input) {
        input.remove();
      });
      selectedItems.forEach(function (checkbox) {
        var input = document.createElement('input');
        input.type = 'hidden';
        input.name = 'bulk_item_ids[]';
        input.value = checkbox.value;
        input.className = 'group-action-item';
        form.appendChild(input);
      });

      var submit = function () {
        HTMLFormElement.prototype.submit.call(form);
      };
      if (typeof Swal === 'undefined') {
        if (confirm(confirmText)) submit();
        return;
      }
      Swal.fire({
        title: confirmTitle,
        text: confirmText,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: confirmButtonColor,
        cancelButtonColor: '#6c757d',
        confirmButtonText: confirmButtonText,
        cancelButtonText: 'Cancel'
      }).then(function (result) {
        if (result.isConfirmed) submit();
      });
    }

    updateGroupButtons();

    document.addEventListener('click', function (e) {
      var approveButton = e.target.closest('.approve-group-button');
      var deleteButton = e.target.closest('.delete-group-button');
      var actionButton = approveButton || deleteButton;
      if (!actionButton) return;

      e.preventDefault();
      var groupToken = actionButton.getAttribute('data-group');
      if (approveButton) {
        submitGroupItems(
          groupApprovalForm,
          groupToken,
          'Approve selected items?',
          'The selected items will be invoiced under their original orders.',
          'Approve',
          '#198754'
        );
      } else {
        submitGroupItems(
          groupDeletionForm,
          groupToken,
          'Delete selected items?',
          'Only selected items will be deleted. Unselected items in their orders will remain.',
          'Delete',
          '#d33'
        );
      }
    });

    document.addEventListener('click', function (e) {
      var toggleEl = e.target.closest('.group-toggle');
      if (!toggleEl) return;

      e.preventDefault();

      var groupToken = toggleEl.getAttribute('data-group');
      if (!groupToken) return;

      var chevron = document.getElementById('group-chevron-' + groupToken.replace('group-', ''));
      var itemRows = document.querySelectorAll('.order-detail-row[data-group="' + groupToken + '"]');
      if (!itemRows.length || !chevron) return;

      var isHidden = itemRows[0].style.display === 'none';
      itemRows.forEach(function (row) {
        row.style.display = isHidden ? '' : 'none';
      });
      chevron.textContent = isHidden ? 'expand_more' : 'chevron_right';
      chevron.setAttribute('aria-expanded', isHidden ? 'true' : 'false');
    });

    document.addEventListener('click', function (e) {
      var itemLink = e.target.closest('a.has-checkbox');
      if (itemLink) e.preventDefault();
    });

    document.addEventListener('change', function (e) {
      var cb = e.target;
      if (!cb || !cb.type || cb.type !== 'checkbox') return;

      if (cb.classList.contains('group-checkall')) {
        var groupToken = cb.getAttribute('data-group');
        var items = groupToken ? document.querySelectorAll('.order-item-check[data-group="' + groupToken + '"]') : [];
        items.forEach(function (itemCheckbox) {
          if (itemCheckbox.disabled) return;
          itemCheckbox.checked = cb.checked;
          itemCheckbox.closest('tr').classList.toggle('is-selected', cb.checked);
        });
        cb.indeterminate = false;
      } else if (cb.name === 'bulk_item_ids[]') {
        var groupItems = Array.prototype.slice.call(document.querySelectorAll('.order-item-check[data-group="' + cb.getAttribute('data-group') + '"]')).filter(function (itemCheckbox) {
          return !itemCheckbox.disabled;
        });
        var selectedCount = groupItems.filter(function (itemCheckbox) {
          return itemCheckbox.checked;
        }).length;
        cb.closest('tr').classList.toggle('is-selected', cb.checked);
        var groupCheckAll = document.querySelector('.group-checkall[data-group="' + cb.getAttribute('data-group') + '"]');
        if (groupCheckAll) {
          groupCheckAll.checked = groupItems.length > 0 && selectedCount === groupItems.length;
          groupCheckAll.indeterminate = selectedCount > 0 && selectedCount < groupItems.length;
        }
      } else {
        return;
      }

      updateGroupButtons();
    });
  })();
</script>