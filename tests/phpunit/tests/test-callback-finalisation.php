<?php

/**
 * The payment callback must not mark an order paid when:
 *  - the key secret or the order's stored Razorpay order id is empty (the signature is then forgeable),
 *  - the payment was refunded or failed after the signature was issued (a replayed callback),
 *  - another run is already finalising the same order (an atomic lock, released when the run ends).
 * verifyOrderAmount must not treat a failed Razorpay order fetch as a verified amount.
 */

use Razorpay\Api\Errors\SignatureVerificationError;

class Test_Callback_Finalisation extends WP_UnitTestCase
{
    const KEY_ID     = 'rzp_test_unitKey';
    const KEY_SECRET = 'unitTestSecret';

    private $instance;

    private $settings;

    public function setUp(): void
    {
        parent::setUp();

        $this->instance = Mockery::mock('WC_Razorpay')->makePartial()->shouldAllowMockingProtectedMethods();
        $this->settings = array('key_id' => self::KEY_ID, 'key_secret' => self::KEY_SECRET);

        $this->instance->shouldReceive('getSetting')->andReturnUsing(function ($key)
        {
            return $this->settings[$key] ?? '';
        });

        $this->instance->shouldReceive('add_notice')->byDefault();
        $this->instance->shouldReceive('newTrackPluginInstrumentation')->andReturn(
            Mockery::mock('stdClass')->shouldReceive('rzpTrackDataLake')->getMock()
        )->byDefault();

        $_POST = array();
        $_GET  = array();
    }

    public function tearDown(): void
    {
        delete_option('woocommerce_razorpay_settings');
        Rzp_Test_Razorpay_Transport::uninstall();
        $_POST = array();
        $_GET  = array();
        parent::tearDown();
    }

    // ---------------------------------------------------------------- helpers

    private function callProtected($method, array $args = array())
    {
        $reflection = new ReflectionMethod('WC_Razorpay', $method);
        $reflection->setAccessible(true);

        return $reflection->invokeArgs($this->instance, $args);
    }

    private function pendingOrder($razorpayOrderId = 'order_unit1')
    {
        $order = wc_create_order();
        $order->set_total(1000);
        $order->set_payment_method('razorpay');
        $order->save();

        if ($razorpayOrderId !== null)
        {
            update_post_meta($order->get_id(), 'razorpay_order_id' . $order->get_id(), $razorpayOrderId);
        }

        return wc_get_order($order->get_id());
    }

    private function enable1cc($order)
    {
        update_option('woocommerce_razorpay_settings', array('enable_1cc' => 'yes'));
        update_post_meta($order->get_id(), 'is_magic_checkout_order', 'yes');
    }

    // Another PHP process finalising the order: a second gateway object owns the lock
    private function lockHeldByAnotherRun($order)
    {
        $other = new WC_Razorpay(false);

        $this->assertTrue($other->acquireLock('order_' . $order->get_id()));

        return $other;
    }

    private function lockRow($name)
    {
        global $wpdb;

        return $wpdb->get_var($wpdb->prepare("SELECT option_value FROM $wpdb->options WHERE option_name = %s", 'rzp_wc_lock_' . $name));
    }

    private function noteText($order)
    {
        return implode(' ', wp_list_pluck(wc_get_order_notes(array('order_id' => $order->get_id())), 'content'));
    }

    private function signature($razorpayOrderId, $paymentId, $secret)
    {
        return hash_hmac('sha256', $razorpayOrderId . '|' . $paymentId, $secret);
    }

    /**
     * Stub the Razorpay API so payment->fetch returns $payment, or throws when $payment is an Exception.
     */
    /**
     * $razorpayOrder is what order->fetch() returns for the amount check. It defaults to the
     * amount pendingOrder() is worth, so a callback that is otherwise good is not rejected.
     */
    private function stubPaymentFetch($payment, $razorpayOrder = array('amount' => 100000))
    {
        $api          = new stdClass();
        $api->order   = new class($razorpayOrder)
        {
            private $order;

            public $fetched = array();

            public function __construct($order)
            {
                $this->order = $order;
            }

            public function fetch($id)
            {
                $this->fetched[] = $id;

                if ($this->order instanceof Exception)
                {
                    throw $this->order;
                }

                return $this->order;
            }
        };
        $api->payment = new class($payment)
        {
            private $payment;

            public $fetched = array();

            public function __construct($payment)
            {
                $this->payment = $payment;
            }

            public function fetch($id)
            {
                $this->fetched[] = $id;

                if ($this->payment instanceof Exception)
                {
                    throw $this->payment;
                }

                return $this->payment;
            }
        };

        $this->instance->shouldReceive('getRazorpayApiInstance')->andReturn($api);

        return $api;
    }

