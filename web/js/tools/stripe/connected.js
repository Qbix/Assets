(function (window, Q, $, undefined) {

/**
 * @module Assets
 */

var connectedAccountReady = null;
var connectedAccountReadyLoading = false;

/**
 * Stripe Connect account button. The markup is rendered from JS.
 * Readiness is checked only after the tool is displayed,
 * so hidden tabs do not trigger a Stripe roundtrip.
 * @class Assets/stripe/connected
 * @constructor
 */
Q.Tool.define("Assets/stripe/connected", function (options) {
	var tool = this;
	var publishableKey = Q.getObject(["Payments", "stripe", "publishableKey"], Q.Assets);

	if (!publishableKey) {
		return;
	}

	Q.Template.render("Assets/stripe/connected", {}, function (err, html) {
		if (err || tool.removed) {
			return;
		}
		tool.replaceElement(html);
		tool.bind();
		tool.whenDisplayed();
	});
},

{
},

{
	button: function () {
		return this.$();
	},
	replaceElement: function (html) {
		var tool = this;
		var old = tool.element;
		var tmp = document.createElement("div");
		tmp.innerHTML = html;
		var next = tmp.firstElementChild;
		if (!old || !next || !old.parentNode) {
			return;
		}
		next.id = old.id;
		next.className = (old.className + " " + next.className).replace(/\s+/g, " ").trim();
		Q.each(old.attributes, function () {
			if (this.name.indexOf("data-") === 0 && !next.hasAttribute(this.name)) {
				next.setAttribute(this.name, this.value);
			}
		});
		next.Q = old.Q;
		if ($) {
			$(next).data("Q_tool", tool);
		}
		old.parentNode.replaceChild(next, old);
		tool.element = next;
	},
	bind: function () {
		var tool = this;
		var $button = tool.button();
		if (!$button.length) {
			return;
		}

		$button.plugin("Q/clickable", {
			onInvoke: function () {
				if ($button.attr("data-ready") === "1") {
					return;
				}
				document.location.href = Q.url("Assets/connected");
			}
		});

		Q.onLayout(tool.element).set(function () {
			if (connectedAccountReady !== null) {
				tool.setReady(connectedAccountReady);
			} else {
				tool.syncClickableOrigin();
			}
			tool.whenDisplayed();
		}, tool);
	},
	whenDisplayed: function () {
		var tool = this;
		clearTimeout(tool._whenDisplayedTimer);
		if (tool.removed) {
			return;
		}
		if (!tool.button().is(":visible")) {
			tool._whenDisplayedTimer = setTimeout(function () {
				tool.whenDisplayed();
			}, 250);
			return;
		}
		tool.refresh();
	},
	syncClickableOrigin: function () {
		var $button = this.button();
		$button.each(function () {
			var $btn = $(this);
			var $container = $btn.closest(".Q_clickable_container");
			if (!$container.length) {
				return;
			}
			$container.attr("data-origin-classes", $btn.attr("class") || "");
			var ready = $btn.attr("data-ready");
			if (ready == null) {
				ready = "";
			}
			var attrs = $container.attr("data-origin-attributes") || "";
			if (attrs.indexOf("data-ready:") !== -1) {
				attrs = attrs.replace(/data-ready:[^;]*;/, "data-ready:" + ready + ";");
			} else {
				attrs += "data-ready:" + ready + ";";
			}
			$container.attr("data-origin-attributes", attrs);
		});
	},
	setReady: function (ready) {
		var $button = this.button();
		$button.removeClass("Q_working");
		if (ready === null) {
			$button.attr("data-ready", "");
		} else {
			$button.attr("data-ready", ready ? "1" : "0");
		}
		this.syncClickableOrigin();
	},
	refresh: function () {
		var tool = this;
		var $button = tool.button();
		if (!$button.length) {
			return;
		}
		if (connectedAccountReady !== null) {
			tool.setReady(connectedAccountReady);
			return;
		}
		var ready = $button.attr("data-ready");
		if (ready === "0" || ready === "1") {
			connectedAccountReady = (ready === "1");
			tool.setReady(connectedAccountReady);
			return;
		}
		tool.setReady(null);
		if (connectedAccountReadyLoading) {
			return;
		}
		connectedAccountReadyLoading = true;
		Q.req("Assets/connected", ["ready"], function (err, response) {
			connectedAccountReadyLoading = false;
			var msg = Q.firstErrorMessage(err, response && response.errors);
			var apply = function (ready) {
				Q.each(Q.Tool.byName("Assets/stripe/connected"), function () {
					this.setReady(ready);
				});
			};
			if (msg) {
				apply(null);
				return;
			}
			var slot = Q.getObject(["slots", "ready"], response);
			connectedAccountReady = !!(slot && slot.ready);
			apply(connectedAccountReady);
		});
	},
	Q: {
		beforeRemove: function () {
			clearTimeout(this._whenDisplayedTimer);
		}
	}
});

Q.Template.set("Assets/stripe/connected",
	`<button class="Q_button Q_aspect_who" data-ready="">{{connectedAccount.Title}}</button>`,
	{ text: ["Assets/content"] }
);

})(window, Q, Q.jQuery);
