<?php

/**
 * Ownership binding for the 1CC abandoned-cart route (ISS-3965536, STRIX-14016, WPScan #45854).
 *
 * POST /1cc/v1/abandoned-cart derives the WooCommerce order from a caller-supplied Razorpay
 * order id (via the order's receipt) and then mutates it: it flips a checkout-draft/draft order
 * to pending and overwrites its billing/shipping address. The receipt is derived from the
 * caller-supplied order id, so it binds nothing. Before the fix, an unauthenticated caller naming
 * another shopper's Razorpay order id could drive those writes against a victim's order.
 *
 * The route is now bound to the caller's WooCommerce session: rzp1ccSessionOwnsOrder() requires the
 * association POST /1cc/v1/order/create leaves in the shopper's session, and the handler returns 403
 * without it. rzp1ccGetVerifiedRazorpayOrderId() still checks the Razorpay order id stored on the WC
 * order, but on its own it binds nothing here: the WC order is resolved from the caller's id, so an
 * attacker holding the victim's Razorpay order id passes it.
 *
 * These tests drive the real route. The Razorpay SDK's order->fetch() is answered without a network
 * by Rzp_Test_Razorpay_Transport (defined in test-callback-finalisation.php), which returns a canned
 * Razorpay order whose receipt names the victim WC order.
 */
