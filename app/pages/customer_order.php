<?php
require_once __DIR__ . '/../../core/customer_balance.php';

$notifyCustomerOrderApproval = function ($customerId, $orderId) {
  $customerId = (int)$customerId;
  $orderId = (int)$orderId;
  if ($customerId < 1 || $orderId < 1 || !function_exists('sendCustomerPush')) {
    return;
  }

  try {
    $results = sendCustomerPush(
      $customerId,
      "Your order #{$orderId} has been confirmed.",
      'Order Confirmed'
    );
    if ($results === false) {
      error_log("Customer order approval push had no registered subscription for order {$orderId}.");
    }
  } catch (Throwable $error) {
    error_log("Customer order approval push failed for order {$orderId}: " . $error->getMessage());
  }
};

$createSingleItemInvoice = function ($order, $item) {
  $creatorId = isset($_SESSION['UID']) ? (int)$_SESSION['UID'] : 0;
  if ($creatorId < 1 && function_exists('uid')) {
    $creatorId = (int)uid();
  }
  if ($creatorId < 1) {
    error_log('Customer order invoice creation skipped: no authenticated creator ID.');
    return 0;
  }

  $variance = R::load('product_variance', (int)$item->product_variance_id);
  if (!$variance || !$variance->id) {
    return 0;
  }
  $product = R::load('product', (int)$variance->product_id);
  if (!$product || !$product->id) {
    return 0;
  }

  $invoice = R::dispense('invoice');
  $invoice->customer_id = (int)$order->customer_id;
  $invoice->customer_order_id = (int)$order->id;
  $invoice->invoice_date = $order->invoice_date ?: today();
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
  $invoiceItem->quantity = isset($item->quantity) ? (float)$item->quantity : 0.0;
  $invoiceItem->price = isset($item->price) ? (float)$item->price : 0.0;
  $invoiceItem->cost = isset($item->cost) && is_numeric($item->cost)
    ? (float)$item->cost
    : (float)$variance->cost;
  $invoiceItem->name = isset($item->name) && trim((string)$item->name) !== ''
    ? trim((string)$item->name)
    : (string)$product->name;
  $invoiceItem->description = isset($item->description) && trim((string)$item->description) !== ''
    ? trim((string)$item->description)
    : (string)$variance->particulars;
  $invoiceItem->delivery_date = $invoice->invoice_date;
  $invoiceItem->branch_id = isset($_SESSION['branch_id']) ? (int)$_SESSION['branch_id'] : 1;
  R::store($invoiceItem);

  return (int)$invoiceId;
};

if (isset($post) && !empty($post->update_item_quantity)) {
  $sendQuantityResponse = function ($statusCode, $payload) {
    if (ob_get_level() > 0) {
      ob_clean();
    }
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload);
    exit;
  };

  $rawItemId = isset($post->item_id) && is_scalar($post->item_id) ? trim((string)$post->item_id) : '';
  $rawQuantity = isset($post->quantity) && is_scalar($post->quantity) ? trim((string)$post->quantity) : '';
  $itemId = ctype_digit($rawItemId) ? filter_var($rawItemId, FILTER_VALIDATE_INT) : false;
  $quantity = ctype_digit($rawQuantity) ? filter_var($rawQuantity, FILTER_VALIDATE_INT) : false;
  if ($itemId === false || $itemId < 1 || $quantity === false || $quantity < 1) {
    $sendQuantityResponse(422, ['success' => false, 'message' => 'Enter a positive whole-number quantity.']);
  }

  $item = R::load('customer_order_item', (int)$itemId);
  if (!$item || !$item->id) {
    $sendQuantityResponse(404, ['success' => false, 'message' => 'Pending item not found.']);
  }
  $order = R::load('customer_order', (int)$item->customer_order_id);
  if (!$order || !$order->id || in_array(strtolower((string)$order->status), ['approved', 'ordered'], true)) {
    $sendQuantityResponse(409, ['success' => false, 'message' => 'This item is no longer pending.']);
  }
  if ((int)R::count('customer_order_item', ' customer_order_id = ? ', [(int)$order->id]) !== 1) {
    $sendQuantityResponse(409, ['success' => false, 'message' => 'Only single-item orders can be edited here.']);
  }

  $item->quantity = (int)$quantity;
  if (!R::store($item)) {
    $sendQuantityResponse(500, ['success' => false, 'message' => 'Quantity could not be saved.']);
  }

  $sendQuantityResponse(200, [
    'success' => true,
    'quantity' => (int)$item->quantity,
    'amount' => (int)$item->quantity * (float)$item->price,
  ]);
}

