<?php
global $c;

if(isset($post->delivery_staff) && isset($post->assign)){
  $deliveryStaff = trim($post->delivery_staff);
  $selectedIids = [];
  $isUnassign = ($deliveryStaff === '--UNASSIGN--');
  
  if (isset($post->iid) && is_array($post->iid)) {
    foreach (array_keys($post->iid) as $iid) {
      $iid = (int) $iid;
      if ($iid <= 0) continue;
      if ($isUnassign) {
        update("invoice_item", "assigned_at=NULL, assigned_by=NULL, assigned_to=NULL", "id=$iid");
      } else {
        update("invoice_item", "assigned_at=NOW(), assigned_by=" . uid() . ", assigned_to='" . mysqli_real_escape_string($c, $deliveryStaff) . "'", "id=$iid");
      }
      $selectedIids[] = $iid;
    }
  }
  
  if (!$selectedIids && isset($post->selected_customer) && is_array($post->selected_customer)) {
    $selectedCustomerIds = array_values(array_unique(array_filter(array_map('intval', $post->selected_customer))));
    if ($selectedCustomerIds) {
      $customerIdsSql = implode(',', $selectedCustomerIds);
      $fallbackQuery = "SELECT ii.id
              FROM invoice_item ii
              INNER JOIN invoice i ON i.id=ii.invoice_id
              WHERE i.customer_id IN ($customerIdsSql)
                AND IFNULL(ii.delivery_date,i.invoice_date) <= CURDATE()
                AND ii.quantity > ii.delivered
                AND (ii.assigned_at IS NOT NULL AND ii.assigned_to IS NOT NULL AND ii.assigned_to != '')";
      $fallbackItems = select($fallbackQuery);
      while ($fallbackItems && ($fallbackItem = mysqli_fetch_object($fallbackItems))) {
        $iid = (int) $fallbackItem->id;
        if ($iid <= 0) continue;
        if ($isUnassign) {
          update("invoice_item", "assigned_at=NULL, assigned_by=NULL, assigned_to=NULL", "id=$iid");
        } else {
          update("invoice_item", "assigned_at=NOW(), assigned_by=" . uid() . ", assigned_to='" . mysqli_real_escape_string($c, $deliveryStaff) . "'", "id=$iid");
        }
        $selectedIids[] = $iid;
      }
    }
  }
  
  if ($selectedIids) {
    if (!$isUnassign) {
      $productList = formatOrderNotificationProductNames(getInvoiceItemProductNames($selectedIids));
      if ($productList === '') {
        $productList = count($selectedIids) . ' selected items';
      }
      $deliveryStaffUserId = getDeliveryStaffAppUserId($deliveryStaff);
      sendPushToDeliveryStaff(
        $deliveryStaff,
        "You have been assigned these products for delivery: {$productList}.",
        'New Delivery Assignment',
        $deliveryStaffUserId
      );
      sendCustomerPushForInvoiceItems(
        $selectedIids,
        "Your order has been assigned to {$deliveryStaff} for delivery.",
        'Delivery Assigned'
      );
      sendPushToUsersForTemplate(
        'assigned_order',
        "Items assigned to {$deliveryStaff} for delivery: {$productList}.",
        'Order Assigned',
        [$deliveryStaffUserId]
      );
    }
    redir("?assigned=1");
  } else {
    redir("?");
  }
  exit;
}
if (isset($post->collect)) {
  // $post = $_POST;
  // var_dump($post);
  $collectedExpr = "(ii.collected_at IS NOT NULL OR EXISTS (SELECT 1 FROM stock_collect_item sci WHERE sci.invoice_item_id=ii.id LIMIT 1))";
  $obj = R::dispense("stock_collect");
  $obj->salesman_id = isset($post->salesman) ? $post->salesman : 0;
  if (isset($post->collect)) {
    // Get delivery staff from the first selected item's assigned_to field
    $obj->delivery_staff = '';
    if (isset($post->iid) && is_array($post->iid)) {
      $firstIid = (int) array_keys($post->iid)[0];
      if ($firstIid > 0) {
        $staffQuery = "SELECT assigned_to FROM invoice_item WHERE id=$firstIid AND assigned_to IS NOT NULL AND assigned_to != ''";
        $staffResult = select($staffQuery);
        if ($staffResult && ($staffRow = mysqli_fetch_object($staffResult))) {
          $obj->delivery_staff = trim($staffRow->assigned_to);
        }
      }
    }
    
    if (!nn($obj->delivery_staff)) {
      redir("?");
      exit;
    }
    $obj->date = today();
    $obj->created_by = uid();
    // $obj->due_date = $post->due_date;
    // $obj->delivery_date = $post->delivery_date;
    // $obj->note = $post->note;

    $stored = false;

    $selectedIids = [];
    if (isset($post->iid) && is_array($post->iid)) {
      foreach (array_keys($post->iid) as $iid) {
        $iid = (int) $iid;
        if ($iid <= 0) continue;
        update("invoice_item", "collected_at=IFNULL(collected_at, NOW()), collected_by=" . uid() . ", delivery_staff='$obj->delivery_staff'", "id=$iid");
        $selectedIids[] = $iid;
      }
    }

    if ($selectedIids && !$stored) {
      R::store($obj);
      $stored = true;
    }

    if ($selectedIids) {
      foreach ($selectedIids as $iid) {
        $invItem = R::load('invoice_item', $iid);
        if (!$invItem || !$invItem->id) continue;

        $variance = null;
        $product = null;
        if (isset($invItem->product_variance_id) && (int)$invItem->product_variance_id > 0) {
          $variance = R::load('product_variance', (int)$invItem->product_variance_id);
          if ($variance && $variance->id && isset($variance->product_id) && (int)$variance->product_id > 0) {
            $product = R::load('product', (int)$variance->product_id);
          }
        }

        $sci = R::dispense('stock_collect_item');
        $sci->stock_collect_id = $obj->id;
        $sci->invoice_item_id = $invItem->id;
        $sci->product_id = ($product && $product->id) ? $product->id : (isset($invItem->product_id) ? (int)$invItem->product_id : 0);
        $sci->product_variance_id = ($variance && $variance->id) ? $variance->id : (isset($invItem->product_variance_id) ? (int)$invItem->product_variance_id : 0);
        $sci->quantity = (float)$invItem->quantity;
        $sci->price = isset($invItem->price) ? (float)$invItem->price : (($variance && isset($variance->price)) ? (float)$variance->price : 0);
        $sci->cost = ($variance && isset($variance->cost)) ? (float)$variance->cost : 0;
        $sci->name = ($product && isset($product->name)) ? $product->name : '';
        $sci->description = ($variance && isset($variance->particulars, $variance->size, $variance->unit)) ? "$variance->particulars $variance->size x $variance->unit" : '';
        $sci->created_by = uid();
        R::store($sci);
      }
    }

    if (!$selectedIids && isset($post['selected_customer']) && is_array($post['selected_customer'])) {
      $selectedCustomerIds = array_values(array_unique(array_filter(array_map('intval', $post['selected_customer']))));
      if ($selectedCustomerIds) {
        $customerIdsSql = implode(',', $selectedCustomerIds);
        $fallbackQuery = "SELECT ii.id
                FROM invoice_item ii
                INNER JOIN invoice i ON i.id=ii.invoice_id
                WHERE i.customer_id IN ($customerIdsSql)
                  AND IFNULL(ii.delivery_date,i.invoice_date) <= CURDATE()
                  AND ii.quantity > ii.delivered
                  AND NOT $collectedExpr";
        $fallbackItems = select($fallbackQuery);
        while ($fallbackItems && ($fallbackItem = mysqli_fetch_object($fallbackItems))) {
          $iid = (int) $fallbackItem->id;
          if ($iid <= 0) continue;
          update("invoice_item", "collected_at=IFNULL(collected_at, NOW()), collected_by=" . uid() . ", delivery_staff='$obj->delivery_staff'", "id=$iid");
          $selectedIids[] = $iid;
        }
      }
    }

    $hasVarianceQty = false;
    if (isset($post->variance) && is_array($post->variance)) {
      foreach ($post->variance as $id => $qty) {
        if ($qty == 0) continue;
        $hasVarianceQty = true;
        if (!$stored) {
          R::store($obj);
          $stored = true;
        }
        $variance = R::load("product_variance", $id);
        $product = R::load("product", $variance->product_id);
        $ii = R::dispense("stock_collect_item");

        $ii->stock_collect_id = $obj->id;
        $ii->product_id = $product->id;
        $ii->product_variance_id = $variance->id;
        $ii->quantity = $qty;
        $ii->price = $variance->price;
        $ii->cost = $variance->cost;
        $ii->name = $product->name;
        $ii->description = "$variance->particulars $variance->size x $variance->unit";
        $ii->created_by = uid();

        R::store($ii);
      }
    }

    if (!$selectedIids && !$hasVarianceQty) {
      redir("?");
      exit;
    }

    if ($selectedIids) {
      sendCustomerPushForInvoiceItems(
        $selectedIids,
        'Your items have been collected and are out for delivery.',
        'Out for Delivery',
        true
      );
      sendPushToUsersForTemplate(
        'collected_order',
        'Customer order items have been collected and are out for delivery.',
        'Order Collected'
      );
      sendPushToAssignedDeliveryStaffForInvoiceItems(
        $selectedIids,
        'The items assigned to you have been collected and are out for delivery.',
        'Items Collected'
      );
    }
    redir(ROOT . "/dcollect_collect");
    // redir(ROOT . "/dcollect_delivery");
    exit;
  }
}


