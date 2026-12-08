<?php
if ((defined('GUEST') && GUEST) || !defined('UID')) {
  redir('?page=home');
  return;
}

$uid = (int) UID;
$cust = R::findOne('customer', ' id = ? ', [$uid]);
if (!$cust) {
  redir('?page=home');
  return;
}

$photoUploadError = '';
$photoUploadSuccess = !empty($_SESSION['customer_photo_updated']);
unset($_SESSION['customer_photo_updated']);
if (empty($_SESSION['customer_photo_upload_token'])) {
  $_SESSION['customer_photo_upload_token'] = bin2hex(random_bytes(32));
}

if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['upload_photo'])) {
  $requestLength = isset($_SERVER['CONTENT_LENGTH']) ? (int)$_SERVER['CONTENT_LENGTH'] : 0;
  $postLimit = ini_get('post_max_size');
  $postLimit = $postLimit !== false ? $postLimit : 'unknown';
  $photoUploadError = 'No form data reached the server (request: ' . $requestLength . ' bytes; PHP post_max_size: ' . $postLimit . '). Choose a smaller photo or ask the site administrator to raise the limit.';
}

if (isset($_POST['upload_photo'])) {
  $submittedToken = isset($_POST['photo_upload_token']) && is_string($_POST['photo_upload_token'])
    ? $_POST['photo_upload_token']
    : '';
  if (!hash_equals($_SESSION['customer_photo_upload_token'], $submittedToken)) {
    $photoUploadError = 'Your session expired. Please try again.';
  } elseif (!isset($_FILES['profile_photo']) || !is_array($_FILES['profile_photo'])) {
    $photoUploadError = 'Choose a photo to upload.';
  } else {
    $upload = $_FILES['profile_photo'];
    $maxPhotoSize = 5 * 1024 * 1024;
    if (
      !isset($upload['error'], $upload['tmp_name'], $upload['size'])
      || !is_int($upload['error'])
      || !is_string($upload['tmp_name'])
      || !is_int($upload['size'])
    ) {
      $photoUploadError = 'The photo could not be uploaded. Please try again.';
    } elseif ($upload['error'] !== UPLOAD_ERR_OK) {
      switch ($upload['error']) {
        case UPLOAD_ERR_INI_SIZE:
        case UPLOAD_ERR_FORM_SIZE:
          $photoUploadError = 'The photo exceeds the server upload limit. Choose a smaller image.';
          break;
        case UPLOAD_ERR_NO_FILE:
          $photoUploadError = 'Choose a photo to upload.';
          break;
        case UPLOAD_ERR_PARTIAL:
          $photoUploadError = 'The photo upload was interrupted. Please try again.';
          break;
        default:
          $photoUploadError = 'The photo could not be uploaded. Please try again.';
      }
    } elseif ((int)$upload['size'] <= 0 || (int)$upload['size'] > $maxPhotoSize || !is_uploaded_file($upload['tmp_name'])) {
      $photoUploadError = 'Choose an image smaller than 5 MB.';
    } else {
      $allowedImageTypes = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
      ];
      $imageInfo = @getimagesize($upload['tmp_name']);
      $fileInfo = class_exists('finfo') ? new finfo(FILEINFO_MIME_TYPE) : null;
      $mimeType = $fileInfo ? $fileInfo->file($upload['tmp_name']) : false;
      $validDimensions = $imageInfo
        && $imageInfo[0] > 0
        && $imageInfo[1] > 0
        && ($imageInfo[0] * $imageInfo[1]) <= 25000000;
      if (!$validDimensions || !isset($allowedImageTypes[$mimeType])) {
        $photoUploadError = 'Choose a valid JPG, PNG, GIF, or WebP image.';
      } else {
        $uploadDirectory = dirname(dirname(__DIR__)) . '/uploads/customer-profiles';
        if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true) && !is_dir($uploadDirectory)) {
          $photoUploadError = 'Photo storage is unavailable. Please try again later.';
        } else {
          $fileName = bin2hex(random_bytes(16)) . '.' . $allowedImageTypes[$mimeType];
          $destination = $uploadDirectory . '/' . $fileName;
          if (!move_uploaded_file($upload['tmp_name'], $destination)) {
            $photoUploadError = 'The photo could not be saved. Please try again.';
          } else {
            $cust->image = 'uploads/customer-profiles/' . $fileName;
            R::store($cust);
            $_SESSION['customer_photo_updated'] = true;
            redir('?page=customer_info');
            return;
          }
        }
      }
    }
  }
}

