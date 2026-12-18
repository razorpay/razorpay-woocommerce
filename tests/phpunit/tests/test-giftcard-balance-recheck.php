<?php

/**
 * PLUG-04: gift card balances are re-checked after payment for orders with a gift card promotion;
 * a failing order is blocked (refund/cancel/hold) before anything is debited, and blocked orders
 * are never completed. Orders without a gift card run the existing code unchanged.
 */

if (class_exists('YITH_YWGC_Gift_Card') === false)
{
    /**
     * Minimal YITH stand-in; behaviour is driven through the static $fixture.
     */
    class YITH_YWGC_Gift_Card
    {
        public static $fixture = array('exists' => true, 'balance' => 0, 'id' => 0);

        public $ID = 0;

        public function __construct($args = array())
        {
            $this->ID = self::$fixture['id'];
        }

        public function exists()
        {
            return self::$fixture['exists'];
        }

        public function get_balance()
        {
            return self::$fixture['balance'];
        }
    }
}

if (function_exists('woo_wallet') === false)
{
    /**
     * Minimal Terra Wallet (woo-wallet) stand-in; the balance is driven through $GLOBALS.
     */
    function woo_wallet()
    {
        $wallet = new class
        {
            public function get_wallet_balance($userId, $context = 'view')
            {
                return $GLOBALS['rzp_test_woo_wallet_balance'] ?? 0;
            }
        };

        return (object) array('wallet' => $wallet);
    }
}

/**
 * Razorpay payment entity stand-in: array access plus refund().
 */
class Rzp_Test_Fake_Payment implements ArrayAccess
{
    public $data;

    public $refunds = array();

    public $throwMessage = null;

    public $beforeRefund = null;

    public function __construct(array $data)
    {
        $this->data = $data;
    }

    public function offsetExists($key): bool
    {
        return isset($this->data[$key]);
    }

    #[\ReturnTypeWillChange]
    public function offsetGet($key)
    {
        return $this->data[$key];
    }

    public function offsetSet($key, $value): void
    {
        $this->data[$key] = $value;
    }

    public function offsetUnset($key): void
    {
        unset($this->data[$key]);
    }

    public function refund($attributes)
    {
        if ($this->beforeRefund !== null)
        {
            ($this->beforeRefund)();
        }

        $this->refunds[] = $attributes;

        if ($this->throwMessage !== null)
        {
            throw new Exception($this->throwMessage);
        }

        return (object) array('id' => 'rfnd_1');
    }
}

class Test_GiftCardBalanceRecheck extends WP_UnitTestCase
{
    // Verifies once()/never() expectations and counts them as assertions
    use \Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;

    private $instance;

    private $settings = array();

    public function setUp(): void
    {
        parent::setUp();

        $this->instance = Mockery::mock('WC_Razorpay')->makePartial()->shouldAllowMockingProtectedMethods();
        $this->settings = array();

        $this->instance->shouldReceive('getSetting')->andReturnUsing(function ($key)
        {
            return $this->settings[$key] ?? '';
        });

        // Defaults; tests that care set explicit expectations, which replace these
        $this->instance->shouldReceive('add_notice')->byDefault();
        $this->instance->shouldReceive('newTrackPluginInstrumentation')->andReturn(
            Mockery::mock('stdClass')->shouldReceive('rzpTrackDataLake')->getMock()
        )->byDefault();

        YITH_YWGC_Gift_Card::$fixture = array('exists' => true, 'balance' => 0, 'id' => 0);

        $GLOBALS['rzp_test_woo_wallet_balance'] = 0;
    }

    public function tearDown(): void
    {
        delete_option('woocommerce_razorpay_settings');
        remove_all_filters('pre_option_active_plugins');
        remove_all_filters('wp_redirect');
        parent::tearDown();
    }

    // ---------------------------------------------------------------- helpers

    private function callProtected($method, array $args = array())
    {
        $reflection = new ReflectionMethod('WC_Razorpay', $method);
        $reflection->setAccessible(true);

        return $reflection->invokeArgs($this->instance, $args);
    }

    private function setCheckedOrderId($orderId)
    {
        $property = new ReflectionProperty('WC_Razorpay', 'giftCardCheckedOrderId');
        $property->setAccessible(true);
        $property->setValue($this->instance, $orderId);
    }

    /**
     * The test bootstrap pins active_plugins through a pre_option filter, so extend that list.
     */
    private function activatePlugin($plugin)
    {
        add_filter('pre_option_active_plugins', function ($plugins) use ($plugin)
        {
            $plugins   = is_array($plugins) ? $plugins : array();
            $plugins[] = $plugin;

            return $plugins;
        }, 20);
    }

    private function giftCard($code, $paise)
    {
        return array('type' => 'gift_card', 'code' => $code, 'value' => $paise);
    }

    private function yithCard($exists, $balance, $postStatus = 'publish')
    {
        $this->activatePlugin('yith-woocommerce-gift-cards/init.php');

        $postId = self::factory()->post->create(array('post_status' => $postStatus));

        YITH_YWGC_Gift_Card::$fixture = array('exists' => $exists, 'balance' => $balance, 'id' => $postId);
    }

    /**
     * Pimwick tables (test DB) with one card 'GC1'. $activity = list of activity amounts (balance = SUM).
     */
    private function pimwickCard(array $activity, $active = 1)
    {
        global $wpdb;

        $this->activatePlugin('pw-woocommerce-gift-cards/pw-gift-cards.php');

        $wpdb->pimwick_gift_card          = $wpdb->prefix . 'pimwick_gift_card';
        $wpdb->pimwick_gift_card_activity = $wpdb->prefix . 'pimwick_gift_card_activity';

        $wpdb->query("CREATE TABLE IF NOT EXISTS {$wpdb->pimwick_gift_card} (pimwick_gift_card_id BIGINT PRIMARY KEY, number VARCHAR(64), active TINYINT(1) NOT NULL DEFAULT 1)");
        $wpdb->query("CREATE TABLE IF NOT EXISTS {$wpdb->pimwick_gift_card_activity} (id BIGINT AUTO_INCREMENT PRIMARY KEY, pimwick_gift_card_id BIGINT, amount DECIMAL(15,4))");
        $wpdb->query("DELETE FROM {$wpdb->pimwick_gift_card}");
        $wpdb->query("DELETE FROM {$wpdb->pimwick_gift_card_activity}");

        $wpdb->insert($wpdb->pimwick_gift_card, array('pimwick_gift_card_id' => 7, 'number' => 'GC1', 'active' => $active));

        foreach ($activity as $amount)
        {
            $wpdb->insert($wpdb->pimwick_gift_card_activity, array('pimwick_gift_card_id' => 7, 'amount' => $amount));
        }
    }

    private function failure(array $promotions)
    {
        $order = wc_create_order();

        return $this->callProtected('giftCardPromotionFailure', array(array('promotions' => $promotions), $order));
    }

    private function payment($method = 'card', $amount = 30000, $status = null, $amountRefunded = 0)
    {
        return new Rzp_Test_Fake_Payment(array(
            'id'              => 'pay_X',
            'method'          => $method,
            'amount'          => $amount,
            'amount_refunded' => $amountRefunded,
            'status'          => $status ?? (($method === 'cod') ? 'pending' : 'captured'),
        ));
    }

    private function pendingOrder($total = 1000)
    {
        $order = wc_create_order();
        $order->set_total($total);
        $order->save();

        return $order;
    }

    private function block($order, $payment)
    {
        $this->callProtected('blockGiftCardOrder', array($order->get_id(), $payment, 'gift card ending GC1 cannot cover 300'));

        return wc_get_order($order->get_id());
    }

    private function noteText($order)
    {
        return implode(' ', wp_list_pluck(wc_get_order_notes(array('order_id' => $order->get_id())), 'content'));
    }

    private function enable1cc($order)
    {
        update_option('woocommerce_razorpay_settings', array('enable_1cc' => 'yes')); // is1ccEnabled() reads the option
        $order->update_meta_data('is_magic_checkout_order', 'yes');
        $order->set_payment_method('razorpay');
        $order->save();
    }

    private function blockFlag($order)
    {
        // A representative real block reason (a balance shortfall), so message/reason assertions see a true category
        $order->update_meta_data(WC_Razorpay::GIFTCARD_BLOCKED_META, 'gift card ending GC1 cannot cover 300');
        $order->save();
    }

