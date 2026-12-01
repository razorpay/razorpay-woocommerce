<?php

/**
 * The feature probe inside init_form_fields (Razorpay API calls that rewrite rzp_afd_enable and
 * rzp_rtb_enable) must only run for a store manager. The gateway is also constructed for anonymous
 * requests to admin-post.php (the webhook URL), where is_admin() is true.
 */
class Test_Settings_Probe_Access extends WP_UnitTestCase
{
    protected $backupGlobals = false;

    private $instance;

    private $apiCalls;

    public function setUp(): void
    {
        parent::setUp();

        $this->apiCalls = new ArrayObject();
        $apiCalls       = $this->apiCalls;

        $api          = new stdClass();
        $api->request = new class($apiCalls)
        {
            private $calls;

            public function __construct($calls)
            {
                $this->calls = $calls;
            }

            public function request($method, $url)
            {
                $this->calls[] = $url;

                // The account behind these keys has neither widget
                return array('enabled' => false, 'widget_enabled' => false);
            }
        };

        $this->instance = Mockery::mock('WC_Razorpay')->makePartial()->shouldAllowMockingProtectedMethods();
        $this->instance->shouldReceive('getRazorpayApiInstance')->andReturn($api);
        $this->instance->shouldReceive('getSetting')->with('key_id')->andReturn('rzp_test_unitKey');
        $this->instance->shouldReceive('getSetting')->andReturn('');

        // Same state as an anonymous POST to admin-post.php?action=rzp_wc_webhook&section=razorpay
        set_current_screen('admin-post');
        $_GET['section'] = 'razorpay';

        update_option('rzp_afd_enable', 'yes');
        update_option('rzp_rtb_enable', 'yes');
    }

    public function tearDown(): void
    {
        unset($_GET['section'], $GLOBALS['current_screen']);
        $_POST = array();
        Rzp_Test_Probe_Transport::uninstall();
        delete_option('rzp_afd_enable');
        delete_option('rzp_rtb_enable');
        parent::tearDown();
    }

    private function actAsStoreManager()
    {
        $userId = self::factory()->user->create(array('role' => 'administrator'));
        get_user_by('id', $userId)->add_cap('manage_woocommerce');
        wp_set_current_user($userId);
    }

    public function testAnonymousRequestDoesNotRunTheProbe()
    {
        wp_set_current_user(0);

        $this->assertTrue(is_admin());

        $this->instance->init_form_fields();

        $this->assertCount(0, $this->apiCalls);
        $this->assertSame('yes', get_option('rzp_afd_enable'));
        $this->assertSame('yes', get_option('rzp_rtb_enable'));
    }

    // With posted keys the probe builds its own SDK client, so the call is caught where the SDK sends it
    public function testAnonymousRequestWithPostedKeysDoesNotRunTheProbe()
    {
        wp_set_current_user(0);

        $_POST['woocommerce_razorpay_key_id']     = 'rzp_test_attacker';
        $_POST['woocommerce_razorpay_key_secret'] = 'attackerSecret';

        Rzp_Test_Probe_Transport::install(array('enabled' => false, 'widget_enabled' => false));

        $this->instance->init_form_fields();

        $this->assertCount(0, Rzp_Test_Probe_Transport::$urls);
        $this->assertSame('yes', get_option('rzp_afd_enable'));
        $this->assertSame('yes', get_option('rzp_rtb_enable'));
    }

    public function testStoreManagerWithPostedKeysRunsTheProbeWithThoseKeys()
    {
        $this->actAsStoreManager();

        $_POST['woocommerce_razorpay_key_id']     = 'rzp_test_newKey';
        $_POST['woocommerce_razorpay_key_secret'] = 'newSecret';

        Rzp_Test_Probe_Transport::install(array('enabled' => false, 'widget_enabled' => false));

        $this->instance->init_form_fields();

        $this->assertCount(3, Rzp_Test_Probe_Transport::$urls);
        $this->assertStringContainsString('rtb?key_id=rzp_test_newKey', Rzp_Test_Probe_Transport::$urls[2]);
        $this->assertSame('no', get_option('rzp_afd_enable'));
        $this->assertSame('no', get_option('rzp_rtb_enable'));
    }

    // The other section that reaches the probe
    public function testAnonymousRequestToTheAffordabilityWidgetSectionDoesNotRunTheProbe()
    {
        wp_set_current_user(0);
        $_GET['section'] = 'affordability-widget';

        $this->instance->init_form_fields();

        $this->assertCount(0, $this->apiCalls);
        $this->assertSame('yes', get_option('rzp_afd_enable'));
        $this->assertSame('yes', get_option('rzp_rtb_enable'));
    }

    public function testStoreManagerRunsTheProbeInTheAffordabilityWidgetSection()
    {
        $this->actAsStoreManager();
        $_GET['section'] = 'affordability-widget';

        $this->instance->init_form_fields();

        $this->assertCount(3, $this->apiCalls);
        $this->assertSame('no', get_option('rzp_afd_enable'));
    }

    public function testCustomerAccountDoesNotRunTheProbe()
    {
        wp_set_current_user(self::factory()->user->create(array('role' => 'subscriber')));

        $this->instance->init_form_fields();

        $this->assertCount(0, $this->apiCalls);
        $this->assertSame('yes', get_option('rzp_afd_enable'));
        $this->assertSame('yes', get_option('rzp_rtb_enable'));
    }

    public function testStoreManagerStillRunsTheProbe()
    {
        $this->actAsStoreManager();

        $this->instance->init_form_fields();

        $this->assertCount(3, $this->apiCalls);
        $this->assertSame('no', get_option('rzp_afd_enable'));
        $this->assertSame('no', get_option('rzp_rtb_enable'));
    }

    public function testFormFieldsAreStillBuiltForAnonymousRequests()
    {
        wp_set_current_user(0);

        $this->instance->init_form_fields();

        $this->assertArrayHasKey('key_id', $this->instance->form_fields);
        $this->assertArrayHasKey('key_secret', $this->instance->form_fields);
    }
}

/**
 * Answers the Razorpay SDK's HTTP calls without a network. The SDK calls Requests::request() itself, so the
 * pre_http_request filter never sees it; this replaces the transport Requests picks instead.
 */
class Rzp_Test_Probe_Transport implements WpOrg\Requests\Transport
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