class Test_Abandoned_Cart_Auth extends WP_UnitTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        // The abandoned-cart route is guarded by the wp_rest nonce, not HMAC; a signed-in
        // request carrying a valid nonce passes the permission_callback and reaches the handler.
        wp_set_current_user(1);

        // The test install runs WooCommerce 3.x, which predates the checkout-draft status that
        // order/create uses on current stores. Without it set_status() silently stores "pending",
        // and the status assertions below would prove nothing.
        add_filter('wc_order_statuses', array($this, 'addCheckoutDraftStatus'));

        // Each test starts from a fresh, empty WooCommerce session, so no order association leaks
        // between tests. It stays set at shutdown, when WooCommerce saves the session customer.
        WC()->session = new WC_Session_Handler();
        WC()->session->init();
    }

    public function addCheckoutDraftStatus($statuses)
    {
        $statuses['wc-checkout-draft'] = 'Draft';

        return $statuses;
    }

    public function tearDown(): void
    {
        Rzp_Test_Razorpay_Transport::uninstall();
        remove_filter('wc_order_statuses', array($this, 'addCheckoutDraftStatus'));
        parent::tearDown();
    }

    /**
     * A WooCommerce order in checkout-draft with the given Razorpay order id stored against it,
     * mirroring what the 1CC order-creation flow records (razorpay_order_id_1cc{orderId}).
     */
    private function makeDraftOrder($storedRazorpayOrderId = 'order_VICTIM')
    {
        $product = new WC_Product_Simple();
        $product->set_name('Test Saree');
        $product->set_regular_price('1000');
        $product->save();

        $order = new WC_Order();
        $order->add_product(wc_get_product($product->get_id()), 1);
        $order->set_status('checkout-draft');
        $order->update_meta_data('is_magic_checkout_order', 'yes');
        $order->save();

        // The association the ownership check reads, keyed by the WC order id.
        $order->update_meta_data('razorpay_order_id_1cc' . $order->get_id(), $storedRazorpayOrderId);
        $order->save();

        return $order->get_id();
    }

    /**
     * Installs a fake Razorpay transport so order->fetch($rzpOrderId) returns an order whose
     * receipt points at $wcOrderId and that carries a shipping address the handler would write.
     */
    private function installRzpOrder($wcOrderId)
    {
        Rzp_Test_Razorpay_Transport::install(array(
            'id'               => 'order_FETCHED',
            'receipt'          => (string) $wcOrderId,
            'amount'           => 100000,
            'shipping_fee'     => 0,
            'customer_details' => array(
                'email'            => 'attacker@example.com',
                'contact'          => '+919000000000',
                'shipping_address' => array(
                    'name'    => 'Attacker',
                    'line1'   => 'Evil Street',
                    'city'    => 'Nowhere',
                    'state'   => 'MH',
                    'zipcode' => '400001',
                    'country' => 'IN',
                    'contact' => '+919000000000',
                ),
            ),
        ));
    }

    /**
     * Records the association POST /1cc/v1/order/create leaves in the caller's WooCommerce session
     * (includes/api/order.php: session key RZP_1CC_CART_HASH . "<cookie>_<cart hash>" => WC order id),
     * and persists it the way WooCommerce does at the end of that request.
     */
    private function bindOrderToCurrentSession($wcOrderId, $hash = 'cookiehash_carthash')
    {
        initCartCommon();
        WC()->session->set(RZP_1CC_CART_HASH . $hash, $wcOrderId);
        WC()->session->save_data();
    }

    private function dispatch($rzpOrderId)
    {
        $request = new WP_REST_Request('POST', '/1cc/v1/abandoned-cart');
        $request->set_body(wp_json_encode(array('order_id' => $rzpOrderId)));
        $request->set_header('Content-Type', 'application/json');
        $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));

        return rest_get_server()->dispatch($request);
    }

    /**
     * The IDOR regression. A caller names a Razorpay order id that is NOT the one stored on the
     * victim's order. The receipt still resolves the victim order, but the ownership check must
     * reject the request with 403 and leave the victim order untouched.
     *
     * Red on the parent commit: without the binding, the handler flips the victim order to
     * pending and overwrites its address, and returns 200.
     */
    public function testForeignRazorpayOrderIdIsRejectedWithForbiddenAndVictimOrderUnchanged()
    {
        $victimOrderId = $this->makeDraftOrder('order_VICTIM');
        $this->installRzpOrder($victimOrderId);

        // The caller holds order_ATTACKER, which is not the id stored on the victim order.
        $response = $this->dispatch('order_ATTACKER');

        $this->assertEquals(403, $response->get_status(),
            'a caller who does not own the resolved order must be rejected with 403');

        $victim = wc_get_order($victimOrderId);
        $this->assertEquals('checkout-draft', $victim->get_status(),
            'victim order status must not be flipped to pending');
        $this->assertNotEquals('Evil Street', $victim->get_address('shipping')['address_1'] ?? '',
            'victim order shipping address must not be overwritten');
    }

    /**
     * The owning caller, whose Razorpay order id matches the one stored on the order, is not
     * rejected by the ownership check (it does not return 403).
     */
    public function testOwningCallerIsNotRejectedByOwnershipCheck()
    {
        $orderId = $this->makeDraftOrder('order_VICTIM');
        $this->installRzpOrder($orderId);
        $this->bindOrderToCurrentSession($orderId);

        $response = $this->dispatch('order_VICTIM');

        $this->assertNotEquals(403, $response->get_status(),
            'the caller whose stored Razorpay order id matches must pass the ownership check');
        $this->assertEquals('pending', wc_get_order($orderId)->get_status(),
            'the owning shopper\'s abandoned-cart call must still move the draft order to pending');
    }

    /**
     * The order id skew the sibling routes already handle: Magic Checkout sends the id without the
     * "order_" prefix while the plugin stores it with one. Both name the same order, so the owning
     * caller must still pass when the prefix differs.
     */
    public function testUnprefixedOwningCallerIsNotRejected()
    {
        $orderId = $this->makeDraftOrder('order_VICTIM');
        $this->installRzpOrder($orderId);
        $this->bindOrderToCurrentSession($orderId);

        $response = $this->dispatch('VICTIM');

        $this->assertNotEquals(403, $response->get_status(),
            'an unprefixed id naming the same stored order must not be treated as a mismatch');
    }

    /**
     * The STRIX-14016 attack as reported. The attacker sends the victim's real Razorpay order id,
     * which is exactly what is stored on the victim's WC order, so the stored-id comparison passes.
     * The attacker's WooCommerce session never created that order, so the route must still refuse
     * with 403 and leave the order, its address and its customer untouched.
     *
     * Red with only rzp1ccGetVerifiedRazorpayOrderId(): that check compares the caller's id with
     * itself here, because the WC order is resolved from the caller's id via its receipt.
     */
    public function testVictimsRazorpayOrderIdFromAnotherSessionIsRejected()
    {
        $victimOrderId = $this->makeDraftOrder('order_VICTIM');
        $this->installRzpOrder($victimOrderId);

        $response = $this->dispatch('order_VICTIM');

        $this->assertEquals(403, $response->get_status(),
            'knowing the Razorpay order id must not be enough to act on the order');

        $victim = wc_get_order($victimOrderId);
        $this->assertEquals('checkout-draft', $victim->get_status(),
            'victim order status must not be flipped to pending');
        $this->assertNotEquals('Evil Street', $victim->get_address('shipping')['address_1'] ?? '',
            'victim order shipping address must not be overwritten');
        $this->assertEquals(0, $victim->get_customer_id(),
            'victim order must not be reassigned to another customer');
    }

    /**
     * A session that created some other 1CC order does not own this one.
     */
    public function testSessionBoundToADifferentOrderIsRejected()
    {
        $victimOrderId = $this->makeDraftOrder('order_VICTIM');
        $ownOrderId    = $this->makeDraftOrder('order_OWN');
        $this->installRzpOrder($victimOrderId);
        $this->bindOrderToCurrentSession($ownOrderId);

        $response = $this->dispatch('order_VICTIM');

        $this->assertEquals(403, $response->get_status());
        $this->assertEquals('checkout-draft', wc_get_order($victimOrderId)->get_status());
    }

    /**
     * A Razorpay order without a receipt names no WC order, so nothing can be bound and the route
     * refuses instead of reaching UpdateOrderAddress() with no order.
     */
    public function testRazorpayOrderWithoutReceiptIsRejected()
    {
        Rzp_Test_Razorpay_Transport::install(array('id' => 'order_NORECEIPT', 'amount' => 100000));

        $response = $this->dispatch('order_NORECEIPT');

        $this->assertEquals(403, $response->get_status());
    }
}