    /**
     * Stub the Razorpay API used by update1ccOrderWC: order fetch returns $promotions, payment fetch returns $payment.
     */
    private function stubApi(array $promotions, $payment)
    {
        $orderData = array('promotions' => $promotions, 'notes' => array(), 'line_items_total' => 0, 'shipping_fee' => 0);

        $api          = new stdClass();
        $api->order   = new class($orderData)
        {
            private $data;

            public function __construct($data)
            {
                $this->data = $data;
            }

            public function fetch($id)
            {
                return $this->data;
            }
        };
        $api->payment = new class($payment)
        {
            private $payment;

            public function __construct($payment)
            {
                $this->payment = $payment;
            }

            public function fetch($id)
            {
                return $this->payment;
            }
        };

        $this->instance->shouldReceive('getRazorpayApiInstance')->andReturn($api);
    }

    // ------------------------------------------------- re-check: YITH

    public function testYithSufficientAndExactBalancePass()
    {
        $this->yithCard(true, 500);
        $this->assertNull($this->failure(array($this->giftCard('GC1', 30000))));

        $this->yithCard(true, 300.0);
        $this->assertNull($this->failure(array($this->giftCard('GC1', 30000))));
    }

    public function testYithOnePaiseShortFails()
    {
        $this->yithCard(true, 299.99);

        $this->assertNotNull($this->failure(array($this->giftCard('GC1', 30000))));
    }

    public function testYithMissingCardFails()
    {
        $this->yithCard(false, 500);

        $this->assertNotNull($this->failure(array($this->giftCard('GC1', 30000))));
    }

    // Older YITH versions can return a trashed card; current YITH does not find it at all (covered by the missing-card test)
    public function testYithTrashedCardFails()
    {
        $this->yithCard(true, 500, 'trash');

        $this->assertNotNull($this->failure(array($this->giftCard('GC1', 30000))));
    }


    // ---------------------------------------------- re-check: Pimwick

    public function testPimwickSufficientAndExactBalancePass()
    {
        $this->pimwickCard(array('500.0000', '-200.0000')); // balance 300

        $this->assertNull($this->failure(array($this->giftCard('GC1', 30000))));
        $this->assertNull($this->failure(array($this->giftCard('GC1', 20000))));
    }

    public function testPimwickShortBalanceFails()
    {
        $this->pimwickCard(array('500.0000', '-200.0100')); // balance 299.99

        $this->assertNotNull($this->failure(array($this->giftCard('GC1', 30000))));
    }

    public function testPimwickMissingInactiveOrEmptyCardFails()
    {
        $this->pimwickCard(array('500.0000'));
        $this->assertNotNull($this->failure(array($this->giftCard('NOPE', 100))), 'missing card');

        $this->pimwickCard(array('500.0000'), 0);
        $this->assertNotNull($this->failure(array($this->giftCard('GC1', 100))), 'inactive card');

        $this->pimwickCard(array());
        $this->assertNotNull($this->failure(array($this->giftCard('GC1', 100))), 'no activity: NULL sum');
    }

    public function testNoGiftCardPluginFails()
    {
        $this->assertNotNull($this->failure(array($this->giftCard('GC1', 100))));
    }

    public function testSameCardTwiceIsCheckedAgainstTotalUse()
    {
        $this->yithCard(true, 100);

        $this->assertNull($this->failure(array($this->giftCard('GC1', 6000), $this->giftCard('GC1', 4000))));
        $this->assertNotNull($this->failure(array($this->giftCard('GC1', 6000), $this->giftCard('GC1', 6000))));
    }

    public function testSameCardInDifferentCaseOrSpacingIsOneCard()
    {
        $this->yithCard(true, 200);

        $this->assertNotNull($this->failure(array($this->giftCard('ABCD', 15000), $this->giftCard('abcd', 15000))));
        $this->assertNotNull($this->failure(array($this->giftCard('ABCD', 15000), $this->giftCard(' abcd ', 15000))));
        $this->assertNull($this->failure(array($this->giftCard('ABCD', 10000), $this->giftCard('abcd', 10000))));
    }

    public function testSecondCardInvalidFailsTheOrder()
    {
        $this->pimwickCard(array('500.0000'));

        $this->assertNotNull($this->failure(array($this->giftCard('GC1', 100), $this->giftCard('NOPE', 100))));
    }

    public function testFailureReasonMasksTheCardCode()
    {
        $this->yithCard(true, 0);

        $reason = $this->failure(array($this->giftCard('SECRET-CODE-1234', 100)));

        $this->assertStringContainsString('1234', $reason);
        $this->assertStringNotContainsString('SECRET', $reason);
    }

    public function testTerraWalletInOrderIsChecked()
    {
        $this->yithCard(true, 500);
        $wallet = array('type' => 'terra_wallet', 'code' => 'W', 'value' => 10000);

        $this->assertNotNull($this->failure(array($this->giftCard('GC1', 100), $wallet)), 'wallet plugin inactive');

        $this->activatePlugin('woo-wallet/woo-wallet.php');
        $GLOBALS['rzp_test_woo_wallet_balance'] = 99.99;
        $this->assertNotNull($this->failure(array($this->giftCard('GC1', 100), $wallet)), 'wallet short');

        $GLOBALS['rzp_test_woo_wallet_balance'] = 100;
        $this->assertNull($this->failure(array($this->giftCard('GC1', 100), $wallet)), 'wallet exact');
    }

    // ------------------------------------------------------ block states

    public function testCapturedPaymentIsRefundedAndOrderCancelled()
    {
        $order   = $this->pendingOrder();
        $payment = $this->payment('card', 30000);

        $fresh = $this->block($order, $payment);

        $this->assertCount(1, $payment->refunds);
        $this->assertSame(30000, $payment->refunds[0]['amount']);
        $this->assertEquals('cancelled', $fresh->get_status());
        $this->assertNotSame('', $fresh->get_meta(WC_Razorpay::GIFTCARD_BLOCKED_META));
        $this->assertStringContainsString('Refund Id: rfnd_1', $this->noteText($fresh));
    }

    public function testFlagIsWrittenBeforeTheRefundCall()
    {
        $order   = $this->pendingOrder();
        $payment = $this->payment();
        $flagged = null;

        $payment->beforeRefund = function () use ($order, &$flagged)
        {
            $flagged = wc_get_order($order->get_id())->get_meta(WC_Razorpay::GIFTCARD_BLOCKED_META) !== '';
        };

        $this->block($order, $payment);

        $this->assertTrue($flagged);
    }

    public function testRefundFailurePutsOrderOnHoldWithoutRetry()
    {
        $order                 = $this->pendingOrder();
        $payment               = $this->payment();
        $payment->throwMessage = 'The payment has not been captured';

        $fresh = $this->block($order, $payment);

        $this->assertCount(1, $payment->refunds);
        $this->assertEquals('on-hold', $fresh->get_status());
        $this->assertNotSame('', $fresh->get_meta(WC_Razorpay::GIFTCARD_BLOCKED_META));
        $this->assertStringContainsString('Razorpay Dashboard', $this->noteText($fresh));
    }

    public function testCodIsCancelledWithoutRefund()
    {
        $order   = $this->pendingOrder();
        $payment = $this->payment('cod');

        $fresh = $this->block($order, $payment);

        $this->assertCount(0, $payment->refunds);
        $this->assertEquals('cancelled', $fresh->get_status());
        $this->assertNotSame('', $fresh->get_meta(WC_Razorpay::GIFTCARD_BLOCKED_META));
    }

    public function testAuthorizeModeIsCancelledWithoutRefund()
    {
        $this->settings['payment_action'] = WC_Razorpay::AUTHORIZE;

        $order   = $this->pendingOrder();
        $payment = $this->payment('card', 30000, 'authorized');

        $fresh = $this->block($order, $payment);

        $this->assertCount(0, $payment->refunds);
        $this->assertEquals('cancelled', $fresh->get_status());
        $this->assertStringContainsString('do not capture', $this->noteText($fresh));
    }

    public function testOrderAlreadyCompletedInParallelGoesOnHoldWithoutRefund()
    {
        foreach (array('processing', 'completed') as $status)
        {
            $order = $this->pendingOrder();
            $order->update_status($status);
            $payment = $this->payment();

            $fresh = $this->block($order, $payment);

            $this->assertCount(0, $payment->refunds, $status);
            $this->assertEquals('on-hold', $fresh->get_status(), $status);
            $this->assertNotSame('', $fresh->get_meta(WC_Razorpay::GIFTCARD_BLOCKED_META), $status);
        }
    }

