  <?php 
  if(isset($post->var_id_del)){
    $variance = R::load('product_variance', $post->var_id_del);
    R::trash($variance);
  }

  if (isset($post->save)) {
    //dd($post);
    try {
        // if($obj->code == ''){
        //   $obj->code = 'AP'.rand(1000,9999);
        // }
      // $variance = R::findOne('product_variance', "product_id=?", [ID, $post->index]);
      // if(!$variance) 
      if(isset($post->var_id)){
        $variance = R::load('product_variance', $post->var_id);
      } else{
        $variance = R::dispense('product_variance');
      }
      $variance->product_id = $post->product_id;
      $variance->index = 1;//$post->index;
      $variance->particulars = $post->particulars;
      $variance->cost = $post->cost;
      $variance->price = $post->price;
      $variance->size = $post->size;
      $variance->unit = $post->unit;
      R::store($variance);

      if (count($_FILES) > 0) {
        if (isset($_FILES['image']['name']) && !empty($_FILES['image']['name'])) {
          $file = upload($_FILES, 'image' . $variance->id . "-" . time(), 'uploads', 'image');
          $variance->image = "uploads/$file";
        }
        if (isset($_FILES['logo']['name']) && !empty($_FILES['logo']['name'])) {
          $file = upload($_FILES, 'logo' . $variance->id . "-" . time(), '../uploads', 'logo');
          $variance->logo = "uploads/$file";
        }
        R::store($variance);
      }
          // print "<script>location.href = '".ROOT."/product'; </script>";
    } catch (\Throwable $th) {
      dump($th);
    }

  }

  $objs = R::find('product');
  $contant = "";
  ?>
  <script type="text/javascript" src="https://cdnjs.cloudflare.com/ajax/libs/flickity/1.0.0/flickity.pkgd.js"></script>
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/animate.css/4.1.1/animate.min.css" integrity="sha512-c42qTSw/wPZ3/5LBzD+Bw5f7bSF2oxou6wEb+I/lqeaKV5FDIfMvvRp772y4jcJLKuGUOpbJMdg/BTl50fJYAw==" crossorigin="anonymous" referrerpolicy="no-referrer" />
  <style type="text/css">
    .product-display .card{
      flex-direction: row;
      justify-content: center;
    }
    .products-wrapper{
      display: flex;
      white-space: wrap;
      overflow-x: auto;
      background: #fefefe;
      border: solid 2px #fafafa;
      border-radius: 5px;
      height: 420px;
      margin-bottom: 15px;
      box-shadow: 0 0 5px #ddd;
    }
    .products-wrapper table{
      font-size: .75rem
    }
    .qty-wrapper{
      position: absolute;
      right: 95px;
      height: 40px;
    }
    .ol .qty-wrapper{
      right: 0px;
    }
    .qty-wrapper select{
      border: solid 1px #eee;
      height: 50px;
    }
    .qty-wrapper select::-ms-expand {
      -webkit-appearance: none;
      -moz-appearance: none;
      text-indent: 1px;
      text-overflow: '';
    }
    .products-wrapper option{
      text-align: center;
    }
    .products-wrapper .ol td{
      height: 52px;
      white-space: wrap;
      background-color: lightblue;
    }
    .products-wrapper .op td{
      width: 47px;
      background-color: lightblue;
    }
    .products-wrapper .ol table{
      width: 380px;
    }
    .products-wrapper .op table{
      width: 80px;
    }
    .products-wrapper table td{
      border: solid 1px #ccc;
      overflow: hidden;
      white-space: nowrap;
      text-align: center;
      vertical-align: middle;
      font-weight: 700;
      font-size: .95rem;
    }
    .products-wrapper .ol, .products-wrapper .op{
      border: solid 1px #aaaaff;
      padding: 1px;
      overflow: hidden;
      flex: 0 0 380px;
      position: relative;
    }
    .products-wrapper .ol{
      width: 380px;
      margin-right: 10px;
    }
    .products-wrapper .op{
      display: flex;
      width: 384px;
      margin-right: 10px;
      white-space: nowrap;
    }
    .products-wrapper .ol div.img{
      object-fit: cover;
      display: inline-block;
      height: 320px;
      width: 380px;
      background-color: rgba(0,0,50,.5);
    }
    .products-wrapper .op div.img{
      object-fit: cover;
      display: inline-block;
      height: 360px;
      width: 300px;
      background-color: rgba(0,0,50,.5);
    }
    .products-wrapper div.img img{
      width: 100%;
      height: 100%;
    }
    .inline-block{
      display: inline-block;
      width: 100px;
    }
    .rotate{
      height: 260px;
    }
    .rotate span{
      transform: rotate(-90deg);
      display: inline-block;
      position: absolute;
      margin-left: -22px;
      width: 30px;
    }
    .unit{
      color: blue;
      font-weight: 700;
    }
  /* Floating Order Button - Fixed position while scrolling */
  .floating-order-btn {
    position: fixed;
    bottom: 20px;
    right: 20px;
    z-index: 1000;
    box-shadow: 0 4px 12px rgba(0, 0, 0, 0.3);
    border-radius: 50px;
    padding: 12px 24px;
  }
  </style>
  <div class="row">
    <!-- Zero config table start -->
    <div class="col-sm-12">
      <div class="card product-pane">
        <div class="card-header">
          <!-- <h5>Product List <span style='float:right'><a href="<?php print ROOT.'/'.$page; ?>/add"><i class='fa fa-file'></i> Add</a></span></h5> -->
        </div>
        <div class="card-body">
          <?php
         // $products = R::find('product');
         $products = R::find('product', '1 ORDER BY sort_order');
		 $cp = [];
		 if(isset($get->c)){
			 $cp = toA("customer_product_variance", "product_variance_id", "price", "customer_id = '$get->c'");
		 }
          foreach($products as $product){
            $variances = R::find("product_variance", "product_id=? AND visible=1 AND deleted_by IS NULL ORDER BY sort_order", [$product->id]);
            $i = 1;
            print "<div class='outer-wrapper'><div class='products-wrapper' id='product-$product->id'>";
            foreach ($variances as $key => $var) {
			  if(isset($cp[$var->id])){
				  $var->price = $cp[$var->id];
			  }
              if($var->image_orientation == 'L'){
                print "<div class='ol' title='W.P: $var->wprice'>";
                print "<div class='qty-wrapper'><select class='cart-item' data-product='$var->id'>";
                for($counter = 0; $counter<=10; $counter++) { print "<option class='dropdown-item qty qty-$counter' value='$counter'>".($counter>0?'+':'')."$counter</option>"; }
                print "<option class='dropdown-item qty qty-custom' value='custom'>Custom</option>";
                print "</select></div>";
                print "<div class='img'><img src='".ROOT."/{$var->image}' height='64px'></div>
                  <table><tr><td width='35%' class='unit'>$var->size x $var->unit</td><td width='35%'>$var->particulars</td><td width='30%' class='price lexend'><small>RM</small>$var->price</td></tr></table>
                </div>";
              } else{
                print "<div class='op' title='$var->id'>";
                print "<div class='qty-wrapper'><select class='cart-item' data-product='$var->id'>";
                for($counter = 0; $counter<=10; $counter++) { print "<option class='dropdown-item qty qty-$counter' value='$counter'>".($counter>0?'+':'')."$counter</option>"; }
                print "<option class='dropdown-item qty qty-custom' value='custom'>Custom</option>";
                print "</select></div>";
                print "
                  <div class='img'><img src='".ROOT."/{$var->image}' height='64px'></div>
                  <div class='inline-block'>
                    <table>
                      <tr><td class='unit'>$var->size<br> x $var->unit</td></tr>
                      <tr><td class='rotate'><span>$var->particulars</span></td></tr>
                      <tr><td class='price'><small>RM</small>$var->price</td></tr>
                    </table>
                  </div>
                </div>";
              }
              $i++;
            }
            print "</div></div>";
          }
          ?>

          <!-- <div class="gallery js-flickity" data-flickity-options='{ "wrapAround": true }'>
            <div class="gallery-cell"></div>
            <div class="gallery-cell"></div>
            <div class="gallery-cell"></div>
            <div class="gallery-cell"></div>
            <div class="gallery-cell"></div>
            <div class="gallery-cell"></div>
            <div class="gallery-cell"></div>
            <div class="gallery-cell"></div>
            <div class="gallery-cell"></div>
            <div class="gallery-cell"></div>
          </div> -->

        </div>
      </div>
    </div>
  </div>
  </div>

  <a class="btn btn-primary floating-order-btn float-end" data-bs-toggle="modal" data-bs-target="#orderModal"
    onclick="placeOrder()">
    <i class="fas fa-shopping-cart"></i> Order
  </a>

  <div class="modal fade modal-lightbox" id="lightboxModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
      <div class="modal-content">
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
        <div class="modal-body">
          <img src="../assets/images/light-box/l1.jpg" alt="images" class="modal-image img-fluid" />
        </div>
      </div>
    </div>
  </div>
  <div id="productFrommOdal" class="modal fade" tabindex="-1" role="dialog" aria-labelledby="productFrommOdalLabel" aria-hidden="true">
    <form class="forms-sample" method="post" enctype="multipart/form-data">
      <div class="modal-dialog" role="document">
        <div class="modal-content">
          <div class="modal-header">
            <h5 class="modal-title" id="productFrommOdalLabel">Product <span></span></h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            <input type="hidden" name="product_id" id="product_id">
            <input type="hidden" name="var_id" id="var_id">
          </div>
          <div class="modal-body">
            <div class='form-group'>
              <lable>Particulars</lable>
              <textarea class='form-control' required name="particulars" id="particulars"></textarea>
            </div>
            <br>
            <div class='row'>
              <div class='col-sm-4'>              
                <div class='form-group'>
                  <lable>ml/L</lable>
                  <input class='form-control' required step='any' name='size' id="size">
                </div>
              </div>
              <div class='col-sm-4'>              
                <div class='form-group'>
                  <lable>Unit</lable>
                  <input class='form-control' required type="number" step='any' name='unit' id="unit">
                </div>
              </div>
              <div class='col-sm-4'>              
                <div class='form-group'>
                  <lable>Cost</lable>
                  <input class='form-control' required type="number" step='any' name='cost' id="cost">
                </div>
              </div>
              <div class='col-sm-4'>           
                <div class='form-group'>
                  <lable>Price</lable>
                  <input class='form-control' required type="number" step='any' name='price' id="price">
                </div>
              </div>
            </div>
            <br>
            <div>
              <input type='file' class='form-control' required  name='image' id="image">
            </div>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
            <button type="submit" name='save' class="btn btn-primary">Save changes</button>
          </div>
        </div>
      </div>
    </form>
  </div>        

  <form method="post" id="del-form"><input type="hidden" name="var_id_del" id="var_id_del"></form>

  <div id="orderModal" class="modal fade" tabindex="-1" role="dialog" aria-labelledby="orderModal" aria-hidden="true">
    <form method="post" action="<?php print ROOT; ?>/invoice" id="form-order">

      <div class="modal-dialog" role="document">
        <div class="modal-content">
          <div class="modal-header">
            <h5 class="modal-title" id="orderModalLabel">Order <span></span></h5>
            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
          </div>
          <div class="modal-body">
            <div class='form-group'>
              <lable>Select Customer</lable>
              <select type="text" class="form-select" name="customer_id" required>
                <option value=''>Please select</option>
                <?php
                $customers = R::find('customer', '1=1 ORDER BY company ASC');
                foreach ($customers as $key => $customer) {
                  print "<option value='$customer->id' ";
                  if(isset($get->c) && $get->c == $customer->id){
                    print "selected";
                  }
                  print ">$customer->company</option>";
                }
                ?>
              </select>
            </div>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
            <button type="submit" name='order' class="btn btn-primary">Save changes</button>
          </div>
        </div>
      </div>
    </form>  
  </form>
