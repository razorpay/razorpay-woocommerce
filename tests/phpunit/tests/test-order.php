<?php

/**
 * Magic Checkout order creation reads the shopper's cookies from the request itself, not from a copy
 * the page posts in the body (Strix #13338).
 */
class Test_Order extends WP_UnitTestCase
{
    private $savedCookies;

    public function setUp(): void
    {
        parent::setUp();
        $this->savedCookies = $_COOKIE;
    }

    public function tearDown(): void
    {
        $_COOKIE = $this->savedCookies;
        parent::tearDown();
    }

    public function testOrderCreateWithoutCookiesInTheBodyReachesTheNonceCheck()
    {
        $_COOKIE = array('wp_woocommerce_session_abc' => 'session');

        $request = new WP_REST_Request('POST', '/1cc/v1/order/create');
        $request->set_header('Content-Type', 'application/json');
        $request->set_body(json_encode(array('siteurl' => 'https://shop.test')));

        $response = createWcOrder($request);

        $this->assertSame(401, $response->get_status());
        $this->assertSame('Authentication failed', $response->get_data()['message']);
    }

    public function testOrderCreateKeepsCookiesPostedByCachedPagesOutOfTheLog()
    {
        update_option('woocommerce_razorpay_settings', array('enable_1cc_debug_mode' => 'yes'));
        $logged  = array();
        $capture = function ($message) use (&$logged) {
            $logged[] = $message;
            return null;
        };
        add_filter('woocommerce_logger_log_message', $capture);

        $request = new WP_REST_Request('POST', '/1cc/v1/order/create');
        $request->set_header('Content-Type', 'application/json');
        $request->set_body(json_encode(array(
            'siteurl' => 'https://shop.test',
            'cookies' => array('wordpress_logged_in_abc' => 'admin-session'),
        )));

        createWcOrder($request);
        remove_filter('woocommerce_logger_log_message', $capture);

        $log = implode("\n", $logged);
        $this->assertStringContainsString('shop.test', $log);
        $this->assertStringNotContainsString('admin-session', $log);
    }

    public function testUtmFieldsComeFromTheBrowserCookiesNotTheBody()
    {
        $_COOKIE = array('pys_utm_source' => 'newsletter');

        $order = wc_create_order();

        wooSaveCheckoutUTMFields($order, array(
            'cookies'        => array('pys_utm_source' => 'forged'),
            'requestData'    => array(
                'utm_source'   => '',
                'utm_medium'   => '',
                'utm_term'     => '',
                'utm_content'  => '',
            ),
            'dateTime'       => array('10-11', 'Friday', 'December'),
            'referrerDomain' => '',
        ));

        $pysData = wc_get_order($order->get_id())->get_meta('pys_enrich_data');
        $this->assertStringContainsString('utm_source:newsletter|', $pysData['pys_utm']);
    }
}