    public function testUnpaidStatusesAreRefundedAndCancelled()
    {
        // WC 3.5 (CI) does not register the draft statuses; register them so set_status keeps them
        add_filter('wc_order_statuses', function ($statuses)
        {
            return $statuses + array('wc-checkout-draft' => 'Draft', 'wc-draft' => 'Draft');
        });

        foreach (array('failed', 'checkout-draft', 'draft') as $status)
        {
            $order = $this->pendingOrder();
            $order->set_status($status);
            $order->save();
            $this->assertEquals($status, wc_get_order($order->get_id())->get_status(), "fixture $status");

            $payment = $this->payment();
            $fresh   = $this->block($order, $payment);

            $this->assertCount(1, $payment->refunds, $status);
            $this->assertEquals('cancelled', $fresh->get_status(), $status);
        }
    }

    public function testCaptureModeAuthorizedPaymentAttemptsRefundThenHolds()
    {
        $order                 = $this->pendingOrder();
        $payment               = $this->payment('card', 30000, 'authorized');
        $payment->throwMessage = 'Only captured payments can be refunded';

        $fresh = $this->block($order, $payment);

        $this->assertCount(1, $payment->refunds);
        $this->assertEquals('on-hold', $fresh->get_status());
    }

    public function testCancelledOrderPaidLateIsRefundedAndStaysCancelled()
    {
        $order = $this->pendingOrder();
        $order->update_status('cancelled');
        $payment = $this->payment();

        $fresh = $this->block($order, $payment);

        $this->assertCount(1, $payment->refunds);
        $this->assertEquals('cancelled', $fresh->get_status());
        $this->assertStringContainsString('Refund Id: rfnd_1', $this->noteText($fresh));
    }

    public function testAuthorizeSettingButCapturedPaymentIsRefunded()
    {
        $this->settings['payment_action'] = WC_Razorpay::AUTHORIZE;

        $order   = $this->pendingOrder();
        $payment = $this->payment('card', 30000, 'captured');

        $fresh = $this->block($order, $payment);

        $this->assertCount(1, $payment->refunds);
        $this->assertEquals('cancelled', $fresh->get_status());
    }

    public function testAlreadyRefundedPaymentIsNotRefundedAgain()
    {
        $order   = $this->pendingOrder();
        $payment = $this->payment('card', 30000, 'refunded', 30000);

        $fresh = $this->block($order, $payment);

        $this->assertCount(0, $payment->refunds);
        $this->assertEquals('cancelled', $fresh->get_status());
    }

    public function testPartlyRefundedPaymentRefundsOnlyTheRemainder()
    {
        $order   = $this->pendingOrder();
        $payment = $this->payment('card', 30000, 'captured', 10000);

        $this->block($order, $payment);

        $this->assertSame(20000, $payment->refunds[0]['amount']);
    }

    public function testOtherStatusesAreLeftAsIsWithoutRefund()
    {
        foreach (array('on-hold', 'refunded') as $status)
        {
            $order = $this->pendingOrder();
            $order->update_status($status);
            $payment = $this->payment();

            $fresh = $this->block($order, $payment);

            $this->assertCount(0, $payment->refunds, $status);
            $this->assertEquals($status, $fresh->get_status(), $status);
            $this->assertNotSame('', $fresh->get_meta(WC_Razorpay::GIFTCARD_BLOCKED_META), $status);
        }
    }

    public function testSecondBlockOnAlreadyBlockedOrderTakesNoAction()
    {
        $order = $this->pendingOrder();
        $this->blockFlag($order);
        $order->update_status('cancelled');
        $payment = $this->payment();

        // Run as the browser callback so the shopper message is observable
        $this->instance->shouldReceive('add_notice')->once()
            ->with('Your gift card balance was insufficient, so your order could not be placed. Any amount charged will be refunded.', 'error');
        add_filter('wp_redirect', function ($location)
        {
            throw new RuntimeException('redirect:' . $location);
        });
        remove_all_actions('woocommerce_api_razorpay');
        add_action('woocommerce_api_razorpay', function () use ($order, $payment)
        {
            $this->block($order, $payment);
        });

        try
        {
            do_action('woocommerce_api_razorpay');
            $this->fail('expected a redirect');
        }
        catch (RuntimeException $e)
        {
            $this->assertEquals('redirect:' . wc_get_cart_url(), $e->getMessage());
        }

        $fresh = wc_get_order($order->get_id());
        $this->assertCount(0, $payment->refunds);
        $this->assertEquals('cancelled', $fresh->get_status());
        $this->assertStringContainsString('already blocked, no action taken', $this->noteText($fresh));
        $this->assertStringNotContainsString('check in the Razorpay Dashboard', $this->noteText($fresh));
    }

    public function testSecondBlockWhileFirstStillPendingAsksMerchantToCheck()
    {
        $order = $this->pendingOrder();
        $this->blockFlag($order); // the first run flagged it but has not settled it (still pending)
        $payment = $this->payment();

        $fresh = $this->block($order, $payment);

        $this->assertCount(0, $payment->refunds);
        $this->assertEquals('pending', $fresh->get_status());
        $this->assertStringContainsString('check in the Razorpay Dashboard that payment pay_X was refunded', $this->noteText($fresh));
    }

    public function testRefundFailureHoldsTheOrderBeforeTelemetry()
    {
        $order                 = $this->pendingOrder();
        $payment               = $this->payment();
        $payment->throwMessage = 'gateway timeout';
        $statusAtTelemetry     = null;
        $notesAtTelemetry      = '';

        $tracker = Mockery::mock('stdClass');
        $tracker->shouldReceive('rzpTrackDataLake')->once()->andReturnUsing(function () use ($order, &$statusAtTelemetry, &$notesAtTelemetry)
        {
            $statusAtTelemetry = wc_get_order($order->get_id())->get_status();
            $notesAtTelemetry  = $this->noteText($order);
        });
        $this->instance->shouldReceive('newTrackPluginInstrumentation')->andReturn($tracker);

        $this->block($order, $payment);

        $this->assertEquals('on-hold', $statusAtTelemetry);
        $this->assertStringContainsString('Automatic refund of payment pay_X failed', $notesAtTelemetry);
    }

    public function testBrowserCallbackGetsNoticeAndCartRedirect()
    {
        $order = $this->pendingOrder();

        $this->instance->shouldReceive('add_notice')->once()
            ->with('Your gift card balance was insufficient, so your order could not be placed. Any amount charged will be refunded.', 'error');
        add_filter('wp_redirect', function ($location)
        {
            throw new RuntimeException('redirect:' . $location);
        });
        remove_all_actions('woocommerce_api_razorpay');
        add_action('woocommerce_api_razorpay', function () use ($order)
        {
            $this->block($order, $this->payment());
        });

        try
        {
            do_action('woocommerce_api_razorpay');
            $this->fail('expected a redirect');
        }
        catch (RuntimeException $e)
        {
            $this->assertEquals('redirect:' . wc_get_cart_url(), $e->getMessage());
        }

        $this->assertEquals('cancelled', wc_get_order($order->get_id())->get_status());
    }

    public function testBlockedOrderRedirectShowsTheMessageForItsStatus()
    {
        add_filter('wp_redirect', function ($location)
        {
            throw new RuntimeException('redirect:' . $location);
        });

        $cases = array(
            'cancelled' => 'Your gift card balance was insufficient, so your order could not be placed. Any amount charged will be refunded.',
            'on-hold'   => 'There is a problem with the gift card on your order. The store will contact you.',
        );

        foreach ($cases as $status => $message)
        {
            $order = $this->pendingOrder();
            $order->update_meta_data(WC_Razorpay::GIFTCARD_BLOCKED_META, 'gift card ending GC1 cannot cover 300'); // a balance block
            $order->update_status($status);

            $this->instance->shouldReceive('add_notice')->once()->with($message, 'error');

            try
            {
                $this->callProtected('redirectBlockedGiftCardShopper', array(wc_get_order($order->get_id())));
                $this->fail('expected a redirect');
            }
            catch (RuntimeException $e)
            {
                $this->assertEquals('redirect:' . wc_get_cart_url(), $e->getMessage());
            }
        }
    }

