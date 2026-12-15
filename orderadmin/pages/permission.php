<?php
if (!orderadminIsAdministrator()) {
    http_response_code(403);
    echo '<div class="max-w-sm mx-auto px-4 py-8 text-center"><h1 class="text-xl font-semibold">Access denied</h1><p class="mt-2">You do not have permission to manage dashboard permissions.</p></div>';
    return;
}

orderadminSeedAdminDashboardPermissions();
$items = orderadminDashboardItems();
$users = R::find('sys_user', 'u_status = 1 ORDER BY u_fullname');
$firstUser = reset($users);
$defaultUserId = $firstUser ? (int) $firstUser->id : 1;
$selectedUserId = isset($post->user_id)
    ? (int) $post->user_id
    : (isset($get->user_id) ? (int) $get->user_id : $defaultUserId);
$selectedUser = R::load('sys_user', $selectedUserId);
$message = '';
$error = '';

if (!$selectedUser || !(int) $selectedUser->id) {
    $selectedUserId = $defaultUserId;
    $selectedUser = R::load('sys_user', $selectedUserId);
    $error = 'Please select a valid user.';
}

if (isset($post->save_permissions)) {
    $postedUserId = (int) $post->user_id;
    $postedUser = R::load('sys_user', $postedUserId);
    if (!$postedUser || !(int) $postedUser->id) {
        $error = 'Please select a valid user.';
    } else {
        $selectedUserId = $postedUserId;
        $selectedUser = $postedUser;
        $allowedPages = array_column($items, 'page');
        $submittedPermissions = isset($post->permissions['dashboard']) && is_array($post->permissions['dashboard'])
            ? $post->permissions['dashboard']
            : [];
        $enabledPages = array_fill_keys(array_intersect($allowedPages, $submittedPermissions), true);

        global $c;
        $userId = (int) $selectedUserId;
        if ($c->query("DELETE FROM `sys_user_dashboard_permission` WHERE user_id=$userId")) {
            foreach ($allowedPages as $page) {
                $enabled = isset($enabledPages[$page]) ? 1 : 0;
                $escapedPage = mysqli_real_escape_string($c, $page);
                $c->query("INSERT INTO `sys_user_dashboard_permission` (`user_id`, `dashboard_page`, `enabled`) VALUES ($userId, '$escapedPage', $enabled)");
            }
            $message = 'Permissions saved successfully.';
        } else {
            $error = 'Unable to save permissions.';
        }
    }
}

$permissions = orderadminDashboardPermissions($selectedUserId);
$hasConfiguration = count($permissions) > 0;
$dashboardSections = [
    ['title' => 'Main Services', 'pages' => ['petty_cash', 'customer_due', 'customer', 'expenses', 'cnr', 'pending_order', 'permission']],
    ['title' => 'Order Tracking', 'pages' => ['customer_order', 'order', 'collect', 'delivery_status']],
    ['title' => 'Product & Sales', 'pages' => ['product_add', 'daily_order', 'daily_sales', 'file']],
    ['title' => 'Supplier', 'pages' => ['supplier_add', 'supplier_due']],
];
$sectionByPage = [];
foreach ($dashboardSections as $sectionIndex => $section) {
    foreach ($section['pages'] as $page) {
        $sectionByPage[$page] = $sectionIndex;
    }
}
foreach ($items as $item) {
    $sectionIndex = isset($sectionByPage[$item['page']]) ? $sectionByPage[$item['page']] : 0;
    $dashboardSections[$sectionIndex]['items'][] = $item;
}
$escape = function ($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
?>
<style>
    .permission-page { max-width: 480px; margin: 0 auto; padding: 24px 16px; }
    .permission-card { background: #fff; border-radius: 16px; padding: 20px; box-shadow: 0 1px 4px rgba(0,0,0,.08); }
    .permission-item { display: flex; align-items: center; gap: 12px; padding: 12px 0; border-bottom: 1px solid #eee; }
    .permission-item:last-child { border-bottom: 0; }
    .permission-icon {
        font-family: 'Material Symbols Outlined' !important;
        font-size: 24px !important;
        line-height: 1;
        font-weight: 400;
        font-style: normal;
        font-variation-settings: 'FILL' 0, 'wght' 400, 'GRAD' 0, 'opsz' 24;
        flex: 0 0 24px;
    }
</style>
<div class="permission-page">
    <div class="flex items-center gap-3 mb-5">
        <a href="?page=dashboard" class="text-gray-600" aria-label="Back">
            <span class="material-symbols-outlined">arrow_back</span>
        </a>
        <h1 class="text-xl font-semibold">Permissions</h1>
    </div>

    <?php if ($message): ?>
        <div class="mb-4 rounded bg-green-100 px-3 py-2 text-green-800"><?php echo $escape($message); ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="mb-4 rounded bg-red-100 px-3 py-2 text-red-800"><?php echo $escape($error); ?></div>
    <?php endif; ?>

    <div class="permission-card">
        <form method="post">
            <label for="permission-user" class="block text-sm font-medium text-gray-700 mb-2">User</label>
            <select id="permission-user" name="user_id" class="form-select mb-4" onchange="this.form.submit()">
                <?php foreach ($users as $user): ?>
                    <option value="<?php echo $escape($user->id); ?>"<?php echo (int) $user->id === $selectedUserId ? ' selected' : ''; ?>>
                        <?php echo $escape($user->u_fullname . ' (' . $user->u_username . ')'); ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <p class="text-xs text-gray-500 mb-5">Choose which dashboard items this user can see.</p>

            <?php foreach ($dashboardSections as $section): ?>
                <?php if (empty($section['items'])) continue; ?>
                <h2 class="text-base font-semibold text-gray-800 mt-4 mb-2"><?php echo $escape($section['title']); ?></h2>
                <?php foreach ($section['items'] as $item):
                    $enabled = !$hasConfiguration || !empty($permissions[$item['page']]);
                    $label = trim(str_replace('<br>', ' ', strip_tags($item['label'])));
                ?>
                    <label class="permission-item">
                        <input type="checkbox" name="permissions[dashboard][]" value="<?php echo $escape($item['page']); ?>"<?php echo $enabled ? ' checked' : ''; ?>>
                        <span class="permission-icon material-symbols-outlined text-gray-600"><?php echo $escape(orderadminDashboardIcon($item['icon'])); ?></span>
                        <span class="text-sm"><?php echo $escape($label); ?></span>
                    </label>
                <?php endforeach; ?>
            <?php endforeach; ?>

            <button type="submit" name="save_permissions" class="w-full mt-5 rounded bg-blue-600 px-4 py-2 text-white font-medium">Save Permissions</button>
        </form>
    </div>
</div>
