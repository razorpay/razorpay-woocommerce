<?php

/**
 * Pages cached before the cookie field left rzp1ccCheckoutData still post the shopper's cookies to the cart
 * routes. With an empty cart, checkCartEmpty() logs the request and sends it to the data lake (Strix #13338).
 */
class Test_Cart extends WP_UnitTestCase
{
    private $cachedPageBody = array(
        'siteurl' => 'https://shop.test',
        'cookies' => array('wordpress_logged_in_abc' => 'admin-session'),
    );

    public function testFetchCartKeepsCookiesPostedByCachedPagesOutOfTheLogAndDataLake()
    {
        $out = Util::logAndSentOf('fetchCartData', $this->cachedPageBody);

        $this->assertStringContainsString('shop.test', $out['log']);
        $this->assertStringNotContainsString('admin-session', $out['log']);
        $this->assertStringContainsString('shop.test', $out['sent']);
        $this->assertStringNotContainsString('admin-session', $out['sent']);
    }

    public function testCreateCartKeepsCookiesPostedByCachedPagesOutOfTheLogAndDataLake()
    {
        $out = Util::logAndSentOf('createCartData', $this->cachedPageBody);

        $this->assertStringContainsString('shop.test', $out['log']);
        $this->assertStringNotContainsString('admin-session', $out['log']);
        $this->assertStringContainsString('shop.test', $out['sent']);
        $this->assertStringNotContainsString('admin-session', $out['sent']);
    }
}