    /**
     * Run the callback for $order with a payment id; verifySignature and redirectUser are stubbed.
     * Returns the $success flag the callback passed to updateOrder.
     */
    private function runCallback($order, $updateOrderResult = null)
    {
        $_GET  = array('order_key' => $order->get_order_key());
        $_POST = array('razorpay_payment_id' => 'pay_unit1', 'razorpay_signature' => 'sig');

        $captured = new stdClass();
        $captured->success = null;

        $this->instance->shouldReceive('verifySignature')->once();
        $this->instance->shouldReceive('redirectUser')->once();
        $this->instance->shouldReceive('updateOrder')->once()->andReturnUsing(
            function ($order, $success) use ($captured, $updateOrderResult)
            {
                $captured->success = $success;

                return $updateOrderResult;
            });

        $this->instance->check_razorpay_response();

        return $captured->success;
    }

    private function insertQueueRow($order, $razorpayOrderId)
    {
        global $wpdb;

        $wpdb->insert(
            $wpdb->prefix . 'rzp_webhook_requests',
            array(
                'integration'                  => 'woocommerce',
                'order_id'                     => $order->get_id(),
                'rzp_order_id'                 => $razorpayOrderId,
                'rzp_webhook_data'             => '[]',
                'rzp_update_order_cron_status' => 0,
            )
        );
    }

    private function queueRowStatus($order)
    {
        global $wpdb;

        return $wpdb->get_var($wpdb->prepare(
            "SELECT rzp_update_order_cron_status FROM {$wpdb->prefix}rzp_webhook_requests WHERE order_id = %d",
            $order->get_id()
        ));
    }

    // ------------------------------------------------------- verifySignature

    public function testVerifySignaturePassesWithKeyStoredOrderAndValidSignature()
    {
        $this->expectNotToPerformAssertions();

        $order = $this->pendingOrder('order_unit1');

        $_POST['razorpay_payment_id'] = 'pay_unit1';
        $_POST['razorpay_signature']  = $this->signature('order_unit1', 'pay_unit1', self::KEY_SECRET);

        $this->callProtected('verifySignature', array($order->get_id()));
    }

    public function testVerifySignatureRejectsWrongSignature()
    {
        $order = $this->pendingOrder('order_unit1');

        $_POST['razorpay_payment_id'] = 'pay_unit1';
        $_POST['razorpay_signature']  = $this->signature('order_other', 'pay_unit1', self::KEY_SECRET);

        $this->expectException(SignatureVerificationError::class);

        $this->callProtected('verifySignature', array($order->get_id()));
    }

    public function testVerifySignatureRejectsForgedSignatureWhenKeySecretIsEmpty()
    {
        $this->settings['key_secret'] = '';

        $order = $this->pendingOrder('order_unit1');

        // With a blank secret anyone can compute this value
        $_POST['razorpay_payment_id'] = 'pay_forged';
        $_POST['razorpay_signature']  = $this->signature('order_unit1', 'pay_forged', '');

        $this->expectException(SignatureVerificationError::class);

        $this->callProtected('verifySignature', array($order->get_id()));
    }

    public function testVerifySignatureRejectsOrderWithoutStoredRazorpayOrderId()
    {
        // An order this plugin never created a Razorpay order for, for example one placed with another gateway
        $order = $this->pendingOrder(null);

        $_POST['razorpay_payment_id'] = 'pay_unit1';
        $_POST['razorpay_signature']  = $this->signature('', 'pay_unit1', self::KEY_SECRET);

        $this->expectException(SignatureVerificationError::class);

        $this->callProtected('verifySignature', array($order->get_id()));
    }

