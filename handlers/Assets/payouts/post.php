<?php
/**
 * Admin-triggered payout for a specific user. Delegates to the same
 * creditsWithdraw logic but allows admins to specify the target user
 * and override the rail.
 *
 * @module Assets
 * @class HTTP Assets payouts
 * @method POST
 * @param {String} $params.userId Target user to pay out
 * @param {Number} $params.credits Credits to withdraw
 * @param {String} [$params.method] 'web3' or 'stripe' (auto-detected if omitted)
 */
function Assets_payouts_post($params = array())
{
	$loggedInUser = Users::loggedInUser(true);
	$req = array_merge($_REQUEST, $params);

	// Only admins can trigger payouts for other users
	$adminLabel = Q_Config::get('Assets', 'credits', 'payout', 'adminLabel', 'Users/admins');
	$roles = Users::roles(null, array($adminLabel), array(), $loggedInUser->id);
	if (empty($roles)) {
		throw new Users_Exception_NotAuthorized();
	}

	Q_Valid::requireFields(array('userId', 'credits'), $req, true);

	// Delegate to creditsWithdraw, impersonating the target user
	$userId = $req['userId'];
	$user = Users_User::fetch($userId, true);

	// Verify target user has payout role
	$payoutRole = Q_Config::get('Assets', 'credits', 'payout', 'role', 'Users/payout');
	$userRoles = Users::roles(null, array($payoutRole), array(), $userId);
	if (empty($userRoles)) {
		throw new Q_Exception(array(
			'message' => "User $userId does not have the payout role ($payoutRole)"
		));
	}

	// Call creditsWithdraw handler with the target user's context.
	// We temporarily set the logged-in user so the handler uses the
	// target user's balances and payout methods.
	$previousUser = Users::loggedInUser(false, false);
	Users::setLoggedInUser($user, array('keepSessionId' => true));

	try {
		Assets_creditsWithdraw_post($req);
	} finally {
		// Restore admin as logged-in user
		if ($previousUser) {
			Users::setLoggedInUser($previousUser, array('keepSessionId' => true));
		}
	}
}