    public function testLateCallbackOnBlockedOrderGoesToCartNotThankYouPage()
    {
        add_filter('wp_redirect', function ($location)
        {
            throw new RuntimeException('redirect:' . $location);
        });

        // Blocked earlier (for example by the webhook cron): cart with notice
        $blocked = $this->pendingOrder();
        $this->blockFlag($blocked);
        $blocked->update_status('cancelled');
        $this->instance->shouldReceive('add_notice')->once()
            ->with('Your gift card balance was insufficient, so your order could not be placed. Any amount charged will be refunded.', 'error');

        try
        {
            $this->callProtected('redirectUser', array(wc_get_order($blocked->get_id())));
            $this->fail('expected a redirect');
        }
        catch (RuntimeException $e)
        {
            $this->assertEquals('redirect:' . wc_get_cart_url(), $e->getMessage());
        }

        // Not blocked: thank-you page as before
        $placed = $this->pendingOrder();
        $placed->update_status('processing');

        try
        {
            $this->callProtected('redirectUser', array(wc_get_order($placed->get_id())));
            $this->fail('expected a redirect');
        }
        catch (RuntimeException $e)
        {
            $this->assertStringContainsString('order-received', $e->getMessage());
        }
    }

    public function testWebhookOrCronGetsNoNoticeAndNoRedirect()
    {
        $order = $this->pendingOrder();

        $this->instance->shouldReceive('add_notice')->never();
        add_filter('wp_redirect', function ($location)
        {
            throw new RuntimeException('unexpected redirect');
        });

        $fresh = $this->block($order, $this->payment());

        $this->assertEquals('cancelled', $fresh->get_status());
    }

    // ------------------------------------------- update1ccOrderWC gate

    public function testOrderWithoutGiftCardRunsExistingPromotions()
    {
        $order = $this->pendingOrder();
        $this->stubApi(array(array('type' => 'offer', 'code' => 'C1', 'value' => 100)), $this->payment());

        $this->instance->shouldReceive('giftCardPromotionFailure')->never();
        $this->instance->shouldReceive('handlePromotions')->once()->andReturn(100);

        $this->assertNotFalse($this->instance->update1ccOrderWC($order, $order->get_id(), 'pay_X'));
        $this->assertSame('', wc_get_order($order->get_id())->get_meta(WC_Razorpay::GIFTCARD_BLOCKED_META));
    }

    public function testTerraOnlyOrderRunsExistingPromotionsUnchecked()
    {
        $order = $this->pendingOrder();
        $this->stubApi(array(array('type' => 'terra_wallet', 'code' => 'W', 'value' => 100)), $this->payment());

        $this->instance->shouldReceive('giftCardPromotionFailure')->never();
        $this->instance->shouldReceive('handlePromotions')->once()->andReturn(100);

        $this->instance->update1ccOrderWC($order, $order->get_id(), 'pay_X');
    }

    public function testGiftCardOrderWithBalanceRunsExistingPromotions()
    {
        $this->yithCard(true, 500);
        $order = $this->pendingOrder();
        $this->stubApi(array($this->giftCard('GC1', 30000)), $this->payment());

        $fetched = array('promotions' => array($this->giftCard('GC1', 30000)), 'notes' => array(), 'line_items_total' => 0, 'shipping_fee' => 0);
        $this->instance->shouldReceive('handlePromotions')->once()
            ->with($fetched, Mockery::type('WC_Order'), $order->get_id(), 'pay_X')
            ->andReturn(30000);

        $this->assertNotFalse($this->instance->update1ccOrderWC($order, $order->get_id(), 'pay_X'));
        $this->assertSame('', wc_get_order($order->get_id())->get_meta(WC_Razorpay::GIFTCARD_BLOCKED_META));
    }

    public function testGiftCardOrderShortBalanceIsBlockedBeforeAnyDebit()
    {
        $this->yithCard(true, 100);
        $order   = $this->pendingOrder();
        $payment = $this->payment();
        $this->stubApi(array($this->giftCard('GC1', 30000)), $payment);

        $this->instance->shouldReceive('handlePromotions')->never();

        $this->assertFalse($this->instance->update1ccOrderWC($order, $order->get_id(), 'pay_X'));

        $fresh = wc_get_order($order->get_id());
        $this->assertEquals('cancelled', $fresh->get_status());
        $this->assertCount(1, $payment->refunds);
        $this->assertStringContainsString('cannot cover', $fresh->get_meta(WC_Razorpay::GIFTCARD_BLOCKED_META));
    }

    public function testShortCardIsBlockedBeforeTheAddressStep()
    {
        $this->yithCard(true, 100);
        $order = $this->pendingOrder();
        $this->stubApi(array($this->giftCard('GC1', 30000)), $this->payment());

        // The address step can throw (for example on an email WordPress rejects), so the check must come first
        $this->instance->shouldReceive('updateOrderAddress')->never();
        $this->instance->shouldReceive('handlePromotions')->never();

        $this->assertFalse($this->instance->update1ccOrderWC($order, $order->get_id(), 'pay_X'));
        $this->assertStringContainsString('cannot cover', wc_get_order($order->get_id())->get_meta(WC_Razorpay::GIFTCARD_BLOCKED_META));
    }

    public function testUpdateFailingAfterAPassingCheckBlocksInsteadOfCompleting()
    {
        $this->yithCard(true, 500);
        $order   = $this->pendingOrder();
        $payment = $this->payment();
        $this->enable1cc($order);
        $this->stubApi(array($this->giftCard('GC1', 30000)), $payment);

        // The card passes, then the address step throws before the card is debited
        $this->instance->shouldReceive('updateOrderAddress')->once()
            ->andThrow(new WC_Data_Exception('order_invalid_billing_email', 'Invalid billing email address'));
        $this->instance->shouldReceive('handlePromotions')->never();

        $this->instance->updateOrder($order, true, '', 'pay_X', null, true);

        $fresh = wc_get_order($order->get_id());
        $this->assertEquals('cancelled', $fresh->get_status());
        $this->assertCount(1, $payment->refunds);
        $this->assertStringContainsString('before any gift card or wallet debit', $fresh->get_meta(WC_Razorpay::GIFTCARD_BLOCKED_META));
        $this->assertStringNotContainsString('Razorpay payment successful', $this->noteText($fresh));
    }

    public function testFailureInsidePromotionsBeforeAnyDebitBlocks()
    {
        $this->pimwickCard(array('500.0000'));
        $order   = $this->pendingOrder();
        $payment = $this->payment();
        $this->enable1cc($order);
        $coupon = array('type' => 'coupon', 'code' => 'SAVE10', 'value' => 1000);
        $this->stubApi(array($coupon, $this->giftCard('GC1', 30000)), $payment);

        // The coupon runs first and throws, so the card is never debited
        $this->instance->shouldReceive('applyCoupon')->once()->andThrow(new Exception('coupon failed'));
        $this->instance->shouldReceive('debitGiftCards')->never();

        $this->instance->updateOrder($order, true, '', 'pay_X', null, true);

        $fresh = wc_get_order($order->get_id());
        $this->assertEquals('cancelled', $fresh->get_status());
        $this->assertCount(1, $payment->refunds);
        $this->assertStringContainsString('before any gift card or wallet debit', $fresh->get_meta(WC_Razorpay::GIFTCARD_BLOCKED_META));
    }

    public function testFailureAfterTheDebitStartedCompletesLikeBefore()
    {
        $this->pimwickCard(array('500.0000'));
        $order   = $this->pendingOrder();
        $payment = $this->payment();
        $this->enable1cc($order);
        $coupon = array('type' => 'coupon', 'code' => 'SAVE10', 'value' => 1000);
        $this->stubApi(array($this->giftCard('GC1', 30000), $coupon), $payment);

        // The card is debited, then the coupon throws: refunding now would leave the shopper without the debited balance
        $this->instance->shouldReceive('debitGiftCards')->once();
        $this->instance->shouldReceive('applyCoupon')->once()->andThrow(new Exception('coupon failed'));

        $this->instance->updateOrder($order, true, '', 'pay_X', null, true);

        $fresh = wc_get_order($order->get_id());
        $this->assertCount(0, $payment->refunds);
        $this->assertSame('', $fresh->get_meta(WC_Razorpay::GIFTCARD_BLOCKED_META));
        $this->assertStringContainsString('Razorpay payment successful', $this->noteText($fresh));
    }

    public function testExceptionInTheCheckBlocksTheOrder()
    {
        $order   = $this->pendingOrder();
        $payment = $this->payment();
        $this->stubApi(array($this->giftCard('GC1', 30000)), $payment);

        $this->instance->shouldReceive('giftCardPromotionFailure')->andThrow(new Error('plugin error'));
        $this->instance->shouldReceive('handlePromotions')->never();

        $this->assertFalse($this->instance->update1ccOrderWC($order, $order->get_id(), 'pay_X'));
        $this->assertEquals('cancelled', wc_get_order($order->get_id())->get_status());
        $this->assertCount(1, $payment->refunds);
        $this->assertStringContainsString('gift card check error', wc_get_order($order->get_id())->get_meta(WC_Razorpay::GIFTCARD_BLOCKED_META));
    }