if (isset($post->update_delivery_date)) {
  $ii = R::load('invoice_item', $post->id);
  $ii->delivery_date = $post->date;
  dd($ii);
  R::store($ii);
}

if (isset($post->save)) {
  $obj = R::dispense("stock_collect");
  $obj->salesman_id = isset($post->salesman) ? $post->salesman : 0;
  if (isset($post->save)) {
    $obj->delivery_staff = $post->delivery_staff;
    $obj->date = today();
    $obj->created_by = uid();
    // $obj->due_date = $post->due_date;
    // $obj->delivery_date = $post->delivery_date;
    // $obj->note = $post->note;

    $stored = false;

    foreach ($post->variance as $id => $qty) {
      if ($qty == 0) continue;
      if (!$stored) {
        R::store($obj);
        $stored = true;
      }
      $variance = R::load("product_variance", $id);
      $product = R::load("product", $variance->product_id);
      $ii = R::dispense("stock_collect_item");

      $ii->stock_collect_id = $obj->id;
      $ii->product_id = $product->id;
      $ii->product_variance_id = $variance->id;
      $ii->quantity = $qty;
      $ii->price = $variance->price;
      $ii->cost = $variance->cost;
      $ii->name = $product->name;
      $ii->description = "$variance->particulars $variance->size x $variance->unit";
      $ii->created_by = uid();

      R::store($ii);
    }

    redir(ROOT . "/delivery?s=$obj->delivery_staff");
  }
}
?>
<style type="text/css">
  th {
    text-align: center;
  }

  td {
    vertical-align: top !important;
  }

  footer.pc-footer {
    display: none !important;
  }

  th {
    text-align: left;
  }

  /* th span:nth-child(n+0) {
    width: 55px;
  } */

  td span:nth-child(n+0) {
    width: 20px;
  }

  a.has-checkbox {
    text-decoration: none;
    color: #000;
  }

  .tbody-toggle-cell {
    width: 24px;
    text-align: center;
  }

  a.tbody-toggle {
    text-decoration: none;
    color: #000;
    display: inline-block;
    padding: 0 6px;
    font-weight: 700;
    cursor: pointer;
    user-select: none;
  }

  .table-customer tbody {
    display: none;
  }

  .table-customer tbody.show {
    display: table-row-group;
  }