$photo = !empty($cust->image) ? getImageOrPlaceholder($cust->image, $cust->contact) : '';
$logoutUrl = '?page=logout&type=c&id=' . $uid;
?>
<style>
  .blob-shape{border-bottom-left-radius:24px;border-bottom-right-radius:24px;position:relative;overflow:hidden}
</style>

<div class="bg-primary blob-shape text-white">
  <div class="max-w-sm mx-auto px-4 py-6">
    <div class="flex items-center justify-between mb-4">
      <a href="?page=account_menu" class="text-white" aria-label="Back">
        <span class="material-symbols-outlined">arrow_back</span>
      </a>
      <h1 class="text-lg font-semibold">Customer</h1>
      <div class="w-6"></div>
    </div>
    <div class="text-center">
      <form id="customer-photo-form" method="post" enctype="multipart/form-data" class="m-0">
        <input type="hidden" name="upload_photo" value="1">
        <input type="hidden" name="photo_upload_token" value="<?php echo htmlspecialchars($_SESSION['customer_photo_upload_token'], ENT_QUOTES, 'UTF-8'); ?>">
        <input id="customer-photo-input" class="sr-only" type="file" name="profile_photo" accept="image/jpeg,image/png,image/gif,image/webp" aria-label="Upload profile photo" onchange="if (this.files.length) submitCustomerPhoto(this.form);">
        <div class="relative mx-auto mb-1 flex h-20 w-20 items-center justify-center overflow-hidden rounded-full bg-white">
          <?php if ($photo): ?>
            <img src="<?php echo htmlspecialchars($photo, ENT_QUOTES, 'UTF-8'); ?>" alt="Customer profile photo" class="h-16 w-16 rounded-full object-cover">
          <?php else: ?>
            <span class="h-16 w-16 rounded-full bg-gradient-to-br from-green-400 to-blue-500"></span>
          <?php endif; ?>
        </div>
        <a href="#" onclick="pickCustomerPhoto(event)" class="mb-3 inline-block text-sm font-medium text-white underline">Edit Photo</a>
        <p id="customer-photo-client-status" class="mx-auto mt-2 mb-2 max-w-xs rounded-lg px-3 py-2 text-sm" role="status" aria-live="polite" hidden></p>
      </form>
      <?php if ($photoUploadError !== ''): ?>
        <p role="alert" class="mx-auto mb-3 max-w-xs rounded-lg bg-red-100 px-3 py-2 text-sm text-red-800"><?php echo htmlspecialchars($photoUploadError, ENT_QUOTES, 'UTF-8'); ?></p>
      <?php elseif ($photoUploadSuccess): ?>
        <p role="status" class="mx-auto mb-3 max-w-xs rounded-lg bg-green-100 px-3 py-2 text-sm text-green-800">Profile photo updated.</p>
      <?php endif; ?>
      <h2 class="text-xl font-bold"><?php echo htmlspecialchars($cust->company, ENT_QUOTES, 'UTF-8'); ?></h2>
      <p class="text-white/80"><?php echo htmlspecialchars($cust->contact, ENT_QUOTES, 'UTF-8'); ?></p>
    </div>
  </div>
</div>

<script>
function pickCustomerPhoto(event) {
  event.preventDefault();
  setCustomerPhotoStatus('Choose a photo to upload.');
  if (typeof window.FlutterInvokeMethod === 'function') {
    window.FlutterInvokeMethod('pickImage');
    return;
  }
  document.getElementById('customer-photo-input').click();
}

function submitCustomerPhoto(form) {
  if (!form) {
    setCustomerPhotoStatus('The photo form is unavailable. Refresh and try again.', true);
  } else {
    setCustomerPhotoStatus('Uploading photo…');
  }
  if (form && typeof form.requestSubmit === 'function') {
    form.requestSubmit();
  } else if (form) {
    form.submit();
  }
}

function setCustomerPhotoStatus(message, isError) {
  const status = document.getElementById('customer-photo-client-status');
  if (!status) return;
  status.textContent = message;
  status.className = 'mx-auto mt-2 mb-2 max-w-xs rounded-lg px-3 py-2 text-sm ' +
    (isError ? 'bg-red-100 text-red-800' : 'bg-blue-100 text-blue-800');
  status.hidden = !message;
}