if (isset($post->bulk_action)) {
  $bulkAction = is_string($post->bulk_action) ? $post->bulk_action : '';
  $submittedOrderIds = isset($post->order_ids) ? (array)$post->order_ids : [];
  $selectedOrderIds = [];
  foreach ($submittedOrderIds as $submittedOrderId) {
    if (is_scalar($submittedOrderId) && ctype_digit((string)$submittedOrderId)) {
      $selectedOrderIds[] = (int)$submittedOrderId;
    }
  }
  $selectedOrderIds = array_values(array_unique(array_filter($selectedOrderIds)));
  $processedOrders = 0;
  $bulkApprovalWarnings = [];
  $confirmedOrderIds = [];
  $confirmedProductNames = [];
  $confirmedCustomerNotifications = [];

  foreach ($selectedOrderIds as $selectedOrderId) {
    $orderBean = R::load('customer_order', $selectedOrderId);
    if (!$orderBean || !$orderBean->id || in_array(strtolower((string)$orderBean->status), ['approved', 'ordered'], true)) {
      continue;
    }

    if ($bulkAction === 'delete') {
      $itemsBeans = R::find('customer_order_item', ' customer_order_id = ? ', [$selectedOrderId]);
      foreach ($itemsBeans as $item) {
        R::trash($item);
      }
      R::trash($orderBean);
      $processedOrders++;
      continue;
    }

    if ($bulkAction !== 'approve') {
      continue;
    }

    $itemsBeans = R::find('customer_order_item', ' customer_order_id = ? ', [$selectedOrderId]);
    $orderTotal = 0;
    foreach ($itemsBeans as $item) {
      $orderTotal += (float)$item->quantity * (float)$item->price;
    }
    $currentBalance = \customerLedgerBalance($orderBean->customer_id);
    $projectedBalance = $currentBalance + $orderTotal;
    if (\customerOrderExceedsDueLimit($orderBean->customer_id, $orderTotal)) {
      $bulkApprovalWarnings[] = "Order #{$selectedOrderId}: projected balance RM " . number_format($projectedBalance, 2) . " exceeds due limit RM " . number_format(\customerDueLimit($orderBean->customer_id), 2) . ".";
    }

    $lastInvoiceId = 0;
    $orderProductNames = [];
    foreach ($itemsBeans as $item) {
      $invoiceId = $createSingleItemInvoice($orderBean, $item);
      if ($invoiceId) {
        $lastInvoiceId = $invoiceId;
        $productName = isset($item->name) ? trim((string)$item->name) : '';
        if ($productName === '' && isset($item->product_id) && (int)$item->product_id > 0) {
          $product = R::load('product', (int)$item->product_id);
          $productName = ($product && $product->id) ? trim((string)$product->name) : '';
        }
        if ($productName !== '') {
          $orderProductNames[] = $productName;
        }
      }
    }

    if ($lastInvoiceId) {
      $orderBean->status = 'ordered';
      $orderBean->invoice_id = $lastInvoiceId;
      R::store($orderBean);
      $confirmedOrderIds[] = $selectedOrderId;
      $confirmedProductNames = array_merge($confirmedProductNames, $orderProductNames);
      $customerId = (int)$orderBean->customer_id;
      if (!isset($confirmedCustomerNotifications[$customerId])) {
        $confirmedCustomerNotifications[$customerId] = [
          'order_ids' => [],
          'product_names' => [],
        ];
      }
      $confirmedCustomerNotifications[$customerId]['order_ids'][] = $selectedOrderId;
      $confirmedCustomerNotifications[$customerId]['product_names'] = array_merge(
        $confirmedCustomerNotifications[$customerId]['product_names'],
        $orderProductNames
      );
      $processedOrders++;
    }
  }

  foreach ($confirmedCustomerNotifications as $customerId => $customerData) {
    $productList = formatOrderNotificationProductNames($customerData['product_names']);
    $confirmedDescription = $productList !== ''
      ? $productList
      : '#' . implode(', #', $customerData['order_ids']);
    $customerOrderCount = count($customerData['order_ids']);
    $customerMessage = $customerOrderCount === 1
      ? 'Your order has been confirmed: ' . $confirmedDescription . '.'
      : $customerOrderCount . ' of your orders have been confirmed: ' . $confirmedDescription . '.';
    sendCustomerPush(
      $customerId,
      $customerMessage,
      $customerOrderCount === 1 ? 'Order Confirmed' : 'Orders Confirmed'
    );
  }

  if ($confirmedOrderIds) {
    $productList = formatOrderNotificationProductNames($confirmedProductNames);
    $confirmedDescription = $productList !== ''
      ? $productList
      : '#' . implode(', #', $confirmedOrderIds);
    $confirmedCount = count($confirmedOrderIds);
    $confirmationMessage = $confirmedCount . ' customer order'
      . ($confirmedCount === 1 ? '' : 's')
      . ' confirmed: ' . $confirmedDescription . '.';
    sendPushToUsersForTemplate(
      'confirm_order',
      $confirmationMessage,
      $confirmedCount === 1 ? 'Order Confirmed' : 'Orders Confirmed'
    );
  }

  if ($bulkAction === 'approve' || $bulkAction === 'delete') {
    $actionLabel = $bulkAction === 'approve' ? 'approved' : 'deleted';
    $bulkActionMessage = $processedOrders
      ? ucfirst($actionLabel) . ' ' . $processedOrders . ' order' . ($processedOrders === 1 ? '' : 's') . '.'
      : 'No eligible orders were selected.';
  } else {
    $bulkActionMessage = 'Invalid bulk action.';
  }
  if ($bulkApprovalWarnings) {
    $orderApprovalWarning = implode(' ', $bulkApprovalWarnings);
  }
}

 if (isset($post->delete_id)) {
   $delete_id = (int)$post->delete_id;
   $orderBean = R::load('customer_order', $delete_id);
   if ($orderBean && $orderBean->id) {
     if (!in_array(strtolower((string)$orderBean->status), ['approved', 'ordered'], true)) {
       $itemsBeans = R::find('customer_order_item', ' customer_order_id = ? ', [$delete_id]);
       foreach ($itemsBeans as $item) {
         R::trash($item);
       }
       R::trash($orderBean);
     }
   }
  //  header('Location: ?page=customer_order');
  //  exit;
 }
