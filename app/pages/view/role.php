<?php
$roleFlashKey = APP . '_role_management_flash';
$roleCsrfKey = APP . '_role_management_csrf';
$roleFlash = isset($_SESSION[$roleFlashKey]) && is_array($_SESSION[$roleFlashKey])
	? $_SESSION[$roleFlashKey]
	: null;
unset($_SESSION[$roleFlashKey]);

if ((int) uid() !== 1) {
	http_response_code(403);
	die('Access denied');
}

if (!isset($_SESSION[$roleCsrfKey])) {
	try {
		$_SESSION[$roleCsrfKey] = bin2hex(random_bytes(32));
	} catch (Throwable $error) {
		$_SESSION[$roleCsrfKey] = '';
	}
}
$roleCsrf = (string) $_SESSION[$roleCsrfKey];
$roleFormMessage = '';
$roleFormOpen = false;
$roleFormValues = array(
	'id' => '',
	'name' => '',
	'code' => '',
	'scope' => 'Local',
	'active' => true
);

$roleAction = isset($post->role_action) && is_scalar($post->role_action)
	? (string) $post->role_action
	: '';
$postedCsrf = isset($post->role_csrf) && is_scalar($post->role_csrf)
	? (string) $post->role_csrf
	: '';

if ($roleAction === 'save') {
	$roleFormOpen = true;
	$rawRoleId = isset($post->role_id) && is_scalar($post->role_id) ? (string) $post->role_id : '';
	$validatedRoleId = $rawRoleId === ''
		? 0
		: filter_var($rawRoleId, FILTER_VALIDATE_INT, array('options' => array('min_range' => 0)));
	$roleId = $validatedRoleId === false ? 0 : (int) $validatedRoleId;
	$roleName = isset($post->r_name) && is_scalar($post->r_name) ? trim((string) $post->r_name) : '';
	$roleCode = isset($post->code) && is_scalar($post->code) ? trim((string) $post->code) : '';
	$roleScope = isset($post->r_scope) && is_scalar($post->r_scope) ? (string) $post->r_scope : '';
	$roleActive = isset($post->r_active) && is_scalar($post->r_active) && (string) $post->r_active === '1';
	$roleFormValues = array(
		'id' => $roleId,
		'name' => $roleName,
		'code' => $roleCode,
		'scope' => $roleScope,
		'active' => $roleActive
	);

	if ($roleCsrf === '' || !hash_equals($roleCsrf, $postedCsrf)) {
		$roleFormMessage = 'This request expired. Refresh the page and try again.';
	} elseif ($validatedRoleId === false || ($roleId > 0 && $roleId < 2)) {
		$roleFormMessage = 'Invalid role selected.';
	} elseif ($roleName === '') {
		$roleFormMessage = 'Enter a role name.';
	} elseif ((function_exists('mb_strlen') ? mb_strlen($roleName, 'UTF-8') : strlen($roleName)) > 32) {
		$roleFormMessage = 'Role names must be 32 characters or fewer.';
	} elseif (strlen($roleCode) > 12) {
		$roleFormMessage = 'Role codes must be 12 characters or fewer.';
	} elseif (!in_array($roleScope, array('Global', 'Local'), true)) {
		$roleFormMessage = 'Choose a valid role scope.';
	} else {
		global $c;
		try {
			$duplicateCheck = $c->prepare('SELECT id FROM sys_role WHERE r_name = ? AND id <> ? LIMIT 1');
			if (!$duplicateCheck) {
				throw new RuntimeException('Could not check the role name: ' . $c->error);
			}
			$duplicateCheck->bind_param('si', $roleName, $roleId);
			if (!$duplicateCheck->execute()) {
				throw new RuntimeException('Could not check the role name: ' . $duplicateCheck->error);
			}
			$duplicateResult = $duplicateCheck->get_result();
			$duplicateFound = $duplicateResult && $duplicateResult->num_rows > 0;
			$duplicateCheck->close();
			if ($duplicateFound) {
				throw new InvalidArgumentException('A role with that name already exists.');
			}

			if ($roleId > 0) {
				$roleExists = $c->prepare('SELECT id FROM sys_role WHERE id = ? AND id > 1 LIMIT 1');
				if (!$roleExists) {
					throw new RuntimeException('Could not verify the role: ' . $c->error);
				}
				$roleExists->bind_param('i', $roleId);
				if (!$roleExists->execute()) {
					throw new RuntimeException('Could not verify the role: ' . $roleExists->error);
				}
				$roleResult = $roleExists->get_result();
				$exists = $roleResult && $roleResult->num_rows === 1;
				$roleExists->close();
				if (!$exists) {
					throw new InvalidArgumentException('Role not found.');
				}

				$saveRole = $c->prepare(
					"UPDATE sys_role
					 SET r_name = ?, code = NULLIF(?, ''), r_active = ?, r_scope = ?
					 WHERE id = ? AND id > 1"
				);
				if (!$saveRole) {
					throw new RuntimeException('Could not prepare role update: ' . $c->error);
				}
				$activeValue = $roleActive ? 1 : 0;
				$saveRole->bind_param('ssisi', $roleName, $roleCode, $activeValue, $roleScope, $roleId);
				if (!$saveRole->execute()) {
					throw new RuntimeException('Could not update the role: ' . $saveRole->error);
				}
				$saveRole->close();
				$successMessage = 'Role updated.';
			} else {
				$saveRole = $c->prepare(
					"INSERT INTO sys_role (r_name, code, r_active, r_date_created, r_owner, r_scope, r_created_by)
					 VALUES (?, NULLIF(?, ''), ?, ?, 0, ?, ?)"
				);
				if (!$saveRole) {
					throw new RuntimeException('Could not prepare role creation: ' . $c->error);
				}
				$activeValue = $roleActive ? 1 : 0;
				$createdBy = (int) uid();
				$createdDate = today();
				$saveRole->bind_param('ssissi', $roleName, $roleCode, $activeValue, $createdDate, $roleScope, $createdBy);
				if (!$saveRole->execute()) {
					throw new RuntimeException('Could not create the role: ' . $saveRole->error);
				}
				$saveRole->close();
				$successMessage = 'Role added.';
			}

			$_SESSION[$roleFlashKey] = array('type' => 'success', 'message' => $successMessage);
			header('Location: ' . ROOT . '/user/role');
			exit;
		} catch (InvalidArgumentException $error) {
			$roleFormMessage = $error->getMessage();
		} catch (Throwable $error) {
			error_log('Could not save role: ' . $error->getMessage());
			$roleFormMessage = 'Could not save role: ' . $error->getMessage();
		}
	}
} elseif ($roleAction === 'delete') {
	$rawRoleId = isset($post->role_id) && is_scalar($post->role_id) ? $post->role_id : '';
	$roleId = filter_var($rawRoleId, FILTER_VALIDATE_INT, array('options' => array('min_range' => 2)));
	if ($roleCsrf === '' || !hash_equals($roleCsrf, $postedCsrf)) {
		$_SESSION[$roleFlashKey] = array('type' => 'error', 'message' => 'This request expired. Refresh the page and try again.');
	} elseif ($roleId === false) {
		$_SESSION[$roleFlashKey] = array('type' => 'error', 'message' => 'Invalid role selected.');
	} else {
		global $c;
		$transactionStarted = false;
		$roleNameForDelete = '';
		try {
			$transactionStarted = $c->begin_transaction();
			if (!$transactionStarted) {
				throw new RuntimeException('Could not start the delete transaction.');
			}
			$lockRole = $c->prepare('SELECT id, r_name FROM sys_role WHERE id = ? AND id > 1 FOR UPDATE');
			if (!$lockRole) {
				throw new RuntimeException('Could not check the role: ' . $c->error);
			}
			$lockRole->bind_param('i', $roleId);
			if (!$lockRole->execute()) {
				throw new RuntimeException('Could not check the role: ' . $lockRole->error);
			}
			$lockedRoleResult = $lockRole->get_result();
			$lockedRole = $lockedRoleResult ? $lockedRoleResult->fetch_assoc() : false;
			$lockRole->close();
			if (!$lockedRole) {
				throw new InvalidArgumentException('Role not found.');
			}
			$roleNameForDelete = (string) $lockedRole['r_name'];

			$assignmentCheck = $c->prepare('SELECT COUNT(*) AS assigned_users FROM sys_user_role WHERE ur_role_id = ?');
			if (!$assignmentCheck) {
				throw new RuntimeException('Could not check role assignments: ' . $c->error);
			}
			$assignmentCheck->bind_param('i', $roleId);
			if (!$assignmentCheck->execute()) {
				throw new RuntimeException('Could not check role assignments: ' . $assignmentCheck->error);
			}
			$assignmentResult = $assignmentCheck->get_result();
			$assignmentRow = $assignmentResult ? $assignmentResult->fetch_assoc() : false;
			$assignmentCheck->close();
			$assignedUsers = $assignmentRow ? (int) $assignmentRow['assigned_users'] : 0;
			if ($assignedUsers > 0) {
				throw new InvalidArgumentException(
					'Cannot delete this role: it is assigned to ' . $assignedUsers . ' user(s).'
				);
			}

			$deleteRole = $c->prepare('DELETE FROM sys_role WHERE id = ? AND id > 1');
			if (!$deleteRole) {
				throw new RuntimeException('Could not prepare role deletion: ' . $c->error);
			}
			$deleteRole->bind_param('i', $roleId);
			if (!$deleteRole->execute() || $deleteRole->affected_rows !== 1) {
				throw new RuntimeException('Could not delete the role: ' . $deleteRole->error);
			}
			$deleteRole->close();
			if (!$c->commit()) {
				throw new RuntimeException('Could not commit role deletion: ' . $c->error);
			}
			$transactionStarted = false;

			$aclDelete = $c->prepare("DELETE FROM sys_acl WHERE appliesto = ? AND utype = 'r'");
			if ($aclDelete) {
				$aclDelete->bind_param('i', $roleId);
				if (!$aclDelete->execute()) {
					error_log('Role was deleted but ACL cleanup failed: ' . $aclDelete->error);
				}
				$aclDelete->close();
			} else {
				error_log('Role was deleted but ACL cleanup could not be prepared: ' . $c->error);
			}
			$_SESSION[$roleFlashKey] = array(
				'type' => 'success',
				'message' => 'Role "' . $roleNameForDelete . '" deleted.'
			);
		} catch (InvalidArgumentException $error) {
			if ($transactionStarted) {
				$c->rollback();
			}
			$_SESSION[$roleFlashKey] = array('type' => 'error', 'message' => $error->getMessage());
		} catch (Throwable $error) {
			if ($transactionStarted) {
				$c->rollback();
			}
			error_log('Could not delete role: ' . $error->getMessage());
			$_SESSION[$roleFlashKey] = array('type' => 'error', 'message' => 'Could not delete role: ' . $error->getMessage());
		}
	}
	header('Location: ' . ROOT . '/user/role');
	exit;
}