window.handleImagePicker = function (imageData) {
  if (!imageData || !imageData.data) {
    setCustomerPhotoStatus('The picker returned no image. Please try again.', true);
    return;
  }

  const input = document.getElementById('customer-photo-input');
  if (!input || !input.form) {
    setCustomerPhotoStatus('The photo upload form was not found. Refresh and try again.', true);
    return;
  }
  try {
    const transfer = new DataTransfer();
    const file = new File([imageData.data], imageData.name || 'profile-photo.jpg', {
      type: imageData.type || 'image/jpeg'
    });
    transfer.items.add(file);
    input.files = transfer.files;
    submitCustomerPhoto(input.form);
  } catch (error) {
    setCustomerPhotoStatus('Could not prepare the selected photo for upload. Try another image.', true);
  }
};
</script>

<div class="max-w-sm mx-auto px-4 -mt-4 mb-6">
  <div class="bg-white rounded-2xl shadow-sm overflow-hidden">
    <dl class="divide-y divide-gray-100">
      <div class="flex justify-between gap-4 px-4 py-3">
        <dt class="text-sm text-gray-500">Code</dt>
        <dd class="text-sm font-medium text-gray-800"><?php echo htmlspecialchars((string)$cust->code, ENT_QUOTES, 'UTF-8'); ?></dd>
      </div>
      <div class="flex justify-between gap-4 px-4 py-3">
        <dt class="text-sm text-gray-500">Shop Name</dt>
        <dd class="text-sm font-medium text-gray-800 text-right"><?php echo htmlspecialchars((string)$cust->company, ENT_QUOTES, 'UTF-8'); ?></dd>
      </div>
      <div class="flex justify-between gap-4 px-4 py-3">
        <dt class="text-sm text-gray-500">Contact</dt>
        <dd class="text-sm font-medium text-gray-800 text-right"><?php echo htmlspecialchars((string)$cust->contact, ENT_QUOTES, 'UTF-8'); ?></dd>
      </div>
      <div class="flex justify-between gap-4 px-4 py-3">
        <dt class="text-sm text-gray-500">Mobile</dt>
        <dd class="text-sm font-medium text-gray-800">
          <?php if (!empty($cust->mobile)): ?>
            <a href="tel:<?php echo htmlspecialchars($cust->mobile, ENT_QUOTES, 'UTF-8'); ?>" class="text-blue-600"><?php echo htmlspecialchars($cust->mobile, ENT_QUOTES, 'UTF-8'); ?></a>
          <?php endif; ?>
        </dd>
      </div>
      <div class="flex justify-between gap-4 px-4 py-3">
        <dt class="text-sm text-gray-500">Area</dt>
        <dd class="text-sm font-medium text-gray-800 text-right"><?php echo htmlspecialchars((string)$cust->city, ENT_QUOTES, 'UTF-8'); ?></dd>
      </div>
    </dl>
  </div>
</div>

<div class="max-w-sm mx-auto px-4 mb-8">
  <button
    id="customer-logout-button"
    type="button"
    data-logout-url="<?php echo htmlspecialchars($logoutUrl, ENT_QUOTES, 'UTF-8'); ?>"
    class="flex w-full items-center justify-center gap-2 rounded-2xl border border-red-100 bg-white px-4 py-3 font-semibold text-red-700 shadow-sm transition hover:bg-red-50 active:scale-[.99]"
  >
    <span class="material-symbols-outlined" aria-hidden="true">logout</span>
    Logout
  </button>
</div>

<script>
(function () {
  const button = document.getElementById('customer-logout-button');
  if (!button) return;

  button.addEventListener('click', function () {
    const logoutUrl = button.getAttribute('data-logout-url');
    const redirectToLogout = function () {
      window.location.assign(logoutUrl);
    };

    if (typeof window.Swal === 'undefined') {
      if (window.confirm('Are you sure you want to log out?')) redirectToLogout();
      return;
    }

    window.Swal.fire({
      title: 'Log out?',
      text: 'You will be signed out of this device.',
      icon: 'warning',
      showCancelButton: true,
      confirmButtonText: 'Log out',
      cancelButtonText: 'Cancel',
      confirmButtonColor: '#b42318',
      reverseButtons: true,
      focusCancel: true
    }).then(function (result) {
      if (result.isConfirmed) redirectToLogout();
    });
  });
})();
</script>