// Detail endpoint: return just the modal body HTML when ?detail=ID
if(isset($post->approve_id)){
  $approve_id = (int)$post->approve_id;
  // Fetch the order and items
  $orderBean = R::load('customer_order', $approve_id);
  if ($orderBean && $orderBean->id && !in_array(strtolower((string)$orderBean->status), ['approved', 'ordered'], true)) {
    $itemsBeans = R::find('customer_order_item', ' customer_order_id = ? ', [$approve_id]);
    $orderTotal = 0;
    foreach ($itemsBeans as $item) {
      $orderTotal += (float)$item->quantity * (float)$item->price;
    }
    $currentBalance = \customerLedgerBalance($orderBean->customer_id);
    $projectedBalance = $currentBalance + $orderTotal;
    if (\customerOrderExceedsDueLimit($orderBean->customer_id, $orderTotal)) {
      $orderApprovalWarning = "Invoice warning. Current balance RM " . number_format($currentBalance, 2) . ", order total RM " . number_format($orderTotal, 2) . ", due limit RM " . number_format(\customerDueLimit($orderBean->customer_id), 2) . ", projected balance RM " . number_format($projectedBalance, 2) . ".";
    }

    $lastInvoiceId = 0;
    foreach ($itemsBeans as $item) {
      $lastInvoiceId = $createSingleItemInvoice($orderBean, $item) ?: $lastInvoiceId;
    }

    if ($lastInvoiceId) {
      $orderBean->status = 'ordered';
      $orderBean->invoice_id = $lastInvoiceId;
      R::store($orderBean);
      $notifyCustomerOrderApproval($orderBean->customer_id, $approve_id);
      sendPushToUsersForTemplate(
        'confirm_order',
        "Customer order #{$approve_id} has been confirmed.",
        'Order Confirmed'
      );
    }
  }

}
// Build and auto-submit a form to /store/invoice for a given order id
if (isset($get) && isset($get->approve_form)) {
  $id = (int)$get->approve_form;
  $order = R::load('customer_order', $id);
  if (!($order && $order->id)) {
    echo '<div class="text-danger">Order not found.</div>';
    exit;
  }

  if (!in_array(strtolower((string)$order->status), ['approved', 'ordered'], true)) {
    $items = R::find('customer_order_item', ' customer_order_id = ? ', [$id]);
    $orderTotal = 0;
    foreach ($items as $item) {
      $orderTotal += (float)$item->quantity * (float)$item->price;
    }
    $currentBalance = \customerLedgerBalance($order->customer_id);
    $projectedBalance = $currentBalance + $orderTotal;
    if (\customerOrderExceedsDueLimit($order->customer_id, $orderTotal)) {
      $orderApprovalWarning = "Invoice warning. Current balance RM " . number_format($currentBalance, 2) . ", order total RM " . number_format($orderTotal, 2) . ", due limit RM " . number_format(\customerDueLimit($order->customer_id), 2) . ", projected balance RM " . number_format($projectedBalance, 2) . ".";
    }

    $lastInvoiceId = 0;
    foreach ($items as $item) {
      $lastInvoiceId = $createSingleItemInvoice($order, $item) ?: $lastInvoiceId;
    }

    if ($lastInvoiceId) {
      $order->status = 'ordered';
      $order->invoice_id = $lastInvoiceId;
      R::store($order);
      $notifyCustomerOrderApproval($order->customer_id, $id);
      sendPushToUsersForTemplate(
        'confirm_order',
        "Customer order #{$id} has been confirmed.",
        'Order Confirmed'
      );
    }
  }

  // redir('?page=customer_order');
}
if (isset($get) && isset($get->detail)) {
  $id = (int)$get->detail;
  $hres = select("SELECT co.*, c.company FROM customer_order co LEFT JOIN customer c ON c.id=co.customer_id WHERE co.id=$id LIMIT 1");
  $h = $hres ? mysqli_fetch_object($hres) : null;
  $items = select("SELECT i.*, pv.particulars AS variant, p.name AS product_name FROM customer_order_item i LEFT JOIN product_variance pv ON pv.id=i.product_variance_id LEFT JOIN product p ON p.id=i.product_id WHERE i.customer_order_id=$id");
  ob_start();
  ?>
  <div class="container-fluid">
    <?php if ($h): ?>
      <div class="mb-2">
        <div><strong>Order #</strong> <?php echo (int)$h->id; ?></div>
        <div><strong>Customer</strong> <?php echo htmlspecialchars($h->company ?: '—'); ?></div>
        <div><strong>Order Date</strong> <?php echo htmlspecialchars($h->order_date ?: '—'); ?></div>
        <div><strong>Status</strong> <?php echo htmlspecialchars($h->status ?: '—'); ?></div>
      </div>
    <?php else: ?>
      <div class="text-danger">Order not found.</div>
    <?php endif; ?>

    <div class="table-responsive">
      <table class="table table-sm table-bordered table-striped align-middle mb-0">
        <thead>
          <tr>
            <th style="width:60%">Item</th>
            <th class="text-center" style="width:10%">Qty</th>
            <th class="text-end" style="width:15%">Price</th>
            <th class="text-end" style="width:15%">Subtotal</th>
          </tr>
        </thead>
        <tbody>
          <?php
          $totalQty = 0; $totalAmt = 0.0;
          if ($items) while ($row = mysqli_fetch_object($items)) {
            $name = $row->product_name ?: $row->name;
            $variant = $row->variant ?: $row->description;
            $qty = (int)$row->quantity;
            $price = (float)($row->price );
            $sub = $qty * $price;
            $totalQty += $qty; $totalAmt += $sub;
            echo '<tr>';
            echo '<td>'.htmlspecialchars(trim($name.' '.$variant)).'</td>';
            echo '<td class="text-center">'.$qty.'</td>';
            echo '<td class="text-end">'.number_format($price,2).'</td>';
            echo '<td class="text-end">'.number_format($sub,2).'</td>';
            echo '</tr>';
          }
          ?>
        </tbody>
        <tfoot>
          <tr>
            <th class="text-end">Totals</th>
            <th class="text-center"><?php echo (int)$totalQty; ?></th>
            <th></th>
            <th class="text-end"><?php echo number_format($totalAmt,2); ?></th>
          </tr>
        </tfoot>
      </table>
    </div>
  </div>
  <?php
  echo ob_get_clean();
  exit;
}
?>

