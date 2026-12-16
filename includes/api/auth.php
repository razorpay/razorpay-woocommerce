<?php

/**
 * custom auth to secure 1cc APIs
 */

require_once __DIR__ . '/../../razorpay-sdk/Razorpay.php';
use Razorpay\Api\Errors;

/**
 * Guard for the 1CC routes the shopper's browser calls. The page hands out this nonce in
 * rzp1ccCheckoutData, so it stops requests forged from another site, not a scripted caller.
 *
 * @param WP_REST_Request $request
 * @return bool|WP_Error
 */
function rzp1ccCheckRestNonce($request)
{
    $nonce = ($request instanceof WP_REST_Request) ? $request->get_header('X-WP-Nonce') : '';

    if (wp_verify_nonce($nonce, 'wp_rest') === false)
    {
        rzpLogError('1cc_nonce_auth_failed');
        return new WP_Error('rest_forbidden', __('Authentication failed'), array('status' => 403));
    }

    return true;
}

/**
 * Validate HMAC signature using Razorpay Webhook Secret.
 * Expects header 'X-Razorpay-Signature' computed over raw request body with HMAC-SHA256.
 *
 * @param WP_REST_Request $request
 * @return bool|WP_Error
 */
function checkHmacSignature($request)
{
	$signature = '';
	if (isset($_SERVER['HTTP_X_RAZORPAY_SIGNATURE']))
	{
		$signature = sanitize_text_field($_SERVER['HTTP_X_RAZORPAY_SIGNATURE']);
	}

	if (empty($signature))
	{
		rzpLogError('1cc_hmac_auth_failed: SIGNATURE_MISSING');
		return new WP_Error('rest_forbidden', __('Signature missing'), array('status' => 403));
	}

	// Prefer the body WordPress already parsed; fall back to the raw stream.
	// Both are the same bytes in production, but get_body() is populated under
	// PHPUnit where php://input is empty, which makes this function testable.
	$payload = '';
	if ($request instanceof WP_REST_Request)
	{
		$payload = $request->get_body();
	}
	if (empty($payload))
	{
		$payload = file_get_contents('php://input');
	}

	// Retrieve 1CC signing HMAC secret saved at plugin load time
	$secret = get_option('rzp1cc_hmac_secret');

	if (empty($secret))
	{
		rzpLogError('1cc_hmac_auth_failed: SECRET_NOT_CONFIGURED');
		return new WP_Error('rest_forbidden', __('Secret not configured'), array('status' => 403));
	}

	// Verify using Razorpay SDK (same as webhook)
	try
	{
		$rzp = new WC_Razorpay(false);
		$api = $rzp->getRazorpayApiInstance();
		$api->utility->verifySignature($payload, $signature, $secret);
	}
	catch (Errors\SignatureVerificationError $e)
	{
		rzpLogError('1cc_hmac_auth_failed: SIGNATURE_INVALID');
		return new WP_Error('rest_forbidden', __('Invalid signature'), array('status' => 403));
	}

	// The signature covers the body only, and handlers read get_params(), which also merges the URL
	// query and $_POST. Drop those, or a replayed signed body can carry unsigned values in the URL.
	if ($request instanceof WP_REST_Request)
	{
		$request->set_query_params(array());

		$contentType = $request->get_content_type();
		// A urlencoded $_POST is parsed from the signed bytes; any other (multipart) is not.
		if (empty($contentType) || $contentType['value'] !== 'application/x-www-form-urlencoded')
		{
			$request->set_body_params(array());
		}
	}

	return true;
}

/**
 * Bind a 1CC request to its order: $rzpOrderId must name the Razorpay order stored on WC order $orderId.
 * Without this, a caller can name any order id (Patchstack PSID 1b9300d255b0, WPScan #45854).
 *
 * @param int    $orderId
 * @param string $rzpOrderId
 * @return string|WP_Error the stored Razorpay order id, to be used downstream instead of the caller's
 */
function rzp1ccGetVerifiedRazorpayOrderId($orderId, $rzpOrderId)
{
	$order = wc_get_order($orderId);
	if (!$order)
	{
		return new WP_Error('invalid_order', 'Invalid order');
	}

	$sessionKey = ($order->get_meta('is_magic_checkout_order') === 'yes') ? 'razorpay_order_id_1cc' : 'razorpay_order_id';
	$storedRazorpayOrderId = $order->get_meta($sessionKey . $orderId);

	if (empty($storedRazorpayOrderId))
	{
		return new WP_Error('razorpay_order_not_found', 'Razorpay order not found for this order');
	}

	// Magic Checkout sends the id without the "order_" prefix while createOrGetRazorpayOrderId()
	// stores it with one; both name the same order, and a different order fails in either spelling.
	if (preg_replace('/^order_/', '', $storedRazorpayOrderId) !== preg_replace('/^order_/', '', $rzpOrderId))
	{
		return new WP_Error('razorpay_order_id_mismatch', 'Razorpay order id mismatch');
	}

	return $storedRazorpayOrderId;
}

/**
 * Whether the caller's WooCommerce session created WC order $orderId. POST /1cc/v1/order/create stores
 * RZP_1CC_CART_HASH . "<cookie>_<cart hash>" => order id in the shopper's session (includes/api/order.php),
 * and the session comes from the caller's cookie, so a caller who only knows an order or Razorpay order id
 * cannot claim it. Every key is scanned, not only the one for the current cart, so editing the cart after
 * checkout opened does not lock the shopper out of their own order.
 *
 * @param int|string $orderId
 * @return bool
 */
function rzp1ccSessionOwnsOrder($orderId)
{
	if (empty($orderId))
	{
		return false;
	}

	initCartCommon();

	$session = WC()->session;
	if (empty($session) || method_exists($session, 'get_session_data') === false)
	{
		return false;
	}

	foreach ((array) $session->get_session_data() as $key => $value)
	{
		if (strpos((string) $key, RZP_1CC_CART_HASH) === 0 &&
			(string) absint(maybe_unserialize($value)) === (string) absint($orderId))
		{
			return true;
		}
	}

	return false;
}

?>