    public function testForgedCallbackOnBlankSecretStoreDoesNotCompleteOrder()
    {
        $this->settings['key_secret'] = '';

        $order = $this->pendingOrder(null);

        $_GET  = array('order_key' => $order->get_order_key());
        $_POST = array(
            'razorpay_payment_id' => 'pay_forged',
            'razorpay_signature'  => $this->signature('', 'pay_forged', ''),
        );

        $this->instance->shouldReceive('redirectUser')->once();

        $this->instance->check_razorpay_response();

        $fresh = wc_get_order($order->get_id());
        $this->assertEquals('failed', $fresh->get_status());
        $this->assertFalse($fresh->is_paid());
    }

    // ------------------------------------------- callback: payment re-check

    public function testCallbackCompletesCapturedPayment()
    {
        $order = $this->pendingOrder();
        $api   = $this->stubPaymentFetch(array('status' => 'captured'));

        $this->assertTrue($this->runCallback($order));
        $this->assertSame(array('pay_unit1'), $api->payment->fetched);
    }

    public function testCallbackCompletesAuthorizedPayment()
    {
        $order = $this->pendingOrder();
        $this->stubPaymentFetch(array('status' => 'authorized'));

        $this->assertTrue($this->runCallback($order));
    }

    public function testCallbackCompletesPendingCodPayment()
    {
        $order = $this->pendingOrder();
        $this->stubPaymentFetch(array('status' => 'pending', 'method' => 'cod'));

        $this->assertTrue($this->runCallback($order));
    }

    public function testReplayedCallbackForRefundedPaymentIsNotCompleted()
    {
        $order = $this->pendingOrder();
        $this->stubPaymentFetch(array('status' => 'refunded'));

        $this->assertFalse($this->runCallback($order));
    }

    public function testCallbackForFailedPaymentIsNotCompleted()
    {
        $order = $this->pendingOrder();
        $this->stubPaymentFetch(array('status' => 'failed'));

        $this->assertFalse($this->runCallback($order));
    }

    public function testCallbackStillCompletesWhenPaymentFetchFails()
    {
        // The signature proves the payment was authorised; a Razorpay outage must not strand a paid order
        $order = $this->pendingOrder();
        $this->stubPaymentFetch(new Exception('timeout'));

        $this->assertTrue($this->runCallback($order));
    }

    public function testRefundedPaymentReplayLeavesOrderUnpaid()
    {
        $order = $this->pendingOrder();
        $this->stubPaymentFetch(array('status' => 'refunded'));

        $_GET  = array('order_key' => $order->get_order_key());
        $_POST = array('razorpay_payment_id' => 'pay_unit1', 'razorpay_signature' => 'sig');

        $this->instance->shouldReceive('verifySignature')->once();
        $this->instance->shouldReceive('redirectUser')->once();

        $this->instance->check_razorpay_response();

        $fresh = wc_get_order($order->get_id());
        $this->assertEquals('failed', $fresh->get_status());
        $this->assertFalse($fresh->is_paid());
        $this->assertStringNotContainsString('Razorpay payment successful', $this->noteText($fresh));
    }

    // --------------------------------------------------- updateOrder: lock

    public function testUpdateOrderDoesNotCompleteMagicOrderAnotherRunIsProcessing()
    {
        $order = $this->pendingOrder();
        $this->enable1cc($order);
        $this->lockHeldByAnotherRun($order);

        $this->instance->shouldReceive('update1ccOrderWC')->never();

        $result = $this->instance->updateOrder($order, true, '', 'pay_unit1', null, true);

        $fresh = wc_get_order($order->get_id());
        $this->assertFalse($result);
        $this->assertEquals('pending', $fresh->get_status());
        $this->assertFalse($fresh->is_paid());
        $this->assertStringNotContainsString('Razorpay payment successful', $this->noteText($fresh));
    }

