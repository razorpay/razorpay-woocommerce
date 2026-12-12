<?php

class Test_Scripts_Styles extends WP_UnitTestCase
{
    private $savedCookies;

    public function setUp(): void
    {
        parent::setUp();
        $this->savedCookies = $_COOKIE;
        wp_scripts()->remove('btn_1cc_checkout');
    }

    public function tearDown(): void
    {
        $_COOKIE = $this->savedCookies;
        parent::tearDown();
    }

    public function testRegisteredScripts()
    {
        $this->assertFileExists(PLUGIN_DIR . '/script.js');

        $this->assertFileExists(PLUGIN_DIR . '/public/js/admin-rzp-settings.js');

        $this->assertFileExists(PLUGIN_DIR . '/public/css/1cc-product-checkout.css');

        $this->assertFileExists(PLUGIN_DIR . '/btn-1cc-checkout.js');
    }

    /**
     * Strix #13338: the page must not hand the browser's cookies to page script, or any script on the
     * page can read the HttpOnly WordPress login cookie.
     */
    public function testMagicCheckoutScriptDataLeavesOutTheBrowserCookies()
    {
        $_COOKIE = array('wordpress_logged_in_abc' => 'admin|session-token');

        enqueueScriptsFor1cc();

        $data = wp_scripts()->get_data('btn_1cc_checkout', 'data');
        $this->assertStringContainsString('"siteurl"', $data);
        $this->assertStringNotContainsString('wordpress_logged_in_abc', $data);
        $this->assertStringNotContainsString('session-token', $data);
    }
}