<div class="row">
  <div class="col-sm-12">
    <div class="card">
      <div class="card-header d-flex justify-content-between align-items-center">
        <h5 class="mb-0">Pending Order</h5>
      </div>
      <div class="card-body">
        <?php
        if (isset($orderApprovalWarning) && $orderApprovalWarning) {
          echo "<script>
            document.addEventListener('DOMContentLoaded', function () {
              Swal.fire({
                icon: 'warning',
                title: 'Customer due limit exceeded',
                text: " . json_encode($orderApprovalWarning, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) . "
              });
            }, { once: true });
          </script>";
        }
        ?>

        <?php if (!empty($bulkActionMessage)): ?>
          <div class="alert alert-info py-2" role="status"><?php echo htmlspecialchars($bulkActionMessage); ?></div>
        <?php endif; ?>

        <div class="d-flex justify-content-end d-md-none mb-2">
          <button type="button" id="coSelectAllMobile" class="btn btn-link btn-sm" aria-pressed="false">Select all</button>
        </div>

        <div class="table-responsive">
          <table id="co-table" class="table table-hover table-bordered table-striped align-middle">
            <thead>
              <tr>
                <th style="width:80px">ID</th>
                <th>Shop Name</th>
                <th>Customer Name</th>
                <th class="text-center"><button type="button" id="coSelectAll" class="btn btn-link btn-sm p-0" aria-pressed="false">All</button></th>
                <th>Order Date</th>
                <th style="width:120px">Time Passed</th>
                <th>Items</th>
                <th class="text-center">Qty</th>
                <th class="text-end">Amount</th>
                <th style="width:200px"></th>
              </tr>
            </thead>
            <tbody>
              <?php
              global $c;
              $customerOrderColumns = [];
              try {
                $customerOrderColumns = R::getColumns('customer_order');
              } catch (Throwable $error) {
                $customerOrderColumns = [];
              }
              $hasCreatedAt = is_array($customerOrderColumns) && array_key_exists('created_at', $customerOrderColumns);
              $createdAtSelect = $hasCreatedAt ? 'co.created_at AS created_at' : 'NULL AS created_at';
              $where = " WHERE LOWER(COALESCE(co.status, '')) NOT IN ('approved', 'ordered') ";

              $sql = "SELECT co.id, co.customer_id, co.invoice_date, co.status, c.company, c.contact, $createdAtSelect,
                             MIN(i.id) AS order_item_id, COUNT(DISTINCT i.id) AS item_count,
                             coItems(co.id) items_html,
                             IFNULL(SUM(i.quantity),0) qty,
                             IFNULL(SUM(i.quantity*i.price),0) amount
                        FROM customer_order co
                        LEFT JOIN customer c ON c.id=co.customer_id
                        LEFT JOIN customer_order_item i ON i.customer_order_id=co.id
                        LEFT JOIN product_variance pv ON pv.id=i.product_variance_id
                        $where
                       GROUP BY co.id
                       ORDER BY COALESCE(c.contact, '') ASC, co.invoice_date DESC, co.id DESC
                       LIMIT 100";
              $res = select($sql);
              if ($res === false) {
                global $c;
                $err = isset($c) ? mysqli_error($c) : 'Query failed.';
                echo '<tr><td colspan="10" class="text-danger">'.htmlspecialchars($err).'</td></tr>';
              } elseif ($res) {
                $i = 1;
                while ($o = mysqli_fetch_object($res)) {
                  $isPending = !in_array(strtolower((string)$o->status), ['approved', 'ordered'], true);
                  $elapsedStr = '—';
                  $hasTimestamp = false;
                  $createdAtStr = isset($o->created_at) ? trim((string)$o->created_at) : '';
                  if ($createdAtStr !== '' && strpos($createdAtStr, '0000-00-00') !== 0) {
                    try {
                      $start = new DateTime($createdAtStr);
                      $now = new DateTime();
                      if ($start <= $now) {
                        $diff = $start->diff($now);
                        $days = (int)$diff->days;
                        $hours = (int)$diff->h;
                        $elapsedStr = $days . 'd ' . $hours . 'h';
                      } else {
                        $elapsedStr = '0d 0h';
                      }
                      $hasTimestamp = true;
                    } catch (Exception $e) {
                      $hasTimestamp = false;
                    }
                  }
                  if (!$hasTimestamp && !empty($o->invoice_date)) {
                    try {
                      $orderDay = new DateTime(substr((string)$o->invoice_date, 0, 10));
                      $today = new DateTime('today');
                      if ($orderDay <= $today) {
                        $days = (int)$orderDay->diff($today)->days;
                        $elapsedStr = $days === 0 ? 'Today' : $days . 'd';
                      } else {
                        $elapsedStr = 'Today';
                      }
                    } catch (Exception $e) {
                      $elapsedStr = '—';
                    }
                  }
                  echo '<tr class="co-row" data-id="'.(int)$o->id.'" data-customer-id="'.(int)$o->customer_id.'">';
                  echo '<td data-label="Order">'.(int)$i++.'</td>';
                  echo '<td data-label="Shop"><a class="co-customer-link" data-customer-id="'.(int)$o->customer_id.'" href="'.ROOT.'/customer/details/'.(int)$o->customer_id.'">'.htmlspecialchars($o->company ?: '—').'</a></td>';
                  echo '<td data-label="Customer"><a class="co-customer-link" data-customer-id="'.(int)$o->customer_id.'" href="'.ROOT.'/customer/details/'.(int)$o->customer_id.'">'.htmlspecialchars($o->contact ?: '—').'</a></td>';
                  if ($isPending) {
                    echo '<td data-label="Select" class="co-select-cell" role="checkbox" tabindex="0" aria-checked="false" aria-label="Select order #'.(int)$o->id.'" data-customer-id="'.(int)$o->customer_id.'">';
                    echo '<input type="checkbox" class="co-select-input" name="order_ids[]" value="'.(int)$o->id.'" form="coBulkForm" hidden>';
                    echo '</td>';
                  } else {
                    echo '<td data-label="Select" class="co-select-cell is-disabled" aria-disabled="true"></td>';
                  }
                  echo '<td data-label="Order Date">'.htmlspecialchars($o->invoice_date ?: '—').'</td>';
                  echo '<td data-label="Age">'.htmlspecialchars($elapsedStr).'</td>';
                  echo '<td data-label="Item">'.($o->items_html ?: '—').'</td>';
                  if ($isPending && (int)$o->item_count === 1) {
                    echo '<td data-label="Qty" class="text-center co-qty-cell" role="button" tabindex="0" data-item-id="'.(int)$o->order_item_id.'" data-quantity="'.(int)$o->qty.'" aria-label="Edit quantity for item #'.(int)$o->order_item_id.'" title="Click to edit quantity">'.(int)$o->qty.'</td>';
                  } else {
                    echo '<td data-label="Qty" class="text-center">'.(int)$o->qty.'</td>';
                  }
                  echo '<td data-label="Amount" class="text-end co-amount-cell">'.number_format((float)$o->amount,2).'</td>';
                  echo '<td data-label="Actions" class="text-center text-nowrap">';
                  if ($isPending) {
                    echo '<button type="button" class="btn btn-sm btn-success" onclick="event.stopPropagation(); approveOrder('.(int)$o->id.')">Approve</button>';
                    echo ' <button type="button" class="btn btn-sm co-delete-item" aria-label="Delete order #'.(int)$o->id.'" title="Delete this order" onclick="event.stopPropagation(); deleteOrder('.(int)$o->id.')"><span aria-hidden="true">&times;</span></button>';
                  }
                  echo '</td>';

                  echo '</tr>';
                }
              }
              ?>
            </tbody>
          </table>
        </div>

        <div id="coBulkActions" class="co-bulk-actions mt-3" hidden>
          <form id="coBulkForm" class="d-flex justify-content-center flex-wrap gap-2" method="post" action="?page=customer_order">
            <button type="submit" name="bulk_action" value="approve" class="btn btn-success" disabled>Approve Selected</button>
            <button type="submit" name="bulk_action" value="delete" class="btn co-bulk-delete-button" disabled>Delete Selected</button>
          </form>
        </div>

        <form id="coDeleteForm" method="post" action="?page=customer_order" style="display:none">
          <input type="hidden" name="delete_id" id="coDeleteId" value="">
        </form>
      </div>
    </div>
  </div>
