<?php

/**
 * Whether the logged-in user's Stripe connected account is ready.
 * Used by the Me Credits tab so Communities/me can render without a Stripe roundtrip.
 * @return {array}
 */
function Assets_connected_response_ready($params)
{
	Users::loggedInUser(true);

	$ready = false;
	$stripeConfigured = (bool) Q_Config::get('Assets', 'payments', 'stripe', 'secret', null);
	if ($stripeConfigured) {
		try {
			$stripe = new Assets_Payments_Stripe();
			$ready = $stripe->connectedAccountReadyCached();
		} catch (Exception $e) {
			$ready = false;
		}
	}

	return array(
		'ready' => (bool) $ready
	);
}
