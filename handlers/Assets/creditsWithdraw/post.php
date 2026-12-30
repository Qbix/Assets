<?php
/**
 * Withdraw credits to Stripe Connect or web3 wallet.
 *
 * The user must hold the payout role (configurable, e.g. 'Users/payout'
 * for KYC-approved users). The handler reads their credits balance,
 * converts at the configured rate, checks the payer account balance
 * (Stripe or on-chain), and sends the payout.
 *
 * The payer address for web3 is the same one users send to when buying
 * credits — Assets/web3/spender/address. Its private key is at
 * Assets/web3/spender/privateKey in local/app.json.
 *
 * Named "creditsWithdraw" (one segment), not "credits/withdraw" (two),
 * deliberately: Q_ActionController::execute() splits the URL path and
 * keeps only the first two segments — anything beyond that is silently
 * discarded, routing to a different action. This handler avoids that
 * by never having more than one segment after the module.
 *
 * @module Assets
 * @class HTTP Assets creditsWithdraw
 * @method POST
 * @param {Number} $params.credits Number of credits to withdraw
 * @param {String} [$params.method] Preferred rail: 'web3' or 'stripe'
 */
function Assets_creditsWithdraw_post($params = array())
{
	$user = Users::loggedInUser(true);
	$req = array_merge($_REQUEST, $params);

	// Check the payout role
	$payoutRole = Q_Config::get('Assets', 'credits', 'payout', 'role', 'Users/payout');
	$roles = Users::roles(null, array($payoutRole), array(), $user->id);
	if (empty($roles)) {
		throw new Users_Exception_NotAuthorized();
	}

	Q_Valid::requireFields(array('credits'), $req, true);
	$credits = (int)$req['credits'];
	if ($credits <= 0) {
		throw new Q_Exception_BadValue(array(
			'internal' => 'credits',
			'problem' => 'must be positive'
		));
	}

	// Fast-fail balance check. Advisory only — Assets_Credits::spend()'s
	// row lock is the actual concurrency guard.
	$balance = Assets_Credits::amount(null, $user->id);
	if ($balance < $credits) {
		throw new Q_Exception(array(
			'message' => "Insufficient credits: have $balance, requested $credits"
		));
	}

	// Determine exchange rate
	$currency = Q_Config::get('Assets', 'credits', 'payout', 'currency', 'USD');
	$exchange = Q_Config::get('Assets', 'credits', 'exchange', $currency, null);
	if (!$exchange) {
		throw new Q_Exception_MissingConfig(array(
			'fieldpath' => "Assets/credits/exchange/$currency"
		));
	}
	$payoutAmount = $credits / $exchange;

	// --- Resolve payout method ---
	$web3Xid = $user->getXid('web3_all');

	// Stripe Connect: look up via Assets_Connected table
	$stripeConnectId = null;
	$connected = new Assets_Connected();
	$connected->userId = $user->id;
	$connected->payments = 'stripe';
	if ($connected->retrieve()) {
		$stripeConnectId = $connected->accountId;
	}

	$rail = null;
	$payoutMethod = Q::ifset($req, 'method', null);

	if ($payoutMethod === 'web3' && $web3Xid) {
		$rail = 'web3';
	} elseif ($payoutMethod === 'stripe' && $stripeConnectId) {
		$rail = 'stripe';
	} elseif ($web3Xid) {
		$rail = 'web3';
	} elseif ($stripeConnectId) {
		$rail = 'stripe';
	}

	if (!$rail) {
		throw new Q_Exception(array(
			'message' => "No payout method configured. Set your wallet address or connect Stripe in your profile."
		));
	}

	$result = array('rail' => $rail);

	if ($rail === 'web3') {
		$result = _web3Payout($user, $credits, $payoutAmount, $web3Xid, $rail);
	} elseif ($rail === 'stripe') {
		$result = _stripePayout($user, $credits, $payoutAmount, $currency, $stripeConnectId, $rail);
	}

	Q_Response::setSlot('result', $result);
}

