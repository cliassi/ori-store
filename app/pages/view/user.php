<?php
$totpResetMessage = '';
$totpResetCsrfKey = APP . '_totp_reset_csrf';
$mobileLogoutMessage = '';
$mobileLogoutCsrfKey = APP . '_mobile_logout_csrf';
$mobileLogoutFlashKey = APP . '_mobile_logout_flash';
$customPushCsrfKey = APP . '_custom_user_push_csrf';
$customPushFlashKey = APP . '_custom_user_push_flash';
$customPushMessage = '';
$notificationSettingsMessage = '';
$notificationSettingsTargetUserId = 0;
$notificationSettingsRestoreScroll = 0;
$notificationSettingsSuccess = false;
$notificationSettingsSavedCount = 0;
$notificationSettingsAction = '';
$notificationSettingsMasterEnabled = null;
$notificationSettingsAjax = isset($post->notification_settings_ajax)
	&& is_scalar($post->notification_settings_ajax)
	&& (string) $post->notification_settings_ajax === '1';
$notificationSettingsCsrfKey = APP . '_notification_settings_csrf';
$notificationSettingsCsrf = '';
$notificationSchemaReady = false;
$notificationTemplates = array();
$notificationSettings = array();
$notificationRolesByUser = array();
$notificationRoleNamesById = array();

if (isset($_SESSION[$mobileLogoutFlashKey])) {
	$mobileLogoutMessage = (string) $_SESSION[$mobileLogoutFlashKey];
	unset($_SESSION[$mobileLogoutFlashKey]);
}
if (isset($_SESSION[$customPushFlashKey])) {
	$customPushMessage = (string) $_SESSION[$customPushFlashKey];
	unset($_SESSION[$customPushFlashKey]);
}

if ((int) uid() === 1 && !isset($_SESSION[$mobileLogoutCsrfKey])) {
	try {
		$_SESSION[$mobileLogoutCsrfKey] = bin2hex(random_bytes(32));
	} catch (Throwable $error) {
		$_SESSION[$mobileLogoutCsrfKey] = '';
	}
}

if ((int) uid() === 1 && !isset($_SESSION[$customPushCsrfKey])) {
	try {
		$_SESSION[$customPushCsrfKey] = bin2hex(random_bytes(32));
	} catch (Throwable $error) {
		$_SESSION[$customPushCsrfKey] = '';
	}
}

if ((int) uid() === 1 && isset($post->custom_push_send)) {
	$customPushMessage = 'Push notification could not be sent.';
	$postedCsrf = isset($post->custom_push_csrf) && is_scalar($post->custom_push_csrf)
		? (string) $post->custom_push_csrf
		: '';
	$targetUserId = isset($post->custom_push_user) && is_scalar($post->custom_push_user)
		? filter_var($post->custom_push_user, FILTER_VALIDATE_INT, array('options' => array('min_range' => 2)))
		: false;
	$title = isset($post->custom_push_title) && is_scalar($post->custom_push_title)
		? trim((string) $post->custom_push_title)
		: '';
	$message = isset($post->custom_push_message) && is_scalar($post->custom_push_message)
		? trim((string) $post->custom_push_message)
		: '';
	$title = $title !== '' ? $title : 'Custom Notification';

	if (
		!isset($_SESSION[$customPushCsrfKey])
		|| $_SESSION[$customPushCsrfKey] === ''
		|| !hash_equals($_SESSION[$customPushCsrfKey], $postedCsrf)
	) {
		$customPushMessage = 'Push request rejected. Refresh the page and try again.';
	} elseif ($targetUserId === false || $message === '' || strlen($title) > 120 || strlen($message) > 2000) {
		$customPushMessage = 'Enter a message (up to 2,000 characters) and a title no longer than 120 characters.';
	} else {
		global $c;
		$activeUser = $c->prepare(
			"SELECT id FROM sys_user
			 WHERE id = ? AND id > 1 AND u_status = 1
			   AND NULLIF(TRIM(last_login), '') IS NOT NULL
			 LIMIT 1"
		);
		if (!$activeUser) {
			error_log('Custom user push session lookup prepare failed: ' . $c->error);
		} else {
			$activeUser->bind_param('i', $targetUserId);
			$activeUserFound = $activeUser->execute();
			$activeUserResult = $activeUserFound ? $activeUser->get_result() : false;
			$activeUserRow = $activeUserResult ? $activeUserResult->fetch_assoc() : false;
			$activeUser->close();

			if (!$activeUserFound || !$activeUserRow) {
				$customPushMessage = 'This user is logged out and cannot receive a push notification.';
			} else {
				$pushType = 'a';
				$subscriptions = $c->prepare(
					"SELECT DISTINCT uuid FROM push_client WHERE `type` = ? AND id = ? AND uuid <> ''"
				);
				if (!$subscriptions) {
					error_log('Custom user push subscription lookup prepare failed: ' . $c->error);
				} else {
					$subscriptions->bind_param('si', $pushType, $targetUserId);
					$subscriptionsFound = $subscriptions->execute();
					$subscriptionResult = $subscriptionsFound ? $subscriptions->get_result() : false;
					$deviceCount = 0;
					$acceptedCount = 0;
					if ($subscriptionResult) {
						while ($subscription = $subscriptionResult->fetch_assoc()) {
							$deviceCount++;
							$result = function_exists('sendPush')
								? sendPush((string) $subscription['uuid'], $message, $title, 'a', (int) $targetUserId)
								: false;
							$accepted = $result !== false;
							if (is_array($result) && isset($result['status'])) {
								$accepted = (int) $result['status'] >= 200 && (int) $result['status'] < 300;
							} elseif (is_array($result) && array_key_exists('queued', $result)) {
								$accepted = !empty($result['queued']);
							}
							if ($accepted) {
								$acceptedCount++;
							}
						}
					}
					$subscriptions->close();
					if (!$subscriptionsFound) {
						error_log('Custom user push subscription lookup failed.');
					} elseif ($deviceCount === 0) {
						logPushDeliveryAttempt('a', (int) $targetUserId, null, $title, $message, 'no_subscription');
						$customPushMessage = 'This user has no registered mobile push subscription.';
					} elseif ($acceptedCount > 0) {
						$customPushMessage = "Push notification sent to {$acceptedCount} device(s).";
					} else {
						$customPushMessage = 'Push delivery failed for this user.';
					}
				}
			}
		}
	}

	try {
		$_SESSION[$customPushCsrfKey] = bin2hex(random_bytes(32));
	} catch (Throwable $error) {
		$_SESSION[$customPushCsrfKey] = '';
	}
	$_SESSION[$customPushFlashKey] = $customPushMessage;
	redir('/store/user');
	exit;
}

