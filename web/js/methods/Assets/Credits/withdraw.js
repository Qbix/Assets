Q.exports(function (Assets, priv) {
	/**
	 * Open a withdrawal dialog using the Assets/credits/withdraw tool.
	 *
	 * Shows the user's balance, available payout rails (Stripe Connect
	 * and/or web3), a credit amount input with live currency estimate,
	 * and a Withdraw button. Replaces the old Q.prompt-based flow.
	 *
	 * @method withdraw
	 * @static
	 * @param {Object} [options]
	 * @param {String} [options.currency="USD"] Display currency
	 * @param {Function} [options.onWithdraw] Called with (rail, result) on success
	 * @param {Function} [options.onError] Called with (errorMessage) on failure
	 */
	return function Assets_Credits_withdraw(options) {
		options = Q.extend({
			currency: 'USD'
		}, options);

		var title = Q.getObject('Assets.credits.Withdraw', Q.text)
			|| 'Withdraw Credits';

		Q.Dialogs.push({
			emoji: '💸',
			title: title,
			className: 'Assets_credits_withdraw_dialog',
			content: '<div id="Assets_credits_withdraw_tool"></div>',
			onActivate: function (dialog) {
				var $el = $(dialog).find('#Assets_credits_withdraw_tool');
				if (!$el.length) return;

				$el.tool('Assets/credits/withdraw', {
					currency: options.currency,
					onWithdraw: new Q.Event(function (rail, result) {
						Q.handle(options.onWithdraw, this, [rail, result]);
						// Close the dialog after a brief delay to show success
						setTimeout(function () {
							Q.Dialogs.close(dialog);
						}, 2000);
					}),
					onError: new Q.Event(function (msg) {
						Q.handle(options.onError, this, [msg]);
					})
				}).activate();
			}
		});
	};
});