$roleNotice = $roleFlash && isset($roleFlash['message']) ? (string) $roleFlash['message'] : '';
$roleNoticeType = $roleFlash && isset($roleFlash['type']) && $roleFlash['type'] === 'success' ? 'success' : 'error';
$roleFormCsrf = htmlspecialchars($roleCsrf, ENT_QUOTES, 'UTF-8');
$roles = $c->query(
	"SELECT r.*, role_owner.r_name AS owner_name,
		(SELECT COUNT(*) FROM sys_user_role ur WHERE ur.ur_role_id = r.id) AS assigned_user_count
	 FROM sys_role r
	 LEFT JOIN sys_role role_owner ON role_owner.id = r.r_owner
	 WHERE r.id > 1
	 ORDER BY r.r_name, r.id"
);
?>
<style>
	.role-management {
		--role-ink: #172033;
		--role-muted: #667085;
		--role-line: #e4e7ec;
		--role-accent: #2563eb;
		color: var(--role-ink);
	}
	.role-management-header {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: 16px;
		margin: 8px 0 18px;
	}
	.role-management-header h2 {
		margin: 0;
		font-size: 22px;
		font-weight: 700;
	}
	.role-management-header p {
		margin: 4px 0 0;
		color: var(--role-muted);
	}
	.role-add-button,
	.role-edit-button,
	.role-delete-button,
	.role-modal-primary,
	.role-modal-secondary {
		border: 0;
		border-radius: 8px;
		padding: 9px 13px;
		font-weight: 600;
		cursor: pointer;
	}
	.role-add-button,
	.role-modal-primary {
		background: var(--role-accent);
		color: #fff;
	}
	.role-edit-button,
	.role-modal-secondary {
		background: #eef2f6;
		color: var(--role-ink);
	}
	.role-delete-button {
		background: #fee4e2;
		color: #b42318;
	}
	.role-management-table {
		width: 100%;
		border-collapse: collapse;
		background: #fff;
	}
	.role-management-table th,
	.role-management-table td {
		padding: 11px 12px;
		border-bottom: 1px solid var(--role-line);
		text-align: left;
		vertical-align: middle;
	}
	.role-management-table th {
		background: #f8fafc;
		color: #475467;
		font-size: 12px;
		text-transform: uppercase;
		letter-spacing: .04em;
	}
	.role-actions {
		display: flex;
		align-items: center;
		gap: 7px;
		white-space: nowrap;
	}
	.role-assigned-note {
		color: var(--role-muted);
		font-size: 12px;
	}
	.role-notice {
		margin: 0 0 14px;
		padding: 11px 14px;
		border-radius: 9px;
	}
	.role-notice.success {
		background: #ecfdf3;
		color: #027a48;
	}
	.role-notice.error {
		background: #fef3f2;
		color: #b42318;
	}
	.role-modal[hidden] {
		display: none;
	}
	.role-modal {
		position: fixed;
		inset: 0;
		z-index: 1100;
		display: grid;
		place-items: center;
		padding: 20px;
	}
	.role-modal-backdrop {
		position: absolute;
		inset: 0;
		background: rgba(16, 24, 40, .58);
		backdrop-filter: blur(3px);
	}
	.role-modal-panel {
		position: relative;
		width: min(100%, 520px);
		max-height: calc(100vh - 40px);
		overflow: auto;
		padding: 24px;
		border: 1px solid rgba(255, 255, 255, .6);
		border-radius: 16px;
		background: #fff;
		box-shadow: 0 24px 70px rgba(16, 24, 40, .28);
	}
	.role-modal-panel h3 {
		margin: 0;
		font-size: 20px;
		font-weight: 700;
	}
	.role-modal-description {
		margin: 6px 0 20px;
		color: var(--role-muted);
		font-size: 14px;
	}
	.role-modal-close {
		position: absolute;
		top: 15px;
		right: 16px;
		width: 34px;
		height: 34px;
		border: 0;
		border-radius: 8px;
		background: #f2f4f7;
		color: #475467;
		font-size: 22px;
		cursor: pointer;
	}
	.role-form-field {
		display: block;
		margin: 0 0 15px;
		font-size: 13px;
		font-weight: 600;
	}
	.role-form-field input,
	.role-form-field select {
		display: block;
		width: 100%;
		height: 42px;
		margin-top: 6px;
		padding: 8px 11px;
		border: 1px solid #d0d5dd;
		border-radius: 8px;
		background: #fff;
		color: var(--role-ink);
		font-size: 14px;
	}
	.role-active-field {
		display: flex;
		align-items: center;
		gap: 9px;
		margin: 3px 0 20px;
		font-size: 14px;
	}
	.role-modal-actions {
		display: flex;
		justify-content: flex-end;
		gap: 9px;
		margin-top: 20px;
	}
	.role-modal-error {
		margin: 0 0 14px;
		padding: 10px 12px;
		border-radius: 8px;
		background: #fef3f2;
		color: #b42318;
		font-size: 13px;
	}
	@media (max-width: 700px) {
		.role-management-table {
			min-width: 680px;
		}
		.role-management-scroll {
			overflow-x: auto;
		}
		.role-modal-panel {
			padding: 21px 18px;
		}
	}