</style>
<div class="text-center position-relative">
  <h3>Assigned Order</h3>
  <div style="position: absolute; top: 0; right: 20px;">
    <select id="delivery-staff-filter" class="form-select form-select-sm" style="min-width: 150px;">
      <option value="">All Staff</option>
      <?php
      $deliveryStaff = select('distinct name', 'staff_salary', "category='Delivery Staff' ORDER BY name");
      while ($staff = mysqli_fetch_object($deliveryStaff)) {
        echo "<option value='" . htmlspecialchars($staff->name) . "'>" . htmlspecialchars($staff->name) . "</option>";
      }
      ?>
    </select>
  </div>
</div>
<table class="table table-bordered table-hover table-striped table-customer">
  <thead>
    <tr>
      <th class='hidden'>
        <a href='' class='has-checkbox'><span><input type='checkbox' checked='true' id='all-order' data-type='all'> Order</span></a>
        <a href='' class='has-checkbox'><span><input type='checkbox' id='delivery-list' class='delivery-list' data-type='delivery-list'> Confirmed Order</span></a>
        <a href='' class='has-checkbox'><span><input type='checkbox' id='pending-only' data-type='all-pending'> Pending</span></a>
        <a href='' class='has-checkbox hidden'><span><input type='checkbox' id='collection-list' class='collection-list' data-type='collection-list'> Collection List</span></a>
        <!-- <span><input type='check='pending-list' data-type='pending-list'> Pending Delivery List</span> -->
      </th>
      <?php
      //$areas = R::find('city');
      $areas = R::find('city', '1 ORDER BY name ASC');
      $cats = R::find('product_category', 'sort_order > -1 ORDER BY sort_order');
      // foreach ($cats as $key => $cat) {
      //  print "<th><a href='' class='has-checkbox'><span><input type='checkbox' data-type='all-area'></span> ";
      //  print "<span>$cat->name</span></a></th>";
      // }
      print "<th></th>";

      foreach ($cats as $key => $cat) {

        print "<th><a href='' class='has-checkbox'><span><input type='checkbox' class='checkbox-product' data-id='$cat->id'></span> ";
        print "<span>$cat->name</span></a></th>";
      }
      print "<th class='tbody-toggle-cell text-left'><a href='' class='tbody-toggle'>▶</a></th>";
      print "<th class='toggle-selected-customer text-left'><a href='' class='toggle-select-all'>Select All</a></th>";

      ?>
    </tr>
  </thead>
  <tbody>

    <?php

    print "<td colspan='12' style='width:1200px'><div style='display:grid;grid-template-columns: repeat(8, 1fr); grid-auto-flow: column; grid-template-rows: repeat(" . ceil(count($areas) / 8) . ", auto); gap: 5px'>";
    foreach ($areas as $key => $area) {
      print "<div><a href='' class='has-checkbox'><span><input type='checkbox' class='checkbox-area' data-type='area' data-id='$area->id'></span><span>" . ucfirst(strtolower($area->name)) . "</span></a></div>";
    }
    print "</div></td>";

    foreach ($cats as $key => $cat) {
      $products = R::find("product", "product_category_id=?", [$cat->id]);
      // print "<td>";
      // foreach($products as $product){
      //     print "<div><a href='' class='has-checkbox'><span><input type='checkbox' class='checkbox-product' data-type='variance' data-id='$product->id'></span><span>$product->name</span></a></div>";
      // }
      // print "</td>";
    }
    print "</tr>";
    ?>
  </tbody>