    public function testUpdateOrderCompletesMagicOrderWhenNoOtherRunHoldsIt()
    {
        $order = $this->pendingOrder();
        $this->enable1cc($order);

        $this->instance->shouldReceive('update1ccOrderWC')->once()->andReturn(null);

        $result = $this->instance->updateOrder($order, true, '', 'pay_unit1', null, true);

        $fresh = wc_get_order($order->get_id());
        $this->assertNotFalse($result);
        $this->assertTrue($fresh->is_paid());
    }

    public function testUpdateOrderDoesNotCompleteStandardOrderAnotherRunIsProcessing()
    {
        $order = $this->pendingOrder();
        $this->lockHeldByAnotherRun($order);

        $result = $this->instance->updateOrder($order, true, '', 'pay_unit1', null, true);

        $fresh = wc_get_order($order->get_id());
        $this->assertFalse($result);
        $this->assertFalse($fresh->is_paid());
        $this->assertStringNotContainsString('Razorpay payment successful', $this->noteText($fresh));
    }

    public function testUpdateOrderReleasesTheLockWhenItFinishes()
    {
        $order = $this->pendingOrder();

        $this->instance->updateOrder($order, true, '', 'pay_unit1', null, true);

        $this->assertTrue(wc_get_order($order->get_id())->is_paid());
        $this->assertNull($this->lockRow('order_' . $order->get_id()));
    }

    public function testUpdateOrderReleasesTheLockWhenAStepThrows()
    {
        $order = $this->pendingOrder();
        $this->enable1cc($order);

        $this->instance->shouldReceive('update1ccOrderWC')->once()->andThrow(new Exception('Razorpay is down'));

        $this->instance->updateOrder($order, true, '', 'pay_unit1', null, true);

        $this->assertNull($this->lockRow('order_' . $order->get_id()));
    }

    // The second run gets the lock after the first released it, and must not finalise the order again
    public function testSecondRunAfterTheFirstFinishedDoesNotRepeatSideEffects()
    {
        $order = $this->pendingOrder();
        $stale = wc_get_order($order->get_id());

        $this->instance->updateOrder($order, true, '', 'pay_unit1', null, true);

        // $stale still says "pending", as the object of a parallel request would
        $result = $this->instance->updateOrder($stale, true, '', 'pay_unit1', null, true);

        $this->assertNull($result);
        $this->assertEquals(1, substr_count($this->noteText(wc_get_order($order->get_id())), 'Razorpay payment successful'));
    }

    // -------------------------------------------------------- lock primitive

    public function testLockIsHeldByOneOwnerAtATime()
    {
        $first  = new WC_Razorpay(false);
        $second = new WC_Razorpay(false);

        $this->assertTrue($first->acquireLock('unit'));
        $this->assertFalse($second->acquireLock('unit'));
        $this->assertFalse($first->acquireLock('unit'));

        $first->releaseLock('unit');

        $this->assertTrue($second->acquireLock('unit'));
    }

    public function testReleaseByANonOwnerLeavesTheLock()
    {
        $first  = new WC_Razorpay(false);
        $second = new WC_Razorpay(false);

        $first->acquireLock('unit');
        $second->releaseLock('unit');

        $this->assertNotNull($this->lockRow('unit'));
    }

    public function testExpiredLockIsTakenOverAndTheOldOwnerCannotReleaseIt()
    {
        $dead = new WC_Razorpay(false);
        $live = new WC_Razorpay(false);

        // A lock whose owner died: its expiry is already in the past
        $dead->acquireLock('unit', -1);

        $this->assertTrue($live->acquireLock('unit'));

        $dead->releaseLock('unit');

        $this->assertNotNull($this->lockRow('unit'));
        $this->assertFalse($dead->acquireLock('unit'));
    }

    public function testExpiredLocksAreClearedAndLiveOnesKept()
    {
        $dead = new WC_Razorpay(false);
        $live = new WC_Razorpay(false);

        $dead->acquireLock('unit_dead', -1);
        $live->acquireLock('unit_live');

        WC_Razorpay::deleteExpiredLocks();

        $this->assertNull($this->lockRow('unit_dead'));
        $this->assertNotNull($this->lockRow('unit_live'));
    }

    // ------------------------------------------------------------ prepay COD

