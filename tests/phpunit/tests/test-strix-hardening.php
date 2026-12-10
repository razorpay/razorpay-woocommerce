<?php

/**
 * Guards added for the remaining Strix findings on the payment paths:
 *
 *  - #14122 the amount paid must cover the order total before an order is completed
 *  - #13569 a redelivered refund.created must not record the same refund twice
 *  - #13531 virtual_account.credited must not act on a payment made on another Razorpay order
 *  - #13520 a callback with no payment id must not fail an order without this shopper's nonce
 */
class Test_Strix_Hardening extends WP_UnitTestCase
{
    private $razorpay;

    private $webhook;

    public function setUp(): void
    {
        parent::setUp();

        $this->razorpay = Mockery::mock('WC_Razorpay')->makePartial()->shouldAllowMockingProtectedMethods();
        $this->webhook  = Mockery::mock('RZP_Webhook')->makePartial()->shouldAllowMockingProtectedMethods();

        $property = new ReflectionProperty('RZP_Webhook', 'razorpay');
        $property->setAccessible(true);
        $property->setValue($this->webhook, $this->razorpay);
    }

    private function callProtected($method, array $args)
    {
        $reflection = new ReflectionMethod('RZP_Webhook', $method);
        $reflection->setAccessible(true);

        return $reflection->invokeArgs($this->webhook, $args);
    }

    private function order($total = 500, $magic = false)
    {
        $order = wc_create_order();
        $order->set_total($total);
        $order->save();

        $id = $order->get_id();

        if ($magic)
        {
            update_post_meta($id, 'is_magic_checkout_order', 'yes');
        }

        return wc_get_order($id);
    }

    // ------------------------------------------------- #14122 Razorpay order covers the total

    /**
     * The check compares the Razorpay ORDER amount with the WooCommerce total, so the gateway is
     * stubbed to return a Razorpay order of a given amount.
     */
    private function gatewayReturningRazorpayOrder($razorpayOrder)
    {
        $gateway = Mockery::mock('WC_Razorpay')->makePartial()->shouldAllowMockingProtectedMethods();
        $gateway->shouldReceive('fetchRazorpayOrderOrNull')->andReturn($razorpayOrder);

        return $gateway;
    }

    private function orderWithRazorpayOrder($total, $magic = false)
    {
        $order = $this->order($total, $magic);
        $id    = $order->get_id();

        update_post_meta($id, ($magic ? 'razorpay_order_id_1cc' : 'razorpay_order_id') . $id, 'order_A');

        return wc_get_order($id);
    }

    public function testRazorpayOrderCoveringTheTotalIsSufficient()
    {
        $order   = $this->orderWithRazorpayOrder(500);
        $gateway = $this->gatewayReturningRazorpayOrder(array('amount' => 50000));

        $this->assertTrue($gateway->isRazorpayOrderAmountSufficient($order));
    }

    public function testRazorpayOrderBelowTheTotalIsNotSufficient()
    {
        // The order total grew after its Razorpay order was created: the finding this check is for.
        $order   = $this->orderWithRazorpayOrder(500);
        $gateway = $this->gatewayReturningRazorpayOrder(array('amount' => 100));

        $this->assertFalse($gateway->isRazorpayOrderAmountSufficient($order));
    }

    public function testOfferPaymentBelowTheRazorpayOrderIsStillSufficient()
    {
        // An instant bank discount settles against the order, so the shopper pays less than the
        // Razorpay order amount while the order is still fully paid. The check must not reject it,
        // which is why it compares the order amount and never the amount paid.
        $order   = $this->orderWithRazorpayOrder(500);
        $gateway = $this->gatewayReturningRazorpayOrder(array('amount' => 50000, 'amount_paid' => 45000));

        $this->assertTrue($gateway->isRazorpayOrderAmountSufficient($order));
    }

    public function testMagicCheckoutOrderIsExemptFromTheAmountCheck()
    {
        // The 1cc total is written from the Razorpay order while the order is being finalised, so
        // the stored total here is not yet what the shopper agreed to pay.
        $order   = $this->orderWithRazorpayOrder(500, true);
        $gateway = $this->gatewayReturningRazorpayOrder(array('amount' => 100));

        $this->assertTrue($gateway->isRazorpayOrderAmountSufficient($order));
    }

    public function testOrderWithoutAStoredRazorpayOrderIsAccepted()
    {
        $order   = $this->order(500);
        $gateway = $this->gatewayReturningRazorpayOrder(array('amount' => 100));

        $this->assertTrue($gateway->isRazorpayOrderAmountSufficient($order));
    }

    public function testUnfetchableRazorpayOrderIsAcceptedSoNoOrderIsStranded()
    {
        $order   = $this->orderWithRazorpayOrder(500);
        $gateway = $this->gatewayReturningRazorpayOrder(null);

        $this->assertTrue($gateway->isRazorpayOrderAmountSufficient($order));
    }

    // ------------------------------------------------- #13569 refund is recorded once

    public function testRefundNotYetRecordedIsNotTreatedAsDuplicate()
    {
        $order = $this->order(500);

        $this->assertFalse($this->callProtected('isRefundAlreadyRecorded', array($order, 'rfnd_1')));
    }

    public function testRefundCarryingTheRazorpayRefundIdIsTreatedAsDuplicate()
    {
        $order = $this->order(500);

        $refund = wc_create_refund(array(
            'amount'         => 100,
            'order_id'       => $order->get_id(),
            'line_items'     => array(),
            'refund_payment' => false,
        ));

        $refund->update_meta_data(RZP_Webhook::RZP_REFUND_ID_META, 'rfnd_1');
        $refund->save();

        $order = wc_get_order($order->get_id());

        $this->assertTrue($this->callProtected('isRefundAlreadyRecorded', array($order, 'rfnd_1')));
        // A different Razorpay refund on the same order is still recorded
        $this->assertFalse($this->callProtected('isRefundAlreadyRecorded', array($order, 'rfnd_2')));
    }

    public function testEmptyRefundIdIsNeverTreatedAsDuplicate()
    {
        $order = $this->order(500);

        $this->assertFalse($this->callProtected('isRefundAlreadyRecorded', array($order, '')));
    }

    // ------------------------------------------------- #13520 callback nonce

    public function testCallbackNonceRoundTrips()
    {
        $nonce = wp_create_nonce(WC_Razorpay::RAZORPAY_WC_CALLBACK_NONCE);

        $this->assertNotFalse(wp_verify_nonce($nonce, WC_Razorpay::RAZORPAY_WC_CALLBACK_NONCE));
    }

    public function testCallbackNonceRejectsAnAbsentOrForgedValue()
    {
        $this->assertFalse(wp_verify_nonce('', WC_Razorpay::RAZORPAY_WC_CALLBACK_NONCE));
        $this->assertFalse(wp_verify_nonce('not-a-nonce', WC_Razorpay::RAZORPAY_WC_CALLBACK_NONCE));
    }

}