    public function testSecondCardInvalidBlocksBeforeAnyDebit()
    {
        $this->pimwickCard(array('500.0000'));
        $order = $this->pendingOrder();
        $this->stubApi(array($this->giftCard('GC1', 100), $this->giftCard('NOPE', 100)), $this->payment());

        $this->instance->shouldReceive('handlePromotions')->never();

        $this->assertFalse($this->instance->update1ccOrderWC($order, $order->get_id(), 'pay_X'));
        $this->assertStringContainsString('ending NOPE cannot cover', wc_get_order($order->get_id())->get_meta(WC_Razorpay::GIFTCARD_BLOCKED_META));
    }

    public function testShortWalletInGiftCardOrderBlocksBeforeAnyDebit()
    {
        $this->yithCard(true, 500);
        $this->activatePlugin('woo-wallet/woo-wallet.php');
        $GLOBALS['rzp_test_woo_wallet_balance'] = 10;

        $order = $this->pendingOrder();
        $this->stubApi(array($this->giftCard('GC1', 100), array('type' => 'terra_wallet', 'code' => 'W', 'value' => 5000)), $this->payment());

        $this->instance->shouldReceive('handlePromotions')->never();

        $this->assertFalse($this->instance->update1ccOrderWC($order, $order->get_id(), 'pay_X'));
        $this->assertStringContainsString('Terra Wallet balance', wc_get_order($order->get_id())->get_meta(WC_Razorpay::GIFTCARD_BLOCKED_META));
    }

    // A card whose exclusive lock this request does not hold is reported (masked); one it holds is not
    public function testUnlockedGiftCardIsReportedWithMaskedCodeAndClearsOnceLocked()
    {
        $data = array('promotions' => array($this->giftCard('SECRET-CODE-1234', 100)));

        $reason = $this->callProtected('unlockedGiftCard', array($data));
        $this->assertStringContainsString('1234', $reason);
        $this->assertStringNotContainsString('SECRET', $reason);
        $this->assertStringContainsString('could not be locked', $reason);

        // Claiming the card's lock (same name the guard checks) clears the failure
        $lockName = $this->callProtected('giftCardLockName', array('secret-code-1234'));
        $this->assertTrue($this->instance->acquireLock($lockName));

        $this->assertNull($this->callProtected('unlockedGiftCard', array($data)));
    }

    // Fail closed: when the per-card lock could not be obtained (claim gave up waiting), a gift card order with
    // plenty of balance is still blocked and refunded, never debited, so two orders cannot spend one card
    public function testGiftCardOrderWithoutItsLockIsBlockedBeforeAnyDebit()
    {
        $this->yithCard(true, 500); // balance covers the 300 redemption; the block is only about the missing lock
        $order   = $this->pendingOrder();
        $payment = $this->payment();
        $this->stubApi(array($this->giftCard('GC1', 30000)), $payment);

        // The lock claim could not get the card lock and returned without it (no lock held by this request)
        $this->instance->shouldReceive('claimPromotionLocks')->once()->andReturnNull();
        $this->instance->shouldReceive('handlePromotions')->never();

        $this->assertFalse($this->instance->update1ccOrderWC($order, $order->get_id(), 'pay_X'));

        $fresh = wc_get_order($order->get_id());
        $this->assertEquals('cancelled', $fresh->get_status());
        $this->assertCount(1, $payment->refunds);
        $this->assertStringContainsString('could not be locked', $fresh->get_meta(WC_Razorpay::GIFTCARD_BLOCKED_META));
    }

    // ---------------------------------------------- lock-name consistency

    // The name used to check a card's lock is held must be the exact name claimPromotionLocks claims, in every case
    // and spacing, or the check would guard a different name than was locked and protect nothing.
    public function testGiftCardLockNameIsStableAndMatchesTheClaimedLock()
    {
        $base = $this->callProtected('giftCardLockName', array('GC1'));

        foreach (array('gc1', ' GC1 ', "GC1\t", 'Gc1') as $variant)
        {
            $this->assertSame($base, $this->callProtected('giftCardLockName', array($variant)), $variant);
        }

        // promotionLockNames (what claimPromotionLocks claims) must produce exactly that name for the card
        $names = $this->callProtected('promotionLockNames', array(array('promotions' => array($this->giftCard('GC1', 100)))));
        $this->assertSame(array($base), $names);

        // Different codes get different locks
        $this->assertNotSame($base, $this->callProtected('giftCardLockName', array('GC2')));
    }

    // ------------------------------------------------- unlockedGiftCard matrix

    public function testUnlockedGiftCardIsNullWithoutAnyGiftCard()
    {
        $this->assertNull($this->callProtected('unlockedGiftCard', array(array('promotions' => array()))));
        $this->assertNull($this->callProtected('unlockedGiftCard', array(array())));
        $this->assertNull($this->callProtected('unlockedGiftCard', array(array('promotions' => array(
            array('type' => 'coupon', 'code' => 'SAVE10', 'value' => 100),
            array('type' => 'terra_wallet', 'code' => 'W', 'value' => 100),
        )))));
    }

    public function testUnlockedGiftCardIsNullWhenEveryCardIsLocked()
    {
        $this->instance->acquireLock($this->callProtected('giftCardLockName', array('GC1')));
        $this->instance->acquireLock($this->callProtected('giftCardLockName', array('GC2')));

        $data = array('promotions' => array($this->giftCard('GC1', 100), $this->giftCard('GC2', 100)));
        $this->assertNull($this->callProtected('unlockedGiftCard', array($data)));
    }

    public function testUnlockedGiftCardFlagsTheUnlockedCardAmongLockedOnes()
    {
        $this->instance->acquireLock($this->callProtected('giftCardLockName', array('GC1')));
        // GC2 is deliberately left unlocked

        $data   = array('promotions' => array($this->giftCard('GC1', 100), $this->giftCard('GC2', 100)));
        $reason = $this->callProtected('unlockedGiftCard', array($data));

        $this->assertNotNull($reason);
        $this->assertStringContainsString('GC2', $reason);
        $this->assertStringNotContainsString('GC1', $reason);
    }

    // A card locked as 'gc1' covers the same card written 'GC1' or ' Gc1 ' in the order: one card, one lock
    public function testUnlockedGiftCardTreatsCaseAndSpacingAsTheSameLockedCard()
    {
        $this->instance->acquireLock($this->callProtected('giftCardLockName', array('gc1')));

        $data = array('promotions' => array($this->giftCard('GC1', 100), $this->giftCard(' Gc1 ', 100)));
        $this->assertNull($this->callProtected('unlockedGiftCard', array($data)));
    }

    // An empty or whitespace-only code is never locked (claim skips it) and cannot name a real card, so the lock
    // check skips it too — the balance re-check is what rejects such a malformed promotion
    public function testUnlockedGiftCardSkipsEmptyOrWhitespaceCode()
    {
        $data = array('promotions' => array($this->giftCard('', 100), $this->giftCard('   ', 100)));
        $this->assertNull($this->callProtected('unlockedGiftCard', array($data)));
    }

    // Short codes must mask without error (substr of the last 4 of a 2-char code is the whole code)
    public function testUnlockedGiftCardMasksShortCodesSafely()
    {
        $reason = $this->callProtected('unlockedGiftCard', array(array('promotions' => array($this->giftCard('AB', 100)))));

        $this->assertStringContainsString('AB', $reason);
        $this->assertStringContainsString('could not be locked', $reason);
    }

    // The very first unlocked card short-circuits: a later card being locked does not matter
    public function testUnlockedGiftCardReturnsOnTheFirstUnlockedCard()
    {
        $this->instance->acquireLock($this->callProtected('giftCardLockName', array('GC2')));

        $data   = array('promotions' => array($this->giftCard('GC1', 100), $this->giftCard('GC2', 100)));
        $reason = $this->callProtected('unlockedGiftCard', array($data));

        $this->assertStringContainsString('GC1', $reason);
    }

    // --------------------------------------- ownsLock: database-verified ownership

