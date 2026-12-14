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

    /**
     * The nonce is checked by the route (rzp1ccCheckRestNonce), so a direct call runs the handler on. With an
     * empty cart, checkCartEmpty() logs the request right after the cookie step: that line proves the step passed.
     */
    public function testOrderCreateWithoutCookiesInTheBodyGetsPastTheCookieStep()
    {
        $_COOKIE = array('wp_woocommerce_session_abc' => 'session');

        $out = Util::logAndSentOf('createWcOrder', array('siteurl' => 'https://shop.test'));

        $this->assertStringContainsString('Cart cannot be empty', $out['log']);
    }

    public function testOrderCreateKeepsCookiesPostedByCachedPagesOutOfTheLogAndDataLake()
    {
        $out = Util::logAndSentOf('createWcOrder', array(
            'siteurl' => 'https://shop.test',
            'cookies' => array('wordpress_logged_in_abc' => 'admin-session'),
        ));

        $this->assertStringContainsString('shop.test', $out['log']);
        $this->assertStringNotContainsString('admin-session', $out['log']);
        $this->assertStringContainsString('shop.test', $out['sent']);
        $this->assertStringNotContainsString('admin-session', $out['sent']);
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