</style>

<div class="role-management">
	<div class="role-management-header">
		<div>
			<h2>Roles</h2>
			<p>Create roles, update their details, and remove roles that are not assigned to users.</p>
		</div>
		<button type="button" class="role-add-button" data-role-add>+ Add role</button>
	</div>

	<?php if ($roleNotice !== ''): ?>
		<div class="role-notice <?php echo $roleNoticeType; ?>" role="status">
			<?php echo htmlspecialchars($roleNotice, ENT_QUOTES, 'UTF-8'); ?>
		</div>
	<?php endif; ?>

	<div class="role-management-scroll">
		<table class="role-management-table">
			<thead>
				<tr>
					<th>No.</th>
					<th>Role Name</th>
					<th>Code</th>
					<th>Assigned Users</th>
					<th>Date Added</th>
					<th>Owner</th>
					<th>Status</th>
					<th>Actions</th>
				</tr>
			</thead>
			<tbody>
				<?php
				$i = 1;
				if ($roles) {
					while ($role = $roles->fetch_object()) {
						$roleId = (int) $role->id;
						$assignedUserCount = (int) $role->assigned_user_count;
						$roleName = (string) $role->r_name;
						$roleCode = (string) $role->code;
						$roleScope = (string) $role->r_scope;
						?>
						<tr>
							<td><?php echo $i++; ?></td>
							<td><?php echo htmlspecialchars($roleName, ENT_QUOTES, 'UTF-8'); ?></td>
							<td><?php echo htmlspecialchars($roleCode, ENT_QUOTES, 'UTF-8'); ?></td>
							<td><?php echo $assignedUserCount; ?></td>
							<td><?php echo htmlspecialchars((string) $role->r_date_created, ENT_QUOTES, 'UTF-8'); ?></td>
							<td><?php echo htmlspecialchars((string) $role->owner_name, ENT_QUOTES, 'UTF-8'); ?></td>
							<td><?php echo (int) $role->r_active === 1 ? 'Enabled' : 'Disabled'; ?></td>
							<td>
								<div class="role-actions">
									<button
										type="button"
										class="role-edit-button"
										data-role-edit
										data-role-id="<?php echo $roleId; ?>"
										data-role-name="<?php echo htmlspecialchars($roleName, ENT_QUOTES, 'UTF-8'); ?>"
										data-role-code="<?php echo htmlspecialchars($roleCode, ENT_QUOTES, 'UTF-8'); ?>"
										data-role-scope="<?php echo htmlspecialchars($roleScope, ENT_QUOTES, 'UTF-8'); ?>"
										data-role-active="<?php echo (int) $role->r_active === 1 ? '1' : '0'; ?>"
									>Edit</button>
									<?php if ($assignedUserCount === 0): ?>
										<button
											type="button"
											class="role-delete-button"
											data-role-delete
											data-role-id="<?php echo $roleId; ?>"
											data-role-name="<?php echo htmlspecialchars($roleName, ENT_QUOTES, 'UTF-8'); ?>"
										>Delete</button>
									<?php else: ?>
										<span class="role-assigned-note">In use</span>
									<?php endif; ?>
								</div>
							</td>
						</tr>
						<?php
					}
				} else {
					?>
					<tr>
						<td colspan="8">Could not load roles. Check the server error log.</td>
					</tr>
					<?php
					error_log('Could not load role list: ' . $c->error);
				}
				?>
			</tbody>
		</table>
	</div>
