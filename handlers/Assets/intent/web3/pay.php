<?php
/**
 * Handler for the "Assets/web3/pay" intent action.
 *
 * When a desktop browser creates a payment intent with a QR code, and
 * the user scans it on their phone's crypto wallet, this handler is
 * called by Users/intent/put to complete the intent.
 *
 * The handler resolves the txHash from the intent's instructions,
 * verifies it on-chain, and stores the result so the desktop session
 * can react (via the Users/intentComplete socket event that
 * Users_Intent::complete() fires).
 *
 * This file is registered in config as:
 *   Users/intents/actions/Assets\/web3\/pay: { duration: 600 }
 *
 * @module Assets
 * @class Assets intent web3 pay
 */

/**
 * Before-handler: validate the web3 transaction before accepting.
 *
 * Called by Q::event("Users/intent/web3", ..., 'before') inside
 * Users/intent/put.php when platform === 'web3' and
 * action === 'Assets/web3/pay'.
 *
 * @param {array} $params
 *   @param {Users_Intent} $params.intent The intent being completed
 *   @param {array} $params.fields PUT request fields (token, payload, etc.)
 */
function Assets_intent_web3_pay($params)
{
	$intent = $params['intent'];
	$fields = $params['fields'];

	// The phone wallet sends the txHash after sending the transaction
	$txHash = Q::ifset($fields, 'payload', null);
	if (!$txHash) {
		throw new Q_Exception_MissingValue(array(
			'field' => 'payload',
			'range' => 'a transaction hash'
		));
	}

	// Read the payment parameters from the intent's instructions
	$instructions = $intent->getAllInstructions();
	$chainId = Q::ifset($instructions, 'chainId', null);
	$tokenAddr = Q::ifset($instructions, 'token', null);
	$expectedAmount = Q::ifset($instructions, 'amount', null);
	$recipientAddr = Q::ifset($instructions, 'recipient', null);

	if (!$chainId) {
		throw new Q_Exception(array(
			'message' => "Intent missing chainId in instructions"
		));
	}

	// Verify the transaction on-chain
	try {
		$receipt = Users_Web3::execute(
			null, null, null, null,
			$chainId, false, null, 0,
			array('method' => 'eth_getTransactionReceipt', 'params' => array($txHash))
		);
	} catch (Exception $e) {
		// Transaction may not be mined yet — store it as pending
		// and let the cron pick it up
		$intent->setInstruction('results', array(
			'txHash' => $txHash,
			'status' => 'pending',
			'chainId' => $chainId
		));
		$intent->completedTime = new Db_Expression('CURRENT_TIMESTAMP');
		$intent->save();

		// Notify desktop via socket
		Q_Utils::sendToNode(array(
			"Q/method" => "Users/intentComplete",
			"token" => $intent->token,
			"userId" => $intent->userId,
			"sessionId" => $intent->sessionId
		));

		return true; // prevent default Users/intent/put processing
	}

	// Check receipt status
	$status = Q::ifset($receipt, 'status', '0x0');
	if ($status !== '0x1') {
		throw new Q_Exception(array(
			'message' => "Transaction $txHash reverted on chain $chainId"
		));
	}

	// Store the verified result in the intent
	$intent->setInstruction('results', array(
		'txHash' => $txHash,
		'status' => 'mined',
		'chainId' => $chainId,
		'blockNumber' => Q::ifset($receipt, 'blockNumber', null)
	));

	// Mark completed — this fires Users/intentComplete via socket
	$intent->complete(array(
		'txHash' => $txHash,
		'status' => 'mined'
	));

	Q_Response::setSlot('intent', $intent->exportArray());
	return true; // prevent default processing
}
