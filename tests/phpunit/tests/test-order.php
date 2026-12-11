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