</table>
<div class='orders'></div>


<div class="modal fade" id="modal-modify-quantity" role="dialog">
  <div class="modal-dialog">
    <div class="modal-content">
      <form method="post" autocomplete="off" enctype='multipart/form-data'>
        <input type="hidden" name="invoice_item_id" id="invoice_item_id" value=''>
        <div class="modal-header">
          <h4 class="modal-title">Update Quantity</h4>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <table>
            <tr>
              <td>Update Quantity</td>
              <td nowrap><input type='number' id='new-quantity' name='quantity' step='1' class='form-control'></td>
            </tr>
          </table>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-success" id='update_quantity_button' name="update_quantity">Save</button>
          <button type="button" class="btn btn-default" data-bs-dismiss="modal">Close</button>
        </div>
      </form>
    </div>
  </div>
</div>
<div class="modal fade" id="modal-modify-price" role="dialog">
  <div class="modal-dialog">
    <div class="modal-content">
      <form method="post" autocomplete="off" enctype='multipart/form-data'>
        <input type="hidden" name="invoice_item_id" id="invoice_item_id" value=''>
        <div class="modal-header">
          <h4 class="modal-title">Update Price</h4>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <table>
            <tr>
              <td>Update Price</td>
              <td nowrap><input type='number' id='new-price' name='price' step='1' class='form-control'></td>
            </tr>
          </table>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-success" id='update_price_button' name="update_price_button">Save</button>
          <button type="button" class="btn btn-default" data-bs-dismiss="modal">Close</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- Bootstrap 5 CSS -->
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">

<!-- Modal -->
<div class="modal fade" id="dateModal" tabindex="-1" aria-labelledby="dateModalLabel" aria-hidden="true">
  <div class="modal-dialog">
    <form id="dateForm" class="modal-content">
      <div class="modal-header">
        <h5 class="modal-title" id="dateModalLabel">Set Date</h5>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
      </div>
      <div class="modal-body">
        <!-- Hidden field to store ID -->
        <input type="hidden" id="hiddenId" name="id">

        <!-- Date picker -->
        <div class="mb-3">
          <label for="datepicker" class="form-label">Select Date</label>
          <input type="date" class="form-control" id="datepicker" name="date" required>

          <div class="form-text">Current delivery date: <span id="currentDeliveryDate"></span></div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="submit" class="btn btn-primary" name='update_delivery_date'>Save</button>
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
      </div>
    </form>
  </div>