/**
 * Execute a web3 ERC-20 payout from the spender wallet to the user's
 * wallet address. Credits are debited before the on-chain send (TOCTOU
 * fix) and refunded if the send fails.
 */
function _web3Payout($user, $credits, $payoutAmount, $web3Xid, $rail)
{
	$tokenAddr = Q_Config::expect('Assets', 'credits', 'payout', 'web3', 'token');
	$decimals = Q_Config::get('Assets', 'credits', 'payout', 'web3', 'decimals', 18);
	$chainId = Q_Config::expect('Assets', 'credits', 'payout', 'web3', 'chainId');
	$spenderKey = Q_Config::expect('Assets', 'web3', 'spender', 'privateKey');
	$spenderAddr = Q_Config::expect('Assets', 'web3', 'spender', 'address');

	$tokenAmount = bcmul((string)$payoutAmount, bcpow('10', (string)$decimals, 0), 0);

	// Check payer balance (read-only, fail-fast)
	$payerBalance = Users_Web3::execute(
		'Assets/templates/ERC20', $tokenAddr, 'balanceOf',
		array($spenderAddr), $chainId, false
	);
	if (bccomp($payerBalance, $tokenAmount) < 0) {
		throw new Q_Exception(array(
			'message' => "Payer account has insufficient token balance for this withdrawal"
		));
	}

	// Debit credits BEFORE sending on-chain (TOCTOU fix).
	// Assets_Credits::spend() row-locks the balance and re-checks inside
	// the lock, so concurrent requests cannot both pass.
	Assets_Credits::spend(null, $credits, 'withdrawal', $user->id, array(
		'rail' => $rail
	));

	set_time_limit(120);

	try {
		$txHash = Users_Web3::execute(
			'Assets/templates/ERC20', $tokenAddr, 'transfer',
			array($web3Xid, $tokenAmount),
			$chainId, false, null, 0,
			array('from' => $spenderAddr),
			$spenderKey
		);
	} catch (Exception $e) {
		// Refund credits on send failure
		Assets_Credits::grant(null, $credits, 'withdrawal_failed_refund', $user->id, array(
			'rail' => $rail,
			'error' => $e->getMessage()
		));
		throw $e;
	}

	return array(
		'rail' => $rail,
		'txHash' => $txHash,
		'amount' => $payoutAmount,
		'token' => $tokenAddr,
		'chainId' => $chainId
	);
}

/**
 * Execute a Stripe payout via Transfer API to the user's Connect account.
 * Credits are debited before the Stripe call and refunded if it fails.
 */
function _stripePayout($user, $credits, $payoutAmount, $currency, $stripeConnectId, $rail)
{
	$stripeSecretKey = Q_Config::expect('Assets', 'payments', 'stripe', 'secret');

	// Debit credits first (same TOCTOU pattern as web3)
	Assets_Credits::spend(null, $credits, 'withdrawal', $user->id, array(
		'rail' => $rail,
		'stripeConnectId' => $stripeConnectId
	));

	try {
		// Stripe expects amounts in smallest currency unit (cents for USD)
		$amountCents = (int)round($payoutAmount * 100);

		\Stripe\Stripe::setApiKey($stripeSecretKey);
		$transfer = \Stripe\Transfer::create(array(
			'amount' => $amountCents,
			'currency' => strtolower($currency),
			'destination' => $stripeConnectId,
			'description' => "Credit withdrawal: $credits credits",
			'metadata' => array(
				'userId' => $user->id,
				'credits' => $credits,
				'exchangeRate' => Q_Config::get(
					'Assets', 'credits', 'exchange', $currency, null
				)
			)
		));
	} catch (Exception $e) {
		// Refund credits on Stripe failure
		Assets_Credits::grant(null, $credits, 'withdrawal_failed_refund', $user->id, array(
			'rail' => $rail,
			'error' => $e->getMessage()
		));
		throw $e;
	}

	return array(
		'rail' => $rail,
		'transferId' => $transfer->id,
		'amount' => $payoutAmount,
		'currency' => $currency,
		'stripeConnectId' => $stripeConnectId
	);
}