</div>

<style>
  #co-table .co-select-cell {
    min-width: 58px;
    text-align: center;
  }
  #co-table .co-select-cell:not(.is-disabled) {
    cursor: pointer;
  }
  #co-table .co-select-cell:not(.is-disabled):hover {
    background-color: #e7f1ff;
  }
  #co-table .co-select-cell.is-selected {
    background-color: #cfe2ff !important;
    box-shadow: inset 0 0 0 2px #0d6efd;
  }
  #co-table .co-select-cell.is-disabled {
    background-color: #f3f4f5;
  }
  #co-table .co-qty-cell {
    cursor: pointer;
    text-decoration: underline dotted #7b8794;
    text-underline-offset: 3px;
  }
  #co-table .co-qty-cell:hover,
  #co-table .co-qty-cell:focus {
    background-color: #eef5ff;
    outline: 2px solid #9ec5fe;
    outline-offset: -2px;
  }
  #co-table .co-delete-item,
  .co-bulk-delete-button {
    color: #842029;
    background-color: #f8d7da;
    border-color: #f5c2c7;
  }
  #co-table .co-delete-item {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 40px;
    min-width: 40px;
    height: 31px;
    padding: 0;
    border-radius: 50%;
    font-size: 1.35rem;
    font-weight: 700;
    line-height: 1;
  }
  #co-table .co-delete-item:hover,
  .co-bulk-delete-button:hover {
    color: #58151c;
    background-color: #f1b0b7;
    border-color: #ea868f;
  }
  .co-bulk-actions { display: flex; justify-content: center; }
  #coBulkActions[hidden] { display: none !important; }
  #coSelectAll {
    color: inherit;
    font-weight: 600;
    text-decoration: none;
  }
  @media (max-width: 767px) {
    .table-responsive {
      overflow-x: visible;
      padding: 0 4px;
    }
    #co-table {
      display: block;
      width: 100%;
      border: 0;
    }
    #co-table thead { display: none; }
    #co-table tbody {
      display: grid;
      gap: 12px;
    }
    #co-table tbody tr.co-row {
      display: grid;
      grid-template-columns: repeat(2, minmax(0, 1fr));
      margin: 0 0 12px;
      overflow: hidden;
      border: 1px solid #111;
      border-radius: 24px;
      background: #fff;
      box-shadow: 0 5px 16px rgba(31, 45, 61, .08);
    }
    #co-table tbody tr:not(.co-row) { display: block; }
    #co-table .co-row td {
      display: flex;
      align-items: center;
      justify-content: space-between;
      min-width: 0;
      padding: 9px 10px !important;
      border: 0 !important;
      border-bottom: 1px solid #e6eaf0 !important;
      white-space: normal;
      overflow-wrap: anywhere;
      font-size: .82rem;
    }
    #co-table .co-row td::before {
      content: attr(data-label);
      flex: 0 0 auto;
      margin-right: 8px;
      color: #596674;
      font-weight: 700;
    }
    #co-table .co-row td:nth-child(1),
    #co-table .co-row td:nth-child(7),
    #co-table .co-row td:nth-child(10) {
      grid-column: 1 / -1;
    }
    #co-table .co-row td.co-select-cell::after { content: "Tap to select"; font-size: .72rem; }
    #co-table .co-row td.co-select-cell.is-selected::after { content: "Selected"; }
    #co-table .co-row td.co-select-cell.is-disabled::after { content: "Unavailable"; }
    #co-table .co-row td:nth-child(10) { justify-content: center; }
  }