    // A lock that expired and was taken over by another order must not pass: the row now carries a different expiry
    // than this request stored, so the stale local record no longer means we own it.
    public function testTakenOverLockNoLongerPasses()
    {
        $lockName = $this->callProtected('giftCardLockName', array('GC1'));
        $this->assertTrue($this->instance->acquireLock($lockName));

        $data = array('promotions' => array($this->giftCard('GC1', 100)));
        $this->assertNull($this->callProtected('unlockedGiftCard', array($data)), 'owned');

        // Another request takes the lock over: the row now holds a different (future) expiry
        global $wpdb;
        $wpdb->update($wpdb->options, array('option_value' => (string) (time() + 999)), array('option_name' => 'rzp_wc_lock_' . $lockName));

        $reason = $this->callProtected('unlockedGiftCard', array($data));
        $this->assertNotNull($reason, 'taken over');
        $this->assertStringContainsString('could not be locked', $reason);
    }

    // A lock whose own expiry has passed must not pass: an expired row can be taken over at any moment, so it is
    // not safe to debit under it even though no one has taken it yet.
    public function testExpiredLockNoLongerPasses()
    {
        $lockName = $this->callProtected('giftCardLockName', array('GC1'));
        $this->assertTrue($this->instance->acquireLock($lockName));

        global $wpdb;
        $expired = (string) (time() - 1);
        $wpdb->update($wpdb->options, array('option_value' => $expired), array('option_name' => 'rzp_wc_lock_' . $lockName));
        // Match our stored copy to the expired value, so this is our-own-expired, not a takeover
        $held = new ReflectionProperty('WC_Razorpay', 'heldLocks');
        $held->setAccessible(true);
        $held->setValue($this->instance, array($lockName => $expired));

        $this->assertFalse($this->instance->ownsLock($lockName));
        $this->assertNotNull($this->callProtected('unlockedGiftCard', array(array('promotions' => array($this->giftCard('GC1', 100))))));
    }

    // ownsLock is false when the row was released or cron-cleared under us
    public function testOwnsLockFalseWhenRowRemoved()
    {
        $lockName = $this->callProtected('giftCardLockName', array('GC1'));
        $this->assertTrue($this->instance->acquireLock($lockName));
        $this->assertTrue($this->instance->ownsLock($lockName));

        global $wpdb;
        $wpdb->delete($wpdb->options, array('option_name' => 'rzp_wc_lock_' . $lockName));

        $this->assertFalse($this->instance->ownsLock($lockName));
    }

    // ------------------------------------------- reassertLock: verify + renew

    private function lockValue($name)
    {
        global $wpdb;

        return $wpdb->get_var($wpdb->prepare("SELECT option_value FROM $wpdb->options WHERE option_name = %s", 'rzp_wc_lock_' . $name));
    }

    // Renews when still owned, even when called in the same second it was claimed (the expiry must still move so the
    // conditional update does not read an unchanged row as a takeover)
    public function testReassertLockRenewsWhenStillOwnedInTheSameSecond()
    {
        $name = 'promo_reassert';
        $this->assertTrue($this->instance->acquireLock($name, 60));
        $before = (int) $this->lockValue($name);

        $this->assertTrue($this->instance->reassertLock($name, 60));

        $this->assertGreaterThan($before, (int) $this->lockValue($name), 'expiry moved forward');
    }

    public function testReassertLockFailsWhenTakenOverOrGoneOrNeverHeld()
    {
        $name = 'promo_reassert2';
        $this->assertTrue($this->instance->acquireLock($name, 60));

        // Taken over: the row now carries another request's expiry
        global $wpdb;
        $wpdb->update($wpdb->options, array('option_value' => (string) (time() + 999)), array('option_name' => 'rzp_wc_lock_' . $name));
        $this->assertFalse($this->instance->reassertLock($name, 60), 'taken over');

        // Never held by this request
        $this->assertFalse((new WC_Razorpay(false))->reassertLock('promo_never', 60), 'never held');

        // Row removed under us
        $name3 = 'promo_reassert3';
        $this->assertTrue($this->instance->acquireLock($name3, 60));
        $wpdb->delete($wpdb->options, array('option_name' => 'rzp_wc_lock_' . $name3));
        $this->assertFalse($this->instance->reassertLock($name3, 60), 'row gone');
    }

    // reassertGiftCardLocks renews every held card lock and flags the first one taken over
    public function testReassertGiftCardLocksRenewsHeldAndFlagsTakenOver()
    {
        $this->instance->acquireLock($this->callProtected('giftCardLockName', array('GC1')), 60);
        $this->instance->acquireLock($this->callProtected('giftCardLockName', array('GC2')), 60);

        $data = array('promotions' => array($this->giftCard('GC1', 100), $this->giftCard('GC2', 100)));
        $this->assertNull($this->callProtected('reassertGiftCardLocks', array($data)), 'both held');

        // GC2 is taken over between calls
        global $wpdb;
        $wpdb->update($wpdb->options, array('option_value' => (string) (time() + 999)), array('option_name' => 'rzp_wc_lock_' . $this->callProtected('giftCardLockName', array('GC2'))));

        $reason = $this->callProtected('reassertGiftCardLocks', array($data));
        $this->assertStringContainsString('GC2', $reason);
        $this->assertStringContainsString('could not be locked', $reason);
    }

    // The TOCTOU the second review raised: the gate passes, then the lock is taken over during the (slow) address
    // step, and the pre-debit reassert catches it — the order is blocked and refunded, the card never debited.
    public function testLockTakenOverDuringTheAddressStepBlocksBeforeDebit()
    {
        $this->yithCard(true, 5000); // ample balance: only the lost lock can stop this order
        $order   = $this->pendingOrder();
        $payment = $this->payment();
        $this->enable1cc($order);
        $this->stubApi(array($this->giftCard('GC1', 30000)), $payment);

        $lockName = $this->callProtected('giftCardLockName', array('GC1'));

        // The claim acquires the lock, so the early gate passes
        $this->instance->shouldReceive('claimPromotionLocks')->once()->andReturnUsing(function () use ($lockName)
        {
            $this->instance->acquireLock($lockName, 60);
        });

        // During the address step another order takes the lock over (rewrites the row with its own expiry)
        $this->instance->shouldReceive('updateOrderAddress')->once()->andReturnUsing(function () use ($lockName)
        {
            global $wpdb;
            $wpdb->update($wpdb->options, array('option_value' => (string) (time() + 999)), array('option_name' => 'rzp_wc_lock_' . $lockName));
        });

        // The debit must never run
        $this->instance->shouldReceive('handlePromotions')->never();

        $this->instance->updateOrder($order, true, '', 'pay_X', null, true);

        $fresh = wc_get_order($order->get_id());
        $this->assertEquals('cancelled', $fresh->get_status());
        $this->assertCount(1, $payment->refunds);
        $this->assertStringContainsString('could not be locked', $fresh->get_meta(WC_Razorpay::GIFTCARD_BLOCKED_META));
        $this->assertStringNotContainsString('Razorpay payment successful', $this->noteText($fresh));
    }

    // ---------------------------------- lock-contention block: accurate messaging

    public function testIsLockContentionBlockDistinguishesTheReasons()
    {
        $order = $this->pendingOrder();

        $order->update_meta_data(WC_Razorpay::GIFTCARD_BLOCKED_META, 'gift card ending GC1 ' . WC_Razorpay::GIFTCARD_LOCK_FAILURE);
        $order->save();
        $this->assertTrue($this->callProtected('isLockContentionBlock', array(wc_get_order($order->get_id()))));
        $this->assertFalse($this->callProtected('isCouponBlock', array(wc_get_order($order->get_id()))));

        $order->update_meta_data(WC_Razorpay::GIFTCARD_BLOCKED_META, 'gift card ending GC1 cannot cover 300');
        $order->save();
        $this->assertFalse($this->callProtected('isLockContentionBlock', array(wc_get_order($order->get_id()))), 'balance block');

        $order->update_meta_data(WC_Razorpay::GIFTCARD_BLOCKED_META, 'coupon once has reached its usage limit');
        $order->save();
        $this->assertFalse($this->callProtected('isLockContentionBlock', array(wc_get_order($order->get_id()))), 'coupon block');
    }

    // The Razorpay refund note must not claim an insufficient balance for a lock-contention block (the balance was ample)
    public function testLockContentionBlockRefundReasonIsNotBalanceInsufficient()
    {
        $order   = $this->pendingOrder();
        $payment = $this->payment('card', 30000);

        $this->callProtected('blockGiftCardOrder', array($order->get_id(), $payment, 'gift card ending GC1 ' . WC_Razorpay::GIFTCARD_LOCK_FAILURE));

        $this->assertCount(1, $payment->refunds);
        $this->assertSame('Gift card locked by another order', $payment->refunds[0]['notes']['reason']);
        $this->assertEquals('cancelled', wc_get_order($order->get_id())->get_status());
    }