if ((int) uid() === 1) {
	if (!isset($_SESSION[$notificationSettingsCsrfKey])) {
		try {
			$_SESSION[$notificationSettingsCsrfKey] = bin2hex(random_bytes(32));
		} catch (Throwable $error) {
			$_SESSION[$notificationSettingsCsrfKey] = '';
		}
	}
	$notificationSettingsCsrf = (string) $_SESSION[$notificationSettingsCsrfKey];

	global $c;
	if (isset($c) && $c instanceof mysqli) {
		try {
			$tableResult = $c->query(
				"SELECT table_name FROM information_schema.tables
				 WHERE table_schema = DATABASE()
				 AND table_name IN ('notification_template', 'user_notification_setting')"
			);
			$foundTables = array();
			if ($tableResult) {
				while ($table = $tableResult->fetch_assoc()) {
					$foundTables[(string) $table['table_name']] = true;
				}
				$tableResult->free();
			}
			$notificationSchemaReady = isset($foundTables['notification_template'])
				&& isset($foundTables['user_notification_setting']);

			if ($notificationSchemaReady) {
				$templateResult = $c->query(
					'SELECT id, name, `role` FROM notification_template ORDER BY sort_order, name, id'
				);
				$settingsResult = $c->query(
					'SELECT user_id, role_id, template_id, is_enabled FROM user_notification_setting'
				);
				if (!$templateResult || !$settingsResult) {
					throw new RuntimeException('Could not load notification settings.');
				}
				while ($template = $templateResult->fetch_assoc()) {
					$notificationTemplates[] = array(
						'id' => (int) $template['id'],
						'name' => (string) $template['name'],
						'role' => (string) $template['role']
					);
				}
				while ($setting = $settingsResult->fetch_assoc()) {
					$notificationSettings[(int) $setting['user_id']][(int) $setting['role_id']][(int) $setting['template_id']]
						= (int) $setting['is_enabled'] === 1;
				}
				$templateResult->free();
				$settingsResult->free();
			}

			$roleNamesResult = $c->query('SELECT id, r_name FROM sys_role ORDER BY r_name');
			if ($roleNamesResult) {
				while ($roleName = $roleNamesResult->fetch_assoc()) {
					$notificationRoleNamesById[(int) $roleName['id']] = (string) $roleName['r_name'];
				}
				$roleNamesResult->free();
			}

			$roleResult = $c->query(
				'SELECT ur.ur_user_id AS user_id, r.id AS role_id, r.r_name AS role_name
				 FROM sys_user_role ur
				 INNER JOIN sys_role r ON r.id = ur.ur_role_id
				 ORDER BY r.r_name'
			);
			if ($roleResult) {
				while ($role = $roleResult->fetch_assoc()) {
					$roleId = (int) $role['role_id'];
					$notificationRoleNamesById[$roleId] = (string) $role['role_name'];
					$notificationRolesByUser[(int) $role['user_id']][] = array(
						'role_id' => $roleId,
						'role_name' => (string) $role['role_name']
					);
				}
				$roleResult->free();
			}
		} catch (Throwable $error) {
			$notificationSchemaReady = false;
			error_log('Could not load user notification settings: ' . $error->getMessage());
		}
	}
}

if ((int) uid() === 1 && isset($post->notification_settings_user)) {
	$rawPostedUserId = is_scalar($post->notification_settings_user)
		? $post->notification_settings_user
		: '';
	$postedUserId = filter_var(
		$rawPostedUserId,
		FILTER_VALIDATE_INT,
		array('options' => array('min_range' => 2))
	);
	$rawScrollPosition = isset($post->notification_scroll_y) && is_scalar($post->notification_scroll_y)
		? $post->notification_scroll_y
		: '0';
	$notificationSettingsRestoreScroll = filter_var(
		$rawScrollPosition,
		FILTER_VALIDATE_INT
	);
	$notificationSettingsRestoreScroll = $notificationSettingsRestoreScroll === false
		? 0
		: max(0, (int) $notificationSettingsRestoreScroll);

	if ($postedUserId !== false) {
		$notificationSettingsTargetUserId = (int) $postedUserId;
	}

	$postedCsrf = isset($post->notification_settings_csrf) && is_scalar($post->notification_settings_csrf)
		? (string) $post->notification_settings_csrf
		: '';
	$notificationSettingsAction = isset($post->notification_action) && is_scalar($post->notification_action)
		? (string) $post->notification_action
		: '';

	if (!$notificationSchemaReady && $notificationSettingsAction !== 'disable') {
		$notificationSettingsMessage = 'Notification settings tables are not installed or could not be read.';
	} elseif (
		$postedUserId === false
		|| $notificationSettingsCsrf === ''
		|| !hash_equals($notificationSettingsCsrf, $postedCsrf)
	) {
		$notificationSettingsMessage = 'The notification settings request was rejected. Refresh the page and try again.';
	} elseif (!in_array($notificationSettingsAction, array('enable', 'save', 'disable'), true)) {
		$notificationSettingsMessage = 'Invalid notification settings action.';
	} else {
		global $c;
		$userCheck = $c->prepare('SELECT id FROM sys_user WHERE id = ? AND id > 1 LIMIT 1');
		$userFound = false;
		if ($userCheck) {
			$userCheck->bind_param('i', $notificationSettingsTargetUserId);
			$userCheck->execute();
			$userResult = $userCheck->get_result();
			$userFound = $userResult && $userResult->num_rows === 1;
			$userCheck->close();
		}

		if (!$userFound) {
			$notificationSettingsMessage = 'User not found.';
		} else {
			$eligibleTemplatesByRole = array();
			foreach (isset($notificationRolesByUser[$notificationSettingsTargetUserId])
				? $notificationRolesByUser[$notificationSettingsTargetUserId]
				: array() as $role) {
				$eligibleTemplatesByRole[(int) $role['role_id']] = array(
					'role_name' => $role['role_name'],
					'templates' => $notificationTemplates
				);
			}

			$postedTemplates = isset($post->notification_templates) && is_array($post->notification_templates)
				? $post->notification_templates
				: array();
			$allowedTemplateIds = array();
			foreach ($notificationTemplates as $template) {
				$allowedTemplateIds[] = (int) $template['id'];
			}
			$selectedTemplateIds = array();
			foreach ($postedTemplates as $rawTemplateId => $rawEnabled) {
				if (!is_scalar($rawTemplateId) || !is_scalar($rawEnabled)) {
					continue;
				}
				$templateId = filter_var($rawTemplateId, FILTER_VALIDATE_INT);
				if (
					$templateId !== false
					&& $templateId > 0
					&& (string) $rawEnabled === '1'
					&& in_array((int) $templateId, $allowedTemplateIds, true)
				) {
					$selectedTemplateIds[] = (int) $templateId;
				}
			}
			$selectedTemplateIds = array_values(array_unique($selectedTemplateIds));
			$hasSelectedTemplate = !empty($selectedTemplateIds);

			if (!$eligibleTemplatesByRole && $notificationSettingsAction !== 'disable') {
				$notificationSettingsMessage = 'This user has no assigned role for saving notification settings.';
			} else {
				$transactionStarted = false;
				$savedTemplateStates = array();
				try {
					$transactionStarted = $c->begin_transaction();
					if (!$transactionStarted) {
						throw new RuntimeException('Could not start the notification settings transaction.');
					}

					if ($notificationSettingsAction !== 'disable' && $notificationSchemaReady) {
						$saveSetting = $c->prepare(
							'INSERT INTO user_notification_setting (user_id, role_id, template_id, is_enabled)
							 VALUES (?, ?, ?, ?)
							 ON DUPLICATE KEY UPDATE is_enabled = VALUES(is_enabled)'
						);
						if (!$saveSetting) {
							throw new RuntimeException('Could not prepare notification setting save: ' . $c->error);
						}

						foreach ($eligibleTemplatesByRole as $roleId => $roleGroup) {
							foreach ($roleGroup['templates'] as $template) {
								$templateId = (int) $template['id'];
								$isEnabled = $notificationSettingsAction !== 'disable'
									&& in_array($templateId, $selectedTemplateIds, true)
									? 1
									: 0;
								$saveSetting->bind_param(
									'iiii',
									$notificationSettingsTargetUserId,
									$roleId,
									$templateId,
									$isEnabled
								);
								if (!$saveSetting->execute()) {
									throw new RuntimeException('Could not save a notification template selection: ' . $saveSetting->error);
								}
								$notificationSettingsSavedCount++;
								$savedTemplateStates[$roleId][$templateId] = $isEnabled === 1;
							}
						}
						$saveSetting->close();
					}

					$masterEnabled = $notificationSettingsAction === 'disable'
						? 0
						: ($hasSelectedTemplate ? 1 : 0);
					$saveMaster = $c->prepare('UPDATE sys_user SET order_notification = ? WHERE id = ?');
					if (!$saveMaster) {
						throw new RuntimeException('Could not prepare the master notification setting update: ' . $c->error);
					}
					$saveMaster->bind_param('ii', $masterEnabled, $notificationSettingsTargetUserId);
					if (!$saveMaster->execute()) {
						throw new RuntimeException('Could not update the master notification setting: ' . $saveMaster->error);
					}
					$saveMaster->close();
					if (!$c->commit()) {
						throw new RuntimeException('Could not commit notification settings: ' . $c->error);
					}
					$notificationSettingsSuccess = true;
					$notificationSettingsMasterEnabled = $masterEnabled === 1;
					foreach ($savedTemplateStates as $roleId => $templateStates) {
						foreach ($templateStates as $templateId => $isEnabled) {
							$notificationSettings[$notificationSettingsTargetUserId][$roleId][$templateId] = $isEnabled;
						}
					}

					if ($notificationSettingsAction === 'disable') {
						$notificationSettingsMessage = 'Notifications turned off. Your template selections were preserved.';
					} elseif (!$hasSelectedTemplate) {
						$notificationSettingsMessage = 'No templates selected. Saved '
							. $notificationSettingsSavedCount . ' template settings; notifications remain off.';
					} else {
						$notificationSettingsMessage = ($notificationSettingsAction === 'enable' ? 'Notifications turned on. ' : '')
							. 'Saved ' . $notificationSettingsSavedCount . ' template settings across '
							. count($eligibleTemplatesByRole) . ' assigned role(s).';
					}
				} catch (Throwable $error) {
					if ($transactionStarted) {
						$c->rollback();
					}
					error_log('Could not save user notification settings: ' . $error->getMessage());
					$notificationSettingsMessage = 'Save failed: ' . $error->getMessage();
				}
			}
		}
	}
}

