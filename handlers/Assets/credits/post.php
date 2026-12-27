<?php

/**
 * Grant credits after a crypto wallet payment, verified on-chain.
 *
 * Called by Assets/credits/buy's _onSuccess() after a standalone (no invoice
 * stream) purchase. It never trusts the client: it re-fetches the transaction
 * receipt from the chain, and it grants credits ONLY for the amount actually
 * paid to this service's own spender address. The number of credits is
 * derived from the on-chain transfer, never from the request -- a caller that
 * asks for a different amount is ignored.
 *
 * Checks, in order (any failure throws; nothing is granted):
 *   1. the transaction is mined;
 *   2. it has not already granted credits (dedupe by chainId + txHash);
 *   3. one of its ERC-20 Transfer logs pays this service's configured
 *      spender address (Assets/web3/spender/address);
 *   4. the token paid is one this service prices for credits
 *      (Assets/credits/web3/rates/<SYMBOL>, credits per whole token);
 *   5. the credited amount = on-chain value / 10^decimals * that rate.
 *
 * Only the "web3" method is handled here. Stripe credit purchases are granted
 * separately via the Assets/buy + Assets_after_Assets_charged webhook path.
 *
 * @module Assets
 * @class HTTP Assets credits
 * @method POST
 * @param {String} $params.reason Reason to record for the grant
 * @param {String} $params.method "web3" (only supported method)
 * @param {String} $params.txHash On-chain transaction hash
 * @param {String} $params.chainId Hex chain ID the transaction was sent on
 * @param {String} [$params.token] Token symbol paid with, for the record
 */
function Assets_credits_post($params = array())
{
	$req = array_merge($_REQUEST, $params);
	Q_Valid::requireFields(array('reason', 'method'), $req, true);

	$user = Users::loggedInUser(true);
	$reason = $req['reason'];
	$method = $req['method'];

	if ($method !== 'web3') {
		throw new Q_Exception(array(
			'message' => "Assets/credits only grants for method=web3; "
				. "other rails grant via their own webhook"
		));
	}

	Q_Valid::requireFields(array('txHash', 'chainId'), $req, true);
	$txHash = $req['txHash'];
	$chainId = $req['chainId'];
	$token = Q::ifset($req, 'token', null);

	// Dedupe by (chainId, txHash): fetch-or-create the tracking row and
	// refuse to grant twice for the same on-chain transaction.
	$tx = new Users_Web3Transaction(array(
		'chainId' => $chainId,
		'transactionId' => $txHash
	));
	$existed = $tx->retrieve();
	if ($existed && $tx->getExtra('assetsCreditsGranted')) {
		throw new Q_Exception_AlreadyExists(array('source' => 'transaction'));
	}

	// Verify on-chain -- never trust the client's claim that it paid.
	$receipt = Users_Web3Transaction::fetchBlockchainReceipt(
		$chainId, $txHash, array('attempts' => 3, 'delay' => 2000000)
	);
	if (!Users_Web3Transaction::isMined($receipt)) {
		throw new Assets_Exception_ChargeFailed();
	}

	// The transaction being mined is not the same as it having paid us. Require
	// an ERC-20 Transfer to this service's own spender address, and take the
	// credited amount from that transfer -- not from the request.
	$spender = Q_Config::get('Assets', 'web3', 'spender', 'address', null);
	if (!$spender) {
		throw new Q_Exception_MissingConfig(array(
			'fieldpath' => 'Assets/web3/spender/address'
		));
	}
	$spender = strtolower($spender);

	// Transfer(address indexed from, address indexed to, uint256 value)
	$TRANSFER_TOPIC = '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';
	$r = ($receipt instanceof stdClass && isset($receipt->result)) ? $receipt->result : $receipt;
	$rarr = (array)$r;
	$logs = Q::ifset($rarr, 'logs', array());
	$paidToken = null;
	$paidValueHex = null;
	foreach ($logs as $log) {
		$la = (array)$log;
		$topics = Q::ifset($la, 'topics', array());
		if (count($topics) < 3 or strtolower($topics[0]) !== $TRANSFER_TOPIC) {
			continue;
		}
		// topics[2] is the 32-byte, left-padded recipient address
		$to = '0x' . substr($topics[2], -40);
		if (strtolower($to) !== $spender) {
			continue;
		}
		$paidToken = strtolower($la['address']);      // the ERC-20 contract
		$paidValueHex = Q::ifset($la, 'data', '0x0'); // uint256 value
		break;
	}
	if (!$paidToken) {
		throw new Q_Exception(array(
			'message' => "Assets/credits: transaction does not pay the credits spender"
		));
	}

	// Identify the token (contract -> symbol, decimals) from the registry.
	$symbol = null;
	$decimals = 18;
	foreach (Q_Config::get('Assets', 'currencies', 'tokens', array()) as $sym => $info) {
		$addr = Q::ifset($info, $chainId, null);
		if ($addr !== null and strtolower($addr) === $paidToken) {
			$symbol = $sym;
			$d = Q::ifset($info, 'decimals', 18);
			$decimals = is_array($d) ? (int)Q::ifset($d, $chainId, Q::ifset($d, '', 18)) : (int)$d;
			break;
		}
	}
	if ($symbol === null) {
		throw new Q_Exception(array(
			'message' => "Assets/credits: paid token is not an accepted credits token"
		));
	}

	// Credits per whole token. Absent config fails closed: no rate, no grant.
	$ratePerToken = Q_Config::get('Assets', 'credits', 'web3', 'rates', $symbol, null);
	if (!$ratePerToken) {
		throw new Q_Exception_MissingConfig(array(
			'fieldpath' => "Assets/credits/web3/rates/$symbol"
		));
	}

	$valueDec = Assets_credits_hexToDec($paidValueHex);
	$whole = bcdiv($valueDec, bcpow('10', (string)$decimals, 0), 18);
	$amount = (int)floor((float)bcmul($whole, (string)$ratePerToken, 18));
	if ($amount <= 0) {
		throw new Q_Exception(array(
			'message' => "Assets/credits: on-chain payment converts to zero credits"
		));
	}

	if (!$existed) {
		$tx->userId = $user->id;
		$tx->fromAddress = '';
		$tx->status = 'mined';
		$tx->methodName = 'transfer';
		$tx->contractABIName = 'Assets/templates/ERC20';
		$tx->contract = '';
		$tx->params = '';
		$tx->extra = '';
	}
	$tx->result = Q::json_encode($receipt);
	$tx->setExtra('assetsCreditsGranted', true);
	$tx->save(true);

	// communityId null matches every other Assets_Credits::grant() call
	// site in the codebase (the real, shared credits stream for a user).
	$result = Assets_Credits::grant(null, $amount, $reason, $user->id, array(
		'method' => $method,
		'chainId' => $chainId,
		'txHash' => $txHash,
		'token' => $token ? $token : $symbol
	));

	Q_Response::setSlot('result', $result);
}

/**
 * Convert a 0x-prefixed hex quantity to a decimal string, using bcmath so
 * uint256 values do not overflow PHP integers.
 * @method Assets_credits_hexToDec
 * @private
 */
function Assets_credits_hexToDec($hex)
{
	$hex = preg_replace('/^0x/i', '', (string)$hex);
	$hex = ltrim($hex, '0');
	if ($hex === '') {
		return '0';
	}
	$dec = '0';
	foreach (str_split(strtoupper($hex)) as $c) {
		$dec = bcadd(bcmul($dec, '16', 0), (string)hexdec($c), 0);
	}
	return $dec;
}
