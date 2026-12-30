<?php

/**
 * Handle mined web3 transactions detected by the cron.
 *
 * When the cron (Users/web3-poll-pending) detects a mined transaction,
 * it fires Users/transaction/registered. This handler checks if the
 * transaction was a credit purchase (has creditsPurchase data in its
 * extra field). If so, it dispatches Assets/update/paymentSucceeded
 * — the same unified handler that Stripe webhooks use — which records
 * the charge, grants credits via the {after} hook, and completes
 * the intent.
 *
 * This is the cron-based fallback path. It is fully idempotent with
 * the client-reported path (Assets/Web3verify), because
 * Assets::charged() uses txHash as chargeId and skips if the charge
 * already exists.
 *
 * @event Users/transaction/registered {after}
 * @param {Users_Web3Transaction} $params.transaction
 * @param {string} $params.contract
 * @param {string} $params.chainId
 * @param {string|null} $params.communityId
 */
function Assets_after_Users_transaction_registered($params)
{
	$tx = $params['transaction'];

	$intentToken = $tx->getExtra('intentToken');
	$purchase = $tx->getExtra('creditsPurchase');

	if (empty($purchase)) {
		return; // Not a credits purchase — nothing to do
	}

	$amount   = Q::ifset($purchase, 'amount', null);
	$currency = Q::ifset($purchase, 'currency', null);
	$token    = Q::ifset($purchase, 'token', null);
	$userId   = Q::ifset($purchase, 'userId', $tx->userId);

	if (!$amount || !$currency) {
		return;
	}

	$txHash  = $tx->transactionId;
	$chainId = $tx->chainId;

	// ─── Verify transfer recipient from stored receipt ───
	$recipient = Q_Config::get('Assets', 'web3', 'spender', 'address', null);
	if ($recipient && $token) {
		$receipt = $tx->result ? Q::json_decode($tx->result) : null;
		if (!$receipt) {
			// Cron should have stored the receipt; fetch it ourselves
			try {
				$receipt = Users_Web3Transaction::fetchBlockchainReceipt(
					$chainId, $txHash
				);
			} catch (Exception $e) {
				$receipt = null;
			}
		}
		if ($receipt) {
			$verified = _Assets_cron_verifyRecipient(
				$receipt, $token, $chainId, $recipient
			);
			if (!$verified) {
				Q::log(
					"Assets_after_Users_transaction_registered: "
					. "transfer recipient mismatch for tx $txHash",
					'warning'
				);
				return; // Don't grant credits for mismatched recipient
			}
		}
	}

	// Dispatch through the unified payment handler.
	// Assets::charged() inside it is idempotent via chargeId = txHash.
	try {
		Q::event('Assets/update/paymentSucceeded', array(
			'payments'  => 'web3',
			'amount'    => $amount,
			'currency'  => $currency,
			'chargeId'  => $txHash,
			'userId'    => $userId,
			'metadata'  => array(
				'intentToken' => $intentToken,
				'web3Token'   => $token,
				'chainId'     => $chainId
			)
		));
	} catch (Exception $e) {
		Q::log(
			"Assets_after_Users_transaction_registered: "
			. "failed for tx $txHash: " . $e->getMessage(),
			'warning'
		);
	}

	// Save with mined status (cron's updateFromBlockchainReceipt
	// sets the status but doesn't save)
	if ($tx->status === 'mined') {
		$tx->save(true);
	}
}

/**
 * Check that the receipt contains a Transfer to the expected recipient.
 * Lighter than Web3verify's _verifyTransfer — just checks recipient,
 * since amount was already client-reported and stored in extra.
 * @return bool
 */
function _Assets_cron_verifyRecipient($receipt, $token, $chainId, $recipient)
{
	$recipientLower = strtolower($recipient);

	// Native tokens: check receipt.to directly
	$native = array('ETH', 'MATIC', 'BNB', 'AVAX');
	if (in_array(strtoupper($token), $native)) {
		return !empty($receipt->to)
			&& strtolower($receipt->to) === $recipientLower;
	}

	// ERC-20: find Transfer event log to our recipient
	$transferTopic = '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';

	$logs = isset($receipt->logs) ? $receipt->logs : array();
	foreach ($logs as $log) {
		$topics = isset($log->topics) ? $log->topics : array();
		if (count($topics) < 3) continue;
		if (strtolower($topics[0]) !== $transferTopic) continue;

		$to = '0x' . substr($topics[2], -40);
		if (strtolower($to) === $recipientLower) {
			return true;
		}
	}
	return false;
}