</div>

<div id="role-edit-modal" class="role-modal" hidden>
	<div class="role-modal-backdrop" data-role-close></div>
	<section class="role-modal-panel" role="dialog" aria-modal="true" aria-labelledby="role-modal-title" tabindex="-1">
		<button type="button" class="role-modal-close" data-role-close aria-label="Close">&times;</button>
		<h3 id="role-modal-title">Add role</h3>
		<p class="role-modal-description">Set the role name, optional code, scope, and status.</p>
		<?php if ($roleFormMessage !== ''): ?>
			<p class="role-modal-error" role="alert"><?php echo htmlspecialchars($roleFormMessage, ENT_QUOTES, 'UTF-8'); ?></p>
		<?php else: ?>
			<p class="role-modal-error" role="alert" hidden></p>
		<?php endif; ?>
		<form id="role-edit-form" method="post">
			<input type="hidden" name="role_action" value="save">
			<input type="hidden" name="role_csrf" value="<?php echo $roleFormCsrf; ?>">
			<input type="hidden" name="role_id" value="<?php echo htmlspecialchars((string) $roleFormValues['id'], ENT_QUOTES, 'UTF-8'); ?>">
			<label class="role-form-field">
				Role name
				<input type="text" name="r_name" maxlength="32" required value="<?php echo htmlspecialchars((string) $roleFormValues['name'], ENT_QUOTES, 'UTF-8'); ?>">
			</label>
			<label class="role-form-field">
				Code
				<input type="text" name="code" maxlength="12" value="<?php echo htmlspecialchars((string) $roleFormValues['code'], ENT_QUOTES, 'UTF-8'); ?>">
			</label>
			<label class="role-form-field">
				Scope
				<select name="r_scope" required>
					<option value="Global"<?php echo $roleFormValues['scope'] === 'Global' ? ' selected' : ''; ?>>Global</option>
					<option value="Local"<?php echo $roleFormValues['scope'] === 'Local' ? ' selected' : ''; ?>>Local</option>
				</select>
			</label>
			<label class="role-active-field">
				<input type="checkbox" name="r_active" value="1"<?php echo $roleFormValues['active'] ? ' checked' : ''; ?>>
				Role is enabled
			</label>
			<div class="role-modal-actions">
				<button type="button" class="role-modal-secondary" data-role-close>Cancel</button>
				<button type="submit" class="role-modal-primary">Save role</button>
			</div>
		</form>
	</section>