if ($notificationSettingsAjax) {
	if ((int) uid() !== 1) {
		http_response_code(403);
		$notificationSettingsMessage = 'Only an administrator can save notification settings.';
	} elseif ($notificationSettingsMessage === '') {
		$notificationSettingsMessage = 'Invalid notification settings request.';
	}

	$notificationSettingsSelected = false;
	if ($notificationSettingsTargetUserId > 0) {
		foreach (isset($notificationRolesByUser[$notificationSettingsTargetUserId])
			? $notificationRolesByUser[$notificationSettingsTargetUserId]
			: array() as $role) {
			$roleId = (int) $role['role_id'];
			foreach ($notificationTemplates as $template) {
				if (!empty($notificationSettings[$notificationSettingsTargetUserId][$roleId][(int) $template['id']])) {
					$notificationSettingsSelected = true;
					break 2;
				}
			}
		}
	}

	$response = array(
		'success' => $notificationSettingsSuccess,
		'message' => $notificationSettingsMessage,
		'selected' => $notificationSettingsSuccess ? $notificationSettingsSelected : null,
		'master_enabled' => $notificationSettingsMasterEnabled,
		'saved_count' => $notificationSettingsSavedCount
	);
	while (ob_get_level() > 0) {
		ob_end_clean();
	}
	header('Content-Type: application/json; charset=utf-8');
	header('Cache-Control: no-store');
	if ($notificationSettingsSuccess) {
		http_response_code(200);
	} elseif (http_response_code() < 400) {
		http_response_code(400);
	}
	echo json_encode($response);
	exit;
}

if ((int) uid() === 1 && isset($post->mobile_logout_user)) {
	if (
		!isset($post->mobile_logout_csrf, $_SESSION[$mobileLogoutCsrfKey])
		|| $_SESSION[$mobileLogoutCsrfKey] === ''
		|| !hash_equals($_SESSION[$mobileLogoutCsrfKey], (string) $post->mobile_logout_csrf)
	) {
		$mobileLogoutMessage = 'Mobile logout request rejected. Refresh the page and try again.';
	} else {
		$targetUserId = filter_var(
			$post->mobile_logout_user,
			FILTER_VALIDATE_INT,
			array('options' => array('min_range' => 2))
		);
		if ($targetUserId === false) {
			$mobileLogoutMessage = 'Invalid user selected.';
		} else {
			global $c;
			$exists = $c->prepare('SELECT id FROM sys_user WHERE id = ? AND id > 1 LIMIT 1');
			if (!$exists) {
				error_log('Admin mobile logout user lookup prepare failed: ' . $c->error);
				$mobileLogoutMessage = 'Mobile logout is unavailable.';
			} else {
				$exists->bind_param('i', $targetUserId);
				$found = $exists->execute();
				$userResult = $found ? $exists->get_result() : false;
				$targetExists = $userResult ? $userResult->fetch_assoc() : false;
				$exists->close();

				if (!$found || !$targetExists) {
					$mobileLogoutMessage = 'User not found.';
				} else {
					$revoke = $c->prepare(
						"DELETE FROM sys_token WHERE user_id = ? AND principal_type = 'a'"
					);
					$release = $c->prepare(
						'UPDATE sys_user SET last_login = NULL WHERE id = ?'
					);
					if (!$revoke || !$release) {
						error_log('Admin mobile logout prepare failed: ' . $c->error);
						if ($revoke) {
							$revoke->close();
						}
						if ($release) {
							$release->close();
						}
						$mobileLogoutMessage = 'Mobile logout is unavailable.';
					} else {
						$revoke->bind_param('i', $targetUserId);
						$revoked = $revoke->execute();
						if (!$revoked) {
							error_log('Admin mobile token revocation failed: ' . $revoke->error);
						}
						$revoke->close();

						$release->bind_param('i', $targetUserId);
						$released = $revoked && $release->execute();
						if (!$released) {
							error_log('Admin mobile lock release failed: ' . $release->error);
						}
						$release->close();

						if ($released) {
							$pushCleanup = $c->prepare(
								"DELETE FROM push_client WHERE `type` = 'a' AND id = ?"
							);
							if ($pushCleanup) {
								$pushCleanup->bind_param('i', $targetUserId);
								$pushCleanupSucceeded = $pushCleanup->execute();
								if (!$pushCleanupSucceeded) {
									error_log('Admin mobile push cleanup failed: ' . $pushCleanup->error);
								}
								$pushCleanup->close();
								$released = $pushCleanupSucceeded;
							} else {
								error_log('Admin mobile push cleanup prepare failed: ' . $c->error);
								$released = false;
							}
						}

						$mobileLogoutMessage = $released
							? 'User mobile session logged out.'
							: 'Mobile logout could not be completed.';
					}
				}
			}
		}
	}

	try {
		$_SESSION[$mobileLogoutCsrfKey] = bin2hex(random_bytes(32));
	} catch (Throwable $error) {
		$_SESSION[$mobileLogoutCsrfKey] = '';
	}
	$_SESSION[$mobileLogoutFlashKey] = $mobileLogoutMessage;
	redir('/store/user');
}

