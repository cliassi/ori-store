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
  .btn { margin-right: 8px; border-radius: 15px; width: auto; }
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
  }
  .orders-table th,
  .orders-table td {
    padding: 8px 7px !important;
    vertical-align: middle;
  }
  .orders-table th:first-child,
  .orders-table td:first-child {
    width: 68px;
    text-align: center;
  }
  .orders-table th:nth-child(3),
  .orders-table td:nth-child(3) { width: 76px; text-align: center; }
  .orders-table th:nth-child(4),
  .orders-table td:nth-child(4) { width: 54px; text-align: center; }
  .orders-table th:last-child,
  .orders-table td:last-child { width: 116px; text-align: center; }
  .order-group-heading td {
    background: #e5f6f2;
    color: #075e54;
    font-weight: 700;
    padding: 9px 10px !important;
  }
  .order-group-heading a {
    float: right;
    color: #22b55e;
    text-decoration: none;
  }
  .order-summary-row td {
    background: #f4f7f8;
    font-weight: 600;
  }
  .order-select-cell { white-space: nowrap; }
  .order-toggle {
    cursor: pointer;
    vertical-align: middle;
    font-size: 18px;
  }
  .order-item-row td { background: #fff; }
  .order-item-row.is-selected td { background: #e7f1ff; }
  .order-item-check,
  .order-checkall { width: 15px; height: 15px; }
  .order-actions { white-space: nowrap; }
  .order-actions .approve-button { padding: 5px 10px; }
  .order-actions .delete-button {
    width: 30px;
    height: 30px;
    padding: 0;
    border-radius: 50%;
    background: #f0f0f0;
    border-color: #e0e0e0;
    color: #888;
    line-height: 26px;
  }
  .bulk-approval-cell { text-align: right; }
  .bulk-approve-button {
    width: auto;
    margin: 0;
    padding: 8px 16px;
    white-space: nowrap;
  }
  @media (max-width: 575px) {
    .orders-table { font-size: .72rem; }
    .orders-table th,
    .orders-table td { padding: 7px 5px !important; }
    .orders-table th:first-child,
    .orders-table td:first-child { width: 58px; }
    .orders-table th:last-child,
    .orders-table td:last-child { width: 106px; }
    .order-actions .approve-button { padding: 5px 7px; }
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
        <thead>
          <tr>
            <th>Order</th>
            <th>Item</th>
            <th>Price</th>
            <th>Qty</th>
            <th>Action</th>
          </tr>
        </thead>
        <tbody>
          <?php
          if ($res && mysqli_num_rows($res) > 0) {
            $serial = 1;
            $lastGroupKey = null;
            while ($row = mysqli_fetch_assoc($res)) {
              $orderDate = new DateTime($row['invoice_date']);
              $now = new DateTime();
              $interval = $orderDate->diff($now);
              $days = $interval->days;
              $hours = $interval->h;
              $timePassed = ($days > 0) ? "{$days}d {$hours}h" : "{$hours}h";
              $orderId = (int)$row['id'];
              $custId = (int)$row['customer_id'];
              $orderSerial = (int)$serial++;
              $groupDateKey = date('Y-m-d', strtotime($row['invoice_date']));
              $groupKey = $groupDateKey . ':' . $custId;
              $isApproved = strtolower((string)$row['status']) === 'approved';

              if ($groupKey !== $lastGroupKey) {
                $groupLabel = date('d/m/Y', strtotime($row['invoice_date'])) . ' - ' .
                  ($row['company'] ?: 'Unknown') . ' - ' . ($row['contact'] ?: 'Unknown');
                $mobile = preg_replace('/\D+/', '', (string)$row['mobile']);
                echo '<tr class="order-group-heading"><td colspan="5">' . htmlspecialchars($groupLabel);
                if ($mobile !== '') {
                  echo '<a href="https://wa.me/' . htmlspecialchars($mobile, ENT_QUOTES) . '" target="_blank" rel="noopener" aria-label="WhatsApp customer">WhatsApp</a>';
                }
                echo '</td></tr>';
                $lastGroupKey = $groupKey;
              }

              echo '<tr class="order-summary-row" data-order="' . $orderId . '">';
              echo '<td class="order-select-cell"><input type="checkbox" class="order-checkall" data-order="' . $orderId . '" aria-label="Select all items in order ' . $orderId . '"' . ($isApproved ? ' disabled' : '') . '> <span>' . $orderSerial . '</span></td>';
              echo '<td colspan="3"><span id="order-chevron-' . $orderId . '" class="material-icons order-toggle" data-order="' . $orderId . '" aria-expanded="true">expand_more</span> Order #' . $orderId . ' &middot; ' . htmlspecialchars($timePassed) . '</td>';
              echo '<td class="order-actions">';
              if (!$isApproved) {
                echo '<button type="button" value="' . $orderId . '" class="btn btn-success btn-sm approve-button">Approve</button>';
                echo '<button type="button" class="btn btn-sm delete-button" onclick="deleteOrder(' . $orderId . ')" aria-label="Delete order" title="Delete order">&times;</button>';
              } else {
                echo '<span class="badge bg-success">Approved</span>';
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
                  echo '<tr class="order-item-row" data-order="' . $orderId . '">';
                  echo '<td><input type="checkbox" class="order-item-check" name="bulk_item_ids[]" value="' . $itemId . '" data-order="' . $orderId . '" aria-label="Select item ' . $itemSerial . ' from order ' . $orderId . '"' . ($isApproved ? ' disabled' : '') . '> ' . $itemSerial++ . '</td>';
                  echo '<td>' . htmlspecialchars($particulars ?: '—') . '</td>';
                  echo '<td>' . number_format($price, 2) . '</td>';
                  echo '<td>' . number_format($qty) . '</td>';
                  echo '<td></td>';
                  echo '</tr>';
                }
              }
            }
          } else {
            echo '<tr><td colspan="5" class="text-center text-muted">No orders found</td></tr>';
          }
          ?>
        </tbody>
        <tfoot>
          <tr>
            <td colspan="5" class="bulk-approval-cell">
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
<form id="coApproveForm" method="post" action="<?php echo htmlspecialchars('?page=customer_order&from=' . urlencode($fromDate) . '&to=' . urlencode($toDate), ENT_QUOTES); ?>" style="display:none">
  <input type="hidden" name="approve_form" id="coApproveId" value="">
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
      var approveButton = e.target.closest('.approve-button');
      if (!approveButton) return;

      e.preventDefault();
      var form = document.getElementById('coApproveForm');
      var approveId = document.getElementById('coApproveId');
      if (!form || !approveId) return;

      var submitApproval = function () {
        form.querySelectorAll('.single-approve-item').forEach(function (input) {
          input.remove();
        });
        document.querySelectorAll('.order-item-check[data-order="' + approveButton.value + '"]:checked').forEach(function (checkbox) {
          var input = document.createElement('input');
          input.type = 'hidden';
          input.name = 'coi[]';
          input.value = checkbox.value;
          input.className = 'single-approve-item';
          form.appendChild(input);
        });
        approveId.value = approveButton.value;
        HTMLFormElement.prototype.submit.call(form);
      };

      if (typeof Swal === 'undefined') {
        console.error('SweetAlert2 did not load; order approval was not submitted.');
        return;
      }

      Swal.fire({
        title: 'Approve this order?',
        text: 'The selected items will be approved and invoiced.',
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
      var toggleEl = e.target.closest('.order-toggle');
      if (!toggleEl) return;

      e.preventDefault();

      var orderId = toggleEl.getAttribute('data-order');
      if (!orderId) return;

      var chevron = document.getElementById('order-chevron-' + orderId);
      var itemRows = document.querySelectorAll('.order-item-row[data-order="' + orderId + '"]');
      if (!itemRows.length || !chevron) return;

      var isHidden = itemRows[0].style.display === 'none';
      itemRows.forEach(function (row) {
        row.style.display = isHidden ? '' : 'none';
      });
      chevron.textContent = isHidden ? 'expand_more' : 'chevron_right';
      chevron.setAttribute('aria-expanded', isHidden ? 'true' : 'false');
    });

    document.addEventListener('change', function (e) {
      var cb = e.target;
      if (!cb || !cb.type || cb.type !== 'checkbox') return;

      if (cb.classList.contains('order-checkall')) {
        var orderId = cb.getAttribute('data-order');
        var items = orderId ? document.querySelectorAll('.order-item-check[data-order="' + orderId + '"]') : [];
        items.forEach(function (itemCheckbox) {
          itemCheckbox.checked = cb.checked;
          itemCheckbox.closest('tr').classList.toggle('is-selected', cb.checked);
        });
        cb.indeterminate = false;
      } else if (cb.name === 'bulk_item_ids[]') {
        var orderItems = Array.prototype.slice.call(document.querySelectorAll('.order-item-check[data-order="' + cb.getAttribute('data-order') + '"]'));
        var selectedCount = orderItems.filter(function (itemCheckbox) {
          return itemCheckbox.checked;
        }).length;
        cb.closest('tr').classList.toggle('is-selected', cb.checked);
        var orderCheckAll = document.querySelector('.order-checkall[data-order="' + cb.getAttribute('data-order') + '"]');
        if (orderCheckAll) {
          orderCheckAll.checked = orderItems.length > 0 && selectedCount === orderItems.length;
          orderCheckAll.indeterminate = selectedCount > 0 && selectedCount < orderItems.length;
        }
      } else {
        return;
      }

      updateBulkApproveButton();
    });
  })();
</script>