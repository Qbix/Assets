(function (window, Q, $, undefined) {

/**
 * @module Assets
 */

var Users = Q.Users;
var Assets = Q.Assets;

/**
 * Withdraw credits to a Stripe Connect account or web3 wallet.
 *
 * Shows available payout rails (Stripe Connect and/or web3),
 * lets the user enter a credit amount, and POSTs to
 * Assets/credits/withdraw.
 *
 * The server converts credits at the configured exchange rate,
 * checks the payer balance, and sends the payout.
 *
 * @class Assets/credits/withdraw
 * @constructor
 * @param {Object} options
 * @param {Number} [options.credits] Pre-filled credit amount
 * @param {String} [options.currency="USD"] Display currency
 * @param {Number} [options.balance] Current credit balance (fetched if omitted)
 * @param {Number} [options.exchangeRate] Credits-per-unit rate (fetched if omitted)
 * @param {Object|null} [options.stripe] Stripe Connect config. null disables.
 * @param {Object|null} [options.web3] Web3 config. null disables.
 * @param {Q.Event} [options.onWithdraw] Fired with (rail, result) on success
 * @param {Q.Event} [options.onError] Fired with (errorMessage) on failure
 */
Q.Tool.define("Assets/credits/withdraw",

function (options) {
	var tool = this;
	var state = this.state;

	Q.addStylesheet('{{Assets}}/css/withdraw.css', 'Assets');

	// Merge config defaults
	var cfg = Q.getObject('Assets.credits.withdraw', Q) || {};
	if (state.stripe === undefined) state.stripe = cfg.stripe || null;
	if (state.web3 === undefined) state.web3 = cfg.web3 || null;

	tool.refresh();
},

{ // defaults
	credits: null,
	currency: 'USD',
	balance: null,
	exchangeRate: null,
	stripe: undefined,
	web3: undefined,
	onWithdraw: new Q.Event(),
	onError: new Q.Event()
},

{ // methods

	refresh: function () {
		var tool = this;
		var state = tool.state;

		// If we don't have the balance yet, fetch it
		if (state.balance == null) {
			tool._fetchBalance(function (balance) {
				state.balance = balance;
				tool._render();
			});
			return;
		}

		tool._render();
	},

	_fetchBalance: function (callback) {
		Q.req('Assets/credits', ['amount'], function (err, response) {
			var msg = Q.firstErrorMessage(err, response && response.errors);
			if (msg) {
				callback(0);
				return;
			}
			callback(parseInt(response.slots.amount) || 0);
		});
	},

	_render: function () {
		var tool = this;
		var state = tool.state;

		// Build rails array
		var rails = [];
		if (state.stripe) {
			rails.push({
				type: 'stripe',
				icon: '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/></svg>',
				iconClass: 'Assets_withdraw_rail_icon_stripe',
				label: Q.getObject('Assets.payment.WithdrawToBank', Q.text)
					|| 'Withdraw to bank',
				detail: 'Via Stripe Connect'
			});
		}
		if (state.web3) {
			rails.push({
				type: 'web3',
				icon: '⬡',
				iconClass: 'Assets_withdraw_rail_icon_web3',
				label: Q.getObject('Assets.payment.WithdrawToCryptoWallet', Q.text)
					|| 'Withdraw to wallet',
				detail: _web3Detail(state.web3)
			});
		}

		if (!rails.length) {
			tool.element.innerHTML =
				'<div class="Assets_withdraw_status Assets_withdraw_status_error">'
				+ 'No payout methods configured. '
				+ 'Connect your Stripe account or web3 wallet in your profile.'
				+ '</div>';
			return;
		}

		tool.rails = rails;

		// Build DOM
		var $te = $(tool.element).empty().addClass('Assets_withdraw');

		// Header: balance
		var $header = $('<div class="Assets_withdraw_header">')
			.append('<div class="Assets_withdraw_balance_label">'
				+ (Q.getObject('Assets.payment.YourBalance', Q.text) || 'Your balance')
				+ '</div>')
			.append('<div class="Assets_withdraw_balance">'
				+ state.balance + ' '
				+ (Q.getObject('Assets.payment.Credits', Q.text) || 'credits')
				+ '</div>');
		$te.append($header);

		// Amount input
		var $form = $('<div class="Assets_withdraw_form">');
		var $inputWrap = $('<div class="Assets_withdraw_input_wrap">');
		var $input = $('<input type="number" class="Assets_withdraw_input"'
			+ ' min="1" max="' + state.balance + '"'
			+ ' placeholder="'
			+ (Q.getObject('Assets.payment.EnterCredits', Q.text) || 'Enter credits to withdraw')
			+ '"'
			+ (state.credits ? ' value="' + state.credits + '"' : '')
			+ '>');
		$inputWrap.append($input);

		// Show payout value estimate if exchange rate is known
		var $estimate = $('<div class="Assets_withdraw_estimate">');
		$inputWrap.append($estimate);
		$form.append($inputWrap);

		$input.on('input', function () {
			var val = parseInt($(this).val()) || 0;
			if (val > 0 && state.exchangeRate) {
				var payout = val / state.exchangeRate;
				$estimate.text('≈ ' + _formatAmount(payout, state.currency));
			} else {
				$estimate.text('');
			}
		});

		// Trigger initial estimate
		if (state.credits && state.exchangeRate) {
			$estimate.text('≈ ' + _formatAmount(state.credits / state.exchangeRate, state.currency));
		}

		$te.append($form);

		// Rail picker (only when more than one rail)
		if (rails.length > 1) {
			var $rails = $('<div class="Assets_withdraw_rails">');
			Q.each(rails, function (i, rail) {
				var $rail = $('<div class="Assets_withdraw_rail" data-type="' + rail.type + '">')
					.append('<div class="Assets_withdraw_rail_icon ' + rail.iconClass + '">'
						+ rail.icon + '</div>')
					.append($('<div>')
						.append('<div class="Assets_withdraw_rail_label">'
							+ Q.encodeHTML(rail.label) + '</div>')
						.append(rail.detail
							? '<div class="Assets_withdraw_rail_detail">'
								+ Q.encodeHTML(rail.detail) + '</div>'
							: '')
					);
				$rail.on(Q.Pointer.fastclick, function () {
					$te.find('.Assets_withdraw_rail')
						.removeClass('Assets_withdraw_rail_selected');
					$(this).addClass('Assets_withdraw_rail_selected');
					tool.selectedRail = rail.type;
				});
				$rails.append($rail);
			});
			$te.append($rails);
		}

		// Auto-select when only one rail
		if (rails.length === 1) {
			tool.selectedRail = rails[0].type;
		}

		// Withdraw button
		var $btn = $('<button class="Assets_withdraw_btn">'
			+ (Q.getObject('Assets.payment.Withdraw', Q.text) || 'Withdraw')
			+ '</button>');
		$btn.on(Q.Pointer.fastclick, function () {
			tool._submit($input, $btn);
		});
		$te.append($btn);

		// Status area
		$te.append('<div class="Assets_withdraw_status_area"></div>');
	},

	_submit: function ($input, $btn) {
		var tool = this;
		var state = tool.state;

		var credits = parseInt($input.val());
		if (!credits || credits <= 0) {
			tool._showStatus('error',
				Q.getObject('Assets.payment.EnterValidAmount', Q.text)
				|| 'Please enter a valid credit amount');
			return;
		}
		if (credits > state.balance) {
			tool._showStatus('error',
				Q.getObject('Assets.payment.InsufficientCredits', Q.text)
				|| 'Insufficient credits');
			return;
		}

		var rail = tool.selectedRail;
		if (!rail) {
			tool._showStatus('error',
				Q.getObject('Assets.payment.SelectPayoutMethod', Q.text)
				|| 'Please select a payout method');
			return;
		}

		$btn.addClass('Q_working').prop('disabled', true);
		tool._showStatus('pending',
			Q.getObject('Assets.payment.Processing', Q.text)
			|| 'Processing withdrawal…');

		Q.req('Assets/creditsWithdraw', ['result'],
		function (err, response) {
			$btn.removeClass('Q_working').prop('disabled', false);

			var msg = Q.firstErrorMessage(err, response && response.errors);
			if (msg) {
				tool._showStatus('error', msg);
				Q.handle(state.onError, tool, [msg]);
				return;
			}

			var result = response.slots.result;

			// Update local balance
			state.balance = state.balance - credits;

			tool._showStatus('success',
				'✓ ' + credits + ' credits withdrawn'
				+ (result.amount
					? ' (' + _formatAmount(result.amount, state.currency) + ')'
					: ''));

			// Update balance display
			$(tool.element).find('.Assets_withdraw_balance')
				.text(state.balance + ' '
					+ (Q.getObject('Assets.payment.Credits', Q.text) || 'credits'));

			// Update input max
			$input.attr('max', state.balance).val('');
			$(tool.element).find('.Assets_withdraw_estimate').text('');

			Q.handle(state.onWithdraw, tool, [rail, result]);
		}, {
			method: 'post',
			fields: {
				credits: credits,
				method: rail
			}
		});
	},

	_showStatus: function (type, message) {
		var $area = $(this.element).find('.Assets_withdraw_status_area');
		$area.html(
			'<div class="Assets_withdraw_status Assets_withdraw_status_' + type + '">'
			+ Q.encodeHTML(message) + '</div>'
		);
	}
});

function _formatAmount(amount, currency) {
	try {
		return new Intl.NumberFormat(undefined, {
			style: 'currency', currency: currency
		}).format(amount);
	} catch (e) { return amount + ' ' + currency; }
}

function _web3Detail(web3) {
	if (web3.detailText) return web3.detailText;
	var tokens = web3.tokens || [];
	var token = tokens[0] || 'crypto';
	var chains = web3.chains || {};
	var chainId = Object.keys(chains)[0] || '0x1';
	var names = {
		'0x1':'Ethereum','0x89':'Polygon','0xa4b1':'Arbitrum',
		'0xa':'Optimism','0x2105':'Base','0x38':'BSC','0x7a69':'Local'
	};
	return token + ' on ' + (names[chainId] || 'Chain ' + chainId);
}

})(window, Q, Q.jQuery);