if ((int) uid() === 1 && isset($post->totp_reset)) {
	if (!isset($post->totp_reset_csrf, $_SESSION[$totpResetCsrfKey]) || $_SESSION[$totpResetCsrfKey] === '' || !hash_equals($_SESSION[$totpResetCsrfKey], (string) $post->totp_reset_csrf)) {
		$totpResetMessage = 'Authenticator reset request rejected. Refresh the page and try again.';
	} else {
		$userId = filter_var($post->totp_reset, FILTER_VALIDATE_INT, array('options' => array('min_range' => 2)));
		if ($userId === false) {
			$totpResetMessage = 'Invalid user selected.';
		} else {
			global $c;
			$stmt = $c->prepare("UPDATE sys_user SET u_totp_secret = NULL WHERE id = ? AND id > 1 AND totp_enabled = 1");
			if ($stmt) {
				$stmt->bind_param('i', $userId);
				$totpResetMessage = $stmt->execute() && $stmt->affected_rows === 1 ? 'Authenticator enrollment reset.' : 'No enrolled user was reset.';
				$stmt->close();
				if ($totpResetMessage === 'Authenticator enrollment reset.') {
					try {
						$_SESSION[$totpResetCsrfKey] = bin2hex(totp_random_bytes(32));
					} catch (Throwable $error) {
						$_SESSION[$totpResetCsrfKey] = '';
					}
				}
			} else {
				$totpResetMessage = 'Authenticator reset is unavailable.';
			}
		}
	}
}
if ((int) uid() === 1 && !isset($_SESSION[$totpResetCsrfKey])) {
	try {
		$_SESSION[$totpResetCsrfKey] = bin2hex(totp_random_bytes(32));
	} catch (Throwable $error) {
		$_SESSION[$totpResetCsrfKey] = '';
	}
}
if (uid() == 1) {
	if (isset($get->token)) {
		$token = R::findOne("sys_token", "user_id=? AND token=?", [uid(), $get->token]);
		if ($token) {
			R::trash($token);
			$user = R::load("sys_user", ID);
			R::trash($user);
			redir("/store/user");
		}
	}
}
if (uid() == 1 && isset($get->loginas)) {
	$get->loginas = $get->loginas + 0;

	$users = select("u.id AS id, u_username, r.id as role, r_name as role_name, u_fullname, u_pin, r.code", "sys_role r, sys_user_role ur, `sys_user` u", "u.id='{$get->loginas}' AND r.id=ur_role_id AND u.id=ur_user_id AND u_status = 1 AND r_active = 1 ");

	$user = mysqli_fetch_object($users);

	unset($_SESSION[APP . '_totp_verified'], $_SESSION[APP . '_totp_verified_user'], $_SESSION[APP . '_totp_pending'], $_SESSION[APP . '_totp_stepup_pending'], $_SESSION[APP . '_totp_stepup_last_counter']);
	$_SESSION['store_id'] = $user->id;
	$_SESSION['store_role'] = $user->role;
	$_SESSION['store_role_name'] = $user->role_name;
	$_SESSION['store_fullname'] = $user->u_fullname;
	$_SESSION['store_pin'] = $user->u_pin;
	$_SESSION['store_loggedin'] = true;
	$_SESSION['store_username'] = $user->u_username;
	$_SESSION['store_username'] = $user->u_username;
	$_SESSION['store_rolecode'] = $user->code;


	redir("/store");
	/*
$user = select("u.id AS id, r.id as role, r_name as role_name, u_fullname, u_pin", "sys_role r, sys_user_role ur, `sys_user` u", "u_username = '{$username}' AND u_password = '{$password}' AND r.id=ur_role_id AND u.id=ur_user_id AND u_status = 1 AND r_active = 1 ");
	if ($user->num_rows>0){
		//setcookie("show", 1);
		$row = mysqli_fetch_object($user);
		$_SESSION[APP.'_id'] = $row->id;
		$_SESSION[APP.'_role'] = $row->role;
		$_SESSION[APP.'_role_name'] = $row->role_name;
	$_SESSION[APP.'_fullname'] = $row->u_fullname;
	$_SESSION[APP.'_pin'] = $row->u_pin;
	*/
}
$con = "<div align='center'>Name <input type='text' name='name' size=15 /> Last Logged in " . dateSelector("df") . " TO " . dateSelector("tf") . "</div><br />";
//$filter = "AND u_status = 1";
$filter = "";
if (uid() != 1) {
	$filter = "AND u_created_by=" . uid();
}

$users = select(
	"u.*, r.id AS assigned_role_id, r.r_name AS assigned_role_name",
	"sys_user u, sys_user_role ur, sys_role r",
	"u.id>1 and u.id=ur_user_id AND r.id=ur_role_id $filter",
	"GROUP BY u.id, r.id ORDER BY r.sortorder ASC, r.r_name ASC, u.u_fullname ASC, r.id ASC"
);

$usersByRole = array();
$rolesByUser = array();
$i = 1;
while ($user = mysqli_fetch_object($users)) {
	$userId = (int) $user->id;
	$roleId = (int) $user->assigned_role_id;
	$rolesByUser[$userId][$roleId] = (string) $user->assigned_role_name;
	if (!isset($usersByRole[$roleId])) {
		$usersByRole[$roleId] = array(
			'name' => (string) $user->assigned_role_name,
			'users' => array()
		);
	}
	$usersByRole[$roleId]['users'][] = $user;
}