</style>

<!-- Detail Modal -->
<div class="modal fade" id="coDetailModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-lg modal-dialog-scrollable">
    <div class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title">Order Details</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <div class="text-muted">Loading...</div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
      </div>
    </div>
  </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
  (function(){
    const table = document.getElementById('co-table');
    const bulkForm = document.getElementById('coBulkForm');
    const bulkActions = document.getElementById('coBulkActions');
    const selectAllButton = document.getElementById('coSelectAll');
    const selectAllMobileButton = document.getElementById('coSelectAllMobile');
    const customerNavigationTimers = new WeakMap();

    function setCellSelected(cell, selected) {
      const checkbox = cell && cell.querySelector('.co-select-input');
      if (!checkbox) return;
      checkbox.checked = selected;
      cell.classList.toggle('is-selected', selected);
      cell.setAttribute('aria-checked', selected ? 'true' : 'false');
    }

    function updateSelectionControls() {
      if (!table) return;
      const checkboxes = Array.from(table.querySelectorAll('.co-select-input'));
      const selectedCount = checkboxes.filter(checkbox => checkbox.checked).length;
      if (bulkActions) bulkActions.hidden = selectedCount === 0;
      if (bulkForm) {
        bulkForm.querySelectorAll('button[type="submit"]').forEach(button => {
          button.disabled = selectedCount === 0;
        });
      }
      const allSelected = checkboxes.length > 0 && selectedCount === checkboxes.length;
      [selectAllButton, selectAllMobileButton].forEach(button => {
        if (button) button.setAttribute('aria-pressed', allSelected ? 'true' : 'false');
      });
    }

    function saveItemQuantity(itemId, quantity) {
      const body = new URLSearchParams({
        update_item_quantity: '1',
        item_id: String(itemId),
        quantity: String(quantity)
      });

      return fetch(window.location.href, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
          'Accept': 'application/json'
        },
        body: body.toString()
      }).then(response => response.json().then(payload => {
        if (!response.ok || !payload.success) {
          throw new Error(payload.message || 'Quantity could not be saved.');
        }
        return payload;
      }));
    }

    function editItemQuantity(cell) {
      const itemId = cell.getAttribute('data-item-id');
      const currentQuantity = parseInt(cell.getAttribute('data-quantity'), 10) || 1;
      if (!window.Swal || typeof window.Swal.fire !== 'function') {
        window.alert('The quantity editor is unavailable. Please try again.');
        return;
      }

      window.Swal.fire({
        title: 'Edit quantity',
        input: 'number',
        inputValue: currentQuantity,
        inputAttributes: { min: '1', step: '1', inputmode: 'numeric' },
        showCancelButton: true,
        confirmButtonText: 'Save',
        cancelButtonText: 'Cancel',
        showLoaderOnConfirm: true,
        allowOutsideClick: function() { return !window.Swal.isLoading(); },
        preConfirm: function(value) {
          const rawValue = String(value == null ? '' : value).trim();
          const quantity = Number(rawValue);
          if (!/^[1-9]\d*$/.test(rawValue) || !Number.isSafeInteger(quantity)) {
            window.Swal.showValidationMessage('Enter a positive whole number.');
            return false;
          }
          return saveItemQuantity(itemId, quantity).catch(function(error) {
            window.Swal.showValidationMessage(error.message || 'Quantity could not be saved.');
          });
        }
      }).then(function(result) {
        if (!result.isConfirmed || !result.value) return;

        cell.textContent = String(result.value.quantity);
        cell.setAttribute('data-quantity', String(result.value.quantity));
        cell.setAttribute('aria-label', 'Edit quantity for item #' + itemId + ', current quantity ' + result.value.quantity);
        const amountCell = cell.closest('tr').querySelector('.co-amount-cell');
        if (amountCell) {
          amountCell.textContent = new Intl.NumberFormat('en-US', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2
          }).format(Number(result.value.amount));
        }
      });
    }

    if (table) {
      table.addEventListener('click', function(event) {
        const customerLink = event.target.closest('.co-customer-link');
        if (!customerLink || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;

        event.preventDefault();
        const pendingTimer = customerNavigationTimers.get(customerLink);
        if (event.detail > 1) {
          if (pendingTimer) window.clearTimeout(pendingTimer);
          customerNavigationTimers.delete(customerLink);
          return;
        }

        if (pendingTimer) window.clearTimeout(pendingTimer);
        customerNavigationTimers.set(customerLink, window.setTimeout(function() {
          window.location.href = customerLink.href;
          customerNavigationTimers.delete(customerLink);
        }, 500));
      });

      table.addEventListener('click', function(event) {
        const quantityCell = event.target.closest('.co-qty-cell');
        if (!quantityCell || !table.contains(quantityCell)) return;
        event.preventDefault();
        event.stopPropagation();
        editItemQuantity(quantityCell);
      });

      table.addEventListener('keydown', function(event) {
        const quantityCell = event.target.closest('.co-qty-cell');
        if (!quantityCell || !table.contains(quantityCell) || !['Enter', ' '].includes(event.key)) return;
        event.preventDefault();
        event.stopPropagation();
        editItemQuantity(quantityCell);
      });

      table.addEventListener('click', function(event) {
        const cell = event.target.closest('.co-select-cell');
        if (!cell || !table.contains(cell) || cell.classList.contains('is-disabled')) return;
        event.preventDefault();
        event.stopPropagation();
        const checkbox = cell.querySelector('.co-select-input');
        setCellSelected(cell, !checkbox.checked);
        updateSelectionControls();
      }, true);

      table.addEventListener('dblclick', function(event) {
        const cell = event.target.closest('.co-select-cell');
        const customerLink = event.target.closest('.co-customer-link');
        const row = event.target.closest('.co-row');
        if (!cell && !customerLink && !row) return;
        if (cell && (!table.contains(cell) || cell.classList.contains('is-disabled'))) return;
        if (event.target.closest('button, .co-qty-cell')) return;

        const customerId = cell
          ? cell.getAttribute('data-customer-id')
          : customerLink
            ? customerLink.getAttribute('data-customer-id')
            : row.getAttribute('data-customer-id');
        if (!customerId) return;

        event.preventDefault();
        event.stopPropagation();
        if (customerLink) {
          const pendingTimer = customerNavigationTimers.get(customerLink);
          if (pendingTimer) window.clearTimeout(pendingTimer);
          customerNavigationTimers.delete(customerLink);
        }
        table.querySelectorAll('.co-select-cell:not(.is-disabled)').forEach(customerCell => {
          if (customerCell.getAttribute('data-customer-id') === customerId) {
            setCellSelected(customerCell, true);
          }
        });
        updateSelectionControls();
      }, true);

      table.addEventListener('keydown', function(event) {
        const cell = event.target.closest('.co-select-cell');
        if (!cell || !table.contains(cell) || cell.classList.contains('is-disabled') || (event.key !== ' ' && event.key !== 'Enter')) return;
        event.preventDefault();
        event.stopPropagation();
        const checkbox = cell.querySelector('.co-select-input');
        setCellSelected(cell, !checkbox.checked);
        updateSelectionControls();
      }, true);
    }

    [selectAllButton, selectAllMobileButton].forEach(button => {
      if (!button || !table) return;
      button.addEventListener('click', function() {
        const checkboxes = Array.from(table.querySelectorAll('.co-select-input'));
        const shouldSelectAll = checkboxes.some(checkbox => !checkbox.checked);
        checkboxes.forEach(checkbox => {
          setCellSelected(checkbox.closest('.co-select-cell'), shouldSelectAll);
        });
        updateSelectionControls();
      });
    });

    if (bulkForm) {
      bulkForm.addEventListener('submit', function(event) {
        const selectedCount = table ? table.querySelectorAll('.co-select-input:checked').length : 0;
        const action = event.submitter ? event.submitter.value : '';
        if (!selectedCount || !action) {
          event.preventDefault();
          return;
        }
        const actionLabel = action === 'delete' ? 'delete' : 'approve';
        if (!confirm(actionLabel.charAt(0).toUpperCase() + actionLabel.slice(1) + ' ' + selectedCount + ' selected order' + (selectedCount === 1 ? '' : 's') + '?')) {
          event.preventDefault();
        }
      });
    }

    updateSelectionControls();

    // function openDetail(id){
    //   const body = document.querySelector('#coDetailModal .modal-body');
    //   if (body) body.innerHTML = '<div class="text-muted">Loading...</div>';
    //   const url = '?page=customer_order&detail=' + encodeURIComponent(id);
    //   fetch(url, { credentials: 'same-origin' })
    //     .then(r => r.text())
    //     .then(html => { if (body) body.innerHTML = html; })
    //     .catch(() => { if (body) body.innerHTML = '<div class="text-danger">Failed to load details.</div>'; });

    //   const modalEl = document.getElementById('coDetailModal');
    //   try{
    //     if (typeof bootstrap !== 'undefined' && bootstrap.Modal){
    //       const m = bootstrap.Modal.getOrCreateInstance(modalEl);
    //       m.show();
    //     } else {
    //       modalEl.classList.add('show');
    //       modalEl.style.display = 'block';
    //     }
    //   }catch(e){
    //     modalEl.classList.add('show');
    //     modalEl.style.display = 'block';
    //   }
    // }

    // Expose approve submitter globally for inline onclick
    window.approveOrder = function(id){
      // Redirect to server endpoint that prepares and auto-submits a full form to /store/invoice
      const url = '?page=customer_order&approve_form=' + encodeURIComponent(id);
      window.location.href = url;
    };

    window.deleteOrder = function(id){
      if (!confirm('Delete this order? This cannot be undone.')) return;
      const input = document.getElementById('coDeleteId');
      const form = document.getElementById('coDeleteForm');
      if (!input || !form) return;
      input.value = id;
      form.submit();
    };

    document.querySelectorAll('#co-table .co-row').forEach(tr => {
      tr.style.cursor = 'pointer';
      tr.addEventListener('click', event => {
        if (event.target.closest('a, button, .co-qty-cell, .co-select-cell')) return;
        if (typeof window.openDetail === 'function') window.openDetail(tr.getAttribute('data-id'));
      });
    });
  })();
</script>
