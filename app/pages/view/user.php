<?php
$totpResetMessage = '';
$totpResetCsrfKey = APP . '_totp_reset_csrf';
$mobileLogoutMessage = '';
$mobileLogoutCsrfKey = APP . '_mobile_logout_csrf';
$mobileLogoutFlashKey = APP . '_mobile_logout_flash';

if (isset($_SESSION[$mobileLogoutFlashKey])) {
	$mobileLogoutMessage = (string) $_SESSION[$mobileLogoutFlashKey];
	unset($_SESSION[$mobileLogoutFlashKey]);
}

if ((int) uid() === 1 && !isset($_SESSION[$mobileLogoutCsrfKey])) {
	try {
		$_SESSION[$mobileLogoutCsrfKey] = bin2hex(random_bytes(32));
	} catch (Throwable $error) {
		$_SESSION[$mobileLogoutCsrfKey] = '';
	}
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
	if (isset($get->notify) && isset($get->uid)) {
		update("sys_user", "order_notification='$get->notify'", "id=" . ($get->uid + 0));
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

$users = select("u.*, GROUP_CONCAT(r_name SEPARATOR ', ') AS roles", "sys_user u, sys_user_role ur, sys_role r", "u.id>1 and u.id=ur_user_id AND r.id=ur_role_id $filter", "GROUP BY u.id");

print "<table class='table table-bordered table-striped' width='100%'>";
//<th>Owner</th><th>Logged In?</th><th>Email</th>
print "<thead>
	<th>Sl.</th><th>Name</th><th style='width: 50px;'>Entry</th><th>Username</th><th>PIN</th><th>Password</th><th>Notification</th><th>Roles</th><th>User Since</th><th>Status</th><th>Last IP</th><th>Last Login Time</th><th>Mobile Session</th><th>Authenticator</th><th>" . options2('user', '', array('add')) . "</th>
	</thead>";
print "<tbody>";
$i = 1;
$owners[uid()] = username();
while ($user = mysqli_fetch_object($users)) {
	$avatar = "";
	if (file_exists("uploads/user/avatar/$user->u_avatar") && nn($user->u_avatar)) {
		$avatar = "<img src='" . BASEURL . APP . "/uploads/user/avatar/$user->u_avatar' class='w30'>";
	} else {
		$avatar = "";
	}
	$owners[$user->id] = $user->u_fullname;
	print "<tr>";
	print "<td>$i</td>";
	// print "<td><a href='profile/$user->id'>$user->u_fullname</a></td>";
	//print "<td><a href='?loginas=$user->id'>$user->u_fullname</a></td>";
	print "<td>$user->u_fullname</td>";
	print "<td>$avatar</td>";
	print "<td><a href='?loginas=$user->id'>$user->u_username</a></td>";
	if (uid() == 1) {
		print "<a href='?loginas=$user->id' class='frht'><i class='glyphicon glyphicon-log-in'></i></a>";
	}
	print "</td>";
	print "<td>$user->u_pin</td>";
	print "<td>$user->pass</td>";
	print "<td class='text-center'><a href='?notify=" . ($user->order_notification ? '0' : '1') . "&uid=$user->id'>" . ($user->order_notification ? 'Yes' : 'No') . "</a></td>";

	// print "<td>$avatar</td>";
	print "<td>$user->roles</td>";
	print "<td>$user->u_date_created</td>";
	print "<td>" . ($user->u_status ? "Active" : "Inactive") . "</td>";
	// print "<td>{$owners[$user->u_created_by]}</td>";
	print "<td>$user->u_last_ip</td>";
	// print "<td>$user->u_loggedin</td>";
	print "<td>$user->u_last_login_time</td>";
	print "<td>";
	if (!empty($user->last_login)) {
		print htmlspecialchars((string) $user->last_login, ENT_QUOTES, 'UTF-8');
		if ((int) uid() === 1) {
			print "<form method='post' onsubmit=\"return confirm('Log this user out of the mobile app?');\">
				<input type='hidden' name='mobile_logout_user' value='" . (int) $user->id . "' />
				<input type='hidden' name='mobile_logout_csrf' value='" . htmlspecialchars($_SESSION[$mobileLogoutCsrfKey], ENT_QUOTES, 'UTF-8') . "' />
				<button type='submit' class='btn btn-warning btn-sm'>Log out mobile</button>
			</form>";
		}
	} else {
		print "Not logged in";
	}
	print "</td>";
	print "<td>" . ((int) $user->totp_enabled === 1 ? (!empty($user->u_totp_secret) ? 'Required - enrolled' : 'Required - enrollment needed') : 'Disabled');
	if ((int) uid() === 1 && (int) $user->totp_enabled === 1 && !empty($user->u_totp_secret)) {
		print "<form method='post' onsubmit=\"return confirm('Reset this user\\'s authenticator? They must enroll again at next sign-in.');\">
			<input type='hidden' name='totp_reset' value='" . (int) $user->id . "' />
			<input type='hidden' name='totp_reset_csrf' value='" . htmlspecialchars($_SESSION[$totpResetCsrfKey], ENT_QUOTES, 'UTF-8') . "' />
			<button type='submit' class='btn btn-warning btn-sm'>Reset</button>
		</form>";
	}
	print "</td>";
	// print "<td>$user->u_email</td>";
	print "<td>" . options2('user', $user->id, array(($user->u_status ? 'deactivate' : 'activate'), 'edit', 'remove', 'reset_password')) . "</td>";
	print "</tr>";
	$i++;
}
print "</tbody>";
print "<tfoot><tr><th colspan='15'>" . options2('', '', array('add')) . "</th></tr></tfoot>";
print "</table><br /><br />";
if ($totpResetMessage !== '') {
	print "<p class='text-center'>" . htmlspecialchars($totpResetMessage, ENT_QUOTES, 'UTF-8') . "</p>";
}
if ($mobileLogoutMessage !== '') {
	print "<p class='text-center'>" . htmlspecialchars($mobileLogoutMessage, ENT_QUOTES, 'UTF-8') . "</p>";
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
</style>
<script type="text/javascript">
	$(".fa-trash").parent().addClass('protected-link');
</script>