if (hasAccess('user', 'add')) {
	print "<div class='user-add-toolbar'><a class='btn user-add-button' href='"
		. htmlspecialchars(ROOT . '/user/add', ENT_QUOTES, 'UTF-8')
		. "'><i class='fas fa-plus' aria-hidden='true'></i><span>Add User</span></a></div>";
}
print "<style>
	.user-add-toolbar { display: flex; justify-content: flex-end; margin: 0 0 14px; }
	.user-add-button { display: inline-flex; align-items: center; gap: 8px; padding: 9px 17px; border: 0; border-radius: 999px; background: linear-gradient(135deg, #4b83ff, #2863df); color: #fff; font-weight: 600; box-shadow: 0 4px 10px rgba(40, 99, 223, .22); transition: transform .15s ease, box-shadow .15s ease, background .15s ease; }
	.user-add-button:hover, .user-add-button:focus-visible { background: linear-gradient(135deg, #3b72ed, #1f54c3); color: #fff; transform: translateY(-1px); box-shadow: 0 6px 14px rgba(40, 99, 223, .3); }
	.user-add-button:focus-visible { outline: 3px solid rgba(75, 131, 255, .3); outline-offset: 2px; }
	.user-list-wrap { box-sizing: border-box; width: 100%; overflow-x: auto; padding: 12px 16px 16px; }
	.user-list-table { width: 100%; min-width: 900px; table-layout: auto; margin-bottom: 0; }
	.user-list-table th, .user-list-table td { vertical-align: middle; white-space: nowrap; }
	.user-list-table .user-role-group th { padding: 10px 12px; background: #edf2f8; color: #334155; text-align: left; }
	.user-role-toggle { display: flex; align-items: center; width: 100%; gap: 9px; padding: 3px 0; border: 0; background: transparent; color: inherit; font: inherit; text-align: left; cursor: pointer; }
	.user-role-toggle:focus-visible { outline: 2px solid #2563eb; outline-offset: 2px; }
	.user-role-toggle:hover .user-role-title { text-decoration: underline; }
	.user-role-chevron { width: 0; height: 0; flex: 0 0 auto; border-top: 5px solid transparent; border-bottom: 5px solid transparent; border-left: 7px solid currentColor; transition: transform .15s ease; }
	.user-role-toggle[aria-expanded='true'] .user-role-chevron { transform: rotate(90deg); }
	.user-role-rows[hidden] { display: none !important; }
	.user-custom-push-open { padding: 0; border: 0; background: transparent; color: #2563eb; font: inherit; text-align: left; text-decoration: underline; cursor: pointer; }
	.user-custom-push-open:focus-visible { outline: 2px solid #2563eb; outline-offset: 2px; }
	.user-mobile-status-cell { width: 42px; min-width: 42px; padding: 4px !important; text-align: center; }
	.user-mobile-power-form { display: inline-flex; margin: 0; vertical-align: middle; }
	.user-mobile-power-button { display: inline-flex; align-items: center; justify-content: center; width: 20px; height: 20px; padding: 0; border: 0; background: transparent; vertical-align: middle; cursor: pointer; }
	.user-mobile-power-button img { display: block; width: 20px; height: 20px; object-fit: contain; }
	.user-mobile-power-button:focus-visible { outline: 2px solid #2563eb; outline-offset: 2px; }
	.user-mobile-power-button:disabled { cursor: default; opacity: 1; }
	.user-list-table .user-extra-column { display: none !important; }
	.user-list-table.show-extra-columns .user-extra-column { display: table-cell !important; }
	.user-list-table .user-column-toggle-gutter { width: 30px; min-width: 30px; padding: 3px !important; border-left: 0 !important; border-right: 0 !important; text-align: center; }
	.user-column-toggle { display: inline-flex; align-items: center; justify-content: center; width: 28px; height: 30px; padding: 2px; border: 0; border-radius: 4px; background: transparent; color: #46556a; cursor: pointer; }
	.user-column-toggle:hover { background: #e8eef7; color: #1d4ed8; }
	.user-column-toggle:focus-visible { outline: 2px solid #2563eb; outline-offset: 1px; }
	.user-column-toggle svg { width: 26px; height: 26px; fill: none; stroke: currentColor; stroke-width: 2; stroke-linecap: round; stroke-linejoin: round; }
	.user-columns-collapse { display: none; }
	.user-list-table.show-extra-columns .user-columns-expand { display: none; }
	.user-list-table.show-extra-columns .user-columns-collapse { display: inline; }
</style>";

if (!$usersByRole) {
	print "<p class='text-center'>No users found.</p>";
} else {
	print "<div class='user-list-wrap'><table id='user-list-table' class='table table-bordered table-striped user-list-table'>
		<thead><tr><th>Sl.</th><th>Name</th><th class='user-mobile-status-cell'>Mobile</th><th>Username</th><th>PIN</th><th>Password</th><th>Notification</th><th>Roles</th><th>Status</th>
			<th class='user-column-toggle-gutter'><button type='button' class='user-column-toggle' data-user-columns-toggle aria-expanded='false' aria-controls='user-list-table' aria-label='Show login, mobile session, and authenticator columns' title='Show additional columns'>
				<svg viewBox='0 0 32 32' aria-hidden='true' focusable='false'>
					<path d='M14 4v24M18 4v24'/>
					<path class='user-columns-expand' d='M11 16H3m0 0 4-4m-4 4 4 4M21 16h8m0 0-4-4m4 4-4 4'/>
					<path class='user-columns-collapse' d='M3 16h8m0 0-4-4m4 4-4 4M29 16h-8m0 0 4-4m-4 4 4 4'/>
				</svg><span class='sr-only'>Show login, mobile session, and authenticator columns</span>
			</button></th>
			<th class='user-extra-column'>Last Login Time</th><th class='user-extra-column'>Mobile Session</th><th class='user-extra-column'>Authenticator</th><th>Actions</th></tr></thead>";
	$roleIndex = 0;
	foreach ($usersByRole as $roleId => $roleGroup) {
		$roleName = htmlspecialchars((string) $roleGroup['name'], ENT_QUOTES, 'UTF-8');
		$roleRowsId = 'user-role-rows-' . (int) $roleId;
		$roleExpanded = $roleIndex === 0;
		$roleRowsHidden = $roleExpanded ? '' : ' hidden';
		print "<tbody><tr class='user-role-group'><th colspan='11' data-user-role-colspan scope='rowgroup'><button type='button' class='user-role-toggle' data-user-role-toggle aria-expanded='" . ($roleExpanded ? 'true' : 'false') . "' aria-controls='$roleRowsId'><span class='user-role-chevron' aria-hidden='true'></span><span class='user-role-title'>$roleName</span><span class='text-muted'>(" . count($roleGroup['users']) . ")</span></button></th></tr></tbody>";
		print "<tbody id='$roleRowsId' class='user-role-rows'$roleRowsHidden>";
		foreach ($roleGroup['users'] as $user) {
			$userId = (int) $user->id;
			$assignedRoleId = (int) $user->assigned_role_id;
			$notificationModalId = 'notification-modal-' . $userId . '-' . $assignedRoleId;
			$userNotificationRoles = isset($notificationRolesByUser[$userId])
				? $notificationRolesByUser[$userId]
				: array();
			$notificationEnabled = false;
			foreach ($userNotificationRoles as $notificationRole) {
				$notificationRoleId = (int) $notificationRole['role_id'];
				foreach ($notificationTemplates as $template) {
					if (!empty($notificationSettings[$userId][$notificationRoleId][(int) $template['id']])) {
						$notificationEnabled = true;
						break 2;
					}
				}
			}
			$notificationLabel = $notificationEnabled ? 'Yes' : 'No';
			print "<tr>";
			print "<td>$i</td>";
			$userFullName = htmlspecialchars((string) $user->u_fullname, ENT_QUOTES, 'UTF-8');
			if ((int) uid() === 1 && !empty($user->last_login)) {
				print "<td><button type='button' class='user-custom-push-open' data-custom-push-open data-custom-push-user='$userId' data-custom-push-name='$userFullName'>$userFullName</button></td>";
			} else {
				print "<td>$userFullName</td>";
			}
			$mobileSessionActive = !empty($user->last_login);
			$mobilePowerIcon = $mobileSessionActive
				? '/store/assets/power-green.png'
				: '/store/assets/power-red.png';
			$mobilePowerTitle = $mobileSessionActive
				? 'Mobile session active'
				: 'Mobile session logged out';
			print "<td class='user-mobile-status-cell'>";
			if ($mobileSessionActive && (int) uid() === 1) {
				print "<form method='post' class='user-mobile-power-form' onsubmit=\"return confirm('Log this user out of the mobile app?');\">
					<input type='hidden' name='mobile_logout_user' value='" . (int) $user->id . "' />
					<input type='hidden' name='mobile_logout_csrf' value='" . htmlspecialchars($_SESSION[$mobileLogoutCsrfKey], ENT_QUOTES, 'UTF-8') . "' />
					<button type='submit' class='user-mobile-power-button' aria-label='Log out mobile session' title='Log out mobile session'>
						<img src='$mobilePowerIcon' alt='' />
					</button>
				</form>";
			} else {
				print "<button type='button' class='user-mobile-power-button' disabled aria-label='$mobilePowerTitle' title='$mobilePowerTitle'>
					<img src='$mobilePowerIcon' alt='' />
				</button>";
			}
			print "</td>";
			print "<td><a href='?loginas=$user->id'>$user->u_username</a>";
			if (uid() == 1) {
				print "<a href='?loginas=$user->id' class='frht'><i class='glyphicon glyphicon-log-in'></i></a>";
			}
			print "</td>";
			print "<td>$user->u_pin</td>";
			print "<td>$user->pass</td>";
			print "<td class='text-center'>";
			if ((int) uid() === 1) {
				print "<button type='button' class='notification-open' data-notification-open='$notificationModalId' aria-haspopup='dialog' aria-controls='$notificationModalId'>$notificationLabel</button>";
				print "<div id='$notificationModalId' class='notification-modal' hidden>";
				print "<div class='notification-modal-backdrop' data-notification-close></div>";
				print "<section class='notification-dialog' role='dialog' aria-modal='true' aria-labelledby='notification-title-$userId-$assignedRoleId' tabindex='-1'>";
				print "<header class='notification-dialog-header'><div><h2 id='notification-title-$userId-$assignedRoleId'>Notification types</h2><p>" . htmlspecialchars((string) $user->u_fullname, ENT_QUOTES, 'UTF-8') . " - Selected: <span data-notification-selected>" . ($notificationEnabled ? 'Yes' : 'No') . "</span> - Master: <span data-notification-master>" . ((int) $user->order_notification === 1 ? 'On' : 'Off') . "</span></p></div>";
				print "<button type='button' class='notification-close' data-notification-close aria-label='Close notification settings'>&times;</button></header>";
				$messageHidden = $notificationSettingsTargetUserId === $userId && $notificationSettingsMessage !== '' ? '' : ' hidden';
				print "<p class='notification-save-message' role='status'$messageHidden>"
					. htmlspecialchars($notificationSettingsTargetUserId === $userId ? $notificationSettingsMessage : '', ENT_QUOTES, 'UTF-8')
					. "</p>";

				if (!$notificationSchemaReady) {
					print "<p class='notification-empty'>Notification tables are unavailable. Apply the supplied SQL before saving selections.</p>";
				} elseif (!$notificationTemplates) {
					print "<p class='notification-empty'>No rows were found in notification_template.</p>";
				} elseif (!$userNotificationRoles) {
					print "<p class='notification-empty'>This user has no assigned role for saving notification settings.</p>";
				} else {
					print "<form method='post' class='notification-settings-form'>";
					print "<input type='hidden' name='notification_settings_user' value='$userId'>";
					print "<input type='hidden' name='notification_settings_csrf' value='" . htmlspecialchars($notificationSettingsCsrf, ENT_QUOTES, 'UTF-8') . "'>";
					print "<input type='hidden' name='notification_scroll_y' value='$notificationSettingsRestoreScroll'>";
					print "<input type='hidden' name='notification_settings_ajax' value='0'>";
					print "<input type='hidden' name='notification_action' value='" . ((int) $user->order_notification === 1 ? 'save' : 'enable') . "'>";
					print "<table class='notification-template-list'><tbody>";
					foreach ($notificationTemplates as $template) {
						$templateId = (int) $template['id'];
						$checked = '';
						foreach ($userNotificationRoles as $notificationRole) {
							if (!empty($notificationSettings[$userId][(int) $notificationRole['role_id']][$templateId])) {
								$checked = ' checked';
								break;
							}
						}
						$radioName = "notification_templates[$templateId]";
						$radioId = "notification-radio-$userId-$assignedRoleId-$templateId";
						$templateRoleLabel = trim((string) $template['role']);
						if (ctype_digit($templateRoleLabel) && isset($notificationRoleNamesById[(int) $templateRoleLabel])) {
							$templateRoleLabel = $notificationRoleNamesById[(int) $templateRoleLabel];
						}
						print "<tr>";
						print "<td class='notification-template-name'><strong>" . htmlspecialchars($template['name'], ENT_QUOTES, 'UTF-8') . "</strong></td>";
						print "<td class='notification-template-choice'><label for='$radioId'><input id='$radioId' type='radio' class='notification-template-radio' name='$radioName' value='1'$checked><span class='sr-only'>Enable " . htmlspecialchars($template['name'], ENT_QUOTES, 'UTF-8') . "</span></label></td>";
						print "<td class='notification-template-role'>" . htmlspecialchars($templateRoleLabel, ENT_QUOTES, 'UTF-8') . "</td>";
						print "</tr>";
					}
					print "</tbody></table>";
					print "<footer class='notification-dialog-actions'>";
					if ((int) $user->order_notification === 1) {
						print "<button type='submit' name='notification_action' value='save' data-notification-action='save' class='notification-save'>Save changes</button>";
						print "<button type='submit' name='notification_action' value='disable' data-notification-action='disable' class='notification-disable'>Turn off</button>";
					} else {
						print "<button type='submit' name='notification_action' value='enable' data-notification-action='enable' class='notification-save'>Turn on and save</button>";
					}
					print "</footer></form>";
				}

				if ((!$notificationSchemaReady || !$notificationTemplates || !$userNotificationRoles) && (int) $user->order_notification === 1) {
					print "<form method='post' class='notification-settings-form notification-disable-form'>";
					print "<input type='hidden' name='notification_settings_user' value='$userId'>";
					print "<input type='hidden' name='notification_settings_csrf' value='" . htmlspecialchars($notificationSettingsCsrf, ENT_QUOTES, 'UTF-8') . "'>";
					print "<input type='hidden' name='notification_scroll_y' value='$notificationSettingsRestoreScroll'>";
					print "<input type='hidden' name='notification_settings_ajax' value='0'>";
					print "<input type='hidden' name='notification_action' value='disable'>";
					print "<button type='submit' name='notification_action' value='disable' data-notification-action='disable' class='notification-disable'>Turn off</button></form>";
				}
				print "</section></div>";
			} else {
				print htmlspecialchars($notificationLabel, ENT_QUOTES, 'UTF-8');
			}
			print "</td>";
			print "<td>" . implode(', ', array_values($rolesByUser[$userId])) . "</td>";
			print "<td>" . ($user->u_status ? "Active" : "Inactive") . "</td>";
			print "<td class='user-column-toggle-gutter' aria-hidden='true'></td>";
			print "<td class='user-extra-column'>$user->u_last_login_time</td>";
			print "<td class='user-extra-column'>";
			if (!empty($user->last_login)) {
				print htmlspecialchars((string) $user->last_login, ENT_QUOTES, 'UTF-8');
			} else {
				print "Not logged in";
			}
			print "</td>";
			print "<td class='user-extra-column'>";
			print ((int) $user->totp_enabled === 1 ? (!empty($user->u_totp_secret) ? 'Required - enrolled' : 'Required - enrollment needed') : 'Disabled');
			if ((int) uid() === 1 && (int) $user->totp_enabled === 1 && !empty($user->u_totp_secret)) {
				print "<form method='post' onsubmit=\"return confirm('Reset this user\\'s authenticator? They must enroll again at next sign-in.');\">
					<input type='hidden' name='totp_reset' value='" . (int) $user->id . "' />
					<input type='hidden' name='totp_reset_csrf' value='" . htmlspecialchars($_SESSION[$totpResetCsrfKey], ENT_QUOTES, 'UTF-8') . "' />
					<button type='submit' class='btn btn-warning btn-sm'>Reset</button>
				</form>";
			}
			print "</td>";
			print "<td>" . options2('user', $user->id, array(($user->u_status ? 'deactivate' : 'activate'), 'edit', 'remove', 'reset_password')) . "</td>";
			print "</tr>";
			$i++;
		}
		print "</tbody>";
		$roleIndex++;
	}
	print "</table></div>";
	print "<script>
		(function () {
			var table = document.getElementById('user-list-table');
			if (!table) return;
			var columnToggle = table.querySelector('[data-user-columns-toggle]');
			if (columnToggle) {
				columnToggle.addEventListener('click', function () {
					var expanded = table.classList.toggle('show-extra-columns');
					var label = expanded
						? 'Hide login, mobile session, and authenticator columns'
						: 'Show login, mobile session, and authenticator columns';
					columnToggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
					columnToggle.setAttribute('aria-label', label);
					columnToggle.setAttribute('title', expanded ? 'Hide additional columns' : 'Show additional columns');
					table.querySelectorAll('[data-user-role-colspan]').forEach(function (cell) {
						cell.colSpan = expanded ? 14 : 11;
					});
					var screenReaderLabel = columnToggle.querySelector('.sr-only');
					if (screenReaderLabel) screenReaderLabel.textContent = label;
				});
			}
			table.querySelectorAll('[data-user-role-toggle]').forEach(function (button) {
				button.addEventListener('click', function () {
					var rows = document.getElementById(button.getAttribute('aria-controls'));
					if (!rows) return;
					var expanded = button.getAttribute('aria-expanded') !== 'true';
					button.setAttribute('aria-expanded', expanded ? 'true' : 'false');
					rows.hidden = !expanded;
				});
			});
		})();
	</script>";
}
print "<br /><br />";
if ((int) uid() === 1) {
	$customPushCsrf = isset($_SESSION[$customPushCsrfKey]) ? (string) $_SESSION[$customPushCsrfKey] : '';
	print "<div id='custom-push-modal' class='notification-modal' hidden>";
	print "<div class='notification-modal-backdrop' data-notification-close></div>";
	print "<section class='notification-dialog' role='dialog' aria-modal='true' aria-labelledby='custom-push-title' tabindex='-1'>";
	print "<header class='notification-dialog-header'><div><h2 id='custom-push-title'>Send custom push</h2><p>To <span data-custom-push-recipient></span></p></div>";
	print "<button type='button' class='notification-close' data-notification-close aria-label='Close custom push form'>&times;</button></header>";
	print "<form method='post' class='custom-push-form'>";
	print "<input type='hidden' name='custom_push_send' value='1'>";
	print "<input type='hidden' name='custom_push_csrf' value='" . htmlspecialchars($customPushCsrf, ENT_QUOTES, 'UTF-8') . "'>";
	print "<input type='hidden' name='custom_push_user' value=''>";
	print "<label for='custom-push-title-input'>Title</label>";
	print "<input id='custom-push-title-input' class='form-control' type='text' name='custom_push_title' value='Custom Notification' maxlength='120' required>";
	print "<label for='custom-push-message-input'>Message</label>";
	print "<textarea id='custom-push-message-input' class='form-control' name='custom_push_message' rows='4' maxlength='2000' required></textarea>";
	print "<div class='custom-push-actions'><button type='button' class='notification-disable' data-notification-close>Cancel</button><button type='submit' class='notification-save'>Send push</button></div>";
	print "</form></section></div>";
}
if ($totpResetMessage !== '') {
	print "<p class='text-center'>" . htmlspecialchars($totpResetMessage, ENT_QUOTES, 'UTF-8') . "</p>";
}
if ($mobileLogoutMessage !== '') {
	print "<p class='text-center'>" . htmlspecialchars($mobileLogoutMessage, ENT_QUOTES, 'UTF-8') . "</p>";
}
if ($customPushMessage !== '') {
	print "<p class='text-center alert alert-info'>" . htmlspecialchars($customPushMessage, ENT_QUOTES, 'UTF-8') . "</p>";
}
?>

<div class="center">
	<a class='btn btn-success' href="user/role">Roles</a>
	<a class='btn btn-primary' href="user/permission">Permission</a>
</div>

<style>
	.w30 {
		width: 30px;
	}
	.notification-open {
		padding: 4px 8px;
		border: 0;
		background: transparent;
		color: #2563eb;
		text-decoration: underline;
	}
	.custom-push-form label { display: block; margin: 0 0 6px; color: #334155; font-weight: 600; }
	.custom-push-form .form-control { margin: 0 0 14px; }
	.custom-push-actions { display: flex; justify-content: flex-end; gap: 8px; margin-top: 4px; }
	.custom-push-actions button { padding: 9px 14px; border: 0; border-radius: 6px; cursor: pointer; }
	.notification-modal[hidden] {
		display: none !important;
	}
	.notification-modal {
		position: fixed;
		inset: 0;
		z-index: 30000;
		display: flex;
		align-items: center;
		justify-content: center;
		padding: 16px;
	}
	.notification-modal-backdrop {
		position: absolute;
		inset: 0;
		background: rgba(15, 23, 42, .48);
	}
	.notification-dialog {
		position: relative;
		z-index: 1;
		width: min(560px, 100%);
		max-height: calc(100vh - 32px);
		overflow-y: auto;
		padding: 22px;
		border: 1px solid #d8dee8;
		border-radius: 14px;
		background: #fff;
		box-shadow: 0 16px 48px rgba(15, 23, 42, .24);
		color: #243041;
	}
	.notification-dialog-header {
		display: flex;
		align-items: flex-start;
		justify-content: space-between;
		gap: 16px;
		margin-bottom: 16px;
	}
	.notification-dialog-header h2 {
		margin: 0 0 5px;
		font-size: 22px;
	}
	.notification-dialog-header p,
	.notification-empty {
		margin: 0;
		color: #64748b;
		font-size: 14px;
	}
	.notification-close {
		padding: 0 4px;
		border: 0;
		background: transparent;
		color: #64748b;
		font-size: 28px;
		line-height: 1;
	}
	.notification-save-message {
		margin: 0 0 14px;
		padding: 9px 12px;
		border-radius: 6px;
		background: #eff6ff;
		color: #1d4ed8;
	}
	.notification-save-message.is-error {
		background: #fef2f2;
		color: #b91c1c;
	}
	.notification-template-list {
		width: 100%;
		border-collapse: collapse;
		table-layout: fixed;
	}
	.notification-template-list td {
		padding: 9px 10px;
		border: 1px solid #334155;
		vertical-align: middle;
	}
	.notification-template-name {
		width: 48%;
		font-size: 16px;
		text-align: left;
	}
	.notification-template-choice {
		width: 10%;
		text-align: center;
	}
	.notification-template-choice label {
		display: inline-flex;
		align-items: center;
		justify-content: center;
		margin: 0;
		cursor: pointer;
	}
	.notification-template-radio {
		width: 19px;
		height: 19px;
		margin: 0;
		accent-color: #2563eb;
		cursor: pointer;
	}
	.notification-template-role {
		width: 42%;
		color: #8a8f98;
		text-align: center;
	}
	.notification-dialog-actions {
		display: flex;
		flex-wrap: wrap;
		justify-content: flex-end;
		gap: 8px;
		margin-top: 18px;
	}
	.notification-save,
	.notification-disable {
		padding: 9px 13px;
		border: 0;
		border-radius: 6px;
		font-weight: 600;
	}
	.notification-save {
		background: #2563eb;
		color: #fff;
	}
	.notification-disable {
		background: #e2e8f0;
		color: #334155;
	}
	.notification-disable-form {
		margin-top: 14px;
		text-align: right;
	}
	@media (max-width: 600px) {
		.notification-dialog {
			width: 100%;
			padding: 18px;
		}
		.notification-dialog-actions > button {
			flex: 1 1 auto;
		}
	}
</style>
<script type="text/javascript">
	$(".fa-trash").parent().addClass('protected-link');

	(function () {
		var activeModal = null;
		var activeTrigger = null;
		var savedScrollY = 0;
		var previousBodyStyles = null;

		function openModal(modal, trigger) {
			if (!modal || activeModal) {
				return;
			}

			savedScrollY = window.pageYOffset || document.documentElement.scrollTop || 0;
			activeTrigger = trigger || null;
			previousBodyStyles = {
				position: document.body.style.position,
				top: document.body.style.top,
				left: document.body.style.left,
				right: document.body.style.right,
				width: document.body.style.width,
				overflow: document.body.style.overflow
			};
			modal.hidden = false;
			activeModal = modal;
			document.body.style.position = 'fixed';
			document.body.style.top = '-' + savedScrollY + 'px';
			document.body.style.left = '0';
			document.body.style.right = '0';
			document.body.style.width = '100%';
			document.body.style.overflow = 'hidden';

			var dialog = modal.querySelector('.notification-dialog');
			if (dialog) {
				try {
					dialog.focus({ preventScroll: true });
				} catch (error) {
					dialog.focus();
				}
			}
		}

		function closeModal() {
			if (!activeModal) {
				return;
			}

			activeModal.hidden = true;
			activeModal = null;
			if (previousBodyStyles) {
				Object.keys(previousBodyStyles).forEach(function (property) {
					document.body.style[property] = previousBodyStyles[property];
				});
			}
			window.scrollTo(0, savedScrollY);
			if (activeTrigger && activeTrigger.isConnected) {
				try {
					activeTrigger.focus({ preventScroll: true });
				} catch (error) {
					activeTrigger.focus();
				}
			}
			activeTrigger = null;
		}

		function radioForTarget(target) {
			if (!target || !target.closest) {
				return null;
			}
			var radio = target.closest('input.notification-template-radio');
			if (radio) {
				return radio;
			}
			var label = target.closest('.notification-template-choice label');
			return label ? label.querySelector('input.notification-template-radio') : null;
		}

		function rememberRadioState(event) {
			var radio = radioForTarget(event.target);
			if (radio) {
				radio.dataset.wasChecked = radio.checked ? '1' : '0';
			}
		}

		document.addEventListener('pointerdown', rememberRadioState);
		document.addEventListener('mousedown', rememberRadioState);
		document.addEventListener('touchstart', rememberRadioState);

		document.addEventListener('keydown', function (event) {
			if (event.key === ' ' || event.key === 'Enter') {
				var radio = radioForTarget(document.activeElement);
				if (radio) {
					radio.dataset.wasChecked = radio.checked ? '1' : '0';
				}
			}
		});

		document.addEventListener('click', function (event) {
			var radio = radioForTarget(event.target);
			if (radio && activeModal && activeModal.contains(radio)) {
				event.preventDefault();
				var shouldSelect = radio.dataset.wasChecked !== '1';
				window.setTimeout(function () {
					radio.checked = shouldSelect;
					radio.dataset.wasChecked = shouldSelect ? '1' : '0';
				}, 0);
				return;
			}

			var actionButton = event.target.closest('.notification-settings-form [data-notification-action]');
			if (actionButton) {
				var actionForm = actionButton.closest('form');
				var actionInput = actionForm ? actionForm.querySelector('[name="notification_action"]') : null;
				if (actionInput) {
					actionInput.value = actionButton.dataset.notificationAction;
				}
			}

			var customPushOpenButton = event.target.closest('[data-custom-push-open]');
			if (customPushOpenButton) {
				var customPushModal = document.getElementById('custom-push-modal');
				if (!customPushModal) return;
				customPushModal.querySelector('[name="custom_push_user"]').value = customPushOpenButton.dataset.customPushUser || '';
				customPushModal.querySelector('[data-custom-push-recipient]').textContent = customPushOpenButton.dataset.customPushName || '';
				customPushModal.querySelector('[name="custom_push_title"]').value = 'Custom Notification';
				customPushModal.querySelector('[name="custom_push_message"]').value = '';
				openModal(
					customPushModal,
					customPushOpenButton
				);
				return;
			}

			var openButton = event.target.closest('[data-notification-open]');
			if (openButton) {
				openModal(
					document.getElementById(openButton.getAttribute('data-notification-open')),
					openButton
				);
				return;
			}

			if (activeModal && event.target.closest('[data-notification-close]')) {
				closeModal();
			}
		});

		document.addEventListener('keydown', function (event) {
			if (event.key === 'Escape') {
				closeModal();
			}
		});

		document.querySelectorAll('.notification-settings-form').forEach(function (form) {
			form.addEventListener('submit', function (event) {
				event.preventDefault();
				if (form.dataset.saving === '1') {
					return;
				}
				form.dataset.saving = '1';

				var scrollInput = form.querySelector('[name="notification_scroll_y"]');
				if (scrollInput) {
					scrollInput.value = String(savedScrollY || window.pageYOffset || document.documentElement.scrollTop || 0);
				}
				var ajaxInput = form.querySelector('[name="notification_settings_ajax"]');
				var actionInput = form.querySelector('[name="notification_action"]');
				if (event.submitter && event.submitter.dataset.notificationAction && actionInput) {
					actionInput.value = event.submitter.dataset.notificationAction;
				}
				if (ajaxInput) {
					ajaxInput.value = '1';
				}

				var modal = form.closest('.notification-modal');
				var message = modal ? modal.querySelector('.notification-save-message') : null;
				var submitButtons = Array.prototype.slice.call(form.querySelectorAll('button[type="submit"]'));
				submitButtons.forEach(function (button) {
					button.disabled = true;
				});
				if (message) {
					message.hidden = false;
					message.classList.remove('is-error');
					message.textContent = 'Saving notification settings...';
				}

				var formData = new FormData(form);
				formData.set('notification_settings_ajax', '1');
				if (actionInput) {
					formData.set('notification_action', actionInput.value);
				}

				function applySavedState(payload) {
					if (!modal) {
						return;
					}
					if (typeof payload.selected === 'boolean') {
						var selectedText = payload.selected ? 'Yes' : 'No';
						var selectedLabel = modal.querySelector('[data-notification-selected]');
						var triggers = document.querySelectorAll('[data-notification-open="' + modal.id + '"]');
						if (selectedLabel) {
							selectedLabel.textContent = selectedText;
						}
						triggers.forEach(function (trigger) {
							trigger.textContent = selectedText;
						});
					}
					if (typeof payload.master_enabled === 'boolean') {
						var masterLabel = modal.querySelector('[data-notification-master]');
						var saveButton = form.querySelector('.notification-save');
						var disableButton = form.querySelector('.notification-disable');
						var actions = form.querySelector('.notification-dialog-actions');
						if (masterLabel) {
							masterLabel.textContent = payload.master_enabled ? 'On' : 'Off';
						}
						if (saveButton) {
							saveButton.value = payload.master_enabled ? 'save' : 'enable';
							saveButton.dataset.notificationAction = saveButton.value;
							saveButton.textContent = payload.master_enabled ? 'Save changes' : 'Turn on and save';
						}
						if (payload.master_enabled && !disableButton && actions) {
							disableButton = document.createElement('button');
							disableButton.type = 'submit';
							disableButton.name = 'notification_action';
							disableButton.value = 'disable';
							disableButton.dataset.notificationAction = 'disable';
							disableButton.className = 'notification-disable';
							disableButton.textContent = 'Turn off';
							actions.appendChild(disableButton);
						} else if (!payload.master_enabled && disableButton) {
							disableButton.remove();
						}
					}
				}

				fetch(window.location.href, {
					method: 'POST',
					credentials: 'same-origin',
					headers: {
						'Accept': 'application/json',
						'X-Requested-With': 'XMLHttpRequest'
					},
					body: formData
				}).then(function (response) {
					return response.json().then(function (payload) {
						return { response: response, payload: payload };
					});
				}).then(function (result) {
					if (!result.response.ok || !result.payload.success) {
						throw new Error(result.payload.message || 'Could not save notification settings.');
					}
					applySavedState(result.payload);
					if (message) {
						message.textContent = result.payload.message;
					}
					window.setTimeout(closeModal, 400);
				}).catch(function (error) {
					if (message) {
						message.hidden = false;
						message.classList.add('is-error');
						message.textContent = error.message || 'Could not save notification settings.';
					}
				}).finally(function () {
					form.dataset.saving = '0';
					if (ajaxInput) {
						ajaxInput.value = '0';
					}
					submitButtons.forEach(function (button) {
						if (button.isConnected) {
							button.disabled = false;
						}
					});
				});
			});
		});

		var reopenUserId = <?php echo (int) $notificationSettingsTargetUserId; ?>;
		var restoreScrollY = <?php echo (int) $notificationSettingsRestoreScroll; ?>;
		if (reopenUserId > 0) {
			window.scrollTo(0, restoreScrollY);
			window.requestAnimationFrame(function () {
				openModal(document.getElementById('notification-modal-' + reopenUserId), null);
			});
		}
	})();
</script>