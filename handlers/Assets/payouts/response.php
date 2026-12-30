<?php
/**
 * Returns a list of users eligible for payouts, with their available
 * payout methods and credit balances. Used by the admin payout dashboard.
 *
 * @module Assets
 * @class HTTP Assets payouts
 * @method response
 * @param {array} [$params]
 *   @param {Number} [$params.offset=0] Pagination offset
 *   @param {Number} [$params.limit=50] Max users to return
 * @return {array} The "users" slot: array of { userId, displayName, balance, methods }
 */
function Assets_payouts_response($params = array())
{
	$loggedInUser = Users::loggedInUser(true);
	$req = array_merge($_REQUEST, $params);

	// Only admins can list payout-eligible users
	$adminLabel = Q_Config::get('Assets', 'credits', 'payout', 'adminLabel', 'Users/admins');
	$roles = Users::roles(null, array($adminLabel), array(), $loggedInUser->id);
	if (empty($roles)) {
		throw new Users_Exception_NotAuthorized();
	}

	$offset = max(0, (int)Q::ifset($req, 'offset', 0));
	$limit = min(100, max(1, (int)Q::ifset($req, 'limit', 50)));

	// Find all users with the payout role
	$payoutRole = Q_Config::get('Assets', 'credits', 'payout', 'role', 'Users/payout');
	$labelRows = Users_Label::select()
		->where(array('label' => $payoutRole))
		->limit($limit, $offset)
		->fetchDbRows();

	$result = array();
	foreach ($labelRows as $row) {
		$userId = $row->userId;
		$user = Users_User::fetch($userId, false);
		if (!$user) continue;

		$balance = Assets_Credits::amount(null, $userId);

		// Resolve payout methods
		$methods = array();

		// Web3
		$web3Xid = $user->getXid('web3_all');
		if ($web3Xid && Users_Web3::isValidAddress($web3Xid)) {
			$methods['web3'] = array('address' => $web3Xid);
		}

		// Stripe Connect
		$connected = new Assets_Connected();
		$connected->userId = $userId;
		$connected->payments = 'stripe';
		if ($connected->retrieve()) {
			$methods['stripe'] = array('connectAccountId' => $connected->accountId);
		}

		$result[] = array(
			'userId' => $userId,
			'displayName' => $user->displayName(),
			'balance' => $balance,
			'methods' => $methods
		);
	}

	Q_Response::setSlot('users', $result);
}
