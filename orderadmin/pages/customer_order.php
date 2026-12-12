<?php
require_once __DIR__ . '/../functions.php';

global $c;

// Approve the checked items from any number of orders, creating one invoice per order.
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

    if ($itemIds) {
        $itemIdList = implode(',', $itemIds);
        $itemsSql = "SELECT i.id, i.customer_order_id, i.product_id, i.product_variance_id, i.quantity, i.price,
                            co.customer_id, co.invoice_date
                       FROM customer_order_item i
                       INNER JOIN customer_order co ON co.id = i.customer_order_id
                      WHERE i.id IN ($itemIdList)
                        AND i.product_variance_id IS NOT NULL
                        AND i.product_variance_id > 0
                        AND LOWER(COALESCE(co.status, '')) <> 'approved'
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
            $invoice = R::dispense('invoice');
            $invoice->customer_id = $orderData['customer_id'];
            $invoice->customer_order_id = (int)$orderId;
            $invoice->invoice_date = $orderData['invoice_date'] ?: today();
            $invoice->delivery_date = $invoice->invoice_date;
            $invoice->status = 'approved';
            $invoice->created_by = isset($_SESSION['UID']) ? (int)$_SESSION['UID'] : (function_exists('uid') ? uid() : null);
            $invoice->branch_id = isset($_SESSION['branch_id']) ? (int)$_SESSION['branch_id'] : 1;
            $invoiceId = R::store($invoice);

            $approvedItemIds = [];
            foreach ($orderData['items'] as $item) {
                $invoiceItem = R::dispense('invoice_item');
                $invoiceItem->invoice_id = (int)$invoiceId;
                $invoiceItem->product_id = isset($item['product_id']) ? (int)$item['product_id'] : null;
                $invoiceItem->product_variance_id = (int)$item['product_variance_id'];
                $invoiceItem->quantity = (float)$item['quantity'];
                $invoiceItem->price = (float)$item['price'];
                $invoiceItem->delivery_date = $invoice->invoice_date;
                R::store($invoiceItem);
                $approvedItemIds[] = (int)$item['id'];
            }

            if ($approvedItemIds) {
                $approvedItemIdList = implode(',', $approvedItemIds);
                mysqli_query($c, "DELETE FROM customer_order_item WHERE customer_order_id = " . (int)$orderId . " AND id IN ($approvedItemIdList)");

                $remainingResult = mysqli_query($c, "SELECT COUNT(*) AS remaining FROM customer_order_item WHERE customer_order_id = " . (int)$orderId);
                $remainingRow = $remainingResult ? mysqli_fetch_assoc($remainingResult) : null;
                $remaining = $remainingRow ? (int)$remainingRow['remaining'] : 0;
                if ($remaining === 0) {
                    mysqli_query($c, "DELETE FROM customer_order WHERE id = " . (int)$orderId);
                }

                if (function_exists('orderadminNotifyCustomer')) {
                    try {
                        orderadminNotifyCustomer(
                            $orderData['customer_id'],
                            "Items from your order #{$orderId} have been approved.",
                            'Order Approved'
                        );
                    } catch (Throwable $error) {
                        error_log('Bulk order approval push failed: ' . $error->getMessage());
                    }
                }
                $bulkApprovedOrders++;
                $bulkApprovedItems += count($approvedItemIds);
            }
        }
    }

    $bulkApprovalMessage = $bulkApprovedItems
        ? "Approved {$bulkApprovedItems} item" . ($bulkApprovedItems === 1 ? '' : 's') . " across {$bulkApprovedOrders} order" . ($bulkApprovedOrders === 1 ? '' : 's') . '.'
        : 'Select at least one eligible order item to approve.';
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

    // Store invoice + invoice_items here (no redirect to invoice page)
    $invoice = R::dispense('invoice');
    $invoice->customer_id = (int)$order->customer_id;
    $invoice->customer_order_id = (int)$order->id;
    $invoice->invoice_date = isset($order->invoice_date) ? $order->invoice_date : today();
    $invoice->delivery_date = $invoice->invoice_date;
    $invoice->status = 'approved';
    $invoice->created_by = isset($_SESSION['UID']) ? (int)$_SESSION['UID'] : (function_exists('uid') ? uid() : null);
    $invoice->branch_id = isset($_SESSION['branch_id']) ? $_SESSION['branch_id'] : 1;
    $invoiceId = R::store($invoice);

    $approvedItemIds = [];
    while ($item = mysqli_fetch_object($itemsResult)) {
        $varianceId = isset($item->product_variance_id) ? (int)$item->product_variance_id : 0;
        if ($varianceId <= 0) continue;

        $ii = R::dispense('invoice_item');
        $ii->invoice_id = (int)$invoiceId;
        $ii->product_id = isset($item->product_id) ? (int)$item->product_id : null;
        $ii->product_variance_id = $varianceId;
        $ii->quantity = isset($item->quantity) ? (float)$item->quantity : 0;
        $ii->price = isset($item->price) ? (float)$item->price : 0;
        $ii->delivery_date = $invoice->invoice_date;
        R::store($ii);

        if (isset($item->id)) {
            $approvedItemIds[] = (int)$item->id;
        }
    }

    if (!empty($approvedItemIds)) {
        $approvedList = implode(',', array_values(array_filter(array_map('intval', $approvedItemIds))));
        mysqli_query($c, "DELETE FROM customer_order_item WHERE customer_order_id = $id AND id IN ($approvedList)");
    }

    $remainRes = mysqli_query($c, "SELECT COUNT(*) c FROM customer_order_item WHERE customer_order_id = $id");
    $remain = $remainRes ? (int)mysqli_fetch_object($remainRes)->c : 0;
    if ($remain <= 0) {
        mysqli_query($c, "DELETE FROM customer_order WHERE id = $id");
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
    if ($order && strtolower((string)$order->status) !== 'approved') {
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

// Get filter parameters
$fromDate = date('Y-m-d', strtotime('-5 days'));
$toDate = date('Y-m-d');

$get = isset($get) ? $get : (object)(isset($_GET) ? $_GET : []);
if (isset($get) && isset($get->from) && $get->from) {
    $fromDate = preg_replace('/[^0-9\-]/', '', (string)$get->from);
    $_SESSION['co_from'] = $fromDate;
} elseif (!empty($_SESSION['co_from'])) {
    $fromDate = preg_replace('/[^0-9\-]/', '', (string)$_SESSION['co_from']);
}
if (isset($get) && isset($get->to) && $get->to) {
    $toDate = preg_replace('/[^0-9\-]/', '', (string)$get->to);
    $_SESSION['co_to'] = $toDate;
} elseif (!empty($_SESSION['co_to'])) {
    $toDate = preg_replace('/[^0-9\-]/', '', (string)$_SESSION['co_to']);
}

// Fetch orders
$fromSql = mysqli_real_escape_string($c, $fromDate);
$toSql = mysqli_real_escape_string($c, $toDate);
$where = " WHERE DATE(co.invoice_date) BETWEEN '$fromSql' AND '$toSql' ";

$sql = "SELECT co.id, co.customer_id, co.invoice_date, co.status, c.company, c.contact, c.mobile,
               coItems(co.id) items_html,
               IFNULL(SUM(i.quantity),0) qty,
               IFNULL(SUM(i.quantity*i.price),0) amount
          FROM customer_order co
          LEFT JOIN customer c ON c.id=co.customer_id
          LEFT JOIN customer_order_item i ON i.customer_order_id=co.id
          LEFT JOIN product_variance pv ON pv.id=i.product_variance_id
          $where
         GROUP BY co.id
         ORDER BY DATE(co.invoice_date) DESC, co.customer_id ASC, co.id DESC
         LIMIT 50";
$res = mysqli_query($c, $sql);

?>
<style>
  @import url('https://fonts.googleapis.com/icon?family=Material+Icons');

  * { box-sizing: border-box; }
  th { text-align: center; }
  .btn { margin-right: 15px; border-radius: 15px; width: 80px; }
  .filter-form {
    background: #f8f9fa;
    padding: 10px;
    border-radius: 8px;
    margin-bottom: 12px;
  }
  .orders-table {
    width: 100%;
    margin-bottom: 0;
    font-size: .8rem;
    table-layout: auto;
  }
  .orders-table th,
  .orders-table td {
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
  .order-header-row th { text-transform: uppercase; position: relative; text-align: center; }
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
  .order-actions { position: relative; height: 40px; text-align: center; }
  .order-actions .approve-group-button {
    position: absolute;
    left: 50%;
    top: 50%;
    transform: translate(-50%, -50%);
  }
  .order-actions .delete-button {
    position: absolute;
    right: 4px;
    top: 50%;
    transform: translateY(-50%);
    width: 30px;
    min-width: 30px;
    height: 30px;
    padding: 0;
    margin-right: 0 !important;
    border-radius: 50% !important;
    background: #f0f0f0 !important;
    border-color: #e0e0e0 !important;
    color: #888 !important;
    font-size: 18px;
    line-height: 30px;
  }
  .bulk-approval-cell { text-align: right; }
  .bulk-approve-button {
    width: auto;
    margin: 0;
    padding: 8px 16px;
    white-space: nowrap;
  }
  @media (max-width: 575px) {
    .orders-table { font-size: .7rem; }
  }
</style>

<form class="filter-form" method="get" action="">
  <input type="hidden" name="page" value="customer_order">
  <div class="row g-2">
    <div class="col-6">
      <input type="date" name="from" class="form-control" value="<?php echo htmlspecialchars($fromDate); ?>" onchange="filterOrders()">
    </div>
    <div class="col-6">
      <input type="date" name="to" class="form-control" value="<?php echo htmlspecialchars($toDate); ?>" onchange="filterOrders()">
    </div>
  </div>
</form>

<?php if (!empty($bulkApprovalMessage)): ?>
  <div class="alert alert-info py-2" role="status"><?php echo htmlspecialchars($bulkApprovalMessage); ?></div>
<?php endif; ?>

<div class="orders">
  <form id="bulkApprovalForm" method="post" action="<?php echo htmlspecialchars('?page=customer_order&from=' . urlencode($fromDate) . '&to=' . urlencode($toDate), ENT_QUOTES); ?>">
    <input type="hidden" name="bulk_approve" value="1">
    <div class="table-responsive">
      <table class="table table-bordered orders-table">
        <tbody>
          <?php
          if ($res && mysqli_num_rows($res) > 0) {
            $groupSerial = 0;
            $lastGroupKey = null;
            $lastGroupToken = null;
            while ($row = mysqli_fetch_assoc($res)) {
              $orderDate = new DateTime($row['invoice_date']);
              $now = new DateTime();
              $interval = $orderDate->diff($now);
              $days = $interval->days;
              $hours = $interval->h;
              $timePassed = ($days > 0) ? "{$days}d {$hours}h" : "{$hours}h";
              $orderId = (int)$row['id'];
              $custId = (int)$row['customer_id'];
              $isApproved = strtolower((string)$row['status']) === 'approved';
              $groupKey = date('Y-m-d', strtotime($row['invoice_date'])) . ':' . $custId;

              if ($groupKey !== $lastGroupKey) {
                if ($lastGroupToken !== null) {
                  echo '<tr class="group-action-row" data-group="' . $lastGroupToken . '"><th colspan="4" class="order-actions"><button type="button" class="btn btn-success btn-sm approve-group-button" data-group="' . $lastGroupToken . '">Approve</button></th></tr>';
                }
                $groupSerial++;
                $groupToken = 'group-' . $groupSerial;
                echo '<tr class="order-header-row"><th colspan="4" style="text-align:center; text-transform:uppercase; position:relative">';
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

              echo '<tr class="order-detail-row order-invoice-row" data-group="' . $lastGroupToken . '"><td colspan="4" style="position:relative; height:40px;"><strong>Order #' . $orderId . '</strong>';
              if (!$isApproved) {
                echo '<button type="button" class="btn btn-sm delete-button" onclick="deleteOrder(' . $orderId . ')" aria-label="Delete order" title="Delete order">&times;</button>';
              } else {
                echo ' <span class="badge bg-success">Approved</span>';
              }
              echo '</td></tr>';
              $itemsSql = "SELECT i.id, i.quantity, i.price, pv.particulars
                             FROM customer_order_item i
                             LEFT JOIN product_variance pv ON pv.id=i.product_variance_id
                            WHERE i.customer_order_id=$orderId";
              $itemsRes = mysqli_query($c, $itemsSql);
              $itemSerial = 1;
              if ($itemsRes) {
                while ($item = mysqli_fetch_object($itemsRes)) {
                  $particulars = isset($item->particulars) ? (string)$item->particulars : '';
                  $qty = isset($item->quantity) ? (float)$item->quantity : 0;
                  $price = isset($item->price) ? (float)$item->price : 0;
                  $itemId = isset($item->id) ? (int)$item->id : 0;
                  echo '<tr class="order-detail-row order-item-row" data-order="' . $orderId . '" data-group="' . $lastGroupToken . '">';
                  echo '<td><div><input type="checkbox" class="order-item-check" name="bulk_item_ids[]" value="' . $itemId . '" data-order="' . $orderId . '" data-group="' . $lastGroupToken . '"> <a href="#" class="has-checkbox">' . (int)$itemSerial++ . '</a></div></td>';
                  echo '<td>' . htmlspecialchars($particulars ?: '—') . '</td>';
                  echo '<td class="text-center"><a href="#">' . number_format($price, 2) . '</a></td>';
                  echo '<td class="text-center">' . number_format($qty) . '</td>';
                  echo '</tr>';
                }
              }
            }
            if ($lastGroupToken !== null) {
              echo '<tr class="group-action-row" data-group="' . $lastGroupToken . '"><th colspan="4" class="order-actions"><button type="button" class="btn btn-success btn-sm approve-group-button" data-group="' . $lastGroupToken . '">Approve</button></th></tr>';
            }
          } else {
            echo '<tr><td colspan="4" class="text-center text-muted">No orders found</td></tr>';
          }
          ?>
        </tbody>
        <tfoot>
          <tr>
            <td colspan="4" class="bulk-approval-cell">
              <button id="bulkApproveButton" type="submit" class="btn btn-success bulk-approve-button" disabled>Approve Selected</button>
            </td>
          </tr>
        </tfoot>
      </table>
    </div>
  </form>
</div>

<form id="coDeleteForm" method="post" action="?page=customer_order" style="display:none">
  <input type="hidden" name="delete_id" id="coDeleteId" value="">
  <input type="hidden" name="from" value="<?php echo htmlspecialchars($fromDate, ENT_QUOTES); ?>">
  <input type="hidden" name="to" value="<?php echo htmlspecialchars($toDate, ENT_QUOTES); ?>">
</form>
<form id="groupApprovalForm" method="post" action="<?php echo htmlspecialchars('?page=customer_order&from=' . urlencode($fromDate) . '&to=' . urlencode($toDate), ENT_QUOTES); ?>" style="display:none">
  <input type="hidden" name="bulk_approve" value="1">
</form>

<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
  function filterOrders() {
    var from = document.querySelector('input[name="from"]').value;
    var to = document.querySelector('input[name="to"]').value;
    var url = '?page=customer_order';
    if (from) url += '&from=' + encodeURIComponent(from);
    if (to) url += '&to=' + encodeURIComponent(to);
    window.location.href = url;
  }

  (function () {
    var bulkForm = document.getElementById('bulkApprovalForm');
    var bulkApproveButton = document.getElementById('bulkApproveButton');
    var groupApprovalForm = document.getElementById('groupApprovalForm');

    function getSelectedOrderItems() {
      return Array.prototype.slice.call(document.querySelectorAll('.order-item-check:checked'));
    }

    function updateBulkApproveButton() {
      if (!bulkApproveButton) return;
      var selectedCount = getSelectedOrderItems().length;
      bulkApproveButton.disabled = selectedCount === 0;
      bulkApproveButton.textContent = selectedCount ? 'Approve Selected (' + selectedCount + ')' : 'Approve Selected';
    }

    if (bulkForm) {
      bulkForm.addEventListener('submit', function (e) {
        e.preventDefault();
        var selectedItems = getSelectedOrderItems();
        if (!selectedItems.length) {
          updateBulkApproveButton();
          return;
        }

        var submitBulkApproval = function () {
          HTMLFormElement.prototype.submit.call(bulkForm);
        };
        if (typeof Swal === 'undefined') {
          if (confirm('Approve ' + selectedItems.length + ' selected order item' + (selectedItems.length === 1 ? '' : 's') + '?')) {
            submitBulkApproval();
          }
          return;
        }

        Swal.fire({
          title: 'Approve selected items?',
          text: 'Selected items across all chosen orders will be invoiced.',
          icon: 'question',
          showCancelButton: true,
          confirmButtonColor: '#198754',
          cancelButtonColor: '#6c757d',
          confirmButtonText: 'Approve',
          cancelButtonText: 'Cancel'
        }).then(function (result) {
          if (result.isConfirmed) submitBulkApproval();
        });
      });
    }

    updateBulkApproveButton();

    document.addEventListener('click', function (e) {
      var approveButton = e.target.closest('.approve-group-button');
      if (!approveButton) return;

      e.preventDefault();
      if (!groupApprovalForm) return;
      var groupToken = approveButton.getAttribute('data-group');
      if (!groupToken) return;
      var groupItems = Array.prototype.slice.call(document.querySelectorAll('.order-item-check[data-group="' + groupToken + '"]'));
      var selectedGroupItems = groupItems.filter(function (checkbox) {
        return checkbox.checked;
      });
      var itemsToApprove = selectedGroupItems.length ? selectedGroupItems : groupItems;
      if (!itemsToApprove.length) return;

      groupApprovalForm.querySelectorAll('.group-approval-item').forEach(function (input) {
          input.remove();
      });
      itemsToApprove.forEach(function (checkbox) {
        var input = document.createElement('input');
        input.type = 'hidden';
        input.name = 'bulk_item_ids[]';
        input.value = checkbox.value;
        input.className = 'group-approval-item';
        groupApprovalForm.appendChild(input);
      });
      var submitApproval = function () {
        HTMLFormElement.prototype.submit.call(groupApprovalForm);
      };

      if (typeof Swal === 'undefined') {
        console.error('SweetAlert2 did not load; order approval was not submitted.');
        return;
      }

      Swal.fire({
        title: selectedGroupItems.length ? 'Approve selected items?' : 'Approve all items in this group?',
        text: selectedGroupItems.length
          ? 'Selected items in this group will be invoiced by their original order.'
          : 'All items for this customer and date will be invoiced by their original order.',
        icon: 'question',
        showCancelButton: true,
        confirmButtonColor: '#198754',
        cancelButtonColor: '#6c757d',
        confirmButtonText: 'Approve',
        cancelButtonText: 'Cancel'
      }).then(function (result) {
        if (result.isConfirmed) submitApproval();
      });
    });

    window.deleteOrder = function (id) {
      var input = document.getElementById('coDeleteId');
      var form = document.getElementById('coDeleteForm');
      if (!input || !form) return;

      if (typeof Swal === 'undefined') {
        console.error('SweetAlert2 did not load; order deletion was not submitted.');
        return;
      }

      Swal.fire({
        title: 'Delete this order?',
        text: 'This cannot be undone.',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#d33',
        cancelButtonColor: '#6c757d',
        confirmButtonText: 'Delete',
        cancelButtonText: 'Cancel'
      }).then(function (result) {
        if (!result.isConfirmed) return;
        input.value = id;
        form.submit();
      });
    };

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
          itemCheckbox.checked = cb.checked;
          itemCheckbox.closest('tr').classList.toggle('is-selected', cb.checked);
        });
        cb.indeterminate = false;
      } else if (cb.name === 'bulk_item_ids[]') {
        var groupItems = Array.prototype.slice.call(document.querySelectorAll('.order-item-check[data-group="' + cb.getAttribute('data-group') + '"]'));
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

      updateBulkApproveButton();
    });
  })();
</script>