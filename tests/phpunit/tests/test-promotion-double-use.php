<?php

/**
 * WOO-R04: a coupon or gift card is checked when it is applied in Magic Checkout and only counted or debited
 * after payment, so two orders could both be paid with a promotion that covers one. After payment:
 *  - orders that share a gift card or a usage-limited coupon are checked and finalised one at a time,
 *  - an order whose coupon has reached its usage limit in the meantime is blocked and refunded.
 */
class Rzp_Test_Promotion_Payment implements ArrayAccess
{
    public $data;

    public $refunds = array();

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
        $this->refunds[] = $attributes;

        return (object) array('id' => 'rfnd_1');
    }
}

class Test_Promotion_Double_Use extends WP_UnitTestCase
{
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

        $this->instance->shouldReceive('add_notice')->byDefault();
        $this->instance->shouldReceive('newTrackPluginInstrumentation')->andReturn(
            Mockery::mock('stdClass')->shouldReceive('rzpTrackDataLake')->getMock()
        )->byDefault();
    }

    public function tearDown(): void
    {
        delete_option('woocommerce_razorpay_settings');
        parent::tearDown();
    }

    // ---------------------------------------------------------------- helpers

    private function callProtected($method, array $args = array())
    {
        $reflection = new ReflectionMethod('WC_Razorpay', $method);
        $reflection->setAccessible(true);

        return $reflection->invokeArgs($this->instance, $args);
    }

    private function coupon($code, $usageLimit = 0, $usageCount = 0, $perUser = 0, array $usedBy = array())
    {
        $coupon = new WC_Coupon();
        $coupon->set_code($code);
        $coupon->set_amount(100);
        $coupon->set_usage_limit($usageLimit);
        $coupon->set_usage_limit_per_user($perUser);
        $coupon->set_usage_count($usageCount);
        $coupon->save();

        // WooCommerce keeps one _used_by row per use
        foreach ($usedBy as $who)
        {
            add_post_meta($coupon->get_id(), '_used_by', $who);
        }

        return $coupon;
    }

    private function promotion($code, $type = 'coupon', $paise = 10000)
    {
        return array('type' => $type, 'code' => $code, 'value' => $paise);
    }

    private function orderData(array $promotions, $email = 'buyer@wp.test')
    {
        return array('promotions' => $promotions, 'notes' => array(), 'line_items_total' => 0, 'shipping_fee' => 0,
            'customer_details' => array('email' => $email));
    }

    private function pendingOrder()
    {
        $order = wc_create_order();
        $order->set_total(1000);
        $order->set_payment_method('razorpay');
        $order->save();

        return $order;
    }

    private function failure(array $promotions, $order = null, $email = 'buyer@wp.test')
    {
        return $this->callProtected('couponPromotionFailure', array($this->orderData($promotions, $email), $order ?? $this->pendingOrder()));
    }

    private function lockNames(array $promotions, $email = 'buyer@wp.test')
    {
        return $this->callProtected('promotionLockNames', array($this->orderData($promotions, $email)));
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

    private function stubApi(array $promotions, $payment, $paymentFetchThrows = false)
    {
        $orderData = $this->orderData($promotions);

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
        $api->payment = new class($payment, $paymentFetchThrows)
        {
            private $payment;

            private $throws;

            public function __construct($payment, $throws)
            {
                $this->payment = $payment;
                $this->throws  = $throws;
            }

            public function fetch($id)
            {
                if ($this->throws)
                {
                    throw new Exception('Razorpay 503');
                }

                return $this->payment;
            }
        };

        $this->instance->shouldReceive('getRazorpayApiInstance')->andReturn($api);
    }

    // ------------------------------------------------------- coupon re-check

    public function testUnlimitedCouponPasses()
    {
        $this->coupon('welcome10', 0, 500);

        $this->assertNull($this->failure(array($this->promotion('WELCOME10'))));
    }

    public function testLimitedCouponWithUsesLeftPasses()
    {
        $this->coupon('once', 1, 0);

        $this->assertNull($this->failure(array($this->promotion('once'))));
    }

    public function testCouponThatReachedItsLimitFails()
    {
        $this->coupon('once', 1, 1);

        $this->assertSame('coupon once has reached its usage limit', $this->failure(array($this->promotion('ONCE'))));
    }

    // Another request used the coupon after this request first read it
    public function testUsageRecordedByAnotherRequestIsSeen()
    {
        $coupon = $this->coupon('once', 1, 0);

        $this->assertNull($this->failure(array($this->promotion('once'))));

        global $wpdb;
        $wpdb->update($wpdb->postmeta, array('meta_value' => 1), array('post_id' => $coupon->get_id(), 'meta_key' => 'usage_count'));

        $this->assertNotNull($this->failure(array($this->promotion('once'))));
    }

    public function testPerCustomerLimitFailsForTheSameEmailOnly()
    {
        $this->coupon('firstorder', 0, 1, 1, array('buyer@wp.test'));

        $this->assertNotNull($this->failure(array($this->promotion('firstorder')), null, 'Buyer@WP.test'));
        $this->assertNull($this->failure(array($this->promotion('firstorder')), null, 'someone.else@wp.test'));
    }

    public function testPerCustomerLimitCountsUsesRecordedUnderTheUserId()
    {
        $userId = self::factory()->user->create(array('user_email' => 'member@wp.test'));
        $this->coupon('firstorder', 0, 1, 1, array((string) $userId));

        $this->assertNotNull($this->failure(array($this->promotion('firstorder')), null, 'member@wp.test'));
    }

    public function testOrderAlreadyCountedForTheCouponIsNotASecondUse()
    {
        $this->coupon('once', 1, 1);

        $order = $this->pendingOrder();
        $item  = new WC_Order_Item_Coupon();
        $item->set_code('once');
        $order->add_item($item);
        $order->save();
        $order->get_data_store()->set_recorded_coupon_usage_counts($order, true);

        $this->assertNull($this->failure(array($this->promotion('once')), wc_get_order($order->get_id())));
    }

    public function testCodesThatAreNotStoreCouponsAndOtherPromotionTypesAreIgnored()
    {
        $this->assertNull($this->failure(array(
            $this->promotion('RZP_OFFER_1'),
            $this->promotion('GC1', 'gift_card'),
            $this->promotion('', 'terra_wallet'),
        )));
    }

    // ----------------------------------------------------------------- locks

    public function testOnlyGiftCardsAndLimitedCouponsAreLocked()
    {
        $this->coupon('welcome10');
        $this->coupon('once', 1);
        $this->coupon('firstorder', 0, 0, 1);

        $this->assertCount(0, $this->lockNames(array($this->promotion('welcome10'), $this->promotion('', 'terra_wallet'))));
        $this->assertCount(1, $this->lockNames(array($this->promotion('once'))));
        $this->assertCount(1, $this->lockNames(array($this->promotion('firstorder'))));
        $this->assertCount(1, $this->lockNames(array($this->promotion('GC1', 'gift_card'))));
    }

    // A per-customer-only coupon must not make unrelated shoppers queue behind one lock
    public function testPerCustomerCouponLocksPerCustomerNotPerCode()
    {
        $this->coupon('firstorder', 0, 0, 1);
        $this->coupon('once', 1);

        $a  = $this->lockNames(array($this->promotion('firstorder')), 'a@wp.test');
        $a2 = $this->lockNames(array($this->promotion('FIRSTORDER')), 'A@wp.test');
        $b  = $this->lockNames(array($this->promotion('firstorder')), 'b@wp.test');

        $this->assertSame($a, $a2);
        $this->assertNotSame($a, $b);

        // An overall limit is shared by everyone, so the customer does not matter
        $this->assertSame($this->lockNames(array($this->promotion('once')), 'a@wp.test'), $this->lockNames(array($this->promotion('once')), 'b@wp.test'));
    }

    public function testSameCodeInAnyCaseOrOrderGivesTheSameLocks()
    {
        $this->coupon('once', 1);

        $first  = $this->lockNames(array($this->promotion('GC1', 'gift_card'), $this->promotion('ONCE'), $this->promotion('gc1 ', 'gift_card')));
        $second = $this->lockNames(array($this->promotion('once'), $this->promotion('gc1', 'gift_card')));

        $this->assertCount(2, $first);
        $this->assertSame($first, $second);
        $this->assertStringNotContainsString('gc1', implode(' ', $first));
    }

    public function testPromotionLocksAreHeldUntilUpdateOrderEnds()
    {
        $this->coupon('once', 1);
        $data = $this->orderData(array($this->promotion('once')));
        $name = $this->lockNames($data['promotions'])[0];

        $this->callProtected('claimPromotionLocks', array($data));
        $this->assertNotNull($this->lockRow($name));

        // A second order cannot take the same code while the first holds it
        $this->assertFalse((new WC_Razorpay(false))->acquireLock($name));

        $order = $this->pendingOrder();
        $this->instance->updateOrder($order, true, '', 'pay_X', null, true);

        $this->assertNull($this->lockRow($name));
    }

    // A blocked order ends the request with exit, which skips updateOrder's finally
    public function testPromotionLocksAreReleasedWhenTheRequestEndsEarly()
    {
        $this->coupon('once', 1);
        $data = $this->orderData(array($this->promotion('once')));
        $name = $this->lockNames($data['promotions'])[0];

        $this->callProtected('claimPromotionLocks', array($data));

        $this->assertNotFalse(has_action('shutdown', array($this->instance, 'releasePromotionLocks')));

        $this->instance->releasePromotionLocks();

        $this->assertNull($this->lockRow($name));
    }

    public function testReleasingPromotionLocksKeepsTheOrderLock()
    {
        $this->instance->acquireLock('order_1');
        $this->instance->acquireLock('promo_abc');

        $this->instance->releasePromotionLocks();

        $this->assertNotNull($this->lockRow('order_1'));
        $this->assertNull($this->lockRow('promo_abc'));
    }

    // -------------------------------------------------- update1ccOrderWC gate

    public function testOrderWhoseCouponRanOutIsBlockedAndRefunded()
    {
        $this->coupon('once', 1, 1);

        $order   = $this->pendingOrder();
        $payment = new Rzp_Test_Promotion_Payment(array('id' => 'pay_X', 'method' => 'card', 'amount' => 90000, 'amount_refunded' => 0, 'status' => 'captured'));
        $this->stubApi(array($this->promotion('once')), $payment);

        $this->instance->shouldReceive('handlePromotions')->never();

        $result = $this->instance->update1ccOrderWC($order, $order->get_id(), 'pay_X');

        $fresh = wc_get_order($order->get_id());
        $this->assertFalse($result);
        $this->assertTrue($this->instance->isGiftCardOrderBlocked($fresh));
        $this->assertEquals('cancelled', $fresh->get_status());
        $this->assertCount(1, $payment->refunds);
        $this->assertSame(90000, $payment->refunds[0]['amount']);
        $this->assertSame('Coupon usage limit reached', $payment->refunds[0]['notes']['reason']);
        $this->assertStringContainsString('Coupon check after payment failed: coupon once has reached its usage limit', $this->noteText($fresh));
    }

    public function testBlockedCouponOrderIsNeverCompleted()
    {
        $this->coupon('once', 1, 1);

        $order   = $this->pendingOrder();
        $payment = new Rzp_Test_Promotion_Payment(array('id' => 'pay_X', 'method' => 'card', 'amount' => 90000, 'amount_refunded' => 0, 'status' => 'captured'));
        $this->stubApi(array($this->promotion('once')), $payment);

        update_option('woocommerce_razorpay_settings', array('enable_1cc' => 'yes'));
        $order->update_meta_data('is_magic_checkout_order', 'yes');
        $order->save();

        $this->instance->updateOrder($order, true, '', 'pay_X', null, true);
        // A later webhook for the same payment
        $again = wc_get_order($order->get_id());
        $this->instance->updateOrder($again, true, '', 'pay_X', null, true);

        $fresh = wc_get_order($order->get_id());
        $this->assertFalse($fresh->is_paid());
        $this->assertEquals('cancelled', $fresh->get_status());
        $this->assertCount(1, $payment->refunds);
        $this->assertStringNotContainsString('Razorpay payment successful', $this->noteText($fresh));
    }

    // Payment fetch failing (Razorpay 5xx) must not let a coupon-only order fall through to payment_complete
    public function testCouponOrderIsBlockedEvenWhenThePaymentFetchThrows()
    {
        $this->coupon('once', 1, 1);

        $order = $this->pendingOrder();
        $this->stubApi(array($this->promotion('once')), null, true);

        update_option('woocommerce_razorpay_settings', array('enable_1cc' => 'yes'));
        $order->update_meta_data('is_magic_checkout_order', 'yes');
        $order->save();

        $this->instance->updateOrder($order, true, '', 'pay_X', null, true);

        $fresh = wc_get_order($order->get_id());
        $this->assertTrue($this->instance->isGiftCardOrderBlocked($fresh));
        $this->assertFalse($fresh->is_paid());
        $this->assertEquals('on-hold', $fresh->get_status());
        $this->assertStringContainsString('could not be fetched', $this->noteText($fresh));
        $this->assertStringNotContainsString('Razorpay payment successful', $this->noteText($fresh));
    }

    // Removing the coupon from a Magic Checkout draft must not give back a use the draft never took, and must
    // put the lines back to full price: Magic Checkout applies the coupon itself, so a discounted draft pays twice
    public function testDraftCouponCleanupKeepsTheUsageCountAndRestoresTheFullPrice()
    {
        $coupon = $this->coupon('once', 1, 1);

        $product = new WC_Product_Simple();
        $product->set_regular_price('1000');
        $product->save();

        // What checkout builds from a cart with the coupon applied: the line already carries the discount
        $order = wc_create_order(array('status' => 'checkout-draft'));
        $order->add_product($product, 1, array('subtotal' => 1000, 'total' => 900));
        $item = new WC_Order_Item_Coupon();
        $item->set_code('once');
        $item->set_discount(100);
        $order->add_item($item);
        $order->calculate_totals();
        $order->save();

        $this->assertEquals(900, $order->get_total());

        removeCouponLinesKeepingUsageCount($order);
        $order->calculate_totals();

        $fresh = wc_get_order($order->get_id());
        $this->assertCount(0, $fresh->get_items('coupon'));
        $this->assertEquals(1000, $fresh->get_total());
        $this->assertEquals(0, $fresh->get_total_discount());
        $this->assertSame(1, (new WC_Coupon($coupon->get_id()))->get_usage_count());
    }

    public function testCouponWithUsesLeftIsNotBlocked()
    {
        $this->coupon('once', 1, 0);

        $order   = $this->pendingOrder();
        $payment = new Rzp_Test_Promotion_Payment(array('id' => 'pay_X', 'method' => 'card', 'amount' => 90000, 'amount_refunded' => 0, 'status' => 'captured'));
        $this->stubApi(array($this->promotion('once')), $payment);

        $this->instance->shouldReceive('handlePromotions')->once()->andReturn(10000);

        $this->assertNotFalse($this->instance->update1ccOrderWC($order, $order->get_id(), 'pay_X'));
        $this->assertFalse($this->instance->isGiftCardOrderBlocked(wc_get_order($order->get_id())));
        $this->assertCount(0, $payment->refunds);
    }

    public function testKillSwitchTurnsTheCouponCheckOff()
    {
        $this->settings['giftcard_balance_guard'] = 'no';
        $this->coupon('once', 1, 1);

        $order   = $this->pendingOrder();
        $payment = new Rzp_Test_Promotion_Payment(array('id' => 'pay_X', 'method' => 'card', 'amount' => 90000, 'amount_refunded' => 0, 'status' => 'captured'));
        $this->stubApi(array($this->promotion('once')), $payment);

        $this->instance->shouldReceive('handlePromotions')->once()->andReturn(10000);

        $this->assertNotFalse($this->instance->update1ccOrderWC($order, $order->get_id(), 'pay_X'));
        $this->assertCount(0, $payment->refunds);
    }
}