<!-- <script src="https://code.jquery.com/ui/1.13.0/jquery-ui.min.js"></script> -->
  <script type="text/javascript">
    $(".fa-shopping-cart").click(function(){
      placeOrder();
    });

    $(document).ready(function() {
      setTimeout(function(){
        window.scrollBy(0, -200);
      }, 1000); 
    });

    $(".splide__slide").click(function(){
      setTimeout(function(){
        window.scrollBy(0, -200);
      }, 500); 
    });

    // $('.products-wrapper').draggable({
    //   axis: "x" // Restrict dragging to the x-axis
    // });

    function placeOrder(){
      // $('#form-order').empty();
          // Iterate over each cart-item button
      $('.cart-item').each(function() {
              var productId = $(this).data('product'); // Get the product ID from data-product attribute
              var quantity = $(this).val(); // Get the quantity from button text

              if (quantity > 0) { // Only include items with quantity greater than 0
                  // Create a hidden input field and append it to the form
                $('#orderModal .modal-title').after(
                  $('<input>').attr({
                    type: 'hidden',
                    name: 'product[' + productId + ']',
                    value: quantity
                  })
                  );
              }
            });
      // $("#form-order").submit();
    }
    $(document).ready(function() {
      // Adjust scroll behavior for anchor links
      $('a[href^="#"]').on('click', function(event) {
        var target = $(this.getAttribute('href'));

        if (target.length) {
          event.preventDefault();
                var offset = 40; // Adjust this value for the top margin
                $('html, body').animate({
                  scrollTop: target.offset().top - offset
                }, 500); // Adjust animation speed as needed
              }
            });
    });

    setTimeout(function(){
      $(".ol,.op").click(function(){
        const t = $(this).find('select');
        const op = $(this).find('select option:selected');
        console.log(op.text());
        let qty = parseInt(t.val());
        qty = qty+1;
        const sq = qty.toString();
        if(qty>10){
          t.append('<option>' + sq + '</option>');
        }
        t.val(sq);
      });

      $(document).on('focus', 'select.cart-item', function(){
        $(this).data('prev', $(this).val());
      });

      $(document).on('change', 'select.cart-item', function(){
        const t = $(this);
        const val = t.val();
        if(val != 'custom') return;

        const prev = t.data('prev');

        Swal.fire({
          title: 'Enter quantity',
          input: 'number',
          inputAttributes: {
            min: 0,
            step: 1
          },
          inputValue: (prev && prev != 'custom') ? prev : '',
          showCancelButton: true,
          confirmButtonText: 'OK'
        }).then((result) => {
          if(!result.isConfirmed){
            t.val(prev ? prev : '0');
            return;
          }

          let q = parseInt(result.value, 10);
          if(isNaN(q) || q < 0) q = 0;
          const sq = q.toString();

          if(t.find('option[value="' + sq + '"]').length === 0){
            t.append('<option value="' + sq + '">' + (q > 0 ? '+' : '') + sq + '</option>');
          }

          t.val(sq);
          t.data('prev', sq);
        });
      });

      $('.product-wrapper button').on('click', function(event) {
          event.stopPropagation(); // Prevents the click from bubbling up to the div
        });
    }, 1000);
    
    function setProduct(i) {
      $("#product_id").val(i);
    }
    $(".qty").click(function(){
      const t = $(this).parent().parent().find("button");
      if($(this).text() == "0"){
        t.text(-1);
      } else{
        let qty = parseInt(t.text()) + parseInt($(this).text()) - 1;
        t.text(qty);
      }
    });
    function setProductEdit(pid, vid) {
      $("#product_id").val(pid);
      $("#var_id").val(vid);

      $("#particulars").val($("#particulars-" + vid).text());
      $("#size").val($("#size-" + vid).text());
      $("#unit").val($("#unit-" + vid).text());
      $("#cost").val($("#cost-" + vid).text());
      $("#price").val($("#price-" + vid).text());
      $("#image").removeAttr('required');
    }

    function delProduct(vid){
      if(confirm("Are you sure?")){
        $("#var_id_del").val(vid);
        $("#del-form").submit();
      }
    }

    function addToCart(id){
      // let items = JSON.parse(localStorage.getItem('items')) ?? []
      // localStorage.setItem('items', JSON.stringify(items.push(id)));
      Swal.fire({
        title: "Added to Cart",
        icon: "success"
      });
    }


  /*
    var lightboxModal = new bootstrap.Modal(document.getElementById('lightboxModal'));
    var elem = document.querySelectorAll('[data-lightbox]');
    for (var j = 0; j < elem.length; j++) {
      elem[j].addEventListener('click', function () {
        var images_path = event.target;
        if (images_path.tagName == 'IMG') {
          images_path = images_path.parentNode;
        }
        var recipient = images_path.getAttribute('data-lightbox');
        var image = document.querySelector('.modal-image');
        image.setAttribute('src', recipient);
        lightboxModal.show();
      });
    }

    function removeClassByPrefix(node, prefix) {
      for (let i = 0; i < node.classList.length; i++) {
        let value = node.classList[i];
        if (value.startsWith(prefix)) {
          node.classList.remove(value);
        }
      }
    }*/
  </script>
