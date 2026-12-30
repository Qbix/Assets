<?php
/**
 * Returns the available payout methods for a user.
 *
 * Checks both Stripe Connect (via Assets_Connected) and web3 wallet
 * (via Users_User::getXid('web3_all')). Used by the withdraw tool
 * and the admin payout dashboard to determine which rails are available
 * for a given user.
 *
 * @module Assets
 * @class HTTP Assets payoutMethods
 * @method response
 * @param {array} [$params]
 *   @param {string} [$params.userId] User to check (defaults to logged-in user)
 * @return {array} The "methods" slot: { web3: {address}, stripe: {connectAccountId}, ... }
 */
function Assets_payoutMethods_response($params = array())
{
	$loggedInUser = Users::loggedInUser(true);
	$req = array_merge($_REQUEST, $params);
	$userId = Q::ifset($req, 'userId', $loggedInUser->id);

	// Only allow admins to check other users' payout methods
	if ($userId !== $loggedInUser->id) {
		$adminLabel = Q_Config::get('Assets', 'credits', 'payout', 'adminLabel', 'Users/admins');
		$roles = Users::roles(null, array($adminLabel), array(), $loggedInUser->id);
		if (empty($roles)) {
			throw new Users_Exception_NotAuthorized();
		}
	}

	$user = Users_User::fetch($userId, true);
	$methods = array();

	// --- Web3 wallet ---
	$web3Xid = $user->getXid('web3_all');
	if ($web3Xid && Users_Web3::isValidAddress($web3Xid)) {
		$chainId = Q_Config::get('Assets', 'credits', 'payout', 'web3', 'chainId', null);
		$tokenAddr = Q_Config::get('Assets', 'credits', 'payout', 'web3', 'token', null);
		$methods['web3'] = array(
			'address' => $web3Xid,
			'chainId' => $chainId,
			'token' => $tokenAddr
		);
	}

	// --- Stripe Connect ---
	// Look up via Assets_Connected table: the user's Stripe Connect account
	// is stored when they complete onboarding via Assets/connected handler.
	$connected = new Assets_Connected();
	$connected->userId = $userId;
	$connected->payments = 'stripe';
	if ($connected->retrieve()) {
		$connectAccountId = $connected->accountId;
		if ($connectAccountId) {
			$methods['stripe'] = array(
				'connectAccountId' => $connectAccountId
			);
		}
	}

	Q_Response::setSlot('methods', $methods);
}