    // A balance block still reports the balance reason (unchanged)
    public function testBalanceBlockRefundReasonUnchanged()
    {
        $order   = $this->pendingOrder();
        $payment = $this->payment('card', 30000);

        $this->callProtected('blockGiftCardOrder', array($order->get_id(), $payment, 'gift card ending GC1 cannot cover 300'));

        $this->assertSame('Gift card balance insufficient', $payment->refunds[0]['notes']['reason']);
    }

    // Blocks that are not balance, coupon or lock (Terra Wallet, order-update error) must NOT be reported as a
    // balance shortfall on the refund — they get a neutral reason
    public function testOtherBlocksDoNotReportABalanceShortfall()
    {
        $cases = array(
            'Terra Wallet balance cannot cover 500',
            'Terra Wallet plugin is not active',
            'order update failed before any gift card or wallet debit: email rejected',
            'gift card check error: plugin fatal',
        );

        foreach ($cases as $reason)
        {
            $order   = $this->pendingOrder();
            $payment = $this->payment('card', 30000);

            $this->callProtected('blockGiftCardOrder', array($order->get_id(), $payment, $reason));

            $this->assertSame('Promotion could not be applied', $payment->refunds[0]['notes']['reason'], $reason);
            $this->assertEquals('other', $this->callProtected('blockCategory', array(wc_get_order($order->get_id()))), $reason);
        }
    }

    // The shopper message for an 'other' block does not claim an insufficient gift-card balance either
    public function testOtherBlockShopperMessageIsNeutral()
    {
        add_filter('wp_redirect', function ($location)
        {
            throw new RuntimeException('redirect:' . $location);
        });

        $order = $this->pendingOrder();
        $order->update_meta_data(WC_Razorpay::GIFTCARD_BLOCKED_META, 'Terra Wallet balance cannot cover 500');
        $order->save();
        $order->update_status('cancelled');

        $this->instance->shouldReceive('add_notice')->once()
            ->with('Your order could not be placed. Any amount charged will be refunded.', 'error');

        try
        {
            $this->callProtected('redirectBlockedGiftCardShopper', array(wc_get_order($order->get_id())));
            $this->fail('expected a redirect');
        }
        catch (RuntimeException $e)
        {
            $this->assertEquals('redirect:' . wc_get_cart_url(), $e->getMessage());
        }
    }

    // The shopper is told the card was in use (and to retry), not that their balance was insufficient
    public function testLockContentionShopperMessageInvitesRetry()
    {
        add_filter('wp_redirect', function ($location)
        {
            throw new RuntimeException('redirect:' . $location);
        });

        $order = $this->pendingOrder();
        $order->update_meta_data(WC_Razorpay::GIFTCARD_BLOCKED_META, 'gift card ending GC1 ' . WC_Razorpay::GIFTCARD_LOCK_FAILURE);
        $order->save();
        $order->update_status('cancelled');

        $this->instance->shouldReceive('add_notice')->once()
            ->with('Your gift card was being used by another order, so your order could not be placed. Any amount charged will be refunded. Please try again.', 'error');

        try
        {
            $this->callProtected('redirectBlockedGiftCardShopper', array(wc_get_order($order->get_id())));
            $this->fail('expected a redirect');
        }
        catch (RuntimeException $e)
        {
            $this->assertEquals('redirect:' . wc_get_cart_url(), $e->getMessage());
        }
    }

    // The pre-debit block reuses the payment fetched earlier in the request, so the automatic refund still runs even
    // if a fresh fetch would fail (Razorpay 5xx/timeout): the order is refunded and cancelled, not held for manual refund.
    public function testPreDebitBlockReusesTheFetchedPaymentSoRefundStillRuns()
    {
        $this->yithCard(true, 5000);
        $order   = $this->pendingOrder();
        $payment = $this->payment('card', 30000);
        $this->enable1cc($order);

        $lockName  = $this->callProtected('giftCardLockName', array('GC1'));
        $orderData = array('promotions' => array($this->giftCard('GC1', 30000)), 'notes' => array(), 'line_items_total' => 0, 'shipping_fee' => 0);

        // payment->fetch succeeds once (the fetch before the debit) and throws on any later call
        $api        = new stdClass();
        $api->order = new class($orderData)
        {
            private $data;
            public function __construct($data) { $this->data = $data; }
            public function fetch($id) { return $this->data; }
        };
        $api->payment = new class($payment)
        {
            private $payment;
            private $calls = 0;
            public function __construct($payment) { $this->payment = $payment; }
            public function fetch($id)
            {
                if (++$this->calls > 1)
                {
                    throw new Exception('Razorpay 503 on re-fetch');
                }

                return $this->payment;
            }
        };
        $this->instance->shouldReceive('getRazorpayApiInstance')->andReturn($api);

        $this->instance->shouldReceive('claimPromotionLocks')->once()->andReturnUsing(function () use ($lockName)
        {
            $this->instance->acquireLock($lockName, 60);
        });
        $this->instance->shouldReceive('updateOrderAddress')->once()->andReturnUsing(function () use ($lockName)
        {
            global $wpdb;
            $wpdb->update($wpdb->options, array('option_value' => (string) (time() + 999)), array('option_name' => 'rzp_wc_lock_' . $lockName));
        });
        $this->instance->shouldReceive('handlePromotions')->never();

        $this->instance->updateOrder($order, true, '', 'pay_X', null, true);

        $fresh = wc_get_order($order->get_id());
        $this->assertEquals('cancelled', $fresh->get_status(), 'refunded automatically, not held');
        $this->assertCount(1, $payment->refunds);
        $this->assertSame('Gift card locked by another order', $payment->refunds[0]['notes']['reason']);
    }

    // ------------------------------------------------- integration: partial lock

    // When only one of two cards in an order could be locked, the order is blocked before any debit: naming the
    // unlocked card, refunding, and never calling handlePromotions
    public function testOrderWithOnlyOneOfTwoCardsLockedIsBlockedBeforeAnyDebit()
    {
        $order   = $this->pendingOrder();
        $payment = $this->payment();
        $this->stubApi(array($this->giftCard('GC1', 100), $this->giftCard('GC2', 100)), $payment);

        // Claim ran but could only get GC1's lock; GC2 stays unlocked
        $this->instance->shouldReceive('claimPromotionLocks')->once()->andReturnUsing(function ()
        {
            $this->instance->acquireLock($this->callProtected('giftCardLockName', array('GC1')));
        });
        $this->instance->shouldReceive('giftCardPromotionFailure')->never(); // blocked before the balance check
        $this->instance->shouldReceive('handlePromotions')->never();

        $this->assertFalse($this->instance->update1ccOrderWC($order, $order->get_id(), 'pay_X'));

        $fresh = wc_get_order($order->get_id());
        $this->assertEquals('cancelled', $fresh->get_status());
        $this->assertCount(1, $payment->refunds);
        $this->assertStringContainsString('GC2', $fresh->get_meta(WC_Razorpay::GIFTCARD_BLOCKED_META));
    }

    // The lock-failure block path must survive a Razorpay 5xx/timeout on the payment fetch: the order is still
    // blocked and held for a manual refund, never left completable by an unhandled exception.
    public function testLockFailureBlocksEvenWhenThePaymentFetchThrows()
    {
        $order     = $this->pendingOrder();
        $orderData = array('promotions' => array($this->giftCard('GC1', 30000)), 'notes' => array(), 'line_items_total' => 0, 'shipping_fee' => 0);

        $api        = new stdClass();
        $api->order = new class($orderData)
        {
            private $data;
            public function __construct($data) { $this->data = $data; }
            public function fetch($id) { return $this->data; }
        };
        $api->payment = new class
        {
            public function fetch($id) { throw new Exception('Razorpay 503'); }
        };
        $this->instance->shouldReceive('getRazorpayApiInstance')->andReturn($api);

        // The card lock could not be obtained, and the payment cannot be fetched to refund
        $this->instance->shouldReceive('claimPromotionLocks')->once()->andReturnNull();
        $this->instance->shouldReceive('handlePromotions')->never();

        $this->assertFalse($this->instance->update1ccOrderWC($order, $order->get_id(), 'pay_X'));

        $fresh = wc_get_order($order->get_id());
        $this->assertTrue($this->instance->isGiftCardOrderBlocked($fresh));
        $this->assertFalse($fresh->is_paid());
        $this->assertEquals('on-hold', $fresh->get_status());
        $this->assertStringContainsString('could not be fetched', $this->noteText($fresh));
    }

