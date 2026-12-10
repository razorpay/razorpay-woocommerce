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

    // ------------------------------------------------- #14122 amount covers the order total

    public function testPaymentCoveringTheOrderTotalIsSufficient()
    {
        $order = $this->order(500);

        $this->assertTrue($this->callProtected('isPaidAmountSufficient',
            array(array('amount' => 50000), $order, 50000)));
    }

    public function testPaymentOverTheOrderTotalIsSufficient()
    {
        $order = $this->order(500);

        $this->assertTrue($this->callProtected('isPaidAmountSufficient',
            array(array('amount' => 60000), $order, 50000)));
    }

    public function testPaymentUnderTheOrderTotalIsNotSufficient()
    {
        $order = $this->order(500);

        $this->assertFalse($this->callProtected('isPaidAmountSufficient',
            array(array('amount' => 100), $order, 50000)));
    }

    public function testMagicCheckoutOrderIsExemptFromTheAmountCheck()
    {
        // The 1cc total is written from the Razorpay order while the order is being finalised, so
        // the stored total here is not yet what the shopper agreed to pay.
        $order = $this->order(500, true);

        $this->assertTrue($this->callProtected('isPaidAmountSufficient',
            array(array('amount' => 100), $order, 50000)));
    }

    public function testPaymentWithoutAnAmountIsAcceptedSoNoOrderIsStranded()
    {
        $order = $this->order(500);

        $this->assertTrue($this->callProtected('isPaidAmountSufficient',
            array(array('status' => 'captured'), $order, 50000)));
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