</div>

<div id="role-delete-modal" class="role-modal" hidden>
	<div class="role-modal-backdrop" data-role-close></div>
	<section class="role-modal-panel" role="dialog" aria-modal="true" aria-labelledby="role-delete-title" tabindex="-1">
		<button type="button" class="role-modal-close" data-role-close aria-label="Close">&times;</button>
		<h3 id="role-delete-title">Delete role?</h3>
		<p class="role-modal-description">Delete <strong data-role-delete-name></strong>? This cannot be undone.</p>
		<form method="post">
			<input type="hidden" name="role_action" value="delete">
			<input type="hidden" name="role_csrf" value="<?php echo $roleFormCsrf; ?>">
			<input type="hidden" name="role_id" value="">
			<div class="role-modal-actions">
				<button type="button" class="role-modal-secondary" data-role-close>Cancel</button>
				<button type="submit" class="role-delete-button">Delete role</button>
			</div>
		</form>
	</section>
</div>

<script>
(function () {
	var editModal = document.getElementById('role-edit-modal');
	var deleteModal = document.getElementById('role-delete-modal');
	var editForm = document.getElementById('role-edit-form');
	var deleteForm = deleteModal.querySelector('form');
	var pageBodyOverflow = '';

	function showModal(modal) {
		pageBodyOverflow = document.body.style.overflow;
		modal.hidden = false;
		document.body.style.overflow = 'hidden';
		var panel = modal.querySelector('.role-modal-panel');
		if (panel) {
			panel.focus();
		}
	}

	function hideModal(modal) {
		if (!modal) {
			return;
		}
		modal.hidden = true;
		document.body.style.overflow = pageBodyOverflow;
	}

	function openEditModal(values, keepError) {
		editForm.elements.role_id.value = values.id || '';
		editForm.elements.r_name.value = values.name || '';
		editForm.elements.code.value = values.code || '';
		editForm.elements.r_scope.value = values.scope || 'Local';
		editForm.elements.r_active.checked = values.active !== false && String(values.active) !== '0';
		editModal.querySelector('#role-modal-title').textContent = values.id ? 'Edit role' : 'Add role';
		var errorMessage = editModal.querySelector('.role-modal-error');
		if (!keepError) {
			errorMessage.textContent = '';
			errorMessage.hidden = true;
		}
		showModal(editModal);
	}

	document.addEventListener('click', function (event) {
		var addButton = event.target.closest('[data-role-add]');
		if (addButton) {
			openEditModal({ id: '', name: '', code: '', scope: 'Local', active: true }, false);
			return;
		}

		var editButton = event.target.closest('[data-role-edit]');
		if (editButton) {
			openEditModal({
				id: editButton.dataset.roleId,
				name: editButton.dataset.roleName,
				code: editButton.dataset.roleCode,
				scope: editButton.dataset.roleScope,
				active: editButton.dataset.roleActive === '1'
			}, false);
			return;
		}

		var deleteButton = event.target.closest('[data-role-delete]');
		if (deleteButton) {
			deleteForm.elements.role_id.value = deleteButton.dataset.roleId;
			deleteModal.querySelector('[data-role-delete-name]').textContent = deleteButton.dataset.roleName;
			showModal(deleteModal);
			return;
		}

		if (event.target.closest('[data-role-close]')) {
			hideModal(editModal);
			hideModal(deleteModal);
		}
	});

	document.addEventListener('keydown', function (event) {
		if (event.key === 'Escape') {
			hideModal(editModal);
			hideModal(deleteModal);
		}
	});

	var reopenEditModal = <?php echo $roleFormOpen ? 'true' : 'false'; ?>;
	if (reopenEditModal) {
		openEditModal(<?php
			echo json_encode(
				array(
					'id' => $roleFormValues['id'],
					'name' => $roleFormValues['name'],
					'code' => $roleFormValues['code'],
					'scope' => $roleFormValues['scope'],
					'active' => $roleFormValues['active']
				),
				JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
			);
		?>, true);
	}
})();
</script>