    // ------------------------------------------ real concurrency (end to end)

    // The double-spend scenario itself: another order is mid-flight holding the card's real lock. This order's
    // genuine claim waits, gives up (PROMOTION_LOCK_WAIT), and finds it still does not hold the lock, so it blocks
    // and refunds instead of debiting — even though the card balance is ample. The other order's lock is untouched.
    // (Exercises the real lock wait, so it is intentionally slow; group 'slow'.)
    //
    // @group slow
    public function testConcurrentOrderHoldingTheCardLockBlocksThisOrderBeforeAnyDebit()
    {
        $this->yithCard(true, 5000); // ample balance: only the missing lock can stop this order

        // A separate request (another order) holds the card lock, as if it were mid-debit
        $other    = new WC_Razorpay(false);
        $lockName = $this->callProtected('giftCardLockName', array('GC1'));
        $this->assertTrue($other->acquireLock($lockName));

        $order   = $this->pendingOrder();
        $payment = $this->payment();
        $this->stubApi(array($this->giftCard('GC1', 30000)), $payment);

        // Real claimPromotionLocks here: it will wait for the held lock, give up, and proceed without it
        $this->instance->shouldReceive('handlePromotions')->never();

        $this->assertFalse($this->instance->update1ccOrderWC($order, $order->get_id(), 'pay_X'));

        $fresh = wc_get_order($order->get_id());
        $this->assertEquals('cancelled', $fresh->get_status());
        $this->assertCount(1, $payment->refunds);
        $this->assertStringContainsString('could not be locked', $fresh->get_meta(WC_Razorpay::GIFTCARD_BLOCKED_META));

        // The in-flight order still owns its lock; this order neither stole nor released it
        global $wpdb;
        $this->assertNotNull($wpdb->get_var($wpdb->prepare("SELECT option_value FROM $wpdb->options WHERE option_name = %s", 'rzp_wc_lock_' . $lockName)));
    }

    public function testGuardOffRunsExistingPromotionsEvenWhenShort()
    {
        $this->settings['giftcard_balance_guard'] = 'no';
        $this->yithCard(true, 100);
        $order = $this->pendingOrder();
        $this->stubApi(array($this->giftCard('GC1', 30000)), $this->payment());

        $this->instance->shouldReceive('giftCardPromotionFailure')->never();
        $this->instance->shouldReceive('handlePromotions')->once()->andReturn(30000);

        $this->instance->update1ccOrderWC($order, $order->get_id(), 'pay_X');

        $this->assertSame('', wc_get_order($order->get_id())->get_meta(WC_Razorpay::GIFTCARD_BLOCKED_META));
    }


    public function testGuardSettingThroughRealSettings()
    {
        update_option('woocommerce_razorpay_settings', array('key_id' => 'k'));
        $this->assertTrue((new WC_Razorpay(false))->isGiftCardGuardEnabled(), 'not saved yet');

        update_option('woocommerce_razorpay_settings', array('giftcard_balance_guard' => 'yes'));
        $this->assertTrue((new WC_Razorpay(false))->isGiftCardGuardEnabled(), 'yes');

        update_option('woocommerce_razorpay_settings', array('giftcard_balance_guard' => 'no'));
        $this->assertFalse((new WC_Razorpay(false))->isGiftCardGuardEnabled(), 'no');
    }

    // ---------------------------------------------------- updateOrder

    public function testBlockedOrderIsNeverCompletedWhateverItsStatus()
    {
        $this->settings['giftcard_balance_guard'] = 'no'; // the guard on blocked orders ignores the kill switch

        foreach (array('pending', 'cancelled', 'on-hold', 'failed') as $status)
        {
            $order = $this->pendingOrder();
            $this->enable1cc($order);
            $order->update_status($status);
            $this->blockFlag($order);

            $this->instance->updateOrder($order, true, '', 'pay_X', null, true);

            $fresh = wc_get_order($order->get_id());
            $this->assertEquals($status, $fresh->get_status(), $status);
            $this->assertStringNotContainsString('Razorpay payment successful', $this->noteText($fresh), $status);
        }
    }

    public function testBlockedOrderIsNotFlippedToFailed()
    {
        $order = $this->pendingOrder();
        $order->update_status('cancelled');
        $this->blockFlag($order);

        $this->instance->updateOrder($order, false, 'failed', 'pay_X', null, true);

        $this->assertEquals('cancelled', wc_get_order($order->get_id())->get_status());
    }


    public function testUpdateOrderStopsWhenUpdate1ccBlocked()
    {
        $order = $this->pendingOrder();
        $this->enable1cc($order);

        $this->instance->shouldReceive('update1ccOrderWC')->once()->andReturn(false);

        $this->instance->updateOrder($order, true, '', 'pay_X', null, true);

        $fresh = wc_get_order($order->get_id());
        $this->assertEquals('pending', $fresh->get_status());
        $this->assertStringNotContainsString('Razorpay payment successful', $this->noteText($fresh));
    }

    public function testConcurrentBlockStopsCompletion()
    {
        $order = $this->pendingOrder();
        $this->enable1cc($order);

        // This run checked the order and passed; a concurrent run blocked it meanwhile
        $this->instance->shouldReceive('update1ccOrderWC')->once()->andReturnUsing(function () use ($order)
        {
            $this->setCheckedOrderId($order->get_id());
            $this->blockFlag(wc_get_order($order->get_id()));

            return null;
        });

        $this->instance->updateOrder($order, true, '', 'pay_X', null, true);

        $fresh = wc_get_order($order->get_id());
        $this->assertEquals('pending', $fresh->get_status());
        $this->assertStringNotContainsString('Razorpay payment successful', $this->noteText($fresh));
    }

    public function testCheckedGiftCardOrderThatPassedCompletes()
    {
        $order = $this->pendingOrder();
        $this->enable1cc($order);

        $this->instance->shouldReceive('update1ccOrderWC')->once()->andReturnUsing(function () use ($order)
        {
            $this->setCheckedOrderId($order->get_id());

            return null;
        });

        $this->instance->updateOrder($order, true, '', 'pay_X', null, true);

        $this->assertStringContainsString('Razorpay payment successful', $this->noteText(wc_get_order($order->get_id())));
    }

    public function testAnotherOrdersBlockDoesNotStopThisOrder()
    {
        $other = $this->pendingOrder();
        $this->blockFlag($other);
        $this->setCheckedOrderId($other->get_id());

        $order = $this->pendingOrder();
        $this->enable1cc($order);
        $this->instance->shouldReceive('update1ccOrderWC')->once()->andReturn(null);

        $this->instance->updateOrder($order, true, '', 'pay_X', null, true);

        $this->assertStringContainsString('Razorpay payment successful', $this->noteText(wc_get_order($order->get_id())));
    }

    public function testExceptionWithoutBlockStillCompletesLikeBefore()
    {
        $order = $this->pendingOrder();
        $this->enable1cc($order);

        $this->instance->shouldReceive('update1ccOrderWC')->once()->andThrow(new Exception('api timeout'));

        $this->instance->updateOrder($order, true, '', 'pay_X', null, true);

        $this->assertStringContainsString('Razorpay payment successful', $this->noteText(wc_get_order($order->get_id())));
    }


    // ------------------------------------------------------ prepay COD

    public function testPrepayCodRefusesBlockedOrderBeforeChangingIt()
    {
        update_option('woocommerce_razorpay_settings', array('key_id' => 'rzp_test_key', 'key_secret' => 'test_secret'));

        $order = $this->pendingOrder();
        $order->update_meta_data('is_magic_checkout_order', 'yes');
        $order->update_meta_data('razorpay_order_id_1cc' . $order->get_id(), 'order_TEST');
        $order->update_status('on-hold');
        $this->blockFlag($order);

        $request = new WP_REST_Request('POST', '/1cc/v1/cod/order/prepay');
        $request->set_param('woocommerce_order_id', $order->get_id());
        $request->set_param('razorpay_payment_id', 'pay_X');
        $request->set_param('razorpay_order_id', 'order_TEST');
        $request->set_param('razorpay_signature', hash_hmac('sha256', 'order_TEST|pay_X', 'test_secret'));
        $request->set_param('razorpay_offer', 0);

        $response = prepayCODOrder($request);

        $this->assertEquals(400, $response->get_status());
        $this->assertEquals('woocommerce_order_gift_card_blocked', $response->get_data()['code']);
        $this->assertEquals('on-hold', wc_get_order($order->get_id())->get_status());
    }
}
