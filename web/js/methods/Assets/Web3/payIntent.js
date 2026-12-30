Q.exports(function (Assets, priv) {
	var Users = Q.Users;

	/**
	 * Start a cross-device web3 payment intent using Users.Intent.
	 *
	 * On desktop (no window.ethereum), this provisions an intent token,
	 * builds an EIP-681 URI with the payment parameters, and shows a
	 * QR code via Users.Intent.start(). The user scans with their phone
	 * wallet, sends the transaction, and the cron/webhook detects the
	 * mined tx. The desktop session gets notified instantly via the
	 * Users/intentComplete socket event.
	 *
	 * On mobile (window.ethereum present), this falls through to the
	 * normal in-page wallet flow — no intent needed.
	 *
	 * @method payIntent
	 * @static
	 * @param {Object} options
	 * @param {String} options.recipient Recipient wallet address
	 * @param {String} options.token ERC-20 token contract address
	 * @param {String} options.amount Amount in token base units (hex or decimal)
	 * @param {String} [options.chainId="0x1"] Chain ID
	 * @param {String} [options.tokenSymbol="USDC"] For display
	 * @param {Number} [options.decimals=6] Token decimals for display
	 * @param {Function} [options.onSuccess] Called with { txHash, status }
	 * @param {Function} [options.onError] Called with error message
	 */
	return function Assets_Web3_payIntent(options) {
		options = Q.extend({
			chainId: '0x1',
			tokenSymbol: 'USDC',
			decimals: 6
		}, options);

		// On mobile with wallet, skip the intent flow
		if (window.ethereum) {
			return false; // let caller use in-page wallet instead
		}

		// Build EIP-681 URI for the QR code
		// Format: ethereum:<token_addr>/transfer?address=<recipient>&uint256=<amount>
		var eip681 = 'ethereum:' + options.token
			+ '@' + parseInt(options.chainId)
			+ '/transfer'
			+ '?address=' + options.recipient
			+ '&uint256=' + options.amount;

		// Provision intent with payment context
		Users.Intent.provision(
			'Assets/web3/pay', 'web3', Q.info.app,
			function (slots) {
				if (!slots || !slots.capability) {
					Q.handle(options.onError, null, ['Failed to provision payment intent']);
					return;
				}

				// Start the intent — this shows QR and sets up socket listener
				Users.Intent.start(slots.capability, {
					action: 'Assets/web3/pay',
					platform: 'web3',
					url: eip681,
					interpolate: {
						token: options.token,
						recipient: options.recipient,
						amount: options.amount,
						chainId: options.chainId,
						tokenSymbol: options.tokenSymbol
					},
					skip: { redirect: true }, // don't redirect, just show QR

					onSuccess: function (response) {
						var results = Q.getObject('intent.instructions.results', response) || {};
						Q.handle(options.onSuccess, null, [results]);
					}
				});

				// Listen for intent completion via socket
				Q.Socket.onEvent('Users/intentComplete', '/Q')
					.setOnce(function (data) {
						Q.handle(options.onSuccess, null, [{
							txHash: data.txHash || null,
							status: data.status || 'completed',
							token: slots.token
						}]);
					}, 'Assets.Web3.payIntent');
			}
		);

		return true; // intent flow started
	};
});