    private function prepayRequest($order, $secret = self::KEY_SECRET)
    {
        $request = new WP_REST_Request('POST', '/1cc/v1/cod/order/prepay');
        $request->set_param('woocommerce_order_id', $order->get_id());
        $request->set_param('razorpay_payment_id', 'pay_unit1');
        $request->set_param('razorpay_order_id', 'order_unit1');
        $request->set_param('razorpay_signature', $this->signature('order_unit1', 'pay_unit1', $secret));
        $request->set_param('razorpay_offer', 0);

        return $request;
    }

    private function onHoldCodOrder($keySecret = self::KEY_SECRET)
    {
        update_option('woocommerce_razorpay_settings', array('key_id' => self::KEY_ID, 'key_secret' => $keySecret));

        $order = $this->pendingOrder();
        $order->set_payment_method('cod');
        $order->update_status('on-hold');

        return $order;
    }

    public function testPrepayCodRejectsForgedSignatureOnBlankSecretStore()
    {
        $order = $this->onHoldCodOrder('');

        $response = prepayCODOrder($this->prepayRequest($order, ''));

        $this->assertEquals(400, $response->get_status());
        $this->assertEquals('woocommerce_order_payment_signature_verfication_failed', $response->get_data()['code']);
        $this->assertEquals('on-hold', wc_get_order($order->get_id())->get_status());
    }

    public function testPrepayCodRejectsReplayAfterThePaymentWasRefunded()
    {
        $order = $this->onHoldCodOrder();
        Rzp_Test_Razorpay_Transport::install(array('status' => 'refunded'));

        $response = prepayCODOrder($this->prepayRequest($order));

        $this->assertEquals(400, $response->get_status());
        $this->assertEquals('razorpay_payment_refunded_or_failed', $response->get_data()['code']);
        $this->assertStringContainsString('/v1/payments/pay_unit1', Rzp_Test_Razorpay_Transport::$urls[0]);
        $this->assertEquals('on-hold', wc_get_order($order->get_id())->get_status());
    }

    public function testPrepayCodCompletesAGenuineCapturedPaymentAndReleasesTheLock()
    {
        $order = $this->onHoldCodOrder();
        Rzp_Test_Razorpay_Transport::install(array('status' => 'captured'));

        $response = prepayCODOrder($this->prepayRequest($order));

        $fresh = wc_get_order($order->get_id());
        $this->assertEquals(200, $response->get_status());
        $this->assertEquals('processing', $fresh->get_status());
        $this->assertEquals('pay_unit1', $fresh->get_transaction_id());
        $this->assertNull($this->lockRow('order_' . $order->get_id()));
    }

    public function testPrepayCodLeavesOrderAloneWhileAnotherRunHoldsIt()
    {
        $order = $this->onHoldCodOrder();
        $this->lockHeldByAnotherRun($order);
        Rzp_Test_Razorpay_Transport::install(array('status' => 'captured'));

        $response = prepayCODOrder($this->prepayRequest($order));

        $this->assertEquals(409, $response->get_status());
        $this->assertEquals('woocommerce_order_under_process', $response->get_data()['code']);
        $this->assertEquals('on-hold', wc_get_order($order->get_id())->get_status());
    }

    // ------------------------------------------------- gateway availability

    public function testGatewayIsNotOfferedWithoutBothKeys()
    {
        $this->instance->enabled = 'yes';

        $this->assertTrue($this->instance->is_available());

        $this->settings['key_secret'] = '';
        $this->assertFalse($this->instance->is_available());

        $this->settings = array('key_id' => '', 'key_secret' => self::KEY_SECRET);
        $this->assertFalse($this->instance->is_available());
    }

    public function testUpdateOrderStillMarksLockedMagicOrderFailedOnFailure()
    {
        $order = $this->pendingOrder();
        $this->enable1cc($order);
        $this->lockHeldByAnotherRun($order);

        $this->instance->updateOrder($order, false, 'The payment has failed.', 'pay_unit1', null, true);

        $this->assertEquals('failed', wc_get_order($order->get_id())->get_status());
    }

    // ------------------------------------------------ callback: queue row