</div>


<script type="text/javascript">
  var __canEditPriceQty = <?php echo canEditPriceAndQuantity() ? 'true' : 'false'; ?>;
  var __canEditAnything = <?php echo canEditAnything() ? 'true' : 'false'; ?>;

  function setItemId(id) {
    $('#invoice_item_id').val(id);
  }

  function setItemIdPrice(id, price) {
    if (!__canEditPriceQty) return;
    $('#new-price').val(price);
    setItemId(id);
  }

  let dateModal;

  $('.has-checkbox').click(function(e) {
    e.stopPropagation();
    e.preventDefault();
    const checked = $(this).find('input').prop('checked');
    $(this).find('input').prop('checked', !checked).trigger('change');
  })

  document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('.table-customer .tbody-toggle-cell .tbody-toggle').forEach((toggle) => {
      toggle.addEventListener('click', (e) => {
        e.preventDefault();
        e.stopPropagation();
        const table = toggle.closest('table');
        if (!table) return;
        const tbody = table.querySelector('tbody');
        if (!tbody) return;
        const isShown = tbody.classList.toggle('show');
        toggle.textContent = isShown ? '▼' : '▶';
      });
    });

    document.addEventListener('click', (e) => {
      const toggle = e.target.closest('.table-customer .toggle-selected-customer .toggle-select-all');
      if (!toggle) return;
      e.preventDefault();
      e.stopPropagation();

      const boxes = Array.from(document.querySelectorAll('.selected-customer'));
      if (boxes.length === 0) return;

      const allChecked = boxes.every((b) => b.checked);
      const nextChecked = !allChecked;
      boxes.forEach((b) => {
        b.checked = nextChecked;
        b.dispatchEvent(new Event('change', {
          bubbles: true
        }));
      });

      toggle.textContent = nextChecked ? 'Unselect All' : 'Select All';
    });

    dateModal = bootstrap.Modal.getOrCreateInstance(document.getElementById('dateModal'));

    // Form submit handler
    document.getElementById('dateForm').addEventListener('submit', function(e) {
      e.preventDefault();
      const id = document.getElementById('hiddenId').value;
      const date = document.getElementById('datepicker').value;

      // You can send the data to server or handle it as needed
      console.log('ID:', id, 'Date:', date);

      $.post('/store/ajax/update_invoice_item_date.php', {
          update_date: 'update_date',
          date: date,
          invoice_item_id: id
        })
        .done((response) => {
          // $('#invoice-item-date-' + invoice_item_id).data('dd', response);
          // var myModal = bootstrap.Modal.getInstance(document.getElementById('modal-modify-quantity'));
          // debugger;
          load();
          setTimeout(() => {
            $('#pending-only').trigger('change');
          }, 1000);

          // Then call the hide() method
          dateModal.hide();
        })
        .fail((jqXHR) => {
          alert(jqXHR.status === 403 ? 'You do not have permission to perform this action.' : 'An error occurred. Please try again.');
        });
    });
  });

  // Function to call and show modal with ID
  function setDate(el, id) {
    if (!__canEditAnything) return;
    var checked = $(".iid-date:checked");
    if (checked.length > 0) {
      // map values into array, join with commas
      var values = checked.map(function() {
        return this.value;
      }).get().join(",");

      document.getElementById('hiddenId').value = values;
    } else {
      // fallback to the argument
      document.getElementById('hiddenId').value = id;
    }

    // document.getElementById('hiddenId').value = id;
    document.getElementById('datepicker').value = ''; // Optional: clear previous value
    document.getElementById('currentDeliveryDate').innerHTML = $(el).data('dd');
    if (!dateModal) {
      dateModal = bootstrap.Modal.getOrCreateInstance(document.getElementById('dateModal'));
    }
    dateModal.show();
  }

  $("#update_quantity_button").click(function() {
    if (!__canEditPriceQty) return;
    const quantity = $('#new-quantity').val();
    const invoice_item_id = $('#invoice_item_id').val();
    $.post('/store/ajax/update_invoice_item_quantity.php', {
        update_quantity: 'update_quantity',
        quantity: quantity,
        invoice_item_id: invoice_item_id
      })
      .done((response) => {
        $('#invoice-item-' + invoice_item_id).text(quantity);        
        const price = $('#invoice-item-price-' + invoice_item_id).data('price');
        $('#invoice-item-price-' + invoice_item_id).text((parseFloat(price) * parseFloat(quantity)).toFixed(2));
        var myModal = bootstrap.Modal.getInstance(document.getElementById('modal-modify-quantity'));

        // Then call the hide() method
        myModal.hide();
      })
      .fail((jqXHR) => {
          alert(jqXHR.status === 403 ? 'You do not have permission to perform this action.' : 'An error occurred. Please try again.');
        });
  });
  $("#update_price_button").click(function() {
    if (!__canEditPriceQty) return;
    const price = $('#new-price').val();
    const invoice_item_id = $('#invoice_item_id').val();
    $.post('/store/ajax/update_invoice_item_price.php', {
        update_price: 'update_price',
        price: price,
        invoice_item_id: invoice_item_id
      })
      .done((response) => {
        if (response != "")
          $('.invoice-item-price-' + invoice_item_id).text(price);
          $('#invoice-item-price-' + invoice_item_id).text(response);
        var myModal = bootstrap.Modal.getInstance(document.getElementById('modal-modify-price'));

        // Then call the hide() method
        myModal.hide();
      })
      .fail((jqXHR) => {
          alert(jqXHR.status === 403 ? 'You do not have permission to perform this action.' : 'An error occurred. Please try again.');
        });
  });
  $("input[type=checkbox]").change(triggerChange);
  triggerChange();

  function triggerChange() {
    let selectedCustomers = $('.checkbox-area:checked').map(function() {
      return $(this).data('id');
    }).get().join(',');
    let selectedProducts = $('.checkbox-product:checked').map(function() {
      return $(this).data('id');
    }).get().join(',');

    const order = $("#all-order").prop('checked');
    const pending = $("#pending-only").prop('checked');
    const delivery = $(".delivery-list").prop('checked');
    const collection = $(".collection-list").prop('checked');
    // if(delivery) $("#pending-list").prop('checked', false);
    const pendingList = $("#pending-list").prop('checked');
    // if(pendingList) $(".delivery-list").prop('checked', false);

    const deliveryStaff = $("#delivery-staff-filter").val();
    console.log('Selected IDs:', selectedCustomers, selectedProducts, pending, 'Staff:', deliveryStaff);
    $.post('/store/ajax/dcollect_collect.php', {
        customers: selectedCustomers,
        products: selectedProducts,
        order: order,
        pending: pending,
        delivery: delivery,
        collection: collection,
        pendingList: pendingList,
        deliveryStaff: deliveryStaff
      })
      .done((response) => {
        $('.orders').html(response);
      })
      .fail((jqXHR) => {
          alert(jqXHR.status === 403 ? 'You do not have permission to perform this action.' : 'An error occurred. Please try again.');
        });
  }

  function load() {
    let selectedCustomers = $('.checkbox-area:checked').map(function() {
      return $(this).data('id');
    }).get().join(',');
    let selectedProducts = $('.checkbox-product:checked').map(function() {
      return $(this).data('id');
    }).get().join(',');
    const order = $("#all-order").prop('checked');
    const pending = $("#pending-only").prop('checked');
    const delivery = $(".delivery-list").prop('checked');
    const collection = $(".collection-list").prop('checked');
    // if(delivery) $("#pending-list").prop('checked', false);
    const pendingList = $("#pending-list").prop('checked');
    // if(pendingList) $(".delivery-list").prop('checked', false);

    const deliveryStaff = $("#delivery-staff-filter").val();
    console.log('Selected IDs:', selectedCustomers, selectedProducts, pending, 'Staff:', deliveryStaff);
    $.post('/store/ajax/dcollect_collect.php', {
        customers: selectedCustomers,
        products: selectedProducts,
        order: order,
        pending: pending,
        delivery: delivery,
        collection: collection,
        pendingList: pendingList,
        deliveryStaff: deliveryStaff
      })
      .done((response) => {
        $('.orders').html(response);
      })
      .fail((jqXHR) => {
          alert(jqXHR.status === 403 ? 'You do not have permission to perform this action.' : 'An error occurred. Please try again.');
        });
  }

  // Add event listener for delivery staff filter
  $("#delivery-staff-filter").change(function() {
    load(); // Call load function directly instead of triggering all checkboxes
  });
</script>
