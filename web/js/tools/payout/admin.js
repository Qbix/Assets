(function (window, Q, $, undefined) {

/**
 * @module Assets
 */

var Users = Q.Users;
var Assets = Q.Assets;

/**
 * Admin dashboard for managing credit payouts.
 *
 * Lists users with the payout role, their credit balances, available
 * payout methods (Stripe Connect and/or web3 wallet), and allows
 * admins to trigger individual payouts.
 *
 * @class Assets/payout/admin
 * @constructor
 * @param {Object} options
 * @param {Number} [options.limit=50] Users per page
 * @param {Q.Event} [options.onPayout] Fired with (userId, result) on success
 */
Q.Tool.define("Assets/payout/admin",

function (options) {
	var tool = this;
	Q.addStylesheet('{{Assets}}/css/payout-admin.css', 'Assets');
	tool.refresh();
},

{
	limit: 50,
	onPayout: new Q.Event()
},

{
	refresh: function () {
		var tool = this;
		var state = tool.state;
		var $te = $(tool.element).empty().addClass('Assets_payout_admin');

		$te.append('<div class="Assets_payout_header">'
			+ '<h2>' + (Q.getObject('Assets.payout.AdminTitle', Q.text) || 'Payout Dashboard') + '</h2>'
			+ '</div>');

		var $list = $('<div class="Assets_payout_list">');
		$te.append($list);
		$te.append('<div class="Assets_payout_status_area">');

		tool._loadUsers($list);
	},

	_loadUsers: function ($list) {
		var tool = this;
		var state = tool.state;

		$list.html('<div class="Assets_payout_loading">'
			+ (Q.getObject('Assets.payout.Loading', Q.text) || 'Loading eligible users…')
			+ '</div>');

		Q.req('Assets/payouts', ['users'], function (err, response) {
			var msg = Q.firstErrorMessage(err, response && response.errors);
			if (msg) {
				$list.html('<div class="Assets_payout_error">' + msg.encodeHTML() + '</div>');
				return;
			}

			var users = response.slots.users || [];
			$list.empty();

			if (!users.length) {
				$list.html('<div class="Assets_payout_empty">'
					+ (Q.getObject('Assets.payout.NoUsers', Q.text)
						|| 'No users with the payout role found.')
					+ '</div>');
				return;
			}

			// Table header
			var $table = $('<table class="Assets_payout_table">');
			$table.append('<thead><tr>'
				+ '<th>User</th>'
				+ '<th>Balance</th>'
				+ '<th>Payout Methods</th>'
				+ '<th>Amount</th>'
				+ '<th>Rail</th>'
				+ '<th></th>'
				+ '</tr></thead>');

			var $tbody = $('<tbody>');
			Q.each(users, function (i, u) {
				var methods = u.methods || {};
				var methodLabels = [];
				if (methods.web3) {
					methodLabels.push('⬡ ' + methods.web3.address.slice(0, 6) + '…' + methods.web3.address.slice(-4));
				}
				if (methods.stripe) {
					methodLabels.push('S ' + methods.stripe.connectAccountId);
				}
				if (!methodLabels.length) {
					methodLabels.push('— none');
				}

				// Rail options
				var railOptions = '';
				if (methods.web3) {
					railOptions += '<option value="web3">Web3</option>';
				}
				if (methods.stripe) {
					railOptions += '<option value="stripe">Stripe</option>';
				}

				var $row = $('<tr data-userid="' + u.userId + '">'
					+ '<td class="Assets_payout_user">'
						+ '<span class="Assets_payout_name">' + (u.displayName || u.userId).encodeHTML() + '</span>'
					+ '</td>'
					+ '<td class="Assets_payout_balance">' + u.balance + '</td>'
					+ '<td class="Assets_payout_methods">'
						+ methodLabels.join('<br>')
					+ '</td>'
					+ '<td class="Assets_payout_amount_cell">'
						+ '<input type="number" class="Assets_payout_amount_input"'
						+ ' min="1" max="' + u.balance + '" placeholder="credits">'
					+ '</td>'
					+ '<td class="Assets_payout_rail_cell">'
						+ '<select class="Assets_payout_rail_select">'
						+ railOptions
						+ '</select>'
					+ '</td>'
					+ '<td class="Assets_payout_action_cell">'
						+ '<button class="Assets_payout_send_btn"'
						+ (railOptions ? '' : ' disabled')
						+ '>'
						+ (Q.getObject('Assets.payout.Send', Q.text) || 'Send')
						+ '</button>'
					+ '</td>'
					+ '</tr>');

				$row.find('.Assets_payout_send_btn').on('click', function () {
					var $btn = $(this);
					var $tr = $btn.closest('tr');
					var userId = $tr.attr('data-userid');
					var credits = parseInt($tr.find('.Assets_payout_amount_input').val());
					var method = $tr.find('.Assets_payout_rail_select').val();

					if (!credits || credits <= 0) {
						tool._showStatus('error', 'Enter a valid credit amount');
						return;
					}

					tool._sendPayout(userId, credits, method, $btn, $tr);
				});

				$tbody.append($row);
			});

			$table.append($tbody);
			$list.append($table);
		}, {
			fields: { limit: state.limit }
		});
	},

	_sendPayout: function (userId, credits, method, $btn, $tr) {
		var tool = this;
		var state = tool.state;

		$btn.prop('disabled', true).text(
			Q.getObject('Assets.payout.Sending', Q.text) || 'Sending…'
		);
		tool._showStatus('pending',
			Q.getObject('Assets.payout.Processing', Q.text)
			|| 'Processing payout…');

		Q.req('Assets/payouts', ['result'], function (err, response) {
			$btn.prop('disabled', false).text(
				Q.getObject('Assets.payout.Send', Q.text) || 'Send'
			);

			var msg = Q.firstErrorMessage(err, response && response.errors);
			if (msg) {
				tool._showStatus('error', msg);
				return;
			}

			var result = response.slots.result;
			var detail = '';
			if (result.txHash) {
				detail = ' (tx: ' + result.txHash.slice(0, 12) + '…)';
			} else if (result.transferId) {
				detail = ' (transfer: ' + result.transferId + ')';
			}

			tool._showStatus('success',
				'✓ ' + credits + ' credits paid out to ' + userId + detail
			);

			// Update displayed balance
			var oldBal = parseInt($tr.find('.Assets_payout_balance').text()) || 0;
			var newBal = Math.max(0, oldBal - credits);
			$tr.find('.Assets_payout_balance').text(newBal);
			$tr.find('.Assets_payout_amount_input').attr('max', newBal).val('');

			Q.handle(state.onPayout, tool, [userId, result]);
		}, {
			method: 'post',
			fields: {
				userId: userId,
				credits: credits,
				method: method
			}
		});
	},

	_showStatus: function (type, message) {
		var $area = $(this.element).find('.Assets_payout_status_area');
		$area.html(
			'<div class="Assets_payout_status Assets_payout_status_' + type + '">'
			+ message.encodeHTML() + '</div>'
		);
	}
});

})(window, Q, Q.jQuery);