    public function testCallbackMarksQueueRowProcessedWhenOrderFinalised()
    {
        $order = $this->pendingOrder('order_unit1');
        $this->insertQueueRow($order, 'order_unit1');
        $this->stubPaymentFetch(array('status' => 'captured'));

        $this->runCallback($order, null);

        $this->assertEquals(1, $this->queueRowStatus($order));
    }

    public function testCallbackLeavesQueueRowOpenWhenAnotherRunHoldsTheOrder()
    {
        $order = $this->pendingOrder('order_unit1');
        $this->insertQueueRow($order, 'order_unit1');
        $this->stubPaymentFetch(array('status' => 'captured'));

        // updateOrder reports it did not finalise the order
        $this->runCallback($order, false);

        $this->assertEquals(0, $this->queueRowStatus($order));
    }

    // --------------------------------------------------------- webhook cron

    public function testWebhookCronKeepsRowOpenWhenAnotherRunHoldsTheOrder()
    {
        $order = $this->pendingOrder();

        $this->instance->shouldReceive('updateOrder')->once()->andReturn(false);

        $webhook = Mockery::mock('RZP_Webhook')->makePartial()->shouldAllowMockingProtectedMethods();
        $webhook->shouldReceive('getPaymentEntity')->andReturn(array('status' => 'captured'));

        $property = new ReflectionProperty('RZP_Webhook', 'razorpay');
        $property->setAccessible(true);
        $property->setValue($webhook, $this->instance);

        $this->expectException(Exception::class);

        $webhook->paymentAuthorized(array(
            'event'                => 'payment.authorized',
            'woocommerce_order_id' => $order->get_id(),
            'razorpay_payment_id'  => 'pay_unit1',
        ));
    }

    public function testWebhookCronFinishesNormallyWhenOrderFinalised()
    {
        $order = $this->pendingOrder();

        $this->instance->shouldReceive('updateOrder')->once()->andReturn(null);

        $webhook = Mockery::mock('RZP_Webhook')->makePartial()->shouldAllowMockingProtectedMethods();
        $webhook->shouldReceive('getPaymentEntity')->andReturn(array('status' => 'captured'));

        $property = new ReflectionProperty('RZP_Webhook', 'razorpay');
        $property->setAccessible(true);
        $property->setValue($webhook, $this->instance);

        $webhook->paymentAuthorized(array(
            'event'                => 'payment.authorized',
            'woocommerce_order_id' => $order->get_id(),
            'razorpay_payment_id'  => 'pay_unit1',
        ));

        $this->assertTrue(true);
    }

    // ---------------------------------------------------- verifyOrderAmount

    public function testVerifyOrderAmountFailsClosedWhenRazorpayOrderFetchFails()
    {
        $order = $this->pendingOrder('order_unit1');

        $api        = new stdClass();
        $api->order = new class
        {
            public function fetch($id)
            {
                throw new Exception('Razorpay unreachable');
            }
        };

        $this->instance->shouldReceive('getRazorpayApiInstance')->andReturn($api);

        $this->assertFalse($this->callProtected('verifyOrderAmount', array('order_unit1', $order->get_id())));
    }
}

/**
 * Answers the Razorpay SDK's HTTP calls without a network. The SDK calls Requests::request() itself, so the
 * pre_http_request filter never sees it; this replaces the transport Requests picks instead.
 */
class Rzp_Test_Razorpay_Transport implements WpOrg\Requests\Transport
{
    public static $urls = array();

    private static $body = array();

    public static function install(array $body)
    {
        self::$urls = array();
        self::$body = $body;
        self::transports(array(self::class));
    }

    public static function uninstall()
    {
        self::transports(array());
    }

    // Requests caches the transport it picked, so both lists are reset
    private static function transports(array $transports)
    {
        foreach (array('transports' => $transports, 'transport' => array()) as $name => $value)
        {
            $property = new ReflectionProperty('WpOrg\Requests\Requests', $name);
            $property->setAccessible(true);
            $property->setValue(null, $value);
        }
    }

    public function request($url, $headers = array(), $data = array(), $options = array())
    {
        self::$urls[] = $url;

        return "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n\r\n" . json_encode(self::$body);
    }

    public function request_multiple($requests, $options)
    {
        return array();
    }

    public static function test($capabilities = array())
    {
        return true;
    }
}
