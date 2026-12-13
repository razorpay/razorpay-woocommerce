<?php
/*
 * Plugin Name: 1 Razorpay
 * Plugin URI: https://razorpay.com
 * Description: Razorpay Payment Gateway Integration for WooCommerce.Razorpay Welcome Back Offer: New to Razorpay? Sign up to enjoy FREE payments* of INR 2 lakh till March 31st! Transact before January 10th to grab the offer.
 * Version: 4.9.0
 * Stable tag: 4.9.0
 * Author: Team Razorpay
 * WC tested up to: 10.6.2
 * Author URI: https://razorpay.com
*/

if ( ! defined( 'ABSPATH' ) )
{
    exit; // Exit if accessed directly
}

define('PLUGIN_MAIN_FILE', __FILE__);

require_once __DIR__.'/includes/razorpay-webhook.php';
require_once __DIR__.'/razorpay-sdk/Razorpay.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once __DIR__.'/includes/razorpay-route.php';
require_once __DIR__ .'/includes/razorpay-route-actions.php';
require_once __DIR__.'/includes/api/api.php';
require_once __DIR__.'/includes/utils.php';
require_once __DIR__.'/includes/state-map.php';
require_once __DIR__.'/includes/plugin-instrumentation.php';
require_once __DIR__.'/includes/support/cartbounty.php';
require_once __DIR__.'/includes/support/wati.php';
require_once __DIR__.'/includes/razorpay-affordability-widget.php';
require_once __DIR__.'/includes/cron/one-click-checkout/Constants.php';
require_once __DIR__.'/includes/cron/one-click-checkout/one-cc-address-sync.php';
require_once __DIR__.'/includes/cron/cron.php';
require_once __DIR__.'/includes/cron/plugin-fetch.php';
require_once ABSPATH . '/wp-admin/includes/upgrade.php';
require_once __DIR__.'/includes/support/smart-coupons.php';

use Razorpay\Api\Api;
use Razorpay\Api\Errors;
use Automattic\WooCommerce\Utilities\OrderUtil;
use Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry;

add_action('plugins_loaded', 'woocommerce_razorpay_init', 0);
add_action('admin_post_nopriv_rzp_wc_webhook', 'razorpay_webhook_init', 10);
add_action('before_woocommerce_init', function() {
	if (class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class))
    {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
	}
});

add_action('before_woocommerce_init', function() {
    if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil'))
    {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
    }
});

add_action('woocommerce_blocks_loaded', 'razorpay_woocommerce_block_support');

function razorpay_woocommerce_block_support()
{
    if (class_exists('Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType'))
    {
        require_once dirname( __FILE__ ) . '/checkout-block.php';

        add_action(
          'woocommerce_blocks_payment_method_type_registration',
          function(PaymentMethodRegistry $payment_method_registry) {
            $container = Automattic\WooCommerce\Blocks\Package::container();
            $container->register(
                WC_Razorpay_Blocks::class,
                function() {
                    return new WC_Razorpay_Blocks();
                }
            );
            $payment_method_registry->register($container->get(WC_Razorpay_Blocks::class));
          },
          5
        );
    }
}

/**
 * Ensure 1CC signing secret is present and in sync with current keys.
 * - If rzp1cc_hmac_secret is missing or key_id changed, generate and register it via internal API.
 */
add_action('plugins_loaded', 'rzpWcEnsure1ccSecret', 20);

function rzpWcEnsure1ccSecret()
{
	// Only act when Magic Checkout is enabled
	if (!(function_exists('is1ccEnabled') && is1ccEnabled()))
	{
		return;
	}

	// Refresh secret if key_id changed since last run OR if secret is missing
	$settings     = get_option('woocommerce_razorpay_settings');
	$settings     = (is_array($settings)) ? $settings : array();
	$currentKeyId = isset($settings['key_id']) ? $settings['key_id'] : '';
	$lastKeyId    = get_option('rzp_wc_last_key_id');
	$existingSecret = get_option('rzp1cc_hmac_secret');

	$hasKeyChanged   = (!empty($currentKeyId) && $currentKeyId !== $lastKeyId);
	$isSecretMissing = empty($existingSecret);

	if ($hasKeyChanged || $isSecretMissing)
	{
		// Short-lived lock to avoid concurrent duplicate registrations across rapid requests
		$lockKey = 'rzp_wc_ensure_1cc_secret_lock';
		if (get_transient($lockKey))
		{
			return;
		}
		// hold for 30s to coalesce bursts; will be deleted on completion
		set_transient($lockKey, 1, 30);

		$secretUpdated = false;
		try
		{
            // Validate credentials once to avoid internal re-fetches
			$currentKeySec = isset($settings['key_secret']) ? $settings['key_secret'] : '';
			if (empty($currentKeyId) || empty($currentKeySec))
			{
				// Release the lock before exiting early
				delete_transient($lockKey);
				return;
			}
            
			$rzp = new WC_Razorpay(false);
			$newSecret = $rzp->registerRzp1ccSigningSecret($currentKeyId, $currentKeySec);
			if ($newSecret)
			{
				update_option('rzp1cc_hmac_secret', $newSecret, false);
				$secretUpdated = true;
                rzpLogInfo("1cc hmac secret is Added/Updated");
			}
		}
		catch (\Exception $e)
		{
			rzpLogError("Refresh 1cc hmac secret on key change failed: ". $e->getMessage());
			// Release the lock on failure as well
			delete_transient($lockKey);
            return;
		}

		if ($hasKeyChanged && $secretUpdated === true)
		{
			// Persist the observed key to detect future changes (add or update; do not autoload)
			update_option('rzp_wc_last_key_id', $currentKeyId, 'no');
		}
		// Release the lock
		delete_transient($lockKey);
	}
}

function woocommerce_razorpay_init()
{
    add_action("woocommerce_update_options_advanced", function()
    {
        $rzp = new WC_Razorpay();

        if (class_exists('Automattic\WooCommerce\Utilities\OrderUtil') and
            OrderUtil::custom_orders_table_usage_is_enabled() and
            (empty(get_option('rzp_hpos')) or
            get_option('rzp_hpos') === 'no'))
        {
            $key_id = $rzp->getSetting('key_id');
            $trackObject = $rzp->newTrackPluginInstrumentation($key_id, '');
            $properties = [
                'isHposEnabled' => true
            ];

            $response = $trackObject->rzpTrackSegment('hpos.interacted', $properties);
            $trackObject->rzpTrackDataLake('hpos.interacted', $properties);

            update_option('rzp_hpos', 'yes');
        }
        else if(class_exists('Automattic\WooCommerce\Utilities\OrderUtil') and
                OrderUtil::custom_orders_table_usage_is_enabled() === false and
                get_option('rzp_hpos') === 'yes')
        {
            $key_id = $rzp->getSetting('key_id');
            $trackObject = $rzp->newTrackPluginInstrumentation($key_id, '');
            $properties = [
                'isHposEnabled' => false
            ];

            $response = $trackObject->rzpTrackSegment('hpos.interacted', $properties);
            $trackObject->rzpTrackDataLake('hpos.interacted', $properties);

            update_option('rzp_hpos', 'no');
        }
    });

    if (!class_exists('WC_Payment_Gateway') || class_exists('WC_Razorpay'))
    {
        return;
    }

    class WC_Razorpay extends WC_Payment_Gateway
    {
        // This one stores the WooCommerce Order Id
        const SESSION_KEY                    = 'razorpay_wc_order_id';
        const RAZORPAY_PAYMENT_ID            = 'razorpay_payment_id';
        const RAZORPAY_ORDER_ID              = 'razorpay_order_id';
        const RAZORPAY_ORDER_ID_1CC          = 'razorpay_order_id_1cc';
        const RAZORPAY_SIGNATURE             = 'razorpay_signature';
        const RAZORPAY_WC_FORM_SUBMIT        = 'razorpay_wc_form_submit';
        const RAZORPAY_WC_NONCE              = 'razorpay_wc_nonce';
        const RAZORPAY_WC_CALLBACK_NONCE     = 'razorpay_wc_callback';

        const INR                            = 'INR';
        const CAPTURE                        = 'capture';
        const AUTHORIZE                      = 'authorize';
        const WC_ORDER_ID                    = 'woocommerce_order_id';
        const WC_ORDER_NUMBER                = 'woocommerce_order_number';

        const DEFAULT_LABEL                  = 'UPI, Cards, NetBanking';
        const DEFAULT_DESCRIPTION            = 'Pay securely via UPI, Credit/Debit Card, or Internet Banking through Razorpay.';
        const DEFAULT_SUCCESS_MESSAGE        = 'Thank you for shopping with us. Your account has been charged and your transaction is successful. We will be processing your order soon.';

        const PREPAY_COD_URL = '1cc/orders/cod/convert';
        const ONE_CC_MERCHANT_PREF = 'one_cc_merchant_preference';

        const RZP_ORDER_CREATED = 0;
        const RZP_ORDER_PROCESSED_BY_CALLBACK = 1;
        const RZP_INTEGRATION = 'woocommerce';

        protected $supportedWebhookEvents = array(
            'payment.authorized',
            'payment.pending',
            'refund.created',
            'virtual_account.credited',
            'subscription.cancelled',
            'subscription.paused',
            'subscription.resumed',
            'subscription.charged'
        );

        protected $defaultWebhookEvents = array(
            'payment.authorized' => true,
            'refund.created' => true
        );

        protected $visibleSettings = array(
            'enabled',
            'title',
            'description',
            'key_id',
            'key_secret',
            'payment_action',
            'order_success_message',
            'route_enable',
            'enable_1cc_debug_mode',
        );

        public $form_fields = array();

        public $supports = array(
            'products',
            'refunds'
        );

        /**
         * Can be set to true if you want payment fields
         * to show on the checkout (if doing a direct integration).
         * @var boolean
         */
        public $has_fields = false;

        /**
         * Unique ID for the gateway
         * @var string
         */
        public $id = 'razorpay';

        /**
         * Title of the payment method shown on the admin page.
         * @var string
         */
        public $method_title = 'Razorpay';


        /**
         * Description of the payment method shown on the admin page.
         * @var  string
         */
        public $method_description = 'Allow customers to securely pay via Razorpay (Credit/Debit Cards, NetBanking, UPI, Wallets)';

        /**
         * Icon URL, set in constructor
         * @var string
         */
        public $icon;

        /**
         * TODO: Remove usage of $this->msg
         */
        protected $msg = array(
            'message'   =>  '',
            'class'     =>  '',
        );

        /**
         * hpos enabled check
         * @var bool
         */
        public $isHposEnabled;

        private static $iso3CountryMap = [
            'AF' => 'AFG', 'AL' => 'ALB', 'DZ' => 'DZA', 'AD' => 'AND', 'AO' => 'AGO',
            'AG' => 'ATG', 'AR' => 'ARG', 'AM' => 'ARM', 'AU' => 'AUS', 'AT' => 'AUT',
            'AZ' => 'AZE', 'BS' => 'BHS', 'BH' => 'BHR', 'BD' => 'BGD', 'BB' => 'BRB',
            'BY' => 'BLR', 'BE' => 'BEL', 'BZ' => 'BLZ', 'BJ' => 'BEN', 'BT' => 'BTN',
            'BO' => 'BOL', 'BA' => 'BIH', 'BW' => 'BWA', 'BR' => 'BRA', 'BN' => 'BRN',
            'BG' => 'BGR', 'BF' => 'BFA', 'BI' => 'BDI', 'CV' => 'CPV', 'KH' => 'KHM',
            'CM' => 'CMR', 'CA' => 'CAN', 'CF' => 'CAF', 'TD' => 'TCD', 'CL' => 'CHL',
            'CN' => 'CHN', 'CO' => 'COL', 'KM' => 'COM', 'CG' => 'COG', 'CD' => 'COD',
            'CR' => 'CRI', 'CI' => 'CIV', 'HR' => 'HRV', 'CU' => 'CUB', 'CY' => 'CYP',
            'CZ' => 'CZE', 'DK' => 'DNK', 'DJ' => 'DJI', 'DM' => 'DMA', 'DO' => 'DOM',
            'EC' => 'ECU', 'EG' => 'EGY', 'SV' => 'SLV', 'GQ' => 'GNQ', 'ER' => 'ERI',
            'EE' => 'EST', 'SZ' => 'SWZ', 'ET' => 'ETH', 'FJ' => 'FJI', 'FI' => 'FIN',
            'FR' => 'FRA', 'GA' => 'GAB', 'GM' => 'GMB', 'GE' => 'GEO', 'DE' => 'DEU',
            'GH' => 'GHA', 'GR' => 'GRC', 'GD' => 'GRD', 'GT' => 'GTM', 'GN' => 'GIN',
            'GW' => 'GNB', 'GY' => 'GUY', 'HT' => 'HTI', 'HN' => 'HND', 'HU' => 'HUN',
            'IS' => 'ISL', 'IN' => 'IND', 'ID' => 'IDN', 'IR' => 'IRN', 'IQ' => 'IRQ',
            'IE' => 'IRL', 'IL' => 'ISR', 'IT' => 'ITA', 'JM' => 'JAM', 'JP' => 'JPN',
            'JO' => 'JOR', 'KZ' => 'KAZ', 'KE' => 'KEN', 'KI' => 'KIR', 'KP' => 'PRK',
            'KR' => 'KOR', 'KW' => 'KWT', 'KG' => 'KGZ', 'LA' => 'LAO', 'LV' => 'LVA',
            'LB' => 'LBN', 'LS' => 'LSO', 'LR' => 'LBR', 'LY' => 'LBY', 'LI' => 'LIE',
            'LT' => 'LTU', 'LU' => 'LUX', 'MG' => 'MDG', 'MW' => 'MWI', 'MY' => 'MYS',
            'MV' => 'MDV', 'ML' => 'MLI', 'MT' => 'MLT', 'MH' => 'MHL', 'MR' => 'MRT',
            'MU' => 'MUS', 'MX' => 'MEX', 'FM' => 'FSM', 'MD' => 'MDA', 'MC' => 'MCO',
            'MN' => 'MNG', 'ME' => 'MNE', 'MA' => 'MAR', 'MZ' => 'MOZ', 'MM' => 'MMR',
            'NA' => 'NAM', 'NR' => 'NRU', 'NP' => 'NPL', 'NL' => 'NLD', 'NZ' => 'NZL',
            'NI' => 'NIC', 'NE' => 'NER', 'NG' => 'NGA', 'MK' => 'MKD', 'NO' => 'NOR',
            'OM' => 'OMN', 'PK' => 'PAK', 'PW' => 'PLW', 'PA' => 'PAN', 'PG' => 'PNG',
            'PY' => 'PRY', 'PE' => 'PER', 'PH' => 'PHL', 'PL' => 'POL', 'PT' => 'PRT',
            'QA' => 'QAT', 'RO' => 'ROU', 'RU' => 'RUS', 'RW' => 'RWA', 'KN' => 'KNA',
            'LC' => 'LCA', 'VC' => 'VCT', 'WS' => 'WSM', 'SM' => 'SMR', 'ST' => 'STP',
            'SA' => 'SAU', 'SN' => 'SEN', 'RS' => 'SRB', 'SC' => 'SYC', 'SL' => 'SLE',
            'SG' => 'SGP', 'SK' => 'SVK', 'SI' => 'SVN', 'SB' => 'SLB', 'SO' => 'SOM',
            'ZA' => 'ZAF', 'SS' => 'SSD', 'ES' => 'ESP', 'LK' => 'LKA', 'SD' => 'SDN',
            'SR' => 'SUR', 'SE' => 'SWE', 'CH' => 'CHE', 'SY' => 'SYR', 'TW' => 'TWN',
            'TJ' => 'TJK', 'TZ' => 'TZA', 'TH' => 'THA', 'TL' => 'TLS', 'TG' => 'TGO',
            'TO' => 'TON', 'TT' => 'TTO', 'TN' => 'TUN', 'TR' => 'TUR', 'TM' => 'TKM',
            'TV' => 'TUV', 'UG' => 'UGA', 'UA' => 'UKR', 'AE' => 'ARE', 'GB' => 'GBR',
            'US' => 'USA', 'UY' => 'URY', 'UZ' => 'UZB', 'VU' => 'VUT', 'VE' => 'VEN',
            'VN' => 'VNM', 'YE' => 'YEM', 'ZM' => 'ZMB', 'ZW' => 'ZWE',
            // WooCommerce-supported territories not in UN member-state list
            'HK' => 'HKG', 'MO' => 'MAC', 'PS' => 'PSE', 'XK' => 'XKX',
            'PR' => 'PRI', 'GU' => 'GUM', 'VI' => 'VIR', 'AS' => 'ASM',
            'MP' => 'MNP', 'UM' => 'UMI',
            // UK Crown dependencies & Overseas Territories
            'JE' => 'JEY', 'GG' => 'GGY', 'IM' => 'IMN', 'GI' => 'GIB',
            'FK' => 'FLK', 'SH' => 'SHN', 'TC' => 'TCA', 'VG' => 'VGB',
            'MS' => 'MSR', 'AI' => 'AIA', 'KY' => 'CYM', 'BM' => 'BMU',
            'PN' => 'PCN', 'GS' => 'SGS', 'IO' => 'IOT',
            // French Overseas territories
            'GP' => 'GLP', 'MQ' => 'MTQ', 'GF' => 'GUF', 'RE' => 'REU',
            'YT' => 'MYT', 'PM' => 'SPM', 'BL' => 'BLM', 'MF' => 'MAF',
            'TF' => 'ATF', 'NC' => 'NCL', 'PF' => 'PYF', 'WF' => 'WLF',
            // Dutch Caribbean & other territories
            'AW' => 'ABW', 'CW' => 'CUW', 'BQ' => 'BES', 'SX' => 'SXM',
            // Other frequently used territories
            'GL' => 'GRL', 'FO' => 'FRO', 'AX' => 'ALA', 'EH' => 'ESH',
            'TL' => 'TLS',
        ];

        /**
         * Return Wordpress plugin settings
         * @param  string $key setting key
         * @return mixed setting value
         */
        public function getSetting($key)
        {
            return $this->get_option($key);
        }

        public function getCustomOrdercreationMessage($thank_you_title, $order)
        {
            $message =  $this->getSetting('order_success_message');
            if (isset($message) === false)
            {
                $message = static::DEFAULT_SUCCESS_MESSAGE;
            }
            return $message;
        }

        /**
         * @param boolean $hooks Whether or not to
         *                       setup the hooks on
         *                       calling the constructor
         */
        public function __construct($hooks = true)
        {

            $this->isHposEnabled = false;

            // file added in woocommerce v7.1.0, maybe removed later
            if (class_exists('Automattic\WooCommerce\Utilities\OrderUtil') and
                OrderUtil::custom_orders_table_usage_is_enabled())
            {
                $this->isHposEnabled = true;
            }

            $this->icon =  "https://cdn.razorpay.com/static/assets/logo/rzp_payment_icon.svg";
            // 1cc flags should be enabled only if merchant has access to 1cc feature
            $is1ccAvailable = false;
            $isAccCreationAvailable = false;
            $merchantPreferences = [];

            $merchantPreferences = get_transient(self::ONE_CC_MERCHANT_PREF);

            // Load preference API call only for administrative interface + razorpay payment settings page.
            if (current_user_can('administrator') &&
                (empty($merchantPreferences['features']['one_click_checkout']) === true) &&
                (isset($_GET['tab']) === true) &&
                ($_GET['tab'] === 'checkout') &&
                (isset($_GET['section']) === true) &&
                ($_GET['section'] === 'razorpay'))
            {
                if (!empty($this->getSetting('key_id')) && !empty($this->getSetting('key_secret')))
                {
                    try {

                      $api = $this->getRazorpayApiInstance();
                      $merchantPreferences = $api->request->request('GET', 'merchant/1cc_preferences');
                      set_transient( self::ONE_CC_MERCHANT_PREF, $merchantPreferences, 7200 );

                    } catch (\Exception $e) {
                      rzpLogError($e->getMessage());
                    }
                }
            }

            if (!empty($merchantPreferences['features']['one_click_checkout'])) {
                $is1ccAvailable = true;
            }

            if (!empty($merchantPreferences['features']['one_cc_store_account'])) {
                $isAccCreationAvailable = true;
            }


            if ($is1ccAvailable) {
              $this->visibleSettings = array_merge($this->visibleSettings, array(
                'enable_1cc',
                'enable_1cc_mandatory_login',
                'enable_1cc_test_mode',
                'enable_1cc_pdp_checkout',
                'enable_1cc_mini_cart_checkout',
                'enable_1cc_ga_analytics',
                'enable_1cc_fb_analytics',
                '1cc_min_cart_amount',
                '1cc_min_COD_slab_amount',
                '1cc_max_COD_slab_amount',
                'giftcard_balance_guard',
              ));

              if ($isAccCreationAvailable) {
                $this->visibleSettings = array_merge($this->visibleSettings, array(
                    '1cc_account_creation',
                ));
              }

            }

            $this->init_form_fields();
            $this->init_settings();

            // TODO: This is hacky, find a better way to do this
            // See mergeSettingsWithParentPlugin() in subscriptions for more details.
            if ($hooks)
            {
                $this->initHooks();
            }

            $this->title = $this->getSetting('title');
        }

        protected function initHooks()
        {
            add_action('woocommerce_receipt_' . $this->id, array($this, 'receipt_page'));

            add_action('woocommerce_api_' . $this->id, array($this, 'check_razorpay_response'));

            $cb = array($this, 'process_admin_options');

            if (version_compare(WOOCOMMERCE_VERSION, '2.0.0', '>='))
            {
                add_action( "woocommerce_update_options_payment_gateways_{$this->id}", array($this, 'pluginInstrumentation'));
                add_action("woocommerce_update_options_payment_gateways_{$this->id}", $cb);
                add_action( "woocommerce_update_options_payment_gateways_{$this->id}", array($this, 'autoEnableWebhook'));
                add_action( "woocommerce_update_options_payment_gateways_{$this->id}", array($this, 'addAdminCheckoutSettingsAlert'));
                add_action( "woocommerce_update_options_payment_gateways_{$this->id}",  'createAllAddressSyncCrons');
                add_action( "woocommerce_update_options_payment_gateways_{$this->id}",  'syncPluginFetchCron');
            }
            else
            {
                add_action( "woocommerce_update_options_payment_gateways", array($this, 'pluginInstrumentation'));
                add_action('woocommerce_update_options_payment_gateways', $cb);
                add_action( "woocommerce_update_options_payment_gateways", array($this, 'autoEnableWebhook'));
                add_action( "woocommerce_update_options_payment_gateways", array($this, 'addAdminCheckoutSettingsAlert'));
                add_action( "woocommerce_update_options_payment_gateways", 'createAllAddressSyncCrons');
                add_action( "woocommerce_update_options_payment_gateways_{$this->id}",  'syncPluginFetchCron');
            }

            add_action('wp_enqueue_scripts', array($this, 'enqueue_checkout_js_script_on_checkout'));
            add_filter('wp_headers', array($this, 'addShieldCspHeader'));

            add_filter('script_loader_tag', array($this, 'add_defer_to_checkout_js'), 10, 3);

            add_filter( 'woocommerce_thankyou_order_received_text', array($this, 'getCustomOrdercreationMessage'), 20, 2 );
        }
        
        private function getGeoBasedTitleAndDescription($key)
        {
            $dbValue = ($key === 'label')
                ? $this->getSetting('title')
                : (($key === 'description') ? $this->getSetting('description') : '');
            
            if (empty($dbValue) === false)
            {
                return $dbValue;
            }
            
            $locBasedTitleDes = [
                'US'    => ['label' => 'Cards', 'description' => 'Pay securely via Razorpay.'],
                'MY'    => ['label' => 'Cards, FPX, Wallets', 'description' => 'Pay securely via Razorpay.'],
                'SG'    => ['label' => 'Cards, ApplePay, PayNow, Wallets', 'description' => 'Pay securely via Razorpay.']
            ];
            
            if (function_exists('wc_get_base_location'))
            {
                $baseLocation = wc_get_base_location();
                $country = isset($baseLocation['country']) ? strtoupper($baseLocation['country']) : '';
                if (isset($locBasedTitleDes[$country][$key]))
                {
                    return $locBasedTitleDes[$country][$key];
                }
            }
			
            // Fallback to class defaults
            if ($key === 'label')
            {
                return static::DEFAULT_LABEL;
            }
            return static::DEFAULT_DESCRIPTION;
        }

        public function init_form_fields()
        {
            $webhookUrl = esc_url(admin_url('admin-post.php')) . '?action=rzp_wc_webhook';

            $defaultFormFields = array(
                'enabled' => array(
                    'title' => __('Enable/Disable', $this->id),
                    'type' => 'checkbox',
                    'label' => __('Enable this module?', $this->id),
                    'default' => 'yes'
                ),
                'title' => array(
                    'title' => __('Title', $this->id),
                    'type'=> 'text',
                    'description' => __('This controls the title which the user sees during checkout.', $this->id),
                    'default' => __($this->getGeoBasedTitleAndDescription('label'), $this->id)
                ),
                'description' => array(
                    'title' => __('Description', $this->id),
                    'type' => 'textarea',
                    'description' => __('This controls the description which the user sees during checkout.', $this->id),
                    'default' => __($this->getGeoBasedTitleAndDescription('description'), $this->id)
                ),
                'key_id' => array(
                    'title' => __('Key ID', $this->id),
                    'type' => 'text',
                    'description' => __('The key Id and key secret can be generated from "API Keys" section of Razorpay Dashboard. Use test or live for test or live mode.', $this->id)
                ),
                'key_secret' => array(
                    'title' => __('Key Secret', $this->id),
                    'type' => 'text',
                    'description' => __('The key Id and key secret can be generated from "API Keys" section of Razorpay Dashboard. Use test or live for test or live mode.', $this->id)
                ),
                'payment_action' => array(
                    'title' => __('Payment Action', $this->id),
                    'type' => 'select',
                    'description' =>  __('Payment action on order compelete', $this->id),
                    'default' => self::CAPTURE,
                    'options' => array(
                        self::AUTHORIZE => 'Authorize',
                        self::CAPTURE   => 'Authorize and Capture'
                    )
                ),
                'order_success_message' => array(
                    'title' => __('Order Completion Message', $this->id),
                    'type'  => 'textarea',
                    'description' =>  __('Message to be displayed after a successful order', $this->id),
                    'default' =>  __(STATIC::DEFAULT_SUCCESS_MESSAGE, $this->id),
                ),
                'enable_1cc_debug_mode' => array( //Added this config for both native and 1cc merchants
                    'title'       => __('Activate debug mode'),
                    'type'        => 'checkbox',
                    'description' => 'When debug mode is active, API logs and errors are collected and stored in your Woocommerce dashboard. It is recommended to keep this activated.',
                    'label'       => __('Enable debug mode'),
                    'default'     => 'yes',
                ),
            );

            do_action_ref_array( 'setup_extra_setting_fields', array( &$defaultFormFields ) );

            foreach ($defaultFormFields as $key => $value)
            {
                if (in_array($key, $this->visibleSettings, true))
                {
                    $this->form_fields[$key] = $value;
                }
            }

            //Affordability Widget Code
            $currentSection = isset($_GET["section"]) ? sanitize_text_field($_GET["section"]) : "";

            if (is_admin() and
                (($currentSection === "razorpay") or
                ($currentSection === "affordability-widget")))
            {
                try
                {
                    if (isset($_POST['woocommerce_razorpay_key_id']) and
                        empty($_POST['woocommerce_razorpay_key_id']) === false and
                        isset($_POST['woocommerce_razorpay_key_secret']) and
                        empty($_POST['woocommerce_razorpay_key_secret']) === false)
                    {
                        $key_id = $_POST['woocommerce_razorpay_key_id'];
                        $api = new Api($_POST['woocommerce_razorpay_key_id'], $_POST['woocommerce_razorpay_key_secret']);
                    }
                    else
                    {
                        $key_id = $this->getSetting('key_id');
                        $api = $this->getRazorpayApiInstance();
                    }

                    if (empty($key_id) === true)
                    {
                        return;
                    }

                    $modeCode      = (strpos($key_id, 'rzp_test_') === 0) ? 2 : 1;
                    $widgetSetResp = $api->request->request('GET', 'app/merchant/api/verify/3/' . $modeCode);
                    $widgetResp    = $api->request->request('GET', 'app/merchant/api/verify/4/' . $modeCode);

                    $afdEnabled = (isset($widgetSetResp['enabled']) and $widgetSetResp['enabled'] === true) or
                                  (isset($widgetResp['enabled'])    and $widgetResp['enabled'] === true);

                    update_option('rzp_afd_enable', 'no');
                    update_option('rzp_rtb_enable', 'no');

                    if ($afdEnabled)
                    {
                        add_action('woocommerce_sections_checkout', 'addSubSection');
                        add_action('woocommerce_settings_tabs_checkout', 'displayAffordabilityWidgetSettings');
                        add_action('woocommerce_update_options_checkout', 'updateAffordabilityWidgetSettings');
                        update_option('rzp_afd_enable', 'yes');
                    }

                    $rtbActivationStatus = $api->request->request('GET', 'rtb?key_id=' . $key_id);

                    if (isset($rtbActivationStatus['widget_enabled']) and
                        $rtbActivationStatus['widget_enabled'] === true)
                    {
                        $this->form_fields['rtb_widget_title'] =  array(
                            'title' => '<span style="font-size: 20px;">' . __('Razorpay Trusted Business'). '</span>',
                            'type' => 'title'
                        );

                        $this->form_fields['enable_rtb_widget'] =  array(
                            'title'                 => __('RTB Widget Enable/Disable'),
                            'type'                  => 'checkbox',
                            'desc'                  => __('Enable RTB Widget?'),
                            'default'               => 'no',
                            'id'                    => 'rzp_rtb_enable'
                        );
                        update_option('rzp_rtb_enable', 'yes');
                    }

                    update_option('rzp_afd_feature_checked', 'yes');
                    update_option('rzp_rtb_feature_checked', 'yes');
                }
                catch (\Exception $e)
                {
                    rzpLogError($e->getMessage());

                    $trackObject = $this->newTrackPluginInstrumentation();
                    $properties = [
                        'error' => $e->getMessage()
                    ];
                    $trackObject->rzpTrackDataLake('razorpay.afd.rtb.set.features.failed', $properties);

                    return;
                }
            }
        }

        protected function getWebhookUrl()
        {
            return esc_url(admin_url('admin-post.php')) . '?action=rzp_wc_webhook';
        }

        protected function triggerValidationInstrumentation($data)
        {
            $properties = [
                'page_url'            => $_SERVER['REQUEST_SCHEME'] . '://' . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI'],
                'field_type'          => 'text',
                'field_name'          => 'key_id or key_secret',
                'is_plugin_activated' => ($this->getSetting('enabled') === 'yes') ? true : false
            ];

            $properties = array_merge($properties, $data);

            $trackObject = $this->newTrackPluginInstrumentation($this->getSetting('key_id'), '');
            $response = $trackObject->rzpTrackSegment('formfield.validation.error', $properties);
            $trackObject->rzpTrackDataLake('formfield.validation.error', $properties);
        }

        public function autoEnableWebhook()
        {
            $webhookExist = false;
            $webhookUrl   = $this->getWebhookUrl();

            $key_id      = $this->getSetting('key_id');
            $key_secret  = $this->getSetting('key_secret');
            $enabled     = true;
            $secret = (empty($this->getSetting('webhook_secret')) === true) ? get_option('webhook_secret') : $this->getSetting('webhook_secret');

            $secret = (empty($secret) === false) ? $secret : $this->generateSecret();

            update_option('webhook_secret', $secret);
            $getWebhookFlag =  get_option('webhook_enable_flag');
            $time = time();

            if (empty($getWebhookFlag))
            {
                add_option('webhook_enable_flag', $time);
            }
            else
            {
                update_option('webhook_enable_flag', $time);
            }
            //validating the key id and key secret set properly or not.
            if($key_id == null || $key_secret == null)
            {
                $validationErrorProperties = $this->triggerValidationInstrumentation(
                    ['error' => 'Key Id and or Key Secret is null']);
                ?>
                <div class="notice error is-dismissible" >
                    <p><b><?php _e( 'Key Id and Key Secret are required.'); ?><b></p>
                </div>
                <?php

                rzpLogError('Key Id and Key Secret are required.');
                return;
            }

            try
            {
                $api = $this->getRazorpayApiInstance();
                $validateKeySecret = $api->request->request("GET", "orders");
            }
            catch (Exception $e)
            {
                $validationErrorProperties = $this->triggerValidationInstrumentation(
                    ['error' => 'Invalid Key Id and Key Secret']);
                ?>
                <div class="notice error is-dismissible" >
                    <p><b><?php _e( 'Please check Key Id and Key Secret.'); ?></b></p>
                </div>
                <?php

                $log = array(
                    'message' => $e->getMessage(),
                );
                rzpLogError(json_encode($log));

                return;
            }

            $domain = parse_url($webhookUrl, PHP_URL_HOST);

            $domain_ip = gethostbyname($domain);

            if (!filter_var($domain_ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE))
            {
                ?>
                <div class="notice error is-dismissible" >
                    <p><b><?php _e( 'Could not enable webhook for localhost server.'); ?><b></p>
                </div>
                <?php

                rzpLogError('Could not enable webhook for localhost');
                return;
            }
            $skip = 0;
            $count = 10;
            $webhookItems= [];

            do {
                $webhook = $this->webhookAPI("GET", "webhooks?count=".$count."&skip=".$skip);
                $skip += 10;
                if ($webhook['count'] > 0)
                {
                    foreach ($webhook['items'] as $key => $value)
                    {
                        $webhookItems[] = $value;
                    }
                }
            } while ( $webhook['count'] === $count);

            $subscriptionWebhookFlag =  get_option('rzp_subscription_webhook_enable_flag');

            if ($subscriptionWebhookFlag)
            {
                $this->defaultWebhookEvents += array(
                    'subscription.cancelled' => true,
                    'subscription.resumed'   => true,
                    'subscription.paused'    => true,
                    'subscription.charged'   => true
                );
            }

            $data = [
                'url'    => $webhookUrl,
                'active' => $enabled,
                'events' => $this->defaultWebhookEvents,
                'secret' => $secret,
            ];

            if (count($webhookItems) > 0)
            {
                foreach ($webhookItems as $key => $value)
                {
                    if ($value['url'] === $webhookUrl)
                    {
                        foreach ($value['events'] as $evntkey => $evntval)
                        {
                            if (($evntval == 1) and
                                (in_array($evntkey, $this->supportedWebhookEvents) === true))
                            {
                                $this->defaultWebhookEvents[$evntkey] =  true;
                            }
                        }

                        if (!$subscriptionWebhookFlag)
                        {
                            unset($this->defaultWebhookEvents['subscription.cancelled']);
                            unset($this->defaultWebhookEvents['subscription.resumed']);
                            unset($this->defaultWebhookEvents['subscription.paused']);
                            unset($this->defaultWebhookEvents['subscription.charged']);
                        }

                        $data = [
                            'url'    => $webhookUrl,
                            'active' => $enabled,
                            'events' => $this->defaultWebhookEvents,
                            'secret' => $secret,
                        ];
                        $webhookExist  = true;
                        $webhookId     = $value['id'];
                    }
                }
            }

            $webhookProperties = [
                'page_url'       => $_SERVER['REQUEST_SCHEME'] . '://' . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI'],
                'prev_page_url'  => $_SERVER['HTTP_REFERER'],
                'is_plugin_activated' => ($this->getSetting('enabled') === 'yes') ? true : false,
                'events_selected'     => $this->defaultWebhookEvents,
            ];

            if ($webhookExist)
            {
                $trackObject = $this->newTrackPluginInstrumentation($this->getSetting('key_id'), '');
                $response = $trackObject->rzpTrackSegment('autowebhook.updated', $webhookProperties);
                $trackObject->rzpTrackDataLake('autowebhook.updated', $webhookProperties);

                rzpLogInfo('Updating razorpay webhook');
                return $this->webhookAPI('PUT', "webhooks/" . $webhookId, $data);
            }
            else
            {
                $trackObject = $this->newTrackPluginInstrumentation($this->getSetting('key_id'), '');
                $response = $trackObject->rzpTrackSegment('autowebhook.created', $webhookProperties);
                $trackObject->rzpTrackDataLake('autowebhook.created', $webhookProperties);

                rzpLogInfo('Creating razorpay webhook');
                return $this->webhookAPI('POST', "webhooks/", $data);
            }
        }

        public function newTrackPluginInstrumentation($key = "", $secret = "")
        {
            $api = $this->getRazorpayApiInstance($key, $secret);

            return new TrackPluginInstrumentation($api, $key);
        }

        public function enqueue_checkout_js_script_on_checkout()
        {
            if (is_checkout())
            {
                wp_enqueue_script(
                    'razorpay-checkout-js',
                    'https://checkout.razorpay.com/v1/checkout.js',
                    [],
                    null,
                    false // Load script in footer
                );
                wp_add_inline_script('razorpay-checkout-js', $this->getShieldDeviceIdJs());
            }
        }

        private function getShieldDeviceIdJs()
        {
            return <<<'SHIELDJS'
(function() {
    // Single fingerprint — used by both sync djb2 path and async SHA-1 path
    var fingerprint = [
        navigator.userAgent, navigator.language,
        new Date().getTimezoneOffset(), navigator.platform,
        navigator.hardwareConcurrency, screen.colorDepth,
        screen.width + 'x' + screen.height,
        screen.width * screen.height, window.devicePixelRatio
    ].join('|');

    // SHA-1 is used for collision-resistance in a device fingerprint, not cryptographic security
    function generateDeviceIdAsync() {
        if (window.crypto && window.crypto.subtle) {
            var encoder = new TextEncoder();
            return window.crypto.subtle.digest('SHA-1', encoder.encode(fingerprint)).then(function(buf) {
                var hex = Array.from(new Uint8Array(buf)).map(function(b) {
                    return b.toString(16).padStart(2, '0');
                }).join('');
                return '1.' + hex + '.' + Date.now() + '.' + Math.floor(Math.random() * 100000000);
            });
        }
        return Promise.resolve(null);
    }

    function setDeviceId(id) {
        if (!id) { return; }
        try { localStorage.setItem('rzp_device_id', id); } catch(e) {}
        // Persist in cookie so Block Checkout (Gutenberg) REST requests can read it server-side
        var secure = location.protocol === 'https:' ? '; Secure' : '';
        document.cookie = 'rzp_device_id=' + encodeURIComponent(id)
            + '; path=/; SameSite=Strict; max-age=31536000' + secure;
        var input = document.getElementById('rzp_device_id_field');
        if (input) { input.value = id; }
    }

    document.addEventListener('DOMContentLoaded', function() {
        // Check localStorage first — if a previously stored ID exists, reuse it
        var stored = null;
        try { stored = localStorage.getItem('rzp_device_id'); } catch(e) {}

        if (stored) {
            // Re-apply to cookie/field in case they were cleared
            setDeviceId(stored);
        } else {
            // Set synchronous djb2 value immediately so fast submits always capture a device ID
            var syncHash = 5381;
            for (var i = 0; i < fingerprint.length; i++) {
                syncHash = ((syncHash << 5) + syncHash) + fingerprint.charCodeAt(i);
                syncHash = syncHash & syncHash;
            }
            var syncId = '1.' + (syncHash >>> 0).toString(16) + '.' + Date.now() + '.' + Math.floor(Math.random() * 100000000);
            setDeviceId(syncId);

            // Then upgrade to crypto-based ID asynchronously if available
            generateDeviceIdAsync().then(function(id) { setDeviceId(id); });
        }

        // Inject hidden input for classic checkout form (Block Checkout uses cookie instead)
        var form = document.querySelector('form.woocommerce-checkout');
        if (!form) { return; }
        var input = document.createElement('input');
        input.type  = 'hidden';
        input.name  = 'rzp_device_id';
        input.id    = 'rzp_device_id_field';
        input.value = stored || '';
        form.appendChild(input);
    });
})();
SHIELDJS;
        }

        public function add_defer_to_checkout_js($tag, $handle, $src)
        {
            if ('razorpay-checkout-js' === $handle)
            {
                return '<script src="' . esc_url($src) . '" defer="defer"></script>' . "\n";
            }

            return $tag;
        }

        public function pluginInstrumentation()
        {
            if (empty($_POST['woocommerce_razorpay_key_id']) or
                empty($_POST['woocommerce_razorpay_key_secret']))
            {
                error_log('Key Id and Key Secret are required.');
                return;
            }

            $trackObject = $this->newTrackPluginInstrumentation($_POST['woocommerce_razorpay_key_id'], $_POST['woocommerce_razorpay_key_secret']);

            $existingVersion = get_option('rzp_woocommerce_current_version');

            if(isset($existingVersion))
            {
                update_option('rzp_woocommerce_current_version', get_plugin_data(__FILE__)['Version']);
            }
            else
            {
                add_option('rzp_woocommerce_current_version', get_plugin_data(__FILE__)['Version']);
            }

            try
            {
                global $wpdb;
                $isTransactingUser = false;

                $orderTable = $wpdb->prefix . 'wc_orders';

                if($this->isHposEnabled)
                {
                    $rzpTrancationData = $wpdb->get_row($wpdb->prepare("SELECT id FROM $orderTable AS P WHERE payment_method = %s", "razorpay"));
                }
                else
                {
                    $rzpTrancationData = $wpdb->get_row($wpdb->prepare("SELECT post_id FROM $wpdb->postmeta AS P WHERE meta_key = %s AND meta_value = %s", "_payment_method", "razorpay"));
                }

                $arrayPost = json_decode(json_encode($rzpTrancationData), true);

                if (empty($arrayPost) === false and
                    ($arrayPost == null) === false)
                {
                    $isTransactingUser = true;
                }
            }
            catch (\Razorpay\Api\Errors\Error $e)
            {
                ?>
                <div class="notice error is-dismissible" >
                    <p><b><?php _e( 'Please check Key Id and Key Secret.'); ?></b></p>
                </div>
                <?php
                error_log('Please check Key Id and Key Secret.');
                return;
            }
            catch (\Exception $e)
            {
                ?>
                <div class="notice error is-dismissible" >
                    <p><b><?php _e( 'something went wrong'); ?></b></p>
                </div>
                <?php
                error_log($e->getMessage());
                return;
            }

            $authEvent = '';
            $pluginStatusEvent = '';

            $authProperties = [
                'is_key_id_populated'     => true,
                'is_key_secret_populated' => true,
                'page_url'                => $_SERVER['REQUEST_SCHEME'] . '://' . $_SERVER['HTTP_HOST'].$_SERVER['REQUEST_URI'],
                'auth_successful_status'  => true,
                'is_plugin_activated'     => (isset($_POST['woocommerce_razorpay_enabled'])) ? true :false
            ];

            // for enable and disable plugin
            $pluginStatusProperties = [
                'current_status'      => ($this->getSetting('enabled')==='yes') ? 'enabled' :'disabled',
                'is_transacting_user' => $isTransactingUser
            ];

            if (empty($this->getSetting('key_id')) and
                empty($this->getSetting('key_secret')))
            {
                $authEvent = 'saving auth details';

                if(empty($_POST['woocommerce_razorpay_enabled']) === false)
                {
                    $pluginStatusEvent = 'plugin enabled';
                }
            }
            else
            {
                $authEvent = 'updating auth details';
            }

            $response = $trackObject->rzpTrackSegment($authEvent, $authProperties);

            $trackObject->rzpTrackDataLake($authEvent, $authProperties);

            if ((empty($_POST['woocommerce_razorpay_enabled']) === false) and
                ($this->getSetting('enabled') === 'no'))
            {
                $pluginStatusEvent = 'plugin enabled';
            }
            elseif ((empty($_POST['woocommerce_razorpay_enabled']) === true) and
                ($this->getSetting('enabled') === 'yes'))
            {
                $pluginStatusEvent = 'plugin disabled';
            }

            if ($pluginStatusEvent !== '')
            {
                $response = $trackObject->rzpTrackSegment($pluginStatusEvent, $pluginStatusProperties);

                $trackObject->rzpTrackDataLake($pluginStatusEvent, $pluginStatusProperties);
            }
        }

        public function generateSecret()
        {
            $alphanumericString = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ-=~!@#$%^&*()_+,./<>?;:[]{}|abcdefghijklmnopqrstuvwxyz';
            $secret = substr(str_shuffle($alphanumericString), 0, 20);

            return $secret;
        }

        /**
         * Register 1CC signing secret with Razorpay internal API using private auth.
         * Caller MUST pass credentials; this method will not fetch from settings.
         *
         * @param string $keyId
         * @param string $keySec
         * @return string|false The registered secret on success, false otherwise
         */
        public function registerRzp1ccSigningSecret($keyId, $keySec)
        {
            // Always generate a new secret for registration
            $secret = $this->generateSecret();

            $payload = array(
                'key_id'   => $keyId,
                'platform' => 'woocommerce',
                'secret'   => $secret,
            );

            try
            {
                $api      = $this->getRazorpayApiInstance($keyId, $keySec);
                $response = $api->request->request('POST', 'magic/merchant/auth/secret', $payload);

                if (is_array($response) && isset($response['success']) && $response['success'] === true)
                {
                    return $secret;
                }
                return false;
            }
            catch (\Exception $e)
            {
                rzpLogError("Register 1cc signing secret failed: " . $e->getMessage());
                return false;
            }
        }

        // showing notice : status of 1cc active / inactive message in admin dashboard
        function addAdminCheckoutSettingsAlert() {
            $enable_1cc  = $this->getSetting('enable_1cc');
            if($enable_1cc == 'no')
            {
                ?>
                    <div class="notice error is-dismissible" >
                        <p><b><?php _e( 'We are sorry to see you opt out of Magic Checkout experience. Please help us understand what went wrong by filling up this form.'); ?></b></p>
                    </div>
                <?php
                error_log('1cc is disabled.');
                return;
            }
            elseif ($enable_1cc == 'yes')
            {
                ?>
                    <div class="notice notice-success is-dismissible" >
                        <p><b><?php _e( 'You are Live with Magic Checkout.'); ?></b></p>
                    </div>
                <?php
                return;
            }
        }

        protected function webhookAPI($method, $url, $data = array())
        {
            $webhook = [];
            try
            {
                $api = $this->getRazorpayApiInstance();
                $api->setHeader('Content-Type', 'application/x-www-form-urlencoded');

                $webhook = $api->request->request($method, $url, $data);
            }
            catch(Exception $e)
            {
                $log = array(
                    'message' => $e->getMessage(),
                );

                $trackObject = $this->newTrackPluginInstrumentation();
                $properties = [
                    'error'     => $e->getMessage(),
                    'method'    => $method,
                    'url'       => $url
                ];
                $trackObject->rzpTrackDataLake('razorpay.webhook.api.failed', $properties);

                rzpLogError(json_encode($log));
            }

            return $webhook;
        }

        /**
         * Without both API keys no Razorpay order can be created and no callback can be verified, so the gateway
         * is not offered at checkout. Limited to this gateway id: add-ons that extend the class keep their own rule.
         */
        public function is_available()
        {
            if ($this->id === 'razorpay' &&
                (empty($this->getSetting('key_id')) || empty($this->getSetting('key_secret'))))
            {
                return false;
            }

            return parent::is_available();
        }

        public function admin_options()
        {
            echo '<h3>'.__('Razorpay Payment Gateway', $this->id) . '</h3>';
            echo '<p>'.__('Allows payments by Credit/Debit Cards, NetBanking, UPI, and multiple Wallets') . '</p>';
            echo '<p>'.__('First <a href="https://easy.razorpay.com/onboarding?recommended_product=payment_gateway&source=woocommerce" target="_blank" onclick="rzpSignupClicked(event)">signup</a> for a Razorpay account or
            <a href="https://dashboard.razorpay.com/signin?screen=sign_in&source=woocommerce" target="_blank" onclick="rzpLoginClicked(event)">login</a> if you have an existing account.'). '</p>';
            echo '<table class="form-table">';

            // Generate the HTML For the settings form.
            $this->generate_settings_html();
            echo '</table>';
        }

        public function get_description()
        {
            return $this->getSetting('description');
        }

        /**
         * Receipt Page
         * @param string $orderId WC Order Id
         **/
        function receipt_page($orderId)
        {
            foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $value)
            {
                if ($value['function'] === 'output' and
                    stripos($value['file'], 'themes/divi') !== false and
                    basename($value['file'], ".php") !== 'CheckoutPaymentInfo')
                {
                    return;
                }
            }

            echo $this->generate_razorpay_form($orderId);
        }

        /**
         * Returns key to use in session for storing Razorpay order Id
         * @param  string $orderId Razorpay Order Id
         * @return string Session Key
         */
        protected function getOrderSessionKey($orderId)
        {
            if ($this->isHposEnabled) {
               $order = wc_get_order($orderId);
               $is1ccOrder = $order->get_meta('is_magic_checkout_order');
            }else{
                $is1ccOrder = get_post_meta( $orderId, 'is_magic_checkout_order', true );
            }

            if($is1ccOrder == 'yes')
            {
                return self::RAZORPAY_ORDER_ID_1CC . $orderId;
            }
            return self::RAZORPAY_ORDER_ID . $orderId;
        }

        /**
         * Given a order Id, find the associated
         * Razorpay Order from the session and verify
         * that is is still correct. If not found
         * (or incorrect), create a new Razorpay Order
         *
         * @param  string $orderId Order Id
         * @return mixed Razorpay Order Id or Exception
         */
        public function createOrGetRazorpayOrderId($order, $orderId, $is1ccCheckout = 'no')
        {
            global $woocommerce;
            rzpLogInfo("createOrGetRazorpayOrderId $orderId and is1ccCheckout is set to $is1ccCheckout");

            $create = false;

            if($is1ccCheckout == 'no')
            {
                if ($this->isHposEnabled) {
                    $order->update_meta_data( 'is_magic_checkout_order', 'no' );
                    $order->save();
                }else{
                    update_post_meta($orderId, 'is_magic_checkout_order', 'no');
                }

                rzpLogInfo("Called createOrGetRazorpayOrderId with params orderId $orderId and is_magic_checkout_order is set to no");
            }

            $sessionKey = $this->getOrderSessionKey($orderId);

            try
            {
                if ($this->isHposEnabled) 
                {
                    $razorpayOrderId = $order->get_meta($sessionKey);
                }
                else
                {
                    $razorpayOrderId = get_post_meta($orderId, $sessionKey, true);
                }
                rzpLogInfo("razorpayOrderId $razorpayOrderId | sessionKey $sessionKey");
                // If we don't have an Order
                // or the if the order is present in transient but doesn't match what we have saved
                if (($razorpayOrderId === false || $razorpayOrderId == "") or
                    (($razorpayOrderId and ($this->verifyOrderAmount($razorpayOrderId, $orderId, $is1ccCheckout)) === false)))
                {
                    $create = true;
                }
                else
                {
                    return $razorpayOrderId;
                }
            }
                // Order doesn't exist or verification failed
                // So try creating one
            catch (Exception $e)
            {
                $create = true;
            }

            if ($create)
            {
                try
                {
                    return $this->createRazorpayOrderId($orderId, $sessionKey);
                }
                    // For the bad request errors, it's safe to show the message to the customer.
                catch (Errors\BadRequestError $e)
                {
                    return $e;
                }
                    // For any other exceptions, we make sure that the error message
                    // does not propagate to the front-end.
                catch (Exception $e)
                {
                    return new Exception("Payment failed");
                }
            }
        }

        /**
         * Returns redirect URL post payment processing
         * @return string redirect URL
         */
        private function getRedirectUrl($orderId)
        {
            $order = wc_get_order($orderId);

            $query = [
                'wc-api' => $this->id,
                'order_key' => $order->get_order_key(),
            ];

            return add_query_arg($query, trailingslashit(get_home_url()));
        }

        /**
         * Specific payment parameters to be passed to checkout
         * for payment processing
         * @param  string $orderId WC Order Id
         * @return array payment params
         */
        protected function getRazorpayPaymentParams($order, $orderId)
        {
            rzpLogInfo("getRazorpayPaymentParams $orderId");

            $razorpayOrderId = $this->createOrGetRazorpayOrderId($order, $orderId);

            if ($razorpayOrderId === null)
            {
                throw new Exception('RAZORPAY ERROR: Razorpay API could not be reached');
            }
            else if ($razorpayOrderId instanceof Exception)
            {
                $message = $razorpayOrderId->getMessage();

                throw new Exception("RAZORPAY ERROR: Order creation failed with the message: '$message'.");
            }

            return [
                'order_id'  =>  $razorpayOrderId
            ];
        }

        /**
         * Generate razorpay button link
         * @param string $orderId WC Order Id
         **/
        public function generate_razorpay_form($orderId)
        {
            $order = wc_get_order($orderId);

            try
            {
                $params = $this->getRazorpayPaymentParams($order, $orderId);
            }
            catch (Exception $e)
            {
                return $e->getMessage();
            }

            $checkoutArgs = $this->getCheckoutArguments($order, $params);

            $html = '<p>'.__('Thank you for your order, please click the button below to pay with Razorpay.', $this->id).'</p>';

            $html .= $this->generateOrderForm($checkoutArgs);

            return $html;
        }

        /**
         * default parameters passed to checkout
         * @param  WC_Order $order WC Order
         * @return array checkout params
         */
        public function getDefaultCheckoutArguments($order)
        {
            global $woocommerce;

            $orderId = $order->get_order_number();

            $wcOrderId = $order->get_id();

            $callbackUrl = $this->getRedirectUrl($wcOrderId);

            $sessionKey = $this->getOrderSessionKey($wcOrderId);

            $orderData = wc_get_order($wcOrderId);

            if ($orderData) {
                if ($this->isHposEnabled) 
                {
                    $razorpayOrderId = $orderData->get_meta($sessionKey);
                }
                else
                {
                    $razorpayOrderId = get_post_meta($wcOrderId, $sessionKey, true);
                }
            } 
            $productinfo = "Order $orderId";

            return array(
                'key'          => $this->getSetting('key_id'),
                'name'         => html_entity_decode(get_bloginfo('name'), ENT_QUOTES),
                'currency'     => self::INR,
                'description'  => $productinfo,
                'notes'        => array(
                    self::WC_ORDER_ID       => $wcOrderId,
                    self::WC_ORDER_NUMBER   => $orderId
                ),
                'order_id'     => $razorpayOrderId,
                'callback_url' => $callbackUrl,
                'prefill'      => $this->getCustomerInfo($order)
            );
        }

        /**
         * @param  WC_Order $order
         * @return string currency
         */
        private function getOrderCurrency($order)
        {
            if (version_compare(WOOCOMMERCE_VERSION, '2.7.0', '>='))
            {
                return $order->get_currency();
            }

            return $order->get_order_currency();
        }

        /**
         * Returns array of checkout params
         */
        private function getCheckoutArguments($order, $params)
        {
            $args = $this->getDefaultCheckoutArguments($order);

            $currency = $this->getOrderCurrency($order);

            if (empty($currency) === false)
            {
                $args['currency'] = $currency;
            }

            // The list of valid currencies is at https://razorpay.freshdesk.com/support/solutions/articles/11000065530-what-currencies-does-razorpay-support-

            $args = array_merge($args, $params);

            return $args;
        }

        public function getCustomerInfo($order)
        {
            if (version_compare(WOOCOMMERCE_VERSION, '2.7.0', '>='))
            {
                $args = array(
                    'name'    => $order->get_billing_first_name() . ' ' . $order->get_billing_last_name(),
                    'email'   => $order->get_billing_email(),
                    'contact' => $order->get_billing_phone(),
                );
            }
            else
            {
                $args = array(
                    'name'    => $order->billing_first_name . ' ' . $order->billing_last_name,
                    'email'   => $order->billing_email,
                    'contact' => $order->billing_phone,
                );
            }

            return $args;
        }

        private function getClientIp()
        {
            // HTTP_X_FORWARDED_FOR is user-controlled and not validated against a trusted proxy
            // allowlist — used for fraud-signal analytics only, not as a verified IP.
            if (!empty($_SERVER['HTTP_X_FORWARDED_FOR']))
            {
                $ips = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
                return trim($ips[0]);
            }
            return isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
        }

        private function buildShieldLineItems($order)
        {
            $lineItems = [];
            foreach ($order->get_items() as $itemId => $item)
            {
                $product = $item->get_product();
                if (!$product)
                {
                    continue;
                }
                // Use actual paid price from the order (after discounts), not catalog price
                $price      = (int) round(($item->get_total() / max(1, $item->get_quantity())) * 100);
                $salePrice  = $product->get_sale_price();
                $offerPrice = ($salePrice !== '' && $salePrice !== null)
                    ? (int) round((float) $salePrice * 100)
                    : $price;
                // Cap offer_price at actual paid price — coupon discounts don't set a sale price,
                // so without this cap offer_price can be higher than the price the customer paid
                $offerPrice = min($offerPrice, $price);
                // get_image_id() returns 0 (not null) when no image is set — use ?: not ??
                $productImage = $product->get_image_id() ?: null;

                $lineItems[] = [
                    'type'        => 'e-commerce',
                    'sku'         => (string) $product->get_sku(),
                    'variant_id'  => (string) $item->get_variation_id(),
                    'price'       => $price,
                    'offer_price' => max(0, $offerPrice),
                    'tax_amount'  => (int) round(($item->get_total_tax() / max(1, $item->get_quantity())) * 100),
                    'quantity'    => (int) $item->get_quantity(),
                    'name'        => mb_substr($item->get_name(), 0, 125, 'UTF-8'),
                    'description' => mb_substr($item->get_name(), 0, 125, 'UTF-8'),
                    'image_url'   => (string) ($productImage ? wp_get_attachment_url($productImage) : ''),
                    'product_url' => (string) $product->get_permalink(),
                ];
            }
            return $lineItems;
        }

        private function buildShieldCustomerDetails($order)
        {
            $name = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());

            $billingAddress  = $this->buildShieldAddress($order, 'billing');
            $shippingCountry = $order->get_shipping_country();
            // Reuse cached billingAddress — avoids building it twice when no shipping country is set
            $shippingAddress = !empty($shippingCountry)
                ? $this->buildShieldAddress($order, 'shipping')
                : $billingAddress;

            return [
                'name'             => $name,
                'email'            => (string) $order->get_billing_email(),
                'contact'          => (string) $order->get_billing_phone(),
                'insights'         => ['has_account' => ($order->get_user_id() > 0)],
                'billing_address'  => $billingAddress,
                'shipping_address' => $shippingAddress,
            ];
        }

        private function buildShieldAddress($order, $type)
        {
            $iso2 = (string) call_user_func([$order, "get_{$type}_country"]);
            $iso3 = isset(self::$iso3CountryMap[$iso2]) ? self::$iso3CountryMap[$iso2] : $iso2;
            $name = trim(
                call_user_func([$order, "get_{$type}_first_name"]) . ' ' .
                call_user_func([$order, "get_{$type}_last_name"])
            );

            return [
                'line1'     => (string) call_user_func([$order, "get_{$type}_address_1"]),
                'line2'     => (string) call_user_func([$order, "get_{$type}_address_2"]),
                'city'      => (string) call_user_func([$order, "get_{$type}_city"]),
                'state'     => (string) call_user_func([$order, "get_{$type}_state"]),
                'zipcode'   => (string) call_user_func([$order, "get_{$type}_postcode"]),
                'country'   => $iso3,
                'name'      => $name,
                'contact'   => (string) $order->get_billing_phone(),
                'latitude'  => null,
                'longitude' => null,
            ];
        }

        public function addShieldCspHeader($headers)
        {
            // Only modify headers on the checkout page where Shield JS is actually injected
            if (!is_checkout())
            {
                return $headers;
            }
            // If no CSP header exists we intentionally don't add one — WP sites commonly omit CSP
            // and adding a partial one here could break other scripts.
            if (isset($headers['Content-Security-Policy']))
            {
                $source = 'https://cdn.razorpay.com';
                $csp    = $headers['Content-Security-Policy'];
                // Guard against duplicate: only modify if source not already present
                if (strpos($csp, $source) === false)
                {
                    if (preg_match('/\bscript-src\b/i', $csp))
                    {
                        // Merge into the existing script-src directive (appending a second script-src
                        // is invalid; browsers only honour the first occurrence)
                        $csp = preg_replace('/\bscript-src\b([^;]*)/i', 'script-src$1 ' . $source, $csp, 1);
                    }
                    else
                    {
                        $csp .= '; script-src ' . $source;
                    }
                    $headers['Content-Security-Policy'] = $csp;
                }
            }
            return $headers;
        }

        protected function createRazorpayOrderId($orderId, $sessionKey)
        {
            rzpLogInfo("Called createRazorpayOrderId with params orderId $orderId and sessionKey $sessionKey");

            // Calls the helper function to create order data
            global $woocommerce;
            global $wpdb;

            $api = $this->getRazorpayApiInstance();

            $data = $this->getOrderCreationData($orderId);
            rzpLogInfo('For order ' . $orderId);
            rzpLogInfo(json_encode($data));
            try
            {
                if ($data['currency'] === "KWD" or
                    $data['currency'] === "OMR" or
                    $data['currency'] === "BHD")
                {
                    throw new Exception($data['currency'] . " currency is not supported at the moment.");
                }

                $razorpayOrder = $api->order->create($data);
            }
            catch (Exception $e)
            {
                rzpLogInfo("rzp order error " . $e->getMessage());

                $trackObject = $this->newTrackPluginInstrumentation();
                $properties = [
                    'error' => $e->getMessage()
                ];
                $trackObject->rzpTrackDataLake('razorpay.create.order.failed', $properties);

                return $e;
            }

            $getWebhookFlag =  get_option('webhook_enable_flag');
            $time = time();

            if (empty($getWebhookFlag) == false)
            {
                    if ($getWebhookFlag + 43200 < time())
                    {
                        $this->autoEnableWebhook();
                    }
            }
            else
            {
                    update_option('webhook_enable_flag', $time);
                    $this->autoEnableWebhook();
            }

            $razorpayOrderId = $razorpayOrder['id'];

            $order = wc_get_order($orderId);
			if ($order) {
                // Update or create the meta data using the session key
                if ($this->isHposEnabled) 
                {
                    $order->update_meta_data($sessionKey, $razorpayOrderId);
                    $order->save();
                }
                else
                {
                    update_post_meta($orderId, $sessionKey, $razorpayOrderId);
                }
                rzpLogInfo("Meta data saved for Order ID {$orderId} with key {$sessionKey} and value {$razorpayOrderId}.");

            } else {
                rzpLogInfo("Order not found for order ID {$orderId}. Unable to update order meta.");
            }

            rzpLogInfo('For order session key ' . $sessionKey);
            //update it in order comments
            $order = wc_get_order($orderId);

            $order->add_order_note("Razorpay OrderId: $razorpayOrderId");

            try
            {
                // insert record in webhook table
                $wpdb->insert(
                    $wpdb->prefix . "rzp_webhook_requests",
                    array(
                        'integration'                   => self::RZP_INTEGRATION,
                        'order_id'                      => $orderId,
                        'rzp_order_id'                  => $razorpayOrderId,
                        'rzp_webhook_data'              => '[]',
                        'rzp_update_order_cron_status'  => self::RZP_ORDER_CREATED
                    )
                );
            }
            catch (Exception $e)
            {
                rzpLogError("Failed to insert order in rzp_webhook_requests table: " . $e->getMessage());
            }

            return $razorpayOrderId;
        }

        protected function verifyOrderAmount($razorpayOrderId, $orderId, $is1ccCheckout = 'no')
        {
            rzpLogInfo("Called verifyOrderAmount with params orderId $orderId and rzporderId $razorpayOrderId");
            $order = wc_get_order($orderId);

            $api = $this->getRazorpayApiInstance();

            try
            {
                $razorpayOrder = $api->order->fetch($razorpayOrderId);
            }
            catch (Exception $e)
            {
                $message = $e->getMessage();
                rzpLogInfo("Failed at verifyOrderAmount with $message");
                $trackObject = $this->newTrackPluginInstrumentation();
                $properties = [
                    'error' => $message
                ];
                $trackObject->rzpTrackDataLake('razorpay.order.amount.validation.failed', $properties);

                // Not verified: the caller creates a fresh Razorpay order instead of reusing this one
                return false;
            }

            $orderCreationData = $this->getOrderCreationData($orderId);

            $razorpayOrderArgs = array(
                'id'        => $razorpayOrderId,
                'currency'  => $orderCreationData['currency'],
                'receipt'   => (string) $orderId,
            );

            if($is1ccCheckout == 'no'){
                $razorpayOrderArgs['amount'] = $orderCreationData['amount'];
            }else{
               $razorpayOrderArgs['line_items_total'] = $orderCreationData['amount'];
            }

            $orderKeys = array_keys($razorpayOrderArgs);

            foreach ($orderKeys as $key)
            {
                if ($razorpayOrderArgs[$key] !== $razorpayOrder[$key])
                {
                    return false;
                }
            }

            return true;
        }

        private function getOrderCreationData($orderId)
        {
            global $wpdb;

            rzpLogInfo("Called getOrderCreationData with params orderId $orderId");
            $order = wc_get_order($orderId);

            $orderMetaTable = $wpdb->prefix . 'wc_orders_meta';

            if ($this->isHposEnabled) {
               $is1ccOrder = $order->get_meta('is_magic_checkout_order');
            }else{
                $is1ccOrder = get_post_meta( $orderId, 'is_magic_checkout_order', true );
            }

            $data = array(
                'receipt'         => (string)$orderId,
                'amount'          => (int) round($order->get_total() * 100),
                'currency'        => $this->getOrderCurrency($order),
                'payment_capture' => ($this->getSetting('payment_action') === self::AUTHORIZE) ? 0 : 1,
                'app_offer'       => ($order->get_discount_total() > 0) ? 1 : 0,
                'notes'           => array(
                    self::WC_ORDER_ID      => (string) $orderId,
                    self::WC_ORDER_NUMBER  => (string) $order->get_order_number()
                )
            );

            if ($this->getSetting('route_enable') == 'yes')
            {
                $razorpayRoute = new RZP_Route_Action();
                $orderTransferArr = $razorpayRoute->getOrderTransferData($orderId);

                if(isset($orderTransferArr) && !empty($orderTransferArr)){

                    $transferData = array(
                        'transfers' => $orderTransferArr
                    );
                    $data = array_merge($data,$transferData);
                }
            }

            rzpLogInfo("Called getOrderCreationData with params orderId $orderId and is1ccOrder is set to $is1ccOrder");

            if (is1ccEnabled() && !empty($is1ccOrder) && $is1ccOrder == 'yes')
            {
                $data = $this->orderArg1CC($data, $order);
                rzpLogInfo("Called getOrderCreationData with params orderId $orderId and adding line_items_total");
            }

            // Shield fraud detection enrichment
            // Value was already validated in process_payment() before saving — no re-validation needed
            $deviceId = (string) ($order->get_meta('rzp_shield_device_id') ?? '');

            $data['notes']['shield_device_id']  = $deviceId;
            // Truncate to 254 chars — Razorpay notes values have a 254-char limit per key
            $data['notes']['shield_user_agent'] = isset($_SERVER['HTTP_USER_AGENT'])
                ? substr((string) $_SERVER['HTTP_USER_AGENT'], 0, 254) : '';
            $data['notes']['shield_client_ip']  = substr($this->getClientIp(), 0, 254);

            // Tax-exclusive subtotal after discounts — matches per-item price basis used in line_items
            $data['line_items_total'] = (int) round(
                ($order->get_subtotal() - $order->get_discount_total()) * 100
            );
            $data['shipping_fee']     = (int) round($order->get_shipping_total() * 100);
            $data['customer_details'] = $this->buildShieldCustomerDetails($order);

            if (empty($data['line_items']))
            {
                $data['line_items'] = $this->buildShieldLineItems($order);
            }

            return $data;
        }

        public function orderArg1CC($data, $order)
        {
            // TODO: trim to 2 deciamls
            $data['line_items_total'] = $order->get_total()*100;

            $i = 0;
            // Get and Loop Over Order Items
            $type = "e-commerce";
            foreach ( $order->get_items() as $item_id => $item )
            {
               $product = $item->get_product();

               $productDetails = $product->get_data();

               // check product type for gift card plugin
               if(is_plugin_active('pw-woocommerce-gift-cards/pw-gift-cards.php') || is_plugin_active('yith-woocommerce-gift-cards/init.php')){
                   if($product->is_type('variation')){
                        $parentProductId = $product->get_parent_id();
                        $parentProduct = wc_get_product($parentProductId);

                        if($parentProduct->get_type() == 'pw-gift-card' || $parentProduct->get_type() == 'gift-card'){
                            $type = 'gift_card';
                        }

                   }else{

                       if($product->get_type() == 'pw-gift-card' || $product->get_type() == 'gift-card'){
                              $type = 'gift_card';
                       }
                   }

               }

               $data['line_items'][$i]['type'] =  $type;
               $data['line_items'][$i]['sku'] = $product->get_sku();
               $data['line_items'][$i]['variant_id'] = (string)$item->get_variation_id();
               $product_id = $product->get_id();
               if (is_a($product, 'WC_Product_Variation')) {
                   $product_id = $product->get_parent_id();
               }
               $data['line_items'][$i]['product_id'] = (string)$product_id;
               // wc_get_weight is a woocommerce function which will help us to get weight in desired metric
               $data['line_items'][$i]['weight'] = round(wc_get_weight($product->get_weight(), 'g', get_option( 'woocommerce_weight_unit', 'g')));
               $data['line_items'][$i]['price'] = (empty($productDetails['price'])=== false) ? round(wc_get_price_excluding_tax($product)*100) + round($item->get_subtotal_tax()*100 / $item->get_quantity()) : 0;
               $data['line_items'][$i]['offer_price'] = (empty($productDetails['sale_price'])=== false) ? (int) $productDetails['sale_price']*100 : $productDetails['price']*100;
               $data['line_items'][$i]['quantity'] = (int)$item->get_quantity();
               $data['line_items'][$i]['name'] = mb_substr($item->get_name(), 0, 125, "UTF-8");
               $data['line_items'][$i]['description'] = mb_substr($item->get_name(), 0, 250,"UTF-8");
               $productImage = $product->get_image_id()?? null;
               $data['line_items'][$i]['image_url'] = (string)($productImage? wp_get_attachment_url( $productImage ) : "");
               $data['line_items'][$i]['product_url'] = (string)$product->get_permalink();

               $i++;
            }

            return $data;
        }

        public function enqueueCheckoutScripts($data)
        {
            if($data === 'checkoutForm' || $data === 'routeAnalyticsForm')
            {
                wp_register_script('razorpay_wc_script', plugin_dir_url(__FILE__)  . 'script.js',
                    null, null);
                $data = array($data);
            }
            else
            {
                wp_register_script('razorpay_wc_script', plugin_dir_url(__FILE__)  . 'script.js',
                    array('razorpay_checkout'));

                wp_register_script('razorpay_checkout',
                    'https://checkout.razorpay.com/v1/checkout.js',
                    null, null);
            }

            wp_localize_script('razorpay_wc_script',
                'razorpay_wc_checkout_vars',
                $data
            );

            wp_enqueue_script('razorpay_wc_script');
        }

        private function hostCheckoutScripts($data)
        {
            $url = Api::getFullUrl("checkout/embedded");

            // Every value below comes from the order (buyer name, email, contact) or from settings and lands in
            // an HTML attribute, so each one is escaped
            $formFields = "";
            foreach ($data as $fieldKey => $val) {
                if(in_array($fieldKey, array('notes', 'prefill', '_')))
                {
                    foreach ($data[$fieldKey] as $field => $fieldVal) {
                        $formFields .= "<input type='hidden' name='" . esc_attr($fieldKey . "[$field]") . "' value='" . esc_attr($fieldVal) . "'> \n";
                    }
                }
            }

            return '<form method="POST" action="'.esc_url($url).'" id="checkoutForm">
                    <input type="hidden" name="key_id" value="'.esc_attr($data['key']).'">
                    <input type="hidden" name="order_id" value="'.esc_attr($data['order_id']).'">
                    <input type="hidden" name="name" value="'.esc_attr($data['name']).'">
                    <input type="hidden" name="description" value="'.esc_attr($data['description']).'">
                    <input type="hidden" name="image" value="'.esc_attr($data['preference']['image']).'">
                    <input type="hidden" name="callback_url" value="'.esc_attr($data['callback_url']).'">
                    <input type="hidden" name="cancel_url" value="'.esc_attr($data['cancel_url']).'">
                    '. $formFields .'
                </form>';

        }


        /**
         * Generates the order form
         **/
        function generateOrderForm($data)
        {
            $data["_"] = $this->getVersionMetaInfo($data);

            $wooOrderId = $data['notes']['woocommerce_order_id'];

            $redirectUrl = $this->getRedirectUrl($wooOrderId);

            $data['cancel_url'] = wc_get_checkout_url();

            $api = $this->getRazorpayApiPublicInstance();

            $merchantPreferences = $api->request->request("GET", "preferences");

            if(isset($merchantPreferences['options']['redirect']) && $merchantPreferences['options']['redirect'] === true)
            {
                $this->enqueueCheckoutScripts('checkoutForm');

                $data['preference']['image'] = $merchantPreferences['options']['image'];

                return $this->hostCheckoutScripts($data);

            } else {
                $this->enqueueCheckoutScripts($data);

                // A callback without a payment id fails the order, and nothing in that request is signed.
                // This nonce proves the request came from this shopper's own checkout page, so another
                // party who learns the order key cannot move the order to failed.
                $failureNonce = wp_create_nonce(self::RAZORPAY_WC_CALLBACK_NONCE);

                return <<<EOT
<form name='razorpayform' action="$redirectUrl" method="POST">
    <input type="hidden" name="razorpay_payment_id" id="razorpay_payment_id">
    <input type="hidden" name="razorpay_signature"  id="razorpay_signature" >
    <!-- This distinguishes all our various wordpress plugins -->
    <input type="hidden" name="razorpay_wc_form_submit" value="1">
    <input type="hidden" name="razorpay_wc_nonce" value="$failureNonce">
</form>
<p id="msg-razorpay-success" class="woocommerce-info" style="display:none;background-color:rgba(176,176,176,.6);padding:1rem 1.5rem 1rem 3.5rem;border-top-style:solid;border-top-width:2px;">
Please wait while we are processing your payment.
</p>
<p>
    <button id="btn-razorpay">Pay Now</button>
    <button id="btn-razorpay-cancel" onclick="document.razorpayform.submit()">Cancel</button>
</p>
EOT;
            }
        }

        /**
         * Gets the Order Key from the Order
         * for all WC versions that we suport
         */
        protected function getOrderKey($order)
        {
            $orderKey = null;

            if (version_compare(WOOCOMMERCE_VERSION, '3.0.0', '>='))
            {
                return $order->get_order_key();
            }

            return $order->order_key;
        }

        public function process_refund($orderId, $amount = null, $reason = '')
        {
            $order = wc_get_order($orderId);

            if (! $order or ! $order->get_transaction_id())
            {
                return new WP_Error('error', __('Refund failed: No transaction ID', 'woocommerce'));
            }

            $client = $this->getRazorpayApiInstance();

            $paymentId = $order->get_transaction_id();

            $data = array(
                'amount'    =>  (int) round($amount * 100),
                'notes'     =>  array(
                    'reason'                =>  $reason,
                    'order_id'              =>  $orderId,
                    'refund_from_website'   =>  true,
                    'source'                =>  'woocommerce',
                )
            );

            try
            {
                $refund = $client->payment
                    ->fetch($paymentId)
                    ->refund($data);

                if (isset($refund) === true)
                {
                    $order->add_order_note(__('Refund Id: ' . $refund->id, 'woocommerce'));
                    /**
                     * @var $refund ->id -- Provides the RazorPay Refund ID
                     * @var $orderId -> Refunded Order ID
                     * @var $refund -> WooCommerce Refund Instance.
                     */
                    do_action('woo_razorpay_refund_success', $refund->id, $orderId, $refund);

                    rzpLogInfo('Refund ID = ' . $refund->id .
                                ' , Refund speed requested = ' . $refund->speed_requested .
                                ' , Refund speed processed = ' . $refund->speed_processed);
                }

                return true;
            }
            catch(Exception $e)
            {
                $trackObject = $this->newTrackPluginInstrumentation();
                $properties = [
                    'error' => $e->getMessage()
                ];
                $trackObject->rzpTrackDataLake('razorpay.refund.failed', $properties);

                return new WP_Error('error', __($e->getMessage(), 'woocommerce'));
            }
        }

        // process refund for rzp payment and WC gift card
        function processRefundForOrdersWithGiftCard($orderId, $razorpayPaymentId, $amount = null, $reason = '')
        {
            $order = wc_get_order($orderId);

            if (! $order or ! $razorpayPaymentId)
            {
                return new WP_Error('error', __('Refund failed: No transaction ID', 'woocommerce'));
            }

            $client = $this->getRazorpayApiInstance();

            $data = array(
                'amount'    =>  (int) round($amount),
                'notes'     =>  array(
                    'reason'                =>  $reason,
                    'order_id'              =>  $orderId,
                    'refund_from_website'   =>  true,
                    'source'                =>  'woocommerce',
                )
            );

            try
            {
                $refund = $client->payment->fetch( $razorpayPaymentId )->refund( $data );

                wc_create_refund(array(
                    'amount'         => $amount,
                    'reason'         => $reason,
                    'order_id'       => $orderId,
                    'refund_id'      => $refund->id,
                    'line_items'     => array(),
                    'refund_payment' => false,
                ));

                $order->add_order_note( __( 'Refund Id: ' . $refund->id, 'woocommerce' ) );
                /**
                 * @var $refund ->id -- Provides the RazorPay Refund ID
                 * @var $orderId -> Refunded Order ID
                 * @var $refund -> WooCommerce Refund Instance.
                 */
                //do_action( 'woo_razorpay_refund_success', $refund->id, $orderId, $refund );
                $this->add_notice("Payment refunded", "error");

            }
            catch(Exception $e)
            {
                rzpLogInfo('failure message for refund:' . $e->getMessage());

                $trackObject = $this->newTrackPluginInstrumentation();
                $properties = [
                    'error' => $e->getMessage()
                ];
                $trackObject->rzpTrackDataLake('razorpay.refund.with.giftcard.failed', $properties);
            }

            wp_redirect(wc_get_cart_url());
            exit;
        }

        /**
         * Process the payment and return the result
         **/
        function process_payment($order_id)
        {
            rzpLogInfo("Called process_payment with params order_id $order_id");

            global $woocommerce;

            $order = wc_get_order($order_id);

            // Classic checkout submits rzp_device_id in POST; Block Checkout (Gutenberg) uses a
            // REST API call and doesn't include POST fields — fall back to the cookie set by JS.
            $rawDeviceId = isset($_POST['rzp_device_id']) ? (string) $_POST['rzp_device_id'] : '';
            if ($rawDeviceId === '' && isset($_COOKIE['rzp_device_id']))
            {
                $rawDeviceId = (string) $_COOKIE['rzp_device_id'];
            }
            if ($rawDeviceId !== '' &&
                strlen($rawDeviceId) <= 255 &&
                preg_match('/^[a-zA-Z0-9._-]+$/', $rawDeviceId))
            {
                $order->update_meta_data('rzp_shield_device_id', $rawDeviceId);
                $order->save();
            }

            set_transient(self::SESSION_KEY, $order_id, 3600);
            rzpLogInfo("Set transient with key " . self::SESSION_KEY . " params order_id $order_id");

            $orderKey = $this->getOrderKey($order);

            if (version_compare(WOOCOMMERCE_VERSION, '2.1', '>='))
            {
                return array(
                    'result' => 'success',
                    'redirect' => add_query_arg('key', $orderKey, $order->get_checkout_payment_url(true))
                );
            }
            else if (version_compare(WOOCOMMERCE_VERSION, '2.0.0', '>='))
            {
                return array(
                    'result' => 'success',
                    'redirect' => add_query_arg('order', $order->get_id(),
                        add_query_arg('key', $orderKey, $order->get_checkout_payment_url(true)))
                );
            }
            else
            {
                return array(
                    'result' => 'success',
                    'redirect' => add_query_arg('order', $order->get_id(),
                        add_query_arg('key', $orderKey, get_permalink(get_option('woocommerce_pay_page_id'))))
                );
            }
        }

        public function getRazorpayApiInstance($key = '', $secret = '')
        {
            if ($key === '')
            {
                $key = $this->getSetting('key_id');
            }

            if ($secret === '')
            {
                $secret = $this->getSetting('key_secret');
            }

            return new Api($key, $secret);
        }

        public function getRazorpayApiPublicInstance()
        {
            return new Api($this->getSetting('key_id'), "");
        }

        /**
         * Check for valid razorpay server callback
         * Called once payment is completed using redirect method
         */
        function check_razorpay_response()
        {
            global $woocommerce;
            global $wpdb;

            $order = false;

            $post_type = 'shop_order';

            $post_password = sanitize_text_field($_GET['order_key']);

            rzpLogInfo("Called check_razorpay_response: $post_password and POST data is " . json_encode($_POST));

            if (empty($_POST))
            {
                rzpLogInfo("check_razorpay_response: Empty POST data, redirecting to checkout.");
                wp_redirect(wc_get_checkout_url());
                exit;
            }

            $meta_key = '_order_key';

            $orderOperationalDataTable = $wpdb->prefix . 'wc_order_operational_data';
            $orderTable = $wpdb->prefix . 'wc_orders';

            if ($this->isHposEnabled)
            {
                $orderOperationalData = $wpdb->get_row($wpdb->prepare("SELECT order_id FROM $orderOperationalDataTable AS P WHERE order_key = %s", $post_password));

                $orderData = $wpdb->get_row($wpdb->prepare("SELECT status FROM $orderTable AS P WHERE id = %s", $orderOperationalData->order_id));
            } else
            {
                $orderOperationalData = $wpdb->get_row($wpdb->prepare("SELECT post_id FROM $wpdb->postmeta AS P WHERE meta_key = %s AND meta_value = %s", $meta_key, $post_password));

                $orderData = $wpdb->get_row($wpdb->prepare("SELECT post_status FROM $wpdb->posts AS P WHERE post_type=%s and ID=%s", $post_type, $orderOperationalData->post_id));
            }

            $arrayPost = json_decode(json_encode($orderOperationalData), true);

            if (!empty($arrayPost) and
                $arrayPost != null)
            {
                if ($this->isHposEnabled)
                {
                    $orderId = $orderOperationalData->order_id;

                    $order = wc_get_order($orderId);

                    if ($orderData->status === 'wc-checkout-draft')
                    {
                        $order->set_status('wc-pending');
                        $order->save();
                    }
                    $orderStatus = $order->get_status();
                    rzpLogInfo("HPOS is enabled and order status: $orderStatus");
                }
                else
                {
                    $orderId = $orderOperationalData->post_id;

                    $order = wc_get_order($orderId);

                    if ($orderData->post_status === 'draft')
                    {
                        updateOrderStatus($orderId, 'wc-pending');
                    }
                    $orderStatus = $order->get_status();
                    rzpLogInfo("HPOS is disabled and order status: $orderStatus");
                }

                rzpLogInfo("Get order id in check_razorpay_response: orderId $orderId");
            }

            // TODO: Handle redirect
            if ($order === false)
            {
                // TODO: Add test mode condition
                if (is1ccEnabled())
                {
                    rzpLogInfo("Order details not found for the orderId: $orderId");

                    wp_redirect(wc_get_cart_url());
                    exit;
                }
                wp_redirect(wc_get_checkout_url());
                exit;
            }

            // If the order has already been paid for
            // redirect user to success page
            if (($order->needs_payment() === false) and
                ($orderStatus != 'draft') and
                ($orderStatus != 'wc-checkout-draft'))
            {
                rzpLogInfo("Order payment is already done for the orderId: " . $orderId . " order status " . $orderStatus);

                $cartHash = get_transient(RZP_1CC_CART_HASH.$orderId);

                if ($cartHash != false)
                {
                  // Need to delete the cart hash stored in transient.
                  // Becuase the cart hash will be depending on the cart items so this will cause the issue when order api triggers.
                  $woocommerce->session->__unset(RZP_1CC_CART_HASH.$cartHash);
                }

                $this->redirectUser($order);
            }

            $razorpayPaymentId = null;

            if ($orderId  and !empty($_POST[self::RAZORPAY_PAYMENT_ID]))
            {
                $error = "";
                $success = false;

                try
                {
                    $this->verifySignature($orderId);
                    $success = true;
                    $razorpayPaymentId = sanitize_text_field($_POST[self::RAZORPAY_PAYMENT_ID]);

                    // A valid signature stays valid for ever, so a callback can be replayed after the payment was
                    // refunded (for example by a failed wallet or gift card promotion) or has failed
                    // Fetched once and shared by both checks below, so a callback still costs one
                    // Razorpay call
                    $callbackPayment = $this->fetchPaymentOrNull($razorpayPaymentId);

                    if ($this->isPaymentRefundedOrFailed($razorpayPaymentId, $callbackPayment))
                    {
                        $success = false;
                        $error = 'WOOCOMMERCE_ERROR: Payment to Razorpay Failed. The payment is refunded or failed.';
                    }
                    // The signature proves which Razorpay order was paid, not that that order covers
                    // what this order is worth
                    else if ($this->isRazorpayOrderAmountSufficient($order) === false)
                    {
                        $success = false;
                        $error = 'WOOCOMMERCE_ERROR: Payment to Razorpay Failed. The Razorpay order does not cover the order total.';
                    }

                    $cartHash = get_transient(RZP_1CC_CART_HASH.$orderId);

                    if ($cartHash != false)
                    {
                      // Need to delete the cart hash stored in transient.
                      // Becuase the cart hash will be depending on the cart items so this will cause the issue when order api triggers.
                      $woocommerce->session->__unset(RZP_1CC_CART_HASH.$cartHash);
                    }
                }
                catch (Errors\SignatureVerificationError $e)
                {
                    $error = 'WOOCOMMERCE_ERROR: Payment to Razorpay Failed. ' . $e->getMessage();

                    $trackObject = $this->newTrackPluginInstrumentation();
                    $properties = [
                        'error'         => $e->getMessage(),
                        'order_id'      => $orderId,
                        'payment_id'    => $_POST[self::RAZORPAY_PAYMENT_ID]
                    ];
                    $trackObject->rzpTrackDataLake('razorpay.callback.signature.verification.failed', $properties);
                }
            }
            else
            {
                // Nothing in a callback without a payment id is signed, so only this shopper's own
                // checkout page may fail the order. Without the nonce the order is left untouched:
                // a genuine failed payment still reaches the order through the webhook.
                if (wp_verify_nonce(isset($_POST[self::RAZORPAY_WC_NONCE]) ? $_POST[self::RAZORPAY_WC_NONCE] : '', self::RAZORPAY_WC_CALLBACK_NONCE) === false)
                {
                    rzpLogError("check_razorpay_response: callback for orderId $orderId has no valid nonce, not failing the order");

                    if (is1ccEnabled())
                    {
                        wp_redirect(wc_get_cart_url());
                        exit;
                    }

                    wp_redirect(wc_get_checkout_url());
                    exit;
                }

                if(isset($_POST[self::RAZORPAY_WC_FORM_SUBMIT]) && $_POST[self::RAZORPAY_WC_FORM_SUBMIT] ==1)
                {
                    $success = false;
                    $error = 'Customer cancelled the payment';
                }
                else
                {
                    $success = false;
                    $error = "Payment Failed.";
                }

                if ($this->isHposEnabled) {
                    $is1ccOrder = $order->get_meta('is_magic_checkout_order');
                }else{
                    $is1ccOrder = get_post_meta( $orderId, 'is_magic_checkout_order', true );
                }

                if (is1ccEnabled() && !empty($is1ccOrder) && $is1ccOrder == 'yes')
                {
                    $api = $this->getRazorpayApiInstance();
                    $sessionKey = $this->getOrderSessionKey($orderId);

                    if ($this->isHposEnabled) 
                    {
                        $razorpayOrderId = $order->get_meta($sessionKey);
                    }
                    else
                    {
                        $razorpayOrderId = get_post_meta($orderId, $sessionKey, true);
                    }

                    $razorpayData = $api->order->fetch($razorpayOrderId);

                    $this->UpdateOrderAddress($razorpayData, $order);
                }

                $this->handleErrorCase($order);
                $this->updateOrder($order, $success, $error, $razorpayPaymentId, null);

                if (is1ccEnabled())
                {
                    wp_redirect(wc_get_cart_url());
                    exit;
                }

                wp_redirect(wc_get_checkout_url());
                exit;
            }

            $finalised = $this->updateOrder($order, $success, $error, $razorpayPaymentId, null);

            // false: another run holds this order, so the queue row stays open for the webhook cron
            if ($success && $finalised !== false)
            {
                try
                {
                    // update order status in webhook table
                    $sessionKey = $this->getOrderSessionKey($orderId);
                    $razorpayOrderId = '';

                    $order = wc_get_order($orderId);
                    if ($this->isHposEnabled) 
                    {
                        $razorpayOrderId = $order->get_meta($sessionKey);
                    }
                    else
                    {
                        $razorpayOrderId = get_post_meta($orderId, $sessionKey, true);
                    }

                    $wpdb->update(
                        $wpdb->prefix . 'rzp_webhook_requests',
                        array(
                            'rzp_update_order_cron_status' => self::RZP_ORDER_PROCESSED_BY_CALLBACK
                        ),
                        array(
                            'integration'   => self::RZP_INTEGRATION,
                            'order_id'      => $orderId,
                            'rzp_order_id'  => $razorpayOrderId
                        )
                    );
                }
                catch (Exception $e)
                {
                    rzpLogError("Failed to update order by callback in rzp_webhook_requests table: " . $e->getMessage());
                }
            }

            $this->redirectUser($order);
        }

        /**
         * True when Razorpay reports the payment as refunded or failed. If the payment cannot be fetched this
         * returns false: the verified signature already proves the payment was authorised, and a Razorpay outage
         * must not leave a paid order unpaid.
         */
        public function isPaymentRefundedOrFailed($razorpayPaymentId, $payment = null)
        {
            if ($payment === null)
            {
                $payment = $this->fetchPaymentOrNull($razorpayPaymentId);
            }

            if ($payment === null or isset($payment['status']) === false)
            {
                return false;
            }

            $status = $payment['status'];

            rzpLogInfo("Payment status check for $razorpayPaymentId : $status");

            return in_array($status, array('refunded', 'failed'), true);
        }

        /**
         * Fetches a payment from Razorpay, or null when it cannot be fetched. Callers decide what a
         * failed fetch means; none of them strand a paid order over it.
         *
         * @param string $razorpayPaymentId
         * @return array|null
         */
        protected function fetchPaymentOrNull($razorpayPaymentId)
        {
            try
            {
                return $this->getRazorpayApiInstance()->payment->fetch($razorpayPaymentId);
            }
            catch (Exception $e)
            {
                rzpLogError("Payment fetch failed for $razorpayPaymentId : " . $e->getMessage());

                return null;
            }
        }

        /**
         * True when the Razorpay order that was paid was created for at least this order's total,
         * so an order is never completed for less than it is worth.
         *
         * This compares the Razorpay ORDER amount, not the amount paid. An offer (for example an
         * instant bank discount) is settled against the order, so the payment legitimately comes in
         * lower than the order amount while the order is still fully paid; comparing the amount paid
         * would reject those payments. The Razorpay order amount is what the shopper's basket was
         * worth when they were sent to pay, which is the value this check is for: it catches an order
         * total that grew after its Razorpay order was created.
         *
         * Magic Checkout orders are exempt and return true without an API call: their total is
         * written from the Razorpay order by update1ccOrderWC() as the order is finalised, so the
         * stored total here is not yet the amount the shopper agreed to pay.
         *
         * Fails open when there is no stored Razorpay order, it cannot be fetched, or it reports no
         * amount: the verified signature already proves the payment was authorised, and a Razorpay
         * outage must not leave a paid order unpaid.
         *
         * @param WC_Order $order
         * @return bool
         */
        public function isRazorpayOrderAmountSufficient($order)
        {
            $orderId = $order->get_id();

            if ($this->isHposEnabled)
            {
                $is1ccOrder = $order->get_meta('is_magic_checkout_order');
            }
            else
            {
                $is1ccOrder = get_post_meta($orderId, 'is_magic_checkout_order', true);
            }

            if ($is1ccOrder === 'yes')
            {
                return true;
            }

            $sessionKey = $this->getOrderSessionKey($orderId);

            if ($this->isHposEnabled)
            {
                $razorpayOrderId = $order->get_meta($sessionKey);
            }
            else
            {
                $razorpayOrderId = get_post_meta($orderId, $sessionKey, true);
            }

            if (empty($razorpayOrderId))
            {
                return true;
            }

            $razorpayOrder = $this->fetchRazorpayOrderOrNull($razorpayOrderId);

            if ($razorpayOrder === null or
                isset($razorpayOrder['amount']) === false or
                is_numeric($razorpayOrder['amount']) === false)
            {
                return true;
            }

            $orderAmount         = (int) round($order->get_total() * 100);
            $razorpayOrderAmount = (int) $razorpayOrder['amount'];

            rzpLogInfo("Order amount check for $razorpayOrderId : razorpay order $razorpayOrderAmount, order total $orderAmount");

            return ($razorpayOrderAmount >= $orderAmount);
        }

        /**
         * Fetches a Razorpay order, or null when it cannot be fetched.
         *
         * @param string $razorpayOrderId
         * @return array|null
         */
        protected function fetchRazorpayOrderOrNull($razorpayOrderId)
        {
            try
            {
                return $this->getRazorpayApiInstance()->order->fetch($razorpayOrderId);
            }
            catch (Exception $e)
            {
                rzpLogError("Razorpay order fetch failed for $razorpayOrderId : " . $e->getMessage());

                return null;
            }
        }

        protected function redirectUser($order)
        {
            // PLUG-04: an order the gift card check blocked (for example by the webhook cron, before this callback)
            // was not placed, so the shopper goes to the cart with a notice, not to the thank-you page
            if ($this->isGiftCardOrderBlocked($order))
            {
                $this->redirectBlockedGiftCardShopper($order);
            }

            $redirectUrl = $this->get_return_url($order);

            wp_redirect($redirectUrl);
            exit;
        }

        protected function verifySignature($orderId)
        {
            rzpLogInfo("verifySignature orderId: $orderId");

            global $woocommerce;

            // With a blank key secret the HMAC key is empty, so anyone can compute a signature that verifies
            if (empty($this->getSetting('key_secret')))
            {
                throw new Errors\SignatureVerificationError('Razorpay key secret is not configured');
            }

            $api = $this->getRazorpayApiInstance();

            $attributes = array(
                self::RAZORPAY_PAYMENT_ID => $_POST[self::RAZORPAY_PAYMENT_ID],
                self::RAZORPAY_SIGNATURE  => $_POST[self::RAZORPAY_SIGNATURE],
            );

            $sessionKey = $this->getOrderSessionKey($orderId);
            $order = wc_get_order($orderId);
            if ($this->isHposEnabled) 
            {
                $razorpayOrderId = $order->get_meta($sessionKey);
            }
            else
            {
                $razorpayOrderId = get_post_meta($orderId, $sessionKey, true);
            }

            // The signature binds the payment to the Razorpay order this plugin created for the order. Without a
            // stored id (for example an order placed with another gateway) there is nothing to bind it to.
            if (empty($razorpayOrderId))
            {
                throw new Errors\SignatureVerificationError('No Razorpay order is stored for this order');
            }

            $attributes[self::RAZORPAY_ORDER_ID] = $razorpayOrderId;
            rzpLogInfo("verifySignature attr");
            rzpLogInfo(json_encode($attributes));
            $api->utility->verifyPaymentSignature($attributes);
        }

        public function rzpThankYouMessage( $thank_you_title, $order )
        {
            return self::DEFAULT_SUCCESS_MESSAGE;
        }

        protected function getErrorMessage($orderId)
        {
            // We don't have a proper order id
            rzpLogInfo("getErrorMessage orderId: $orderId");

            if ($orderId !== null)
            {
                $message = 'An error occured while processing this payment';
            }
            if (isset($_POST['error']) === true && is_array($_POST['error']))
            {
                $error = $_POST['error'];

                $description = htmlentities($error['description']);
                $code = htmlentities($error['code']);

                $message = 'An error occured. Description : ' . $description . '. Code : ' . $code;

                if (isset($error['field']) === true)
                {
                    $fieldError = htmlentities($error['field']);
                    $message .= 'Field : ' . $fieldError;
                }
            }
            else
            {
                $message = 'An error occured. Please contact administrator for assistance';
            }
            rzpLogInfo("returning $message");
            return $message;
        }

        /**
         * Modifies existing order and handles success case
         *
         * @param $success, & $order
         * @return false|null false when the order was left for the run that already holds its lock
         */
        public function updateOrder(& $order, $success, $errorMessage, $razorpayPaymentId, $virtualAccountId = null, $webhook = false)
        {
            $orderLock = null;

            try
            {
                global $woocommerce;

                $orderId = $order->get_id();

                rzpLogInfo("updateOrder orderId: $orderId , razorpayPaymentId: $razorpayPaymentId , success: $success");

                // PLUG-04: an order blocked by the gift card check is never completed or failed, whichever path calls this
                if ($this->isGiftCardOrderBlocked(wc_get_order($orderId)))
                {
                    rzpLogInfo("updateOrder: orderId $orderId is blocked by the gift card check, not processing");

                    return;
                }

                if ($success === true)
                {
                    // One run finalises an order. The callback and the webhook run in separate processes, so the
                    // claim has to be atomic and has to come before any side effect (transfers, debits, emails).
                    // Callers treat false as "not finalised".
                    if ($this->acquireLock("order_$orderId") === false)
                    {
                        rzpLogInfo("updateOrder: orderId $orderId is under process by another run, not completing");

                        return false;
                    }

                    $orderLock = "order_$orderId";

                    // The run that held the lock before this one may have completed the order already
                    if ($this->isOrderPaidInDatabase($orderId))
                    {
                        rzpLogInfo("updateOrder: orderId $orderId was already completed by another run");

                        return;
                    }

                    try
                    {
                        if ($this->isHposEnabled) {
                            $is1ccOrder = $order->get_meta('is_magic_checkout_order');
                        }else{
                            $is1ccOrder = get_post_meta($orderId, 'is_magic_checkout_order', true);
                        }

                        rzpLogInfo("Order details check initiated step 1 for the orderId: $orderId");

                        if (is1ccEnabled() && !empty($is1ccOrder) && $is1ccOrder == 'yes')
                        {
                            rzpLogInfo("Order details update initiated step 1 for the orderId: $orderId");

                            // false only when the gift card check blocked the order (PLUG-04)
                            if ($this->update1ccOrderWC($order, $orderId, $razorpayPaymentId) === false)
                            {
                                return;
                            }
                        }
                    } catch (Exception $e) {
                        $message = $e->getMessage();
                        rzpLogError("Failed to update 1cc flow with error : $message");

                        // PLUG-04: a checked gift card order whose update failed before any gift card or wallet debit
                        // must not be completed below, or the card keeps its balance and can be spent again. Once a
                        // debit has started, it completes as before so the shopper does not lose the debited balance.
                        if ($this->giftCardCheckedOrderId === (int) $orderId && $this->giftCardDebitStartedOrderId !== (int) $orderId)
                        {
                            $payment = $this->getRazorpayApiInstance()->payment->fetch($razorpayPaymentId);
                            $this->blockGiftCardOrder($orderId, $payment, "order update failed before any gift card or wallet debit: $message");

                            return;
                        }
                    }

                    // PLUG-04: a concurrent run may have blocked this gift card order while this one was processing it
                    if ($this->giftCardCheckedOrderId === (int) $orderId && $this->isGiftCardOrderBlocked(wc_get_order($orderId)))
                    {
                        return;
                    }

                    $payment_method=$order->get_payment_method();

                    // Need to set the status manually to processing incase of COD payment method.
                    if ($payment_method == "cod")
                    {
                        $order->update_status( 'processing' );
                    }
                    else
                    {
                        $order->payment_complete($razorpayPaymentId);
                    }

                    if(is1ccEnabled() && !empty($is1ccOrder) && $is1ccOrder == 'yes' && is_plugin_active('woo-save-abandoned-carts/cartbounty-abandoned-carts.php')){
                        handleCBRecoveredOrder($orderId);
                    }

                    // Check Wati.io retargetting plugin is active or not
                    if (is1ccEnabled() && !empty($is1ccOrder) && $is1ccOrder == 'yes' && is_plugin_active('wati-chat-and-notification/wati-chat-and-notification.php')){
                        handleWatiRecoveredOrder($orderId);
                    }

                    $order->add_order_note("Razorpay payment successful <br/>Razorpay Id: $razorpayPaymentId");

                    if($this->getSetting('route_enable') == 'yes')
                    {
                        $razorpayRoute = new RZP_Route_Action();

                        $razorpayRoute->transferFromPayment($orderId, $razorpayPaymentId); // creates transfers from payment
                    }

                    if($virtualAccountId != null)
                    {
                        $order->add_order_note("Virtual Account Id: $virtualAccountId");
                    }

                    if (isset($woocommerce->cart) === true)
                    {
                        $woocommerce->cart->empty_cart();
                    }
                }
                else
                {
                    $this->msg['class'] = 'error';
                    $this->msg['message'] = $errorMessage;

                    if ($razorpayPaymentId)
                    {
                        $order->add_order_note("Payment Failed. Please check Razorpay Dashboard. <br/> Razorpay Id: $razorpayPaymentId");
                    }

                    $order->add_order_note("Transaction Failed: $errorMessage<br/>");
                    $order->update_status('failed');
                }

                if ($webhook === false)
                {
                    $this->add_notice($this->msg['message'], $this->msg['class']);

                    rzpLogInfo("Woocommerce orderId: $orderId processed through callback");
                }
                else
                {
                    rzpLogInfo("Woocommerce orderId: $orderId processed through webhook");
                }
            }
            catch (\Exception $e)
            {
                $trackObject = $this->newTrackPluginInstrumentation();
                $properties = [
                    'error' => $e->getMessage()
                ];
                $trackObject->rzpTrackDataLake('razorpay.update.order.failed', $properties);
            }
            finally
            {
                // Not reached when a step exits the request (a promotion refund redirects and exits): the lock then
                // stays until it expires, so no other run completes an order whose payment was just refunded.
                if ($orderLock !== null)
                {
                    $this->releaseLock($orderLock);
                }

                // Held until here so the coupon usage WooCommerce records on completion is visible to the next order
                $this->releasePromotionLocks();
            }
        }

        const LOCK_OPTION_PREFIX = 'rzp_wc_lock_';

        // Seconds after which a lock left behind by a dead request can be taken over. Longer than a request is
        // allowed to run on common hosts; a run that outlives it could be overtaken while still working.
        const LOCK_TTL = 300;

        // Locks this request holds: name => expiry stored in the row
        protected $heldLocks = array();

        /**
         * Claim a lock that only one PHP process can hold. A transient cannot do this (two processes can both read
         * "not set"), so the claim is a single INSERT IGNORE on the unique option_name, the way WP_Upgrader does it.
         * The row holds the expiry time; an expired row is taken over with one conditional UPDATE.
         */
        public function acquireLock($name, $ttl = self::LOCK_TTL)
        {
            global $wpdb;

            $option = self::LOCK_OPTION_PREFIX . $name;
            $now    = time();
            $expiry = (string) ($now + $ttl);

            $claimed = $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO `$wpdb->options` (`option_name`, `option_value`, `autoload`) VALUES (%s, %s, 'no')",
                $option,
                $expiry
            ));

            if ($claimed !== 1)
            {
                $claimed = $wpdb->query($wpdb->prepare(
                    "UPDATE `$wpdb->options` SET `option_value` = %s WHERE `option_name` = %s AND `option_value` < %d",
                    $expiry,
                    $option,
                    $now
                ));
            }

            if ($claimed !== 1)
            {
                return false;
            }

            $this->heldLocks[$name] = $expiry;

            return true;
        }

        // Releases only a lock this request still owns: after a takeover the stored expiry is someone else's
        public function releaseLock($name)
        {
            global $wpdb;

            if (isset($this->heldLocks[$name]) === false)
            {
                return;
            }

            $wpdb->query($wpdb->prepare(
                "DELETE FROM `$wpdb->options` WHERE `option_name` = %s AND `option_value` = %s",
                self::LOCK_OPTION_PREFIX . $name,
                $this->heldLocks[$name]
            ));

            unset($this->heldLocks[$name]);
        }

        // A request that exits while holding a lock (see updateOrder) leaves its row behind; the webhook cron clears them
        public static function deleteExpiredLocks()
        {
            global $wpdb;

            $wpdb->query($wpdb->prepare(
                "DELETE FROM `$wpdb->options` WHERE `option_name` LIKE %s AND `option_value` < %d",
                $wpdb->esc_like(self::LOCK_OPTION_PREFIX) . '%',
                time()
            ));
        }

        // Order status straight from the database: this request's cached order may predate another run's update
        public function isOrderPaidInDatabase($orderId)
        {
            global $wpdb;

            if ($this->isHposEnabled)
            {
                $status = $wpdb->get_var($wpdb->prepare("SELECT status FROM {$wpdb->prefix}wc_orders WHERE id = %d", $orderId));
            }
            else
            {
                $status = $wpdb->get_var($wpdb->prepare("SELECT post_status FROM $wpdb->posts WHERE ID = %d", $orderId));
            }

            return in_array(preg_replace('/^wc-/', '', (string) $status), wc_get_is_paid_statuses(), true);
        }

        public function update1ccOrderWC(& $order, $wcOrderId, $razorpayPaymentId)
        {
            global $woocommerce;

            $logObj = array();
            rzpLogInfo("update1ccOrderWC wcOrderId: $wcOrderId, razorpayPaymentId: $razorpayPaymentId");

            $api = $this->getRazorpayApiInstance();
            $sessionKey = $this->getOrderSessionKey($wcOrderId);

            if ($this->isHposEnabled) 
            {
                $razorpayOrderId = $order->get_meta($sessionKey);
            }
            else
            {
                $razorpayOrderId = get_post_meta($wcOrderId, $sessionKey, true);
            }

            $razorpayData = $api->order->fetch($razorpayOrderId);

            // PLUG-04: orders with a gift card re-check balances first. Anything below can throw (for example an email
            // that WordPress rejects), and updateOrder then completes the order without running promotions. On failure
            // the order is blocked and nothing below runs. Orders without a gift card continue unchanged.
            if ($this->isGiftCardGuardEnabled())
            {
                // Two orders that use the same gift card or limited coupon are checked and debited one at a time
                $this->claimPromotionLocks($razorpayData, $order);

                // A coupon that reached its usage limit while this shopper was paying is handled like a gift card
                // that ran out: the order is blocked and refunded, not completed at the discounted amount
                try
                {
                    $couponFailure = $this->couponPromotionFailure($razorpayData, $order);
                }
                catch (Throwable $e)
                {
                    // Fail closed: a coupon that could not be checked is not honoured
                    $couponFailure = 'coupon check error: ' . $e->getMessage();
                }

                if ($couponFailure !== null)
                {
                    // If the payment cannot be fetched (Razorpay 5xx/timeout) the order is still blocked, then
                    // flagged for a manual refund. Throwing here would let a coupon-only order be completed.
                    try
                    {
                        $payment = $api->payment->fetch($razorpayPaymentId);
                    }
                    catch (Throwable $e)
                    {
                        rzpLogError("Payment $razorpayPaymentId fetch failed while blocking orderId: $wcOrderId: " . $e->getMessage());
                        $payment = null;
                    }

                    $this->blockGiftCardOrder($wcOrderId, $payment, $couponFailure, $razorpayPaymentId);

                    return false;
                }
            }

            if ($this->isGiftCardGuardEnabled() && $this->hasGiftCardPromotion($razorpayData))
            {
                $this->giftCardCheckedOrderId = (int) $wcOrderId;

                try
                {
                    $giftCardFailure = $this->giftCardPromotionFailure($razorpayData, $order);
                }
                catch (Throwable $e)
                {
                    // Fail closed: if the check itself breaks, the card was not verified
                    $giftCardFailure = 'gift card check error: ' . $e->getMessage();
                }

                if ($giftCardFailure !== null)
                {
                    $this->blockGiftCardOrder($wcOrderId, $api->payment->fetch($razorpayPaymentId), $giftCardFailure);

                    return false;
                }
            }

            $this->UpdateOrderAddress($razorpayData, $order);

            $gstNo             = $razorpayData['notes']['gstin']??'';
            $orderInstructions  = $razorpayData['notes']['order_instructions']??'';

            if($gstNo != ''){
                $order->add_order_note( "GSTIN No. : ". $gstNo );
            }
            if($orderInstructions != ''){
                $order->add_order_note( "Order Instructions: ". $orderInstructions);
            }

            //Apply shipping charges to woo-order
            if(isset($razorpayData['shipping_fee']) === true)
            {

                //To remove by default shipping method added on order.
                $existingItems = (array) $order->get_items('shipping');
                rzpLogInfo("Shipping details updated for orderId: $wcOrderId is".json_encode($existingItems));

                if (sizeof($existingItems) != 0) {
                    // Loop through shipping items
                    foreach ($existingItems as $existingItemKey => $existingItemVal) {
                        $order->remove_item($existingItemKey);
                    }
                }

                // Get a new instance of the WC_Order_Item_Shipping Object
                $item = new WC_Order_Item_Shipping();

                // if shipping charges zero
                if($razorpayData['shipping_fee'] == 0)
                {
                    $item->set_method_title( 'Free Shipping' );
                    if(isset($razorpayData['notes']) && isset($razorpayData['notes']['shipping_method_name']))
                    {
                        $item->set_method_title($razorpayData['notes']['shipping_method_name']);
                    }
                }
                else
                {
                    $isStoreShippingEnabled = "";
                    if ($this->isHposEnabled)
                    {
                         $shippingData = $order->get_meta('1cc_shippinginfo');

                    }else{
                        $shippingData = get_post_meta( $wcOrderId, '1cc_shippinginfo', true );
                    }

                    if (class_exists('WCFMmp'))
                    {
                        $shippingOptions = get_option( 'wcfm_shipping_options', array());
                        // By default store shipping should be consider enable
                        $isStoreShippingEnabled = isset( $shippingOptions['enable_store_shipping'] ) ? $shippingOptions['enable_store_shipping'] : 'yes';
                    }

                    if ($isStoreShippingEnabled == 'yes')
                    {
                        foreach ($shippingData as $key => $value)
                        {
                            $item = new WC_Order_Item_Shipping();
                            //$item->set_method_id($test[$key]['rate_id']);
                            $item->set_method_title($shippingData[$key]['name']);
                            $item->set_total($shippingData[$key]['price']/100 );
                            $order->add_item($item);
                            $item->save();
                            $itemId = $item->get_id();

                            $wcfmCommissionOptions = get_option( 'wcfm_commission_options', array() );

                            $vendorGetShipping = isset( $wcfmCommissionOptions['get_shipping'] ) ? $wcfmCommissionOptions['get_shipping'] : 'yes';

                            if (isset($shippingData[$key]['vendor_id']) && $vendorGetShipping == 'yes')
                            {
                                $itemData = array(
                                    'method_id' => $shippingData[$key]['method_id'],
                                    'instance_id' => $shippingData[$key]['instance_id'],
                                    'vendor_id' => $shippingData[$key]['vendor_id'],
                                    'Items' => $shippingData[$key]['meta_data'][0]['value']
                                );
                                updateVendorDetails($shippingData[$key]['price']/100, $shippingData[$key]['vendor_id'], $wcOrderId);

                                foreach ($itemData as $itemkey => $itemval)
                                {
                                    wc_update_order_item_meta( $itemId, $itemkey, $itemval);
                                }
                            }

                        }
                    }
                    else
                    {
                        $item = new WC_Order_Item_Shipping();

                        // if shipping charges zero
                        if ($razorpayData['shipping_fee'] == 0)
                        {
                            $item->set_method_title( 'Free Shipping' );
                        }
                        else
                        {
                             $item->set_method_title($shippingData??[0]['name']);
                        }

                        // set an non existing Shipping method rate ID will mark the order as completed instead of processing status
                        // $item->set_method_id( "flat_rate:1" );
                        $item->set_total( $razorpayData['shipping_fee']/100 );

                        if(isset($razorpayData['notes']) && isset($razorpayData['notes']['shipping_method_name']))
                        {
                            $item->set_method_title($razorpayData['notes']['shipping_method_name']);
                        }

                        $order->add_item( $item );

                        $item->save();
                    }
                    // Calculate totals and save
                    $order->calculate_totals();

                }
            }

            // set default payment method
            $payment_method = $this->id;
            $payment_method_title = $this->title;

            // To verify the payment method for particular payment id.
            $razorpayPaymentData = $api->payment->fetch($razorpayPaymentId);

            $paymentDoneBy = $razorpayPaymentData['method'];

            $codFee = 0;
            if (($paymentDoneBy === 'cod') && isset($razorpayData['cod_fee']) == true)
            {
                $codFee = $razorpayData['cod_fee']/100;
                $payment_method = 'cod';
                $payment_method_title = 'Cash on delivery';
            }

            //update payment method title
            $order->set_payment_method($payment_method);
            $order->set_payment_method_title($payment_method_title);
            $order->save();

            if (($paymentDoneBy === 'cod') && isset($razorpayData['cod_fee']) == true)
            {
                // Get a new instance of the WC_Order_Item_Fee Object
                $itemFee = new WC_Order_Item_Fee();

                $itemFee->set_name('COD Fee'); // Generic fee name
                $itemFee->set_amount($codFee); // Fee amount
                // $itemFee->set_tax_class(''); // default for ''
                $itemFee->set_tax_status( 'none' ); // If we don't set tax status then it will consider by dafalut tax class.
                $itemFee->set_total($codFee); // Fee amount

                // Calculating Fee taxes
                // $itemFee->calculate_taxes( $calculateTaxFor );

                // Add Fee item to the order
                $order->add_item($itemFee);
                $order->calculate_totals();
                $order->save();
            }

            // handle promotions in order which include handling coupons, gift cards and terra wallet if applicable
            $rzpPromotionAmount = $this->handlePromotions($razorpayData, $order, $wcOrderId, $razorpayPaymentId);

            if(!empty($razorpayData['offers']))
            {
                $offerDiff = $razorpayData['line_items_total'] + $razorpayData['shipping_fee'] + $codFee*100 - $razorpayPaymentData['amount'] - $rzpPromotionAmount;

                if($offerDiff > 0){
                    $offerDiscount = ($offerDiff/100);
                    $title = 'Razorpay_offers_'. $wcOrderId .'(₹'. $offerDiscount .')';

                    $this->createRzpOfferCoupon($title, $offerDiscount);
                    $this->applyCoupon($order, $title, $offerDiff);

                }

            }


            //For abandon cart Lite recovery plugin recovery function
            if(is_plugin_active( 'woocommerce-abandoned-cart/woocommerce-ac.php'))
            {
                $this->updateRecoverCartInfo($wcOrderId);
            }

            $note = __('Order placed through Razorpay Magic Checkout');
            $order->add_order_note( $note );
            if ($paymentDoneBy === 'cod')
            {
                try
                {
                    $body = ['order_id' => $razorpayOrderId];
                    rzpLogInfo("making prepay API Call for order : $razorpayOrderId");
                    $response = $api->request->request('POST', self::PREPAY_COD_URL , $body);
                    rzpLogInfo("makeAPICall: url: ". self::PREPAY_COD_URL . " is success");
                }
                catch (\Razorpay\Api\Errors\Error $e)
                {
                    $statusCode = $e->getHttpStatusCode();
                    rzpLogError("make prepayAPICall failed: message:" . $e->getMessage() . ", url: " . self::PREPAY_COD_URL . ", statusCode : " . $statusCode . ", stacktrace : " . $e->getTraceAsString());
                }
            }
        }

        // PLUG-04 (gift card double spend): set on orders blocked by the post-payment gift card re-check
        const GIFTCARD_BLOCKED_META = '_rzp_giftcard_blocked';

        // Order id whose gift card promotions this request checked; used by the pre-completion re-check
        protected $giftCardCheckedOrderId = null;

        // Order id whose gift card or wallet debits this request started
        protected $giftCardDebitStartedOrderId = null;

        // Kill switch: on unless the merchant explicitly set it to 'no'
        public function isGiftCardGuardEnabled()
        {
            return $this->getSetting('giftcard_balance_guard') !== 'no';
        }

        // A blocked order is never completed or failed later. Ignores the kill switch: the meta only exists if the guard was on.
        public function isGiftCardOrderBlocked($order)
        {
            return $order && $order->get_meta(self::GIFTCARD_BLOCKED_META) !== '';
        }

        // The same block flag is used for coupons; its value says which check failed
        protected function isCouponBlock($order)
        {
            return strpos((string) $order->get_meta(self::GIFTCARD_BLOCKED_META), 'coupon ') === 0;
        }

        protected function hasGiftCardPromotion($razorpayData)
        {
            foreach ($razorpayData['promotions'] ?? array() as $promotion)
            {
                if (($promotion['type'] ?? null) === 'gift_card')
                {
                    return true;
                }
            }

            return false;
        }

        /**
         * Why the gift card (and Terra wallet) promotions can no longer be honoured, or null. Compared in paise against
         * each card's total use; the wallet is checked here so a wallet failure cannot follow a card debit.
         */
        protected function giftCardPromotionFailure($razorpayData, $order)
        {
            $cards       = array();
            $walletPaise = 0;

            foreach ($razorpayData['promotions'] as $promotion)
            {
                if ($promotion['type'] === 'gift_card')
                {
                    // Card lookups ignore case, so "ABCD" and "abcd" are one card: sum them together
                    $code = (string) $promotion['code'];
                    $key  = strtoupper(trim($code));

                    $cards[$key]['code']  = $cards[$key]['code'] ?? $code;
                    $cards[$key]['paise'] = ($cards[$key]['paise'] ?? 0) + (int) $promotion['value'];
                }
                else if ($promotion['type'] === 'terra_wallet')
                {
                    $walletPaise += (int) $promotion['value'];
                }
            }

            foreach ($cards as $card)
            {
                if ($this->isBalanceInsufficient($this->giftCardBalance($card['code']), $card['paise']))
                {
                    // Card codes are bearer values: keep only the last 4 characters in notes and logs
                    return 'gift card ending ' . substr($card['code'], -4) . ' cannot cover ' . ($card['paise'] / 100);
                }
            }

            if ($walletPaise > 0)
            {
                if (is_plugin_active('woo-wallet/woo-wallet.php') === false)
                {
                    return 'Terra Wallet plugin is not active';
                }

                // Same comparison as the wallet step in handlePromotions, so we never pass what it would then reject
                if (woo_wallet()->wallet->get_wallet_balance($order->get_user_id(), 'edit') < $walletPaise / 100)
                {
                    return 'Terra Wallet balance cannot cover ' . ($walletPaise / 100);
                }
            }

            return null;
        }

        const PROMOTION_LOCK_PREFIX = 'promo_';

        // A dead request must not hold a coupon or card for long; a live one finishes well inside this
        const PROMOTION_LOCK_TTL = 60;

        // Seconds an order waits for another order that is using the same coupon or card
        const PROMOTION_LOCK_WAIT = 10;

        /**
         * Lock names for the promotions that two orders must not use at the same moment: every gift card, and
         * coupons with a usage limit. Unlimited coupons need no lock. Sorted, so two orders claim in one order.
         */
        protected function promotionLockNames($razorpayData, $order = null)
        {
            $names = array();

            foreach ($razorpayData['promotions'] ?? array() as $promotion)
            {
                $code = strtolower(trim((string) ($promotion['code'] ?? '')));
                $type = $promotion['type'] ?? null;

                if ($code === '' || $type === 'terra_wallet')
                {
                    continue;
                }

                // Hashed: codes are bearer values and option names are length-limited
                if ($type === 'gift_card')
                {
                    $names[] = self::PROMOTION_LOCK_PREFIX . md5('card|' . $code);

                    continue;
                }

                $coupon = $this->limitedCoupon($code);

                if ($coupon === null)
                {
                    continue;
                }

                // An overall limit is shared by every shopper: one lock per code. A per-customer limit only concerns
                // one shopper: lock per code and customer, so unrelated shoppers do not queue behind each other.
                if ($coupon->get_usage_limit() > 0)
                {
                    $names[] = self::PROMOTION_LOCK_PREFIX . md5('coupon|' . $code);
                }
                else
                {
                    list($email, $userId) = $this->couponCustomer($razorpayData, $order);

                    $names[] = self::PROMOTION_LOCK_PREFIX . md5('coupon|' . $code . '|' . ($userId > 0 ? 'user:' . $userId : 'email:' . $email));
                }
            }

            $names = array_unique($names);
            sort($names);

            return $names;
        }

        // Waits for another order to finish with the same code. On timeout the order goes on unprotected and
        // relies on the re-checks: refusing a paid order because a lock was slow would be worse.
        protected function claimPromotionLocks($razorpayData, $order = null)
        {
            // Blocking an order ends the request with exit, which skips the finally in updateOrder. The next
            // order with the same code must not wait for a lock nobody is using.
            add_action('shutdown', array($this, 'releasePromotionLocks'));

            $deadline = microtime(true) + self::PROMOTION_LOCK_WAIT;

            foreach ($this->promotionLockNames($razorpayData, $order) as $name)
            {
                while ($this->acquireLock($name, self::PROMOTION_LOCK_TTL) === false)
                {
                    if (microtime(true) >= $deadline)
                    {
                        rzpLogError("Promotion lock $name not released in time, continuing without it");

                        break;
                    }

                    usleep(200000);
                }
            }
        }

        public function releasePromotionLocks()
        {
            foreach (array_keys($this->heldLocks) as $name)
            {
                if (strpos($name, self::PROMOTION_LOCK_PREFIX) === 0)
                {
                    $this->releaseLock($name);
                }
            }
        }

        // The WooCommerce coupon for a code when it has an overall or per-customer usage limit, else null.
        // Read past the object cache: another order may have used the coupon since this request started.
        protected function limitedCoupon($code)
        {
            $couponId = wc_get_coupon_id_by_code($code);

            if (empty($couponId))
            {
                return null;
            }

            clean_post_cache($couponId);

            $coupon = new WC_Coupon($couponId);

            return ($coupon->get_usage_limit() > 0 || $coupon->get_usage_limit_per_user() > 0) ? $coupon : null;
        }

        // Lowercase email and user id the coupon's per-customer limit is counted against
        protected function couponCustomer($razorpayData, $order)
        {
            $email  = strtolower((string) ($razorpayData['customer_details']['email'] ?? ($order ? $order->get_billing_email() : '')));
            $user   = $email !== '' ? get_user_by('email', $email) : false;
            $userId = $user ? (int) $user->ID : ($order ? (int) $order->get_user_id() : 0);

            return array($email, $userId);
        }

        /**
         * Why a coupon promotion can no longer be honoured, or null. Only usage limits are checked: they are the
         * rules another order can change between "applied in checkout" and "paid".
         */
        protected function couponPromotionFailure($razorpayData, $order)
        {
            // A coupon this order was already counted for is not a second use
            $alreadyCounted = $order->get_data_store()->get_recorded_coupon_usage_counts($order)
                ? array_map('strtolower', method_exists($order, 'get_coupon_codes') ? $order->get_coupon_codes() : $order->get_used_coupons())
                : array();

            list($email, $userId) = $this->couponCustomer($razorpayData, $order);

            foreach ($razorpayData['promotions'] ?? array() as $promotion)
            {
                $code = strtolower(trim((string) ($promotion['code'] ?? '')));

                if ($code === '' || in_array($promotion['type'] ?? null, array('gift_card', 'terra_wallet'), true) || in_array($code, $alreadyCounted, true))
                {
                    continue;
                }

                $coupon = $this->limitedCoupon($code);

                if ($coupon === null)
                {
                    continue;
                }

                if ($coupon->get_usage_limit() > 0 && $coupon->get_usage_count() >= $coupon->get_usage_limit())
                {
                    return "coupon $code has reached its usage limit";
                }

                if ($coupon->get_usage_limit_per_user() > 0)
                {
                    // WooCommerce records a use under the user id when it has one, else under the billing email
                    $uses = 0;

                    foreach ($coupon->get_used_by() as $usedBy)
                    {
                        if (($userId > 0 && (string) $usedBy === (string) $userId) || ($email !== '' && strtolower((string) $usedBy) === $email))
                        {
                            $uses++;
                        }
                    }

                    if ($uses >= $coupon->get_usage_limit_per_user())
                    {
                        return "coupon $code has reached its usage limit for this customer";
                    }
                }
            }

            return null;
        }

        // Balance of a usable gift card in store currency, else null. Same plugin precedence and rules as giftcard/apply.
        protected function giftCardBalance($code)
        {
            global $wpdb;

            if (is_plugin_active('yith-woocommerce-gift-cards/init.php'))
            {
                $card = new YITH_YWGC_Gift_Card(array('gift_card_number' => $code));

                // Current YITH only finds published cards; the trash check covers older versions
                if ($card->exists() === false || get_post_status($card->ID) === 'trash')
                {
                    return null;
                }

                return $card->get_balance();
            }

            if (is_plugin_active('pw-woocommerce-gift-cards/pw-gift-cards.php'))
            {
                $card = $wpdb->get_row($wpdb->prepare("SELECT * FROM `{$wpdb->pimwick_gift_card}` WHERE `number` = %s AND `active` = %s", $code, 1));

                if ($card === null)
                {
                    return null;
                }

                return $wpdb->get_var($wpdb->prepare("SELECT SUM(amount) FROM {$wpdb->pimwick_gift_card_activity} WHERE pimwick_gift_card_id = %d", $card->pimwick_gift_card_id));
            }

            return null;
        }

        // Balance in store currency; amount in paise
        protected function isBalanceInsufficient($balance, $paise)
        {
            return is_numeric($balance) === false || (int) round((float) $balance * 100) < (int) $paise;
        }

        /**
         * Move the money and status of a just-blocked gift card order. True when it ends cancelled
         * (refunded or nothing to refund), false when it is left for the merchant to review.
         */
        protected function settleBlockedGiftCardOrder($order, $payment)
        {
            $orderId   = $order->get_id();
            $paymentId = $payment['id'];

            if ($order->has_status(array('pending', 'failed', 'cancelled', 'checkout-draft', 'draft')) === false)
            {
                // Completed by a parallel request (lock-held path): stop shipping, no refund. Other statuses: leave as is.
                $note = "Order status is '{$order->get_status()}'. Do not ship it; review payment $paymentId and the gift card.";

                if ($order->has_status(array('processing', 'completed')))
                {
                    $order->update_status('on-hold', $note);
                }
                else
                {
                    $order->add_order_note($note);
                }

                return false;
            }

            // Paise actually held by Razorpay for this payment (already reflects offers, coupons, shipping, tax, COD fee)
            $refundable = (int) $payment['amount'] - (int) ($payment['amount_refunded'] ?? 0);

            if ($payment['method'] === 'cod')
            {
                $note = 'Cash on delivery: nothing to refund.';
            }
            else if ($payment['status'] === 'authorized' && $this->getSetting('payment_action') === self::AUTHORIZE)
            {
                $note = "Payment $paymentId is only authorized: do not capture it.";
            }
            else if ($refundable <= 0)
            {
                $note = "Payment $paymentId is already refunded.";
            }
            else
            {
                try
                {
                    $refund = $payment->refund(array(
                        'amount' => $refundable,
                        'notes'  => array(
                            'reason'              => $this->isCouponBlock($order) ? 'Coupon usage limit reached' : 'Gift card balance insufficient',
                            'order_id'            => $orderId,
                            'refund_from_website' => true,
                            'source'              => 'woocommerce',
                        ),
                    ));

                    $note = "Payment $paymentId refunded (Refund Id: {$refund->id}).";
                }
                catch (Throwable $e)
                {
                    rzpLogError("Gift card refund failed for orderId: $orderId payment: $paymentId: " . $e->getMessage());

                    // Note and hold first: on-hold hooks run before WC's own transition note (and drafts get none),
                    // and the telemetry call below is synchronous and slow, so the request may not survive it
                    $order->add_order_note("Automatic refund of payment $paymentId failed: " . $e->getMessage() . ' Refund it from the Razorpay Dashboard if it has not already been refunded.');
                    $order->update_status('on-hold');
                    $this->newTrackPluginInstrumentation()->rzpTrackDataLake('razorpay.refund.with.giftcard.failed', array('error' => $e->getMessage()));

                    return false;
                }
            }

            // update_status() only adds its note on a status change, and the order may already be cancelled
            $order->add_order_note($note);
            $order->update_status('cancelled');

            return true;
        }

        /**
         * Stop a gift card order that failed the re-check. The flag is written first, so nothing can complete
         * the order even if a later step dies. Browser callback: notice + cart redirect + exit; otherwise returns.
         */
        protected function blockGiftCardOrder($orderId, $payment, $failure, $paymentId = null)
        {
            $order     = wc_get_order($orderId);
            $paymentId = $payment === null ? $paymentId : $payment['id'];

            if ($this->isGiftCardOrderBlocked($order))
            {
                // A concurrent run already blocked it and handles the money: act once only
                $note = "Gift card check failed again for payment $paymentId; the order was already blocked, no action taken.";

                if ($order->has_status(array('pending', 'failed', 'checkout-draft', 'draft')))
                {
                    // The other run may still be refunding, or may have died before it could
                    $note .= " If the order stays '{$order->get_status()}', check in the Razorpay Dashboard that payment $paymentId was refunded.";
                }

                $order->add_order_note($note);

                rzpLogInfo("Gift card order already blocked, orderId: $orderId, payment: $paymentId");
            }
            else
            {
                $order->update_meta_data(self::GIFTCARD_BLOCKED_META, $failure);
                $order->add_order_note((strpos($failure, 'coupon ') === 0 ? 'Coupon' : 'Gift card') . " check after payment failed: $failure. Order blocked.");
                $order->save();

                if ($payment === null)
                {
                    // Payment details unavailable: nothing can be refunded here, so hold the order for the merchant
                    $order->add_order_note("Payment $paymentId could not be fetched from Razorpay, so it was not refunded. Refund it from the Razorpay Dashboard.");
                    $order->update_status('on-hold');
                }
                else
                {
                    $this->settleBlockedGiftCardOrder($order, $payment);
                }

                rzpLogInfo("Gift card order blocked, orderId: $orderId, payment: $paymentId, reason: $failure");
            }

            // Only the browser callback has a shopper session to show a notice and redirect
            if (doing_action('woocommerce_api_' . $this->id))
            {
                $this->redirectBlockedGiftCardShopper($order);
            }
        }

        /**
         * Browser callback for a blocked gift card order: tell the shopper and send them to the cart, never to the
         * thank-you page. Cancelled means the payment was settled (refunded, or nothing to refund); otherwise the
         * merchant has to review it.
         */
        protected function redirectBlockedGiftCardShopper($order)
        {
            $message = $order->has_status('cancelled')
                ? 'Your gift card balance was insufficient, so your order could not be placed. Any amount charged will be refunded.'
                : 'There is a problem with the gift card on your order. The store will contact you.';

            if ($this->isCouponBlock($order))
            {
                $message = $order->has_status('cancelled')
                    ? 'The coupon on your order is no longer available, so your order could not be placed. Any amount charged will be refunded.'
                    : 'There is a problem with the coupon on your order. The store will contact you.';
            }

            $this->add_notice($message, 'error');
            wp_redirect(wc_get_cart_url());
            exit;
        }

        public function handlePromotions($razorpayData, $order, $orderId, $razorpayPaymentId)
        {
            global $woocommerce;
            global $wpdb;

            foreach($razorpayData['promotions'] as $promotion)
            {
                $rzpGiftAndCouponAmount += $promotion['value'];

                // PLUG-04: from here a balance may be debited, so a later failure in updateOrder no longer blocks the order
                if (in_array($promotion['type'], array('gift_card', 'terra_wallet'), true))
                {
                    $this->giftCardDebitStartedOrderId = (int) $orderId;
                }

                if($promotion['type'] == 'gift_card'){

                    $usedAmt = $promotion['value']/100;
                    $giftCode = $promotion['code'];
                    if(is_plugin_active('yith-woocommerce-gift-cards/init.php')){

                        $yithCard = new YITH_YWGC_Gift_Card( $args = array('gift_card_number'=> $giftCode));

                        //Get GC status
                        $post  = get_post($yithCard->ID);
                        $status = $post->post_status;

                        $giftCardBalance = $yithCard->get_balance();

                        if($giftCardBalance == null && $giftCardBalance >= 0 && $usedAmt > $giftCardBalance && 'trash' == $status && !$yithCard->exists()){
                            // initiate refund in case gift card faliure
                            $this->processRefundForOrdersWithGiftCard($orderId, $razorpayPaymentId, $razorpayData['amount_paid'], $reason = '');
                        }else{
                            //Deduct amount of gift card
                            $yithCard->update_balance( $yithCard->get_balance() - $usedAmt );
                            $yithCard->register_order($orderId);

                            $code = "Gift Card ($giftCode)";

                            $wpdb->query( // phpcs:ignore
                                $wpdb->prepare(
                                    'INSERT INTO `' . $wpdb->prefix . 'woocommerce_order_items`( order_item_name, order_item_type, order_id ) VALUES ( %s, %s, %s)',
                                    $code,
                                    'fee',
                                    $orderId
                                )
                            );

                            $itemId = $wpdb->insert_id;
                            wc_add_order_item_meta( $itemId, '_line_total', -$usedAmt );

                            $order->add_order_note( sprintf( esc_html__( 'Order paid with gift cards for a total amount of %s.', 'yith-woocommerce-gift-cards' ), wc_price( $usedAmt ) ) );

                            $orderTotal = $order->get_total() - $usedAmt;
                            $order->set_total($orderTotal);
                            $order->save();
                        }

                    }
                    else if(is_plugin_active('pw-woocommerce-gift-cards/pw-gift-cards.php'))
                    {
                        $result = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$wpdb->pimwick_gift_card}` WHERE `number` = %s", $promotion['code'] ) );
                        if($result != null){
                            $balance = $wpdb->get_var( $wpdb->prepare( "SELECT SUM(amount) FROM {$wpdb->pimwick_gift_card_activity} WHERE pimwick_gift_card_id = %d", $result->pimwick_gift_card_id ) );

                            if($balance == null && $balance >= 0 && $usedAmt > $balance ){
                                // initiate refund in case gift card faliure
                                $this->processRefundForOrdersWithGiftCard($orderId, $razorpayPaymentId, $razorpayData['amount_paid'], $reason = '');
                            }else{
                                //Deduct amount of gift card
                               $this->debitGiftCards($orderId, $order, "order_id: $orderId checkout_update_order_meta", $usedAmt, $giftCode);
                            }

                        }else{
                            $this->processRefundForOrdersWithGiftCard($orderId, $razorpayPaymentId, $razorpayData['amount_paid'], $reason = '');
                        }

                    }else{
                       $this->processRefundForOrdersWithGiftCard($orderId,  $razorpayPaymentId, $razorpayData['amount_paid'], $reason = '');
                    }

                }else if($promotion['type'] == 'terra_wallet') {
                    if (!is_plugin_active('woo-wallet/woo-wallet.php')) {
                        $this->processRefundForOrdersWithGiftCard(
                            $orderId,
                            $razorpayPaymentId,
                            $razorpayData['amount_paid'],
                            'Terra Wallet Plugin is not active');
                        continue;
                    }
                    $viaWalletAmount = $promotion['value'] / 100;
                    $walletBalance = woo_wallet()->wallet->get_wallet_balance($order->get_user_id(), 'edit');
                    if ($walletBalance < $viaWalletAmount)
                    {
                            $this->processRefundForOrdersWithGiftCard(
                                $orderId,
                                $razorpayPaymentId,
                                $razorpayData['amount_paid'],
                                'Terra Wallet Insufficient Balance');
                            continue;
                    }
                    $this->addTerraWalletAmountAsPartialPaymentFee($viaWalletAmount, $order);
                    woo_wallet()->wallet->wallet_partial_payment($orderId);
                    $terraWalletTransactionID = get_post_meta($orderId, '_partial_pay_through_wallet_compleate', true);
                    if (!$terraWalletTransactionID) {
                        $this->processRefundForOrdersWithGiftCard(
                            $orderId,
                            $razorpayPaymentId,
                            $razorpayData['amount_paid'],
                            'Terra Wallet Transaction Failed');
                    } else {
                        rzpLogInfo("TerraWallet TransactionID for order id $orderId is $terraWalletTransactionID");
                    }
                }
                else{


                    $couponKey = $promotion['code'];

                    if (empty($couponKey) === false)
                    {
                        $this->applyCoupon($order, $couponKey, $promotion['value']);
                        rzpLogInfo("Coupon details updated for orderId: $orderId");
                    }
                }

            }
            return $rzpGiftAndCouponAmount;
        }

        private function addTerraWalletAmountAsPartialPaymentFee($amount, $order) {
            if ( $amount > 0 ) {
				$walletAmount = -1.0 * $amount;
                $itemFee = new WC_Order_Item_Fee();
                $itemFee->set_name(__( 'Via wallet', 'woo-wallet' ));
                $itemFee->set_amount($walletAmount);
                $itemFee->set_tax_status('none');
                $itemFee->set_total($walletAmount);
                $order->add_item($itemFee);
				$order->set_total($order->get_total() - $amount);
				$order->save();
            }
        }

        protected function debitGiftCards( $orderId, $order, $note, $usedAmt, $giftCardNo) {

            global $woocommerce;
            global $wpdb;

            if ( ! is_a( $order, 'WC_Order' ) ) {
                return;
            }

            // insert GC in orderitems
            $wpdb->query( // phpcs:ignore
                $wpdb->prepare(
                    'INSERT INTO `' . $wpdb->prefix . 'woocommerce_order_items`( order_item_name, order_item_type, order_id ) VALUES ( %s, %s, %s)',
                    $code,
                    'pw_gift_card',
                    $orderId
                )
            );

            $itemId = $wpdb->insert_id;
            wc_add_order_item_meta( $itemId, 'card_number', $giftCardNo );
            wc_add_order_item_meta( $itemId, 'amount', $usedAmt );

            foreach( $order->get_items( 'pw_gift_card' ) as $order_item_id => $line ) {
                $gift_card = new PW_Gift_Card( $giftCardNo );

                if ( $gift_card->get_id() ) {
                    if ( !$line->meta_exists( '_pw_gift_card_debited' ) ) {
                        if ( $line->get_amount() != 0 ) {
                            $gift_card->debit( ( $line->get_amount() * -1 ), "$note, order_item_id: $order_item_id" );
                        }

                        $line->add_meta_data( '_pw_gift_card_debited', true );
                        $line->save();
                    }
                }
            }
        }

        //To update customer address info to wc order.
        public function updateOrderAddress($razorpayData, $order)
        {
            $this->newUserAccount($razorpayData, $order);
            rzpLogInfo("updateOrderAddress function called");
            $receipt = $razorpayData['receipt'];

            if (isset($razorpayData['customer_details']['shipping_address']))
            {
                $shippingAddressKey = $razorpayData['customer_details']['shipping_address'];

                $shippingAddress = [];

                $shippingAddress['first_name'] = $shippingAddressKey['name'];
                $shippingAddress['address_1'] = $shippingAddressKey['line1'];
                $shippingAddress['address_2'] = $shippingAddressKey['line2'];
                $shippingAddress['city'] = $shippingAddressKey['city'];
                $shippingAddress['country'] = strtoupper($shippingAddressKey['country']);
                $shippingAddress['postcode'] = $shippingAddressKey['zipcode'];
                $shippingAddress['email'] = $razorpayData['customer_details']['email'];
                $shippingAddress['phone'] = $shippingAddressKey['contact'];

                $order->set_address( $shippingAddress, 'shipping' );

                $shippingState = strtoupper($shippingAddressKey['state']);
                $shippingStateName = str_replace(" ", '', $shippingState);
                $shippingStateCode = getWcStateCodeFromName($shippingStateName);
                $order->set_shipping_state($shippingStateCode);

                $this->updateUserAddressInfo('shipping_', $shippingAddress, $shippingStateCode, $order);
                rzpLogInfo('shipping details for receipt id: '.$receipt .' is '. json_encode($shippingAddress));

                if (empty($razorpayData['customer_details']['billing_address']) == false)
                {
                    $billingAddress['first_name'] = $razorpayData['customer_details']['billing_address']['name'];
                    $billingAddress['address_1'] = $razorpayData['customer_details']['billing_address']['line1'];
                    $billingAddress['address_2'] = $razorpayData['customer_details']['billing_address']['line2'];
                    $billingAddress['city'] = $razorpayData['customer_details']['billing_address']['city'];
                    $billingAddress['country'] = strtoupper($razorpayData['customer_details']['billing_address']['country']);
                    $billingAddress['postcode'] = $razorpayData['customer_details']['billing_address']['zipcode'];
                    $billingAddress['email'] = $razorpayData['customer_details']['email'];
                    $billingAddress['phone'] = $razorpayData['customer_details']['billing_address']['contact'];
                    $order->set_address( $billingAddress, 'billing' );

                    $billingState = strtoupper($razorpayData['customer_details']['billing_address']['state']);
                    $billingStateName = str_replace(" ", '', $billingState);
                    $billingStateCode = getWcStateCodeFromName($billingStateName);
                    $order->set_billing_state($billingStateCode);

                    $this->updateUserAddressInfo('billing_', $billingAddress, $billingStateCode, $order);
                    rzpLogInfo('billing details for receipt id: '.$receipt .' is '. json_encode($billingAddress));
                }
                else
                {
                    $order->set_address( $shippingAddress, 'billing' );
                    $order->set_billing_state($shippingStateCode);

                    $this->updateUserAddressInfo('billing_', $shippingAddress, $shippingStateCode, $order);
                }

                rzpLogInfo("updateOrderAddress function executed");

                $email = $razorpayData['customer_details']['email'];

                if (empty($email) === false)
                {
                    $user = get_user_by('email', $email);

                    if ($user)
                    {
                        $user_id = $user->ID;
                        $order->set_customer_id($user_id);
                    }
                }

                $order->save();
            }
        }

        //Create new user account
        public function newUserAccount($razorpayData, $order)
        {
            global $woocommerce;

            if (!email_exists($razorpayData['customer_details']['email']) && isMandatoryAccCreationEnabled()) {

                $contact = $razorpayData['customer_details']['contact'];

                $email = $razorpayData['customer_details']['email'];
                $random_password = wp_generate_password(8, false);

                //create user name with the help default woocommerce function
                $username = wc_create_new_customer_username( $email );
                $userId  = wp_create_user( $username, $random_password, $email );
                $user = get_user_by('id', $userId);

                $order->set_customer_id( $userId );
                $order->save();

                // Get all WooCommerce emails Objects from WC_Emails Object instance
                $emails = wc()->mailer()->emails;

                // Send WooCommerce "Customer New Account" email notification with the password
                $emails['WC_Email_Customer_New_Account']->trigger( $userId, $random_password, true );

                update_user_meta( $userId, 'shipping_email', $email);
                update_user_meta( $userId, 'shipping_phone', $contact );

                if (isset($razorpayData['customer_details']['shipping_address']))
                {
                    $shpping = $razorpayData['customer_details']['shipping_address'];

                    //extract data
                    if (empty($razorpayData['customer_details']['billing_address']) == false)
                    {
                        $billing = $razorpayData['customer_details']['billing_address'];
                    }
                    else
                    {
                        $billing = $razorpayData['customer_details']['shipping_address'];
                    }

                    $shippingState = strtoupper($shpping->state);
                    $shippingStateName = str_replace(" ", '', $shippingState);
                    $shippingStateCode = getWcStateCodeFromName($shippingStateName);

                    $billingState = strtoupper($billing->state);
                    $billingStateName = str_replace(" ", '', $billingState);
                    $billingStateCode = getWcStateCodeFromName($billingStateName);

                    // user's shipping data
                    update_user_meta( $userId, 'shipping_first_name', $shpping->name );
                    update_user_meta( $userId, 'shipping_address_1', $shpping->line1);
                    update_user_meta( $userId, 'shipping_address_2', $shpping->line2);
                    update_user_meta( $userId, 'shipping_city', $shpping->city);
                    update_user_meta( $userId, 'shipping_country', strtoupper($shpping->country));
                    update_user_meta( $userId, 'shipping_postcode', $shpping->zipcode);
                    update_user_meta( $userId, 'shipping_state', $shippingStateCode);

                    // user's billing data
                    update_user_meta( $userId, 'billing_first_name', $shpping->name);
                    update_user_meta( $userId, 'billing_phone', $contact);
                    update_user_meta( $userId, 'billing_address_1', $billing->line1);
                    update_user_meta( $userId, 'billing_address_2', $billing->line2);
                    update_user_meta( $userId, 'billing_city', $billing->city);
                    update_user_meta( $userId, 'billing_country', strtoupper($billing->country));
                    update_user_meta( $userId, 'billing_postcode', $billing->zipcode);
                    update_user_meta( $userId, 'billing_state', $billingStateCode);
                }
            }
        }

        /**
          * Retrieve a Shipping Zone by it's ID.
          *
          * @param int $zone_id Shipping Zone ID.
          * @return WC_Shipping_Zone|WP_Error
          */
          // TODO: can't we directly return the statement?
        protected function getShippingZone($zoneId)
        {
            $zone = WC_Shipping_Zones::get_zone_by('zone_id', $zoneId);

            return $zone;
        }

        // Update user billing and shipping information
        protected function updateUserAddressInfo($addressKeyPrefix, $addressValue, $stateValue, $order)
        {
            foreach ($addressValue as $key => $value)
            {
                $metaKey = $addressKeyPrefix;
                $metaKey .= $key;

                update_user_meta($order->get_user_id(), $metaKey, $value);
            }

            update_user_meta($order->get_user_id(), $addressKeyPrefix . 'state', $stateValue);
        }

        // Update Abandonment cart plugin table for recovered cart.
        protected function updateRecoverCartInfo($wcOrderId)
        {
            global $woocommerce;
            global $wpdb;

            $order = wc_get_order($wcOrderId);
            $userId = $order->get_customer_id();
            $currentTime  = current_time('timestamp'); // phpcs:ignore
            $cutOffTime  = get_option('ac_lite_cart_abandoned_time');

            if (isset($cut_off_time))
            {
                $cartCutOffTime = intval($cutOffTime) * 60;
            }
            else
            {
                $cartCutOffTime = 60 * 60;
            }

            $compareTime = $currentTime - $cutOffTime;
            if($userId > 0)
            {
                $userType = 'REGISTERED';
            }
            else
            {
                $userType = 'GUEST';
                if ($this->isHposEnabled) {
                   $userId = $order->get_meta('abandoned_user_id');
                }else{
                  $userId = get_post_meta($wcOrderId, 'abandoned_user_id', true);
                }

            }

            $results = $wpdb->get_results( // phpcs:ignore
                $wpdb->prepare(
                    'SELECT * FROM `' . $wpdb->prefix . 'ac_abandoned_cart_history_lite` WHERE user_id = %s AND cart_ignored = %s AND recovered_cart = %s AND user_type = %s',
                    $userId,
                    0,
                    0,
                    $userType
                )
            );

            if(count($results) > 0)
            {
                if(isset($results[0]->abandoned_cart_time) && $compareTime > $results[0]->abandoned_cart_time)
                {
                     wcal_common::wcal_set_cart_session('abandoned_cart_id_lite', $results[0]->id);
                }
            }

            $abandonedOrderId    = wcal_common::wcal_get_cart_session('abandoned_cart_id_lite');

            if ($this->isHposEnabled) {
                $order->update_meta_data( 'abandoned_id', $abandonedOrderId);
                $order->save();
            }else{
               add_post_meta($wcOrderId, 'abandoned_id', $abandonedOrderId);
            }
            $wpdb->query( // phpcS:ignore
            $wpdb->prepare(
                'UPDATE `' . $wpdb->prefix . 'ac_abandoned_cart_history_lite` SET recovered_cart = %s, cart_ignored = %s WHERE id = %s',
                    $wcOrderId,
                    '1',
                    $abandonedOrderId
                )
            );
        }

        protected function handleErrorCase($order)
        {
            $orderId = $order->get_id();
            rzpLogInfo('handleErrorCase');
            $this->msg['class'] = 'error';
            $this->msg['message'] = $this->getErrorMessage($orderId);
        }

        /**
         * Add a woocommerce notification message
         *
         * @param string $message Notification message
         * @param string $type Notification type, default = notice
         */
        protected function add_notice($message, $type = 'notice')
        {
            global $woocommerce;
            $type = in_array($type, array('notice','error','success'), true) ? $type : 'notice';
            // Check for existence of new notification api. Else use previous add_error
            if (function_exists('wc_add_notice'))
            {
                wc_add_notice($message, $type);
            }
            else
            {
                // Retrocompatibility WooCommerce < 2.1
                switch ($type)
                {
                    case "error" :
                        $woocommerce->add_error($message);
                        break;
                    default :
                        $woocommerce->add_message($message);
                        break;
                }
            }
        }

        /**
         * Fetching version info for woo-razorpay and woo-razorpay-subscription
         * Which will be sent through checkout as meta info
         * @param $data
         * @return array
         */
        public function getVersionMetaInfo($data = array())
        {
            if (isset($data['subscription_id']) && isset($data['recurring'])) {
                $pluginRoot = WP_PLUGIN_DIR . '/razorpay-subscriptions-for-woocommerce';
                return array(
                    'integration' => 'woocommerce-subscription',
                    'integration_version' => get_plugin_data($pluginRoot . '/razorpay-subscriptions.php')['Version'],
                    'integration_woo_razorpay_version' => get_plugin_data(plugin_dir_path(__FILE__) . 'woo-razorpay.php')['Version'],
                    'integration_parent_version' => WOOCOMMERCE_VERSION,
                    'integration_type' => 'plugin',
                );
            } else {
                return array(
                    'integration' => 'woocommerce',
                    'integration_version' => get_plugin_data(plugin_dir_path(__FILE__) . 'woo-razorpay.php')['Version'],
                    'integration_parent_version' => WOOCOMMERCE_VERSION,
                    'integration_type' => 'plugin',
                );
            }
        }

        public function applyCoupon($order, $couponKey, $couponValue) {
            // Remove the same coupon, if already being added to order.
            $order->remove_coupon($couponKey);

            //TODO: Convert all razorpay amount in paise to rupees
            $discount_total = $couponValue/100;

            //TODO: Verify source code implementation
            // Loop through products and apply the coupon discount
            foreach($order->get_items() as $order_item)
            {
                $total = $order_item->get_total();
                $order_item->set_total($total - $discount_total);
                $order_item->save();
            }

            // Apply Smart Coupon if allowed for selected payment method (e.g., Razorpay)
            if (is_plugin_active('wt-smart-coupons-for-woocommerce/wt-smart-coupon.php')) {
				try 
				{
                    smartCouponPaymentRestriction($couponKey);
				} 
				catch ( Throwable $e ) 
				{
                    rzpLogError('Smart Coupon restricted by payment method  : ' . $e->getMessage());
				}
			}
            // TODO: Test if individual use coupon fails by hardcoding here
            $isApplied = $order->apply_coupon($couponKey);
            $order->save();
        }

        //TODO: create a common function to create a coupon functionality
        public function createRzpOfferCoupon($couponCode, $amount) : bool {

            $coupon = array(
                'post_title' => $couponCode,
                'post_content' => '',
                'post_status' => 'publish',
                'post_author' => 1,
                'post_type' => 'shop_coupon');

            $newCouponId = wp_insert_post( $coupon );

            if( $newCouponId === 0) {
                return false;
            }

            $input = [
                'discount_type' => 'fixed_cart',
                'coupon_amount' => $amount,
                'usage_limit' => 1,
                'minimum_amount' => $amount,
            ];

            foreach ($input as $key => $value) {
                $isSuccess = update_post_meta($newCouponId, $key, $value);
                if($isSuccess === false) {
                    rzpLogError("rzp offer create coupon : update post meta error, key : " . $key . ", value : " . $value);
                    return false;
                }
            }
            return true;
        }

    }

    //update vendor data into wp_wcfm_marketplace_orders
    function updateVendorDetails($shippingFee, $vendorId, $orderId)
    {
        global $woocommerce;
        global $wpdb;
        $commission = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM `' . $wpdb->prefix . 'wcfm_marketplace_orders` WHERE vendor_id = %d AND order_id = %d',
                $vendorId,
                $orderId
            )
        );

        if (count($commission) > 0)
        {
            $totalComm = $commission[0]->total_commission+$shippingFee;
            $wpdb->query(
                $wpdb->prepare(
                 'UPDATE `' . $wpdb->prefix . 'wcfm_marketplace_orders` SET shipping = %d, total_commission = %d WHERE vendor_id = %d AND order_id = %d',
                    $shippingFee,
                    $totalComm,
                    $vendorId,
                    $orderId
                )
            );
        }
    }

    /**
     * Add the Gateway to WooCommerce
     **/
    function woocommerce_add_razorpay_gateway($methods)
    {
        $methods[] = 'WC_Razorpay';
        return $methods;
    }

    add_filter('woocommerce_payment_gateways', 'woocommerce_add_razorpay_gateway');

    /**
     * Creating the settings link from the plugins page
     **/
    function razorpay_woo_plugin_links($links)
    {
        $pluginLinks = array(
            'settings' => '<a href="'. esc_url(admin_url('admin.php?page=wc-settings&tab=checkout&section=razorpay')) .'">Settings</a>',
            'docs'     => '<a href="https://razorpay.com/docs/payment-gateway/ecommerce-plugins/woocommerce/woocommerce-pg/">Docs</a>',
            'support'  => '<a href="https://razorpay.com/contact/">Support</a>'
        );

        $links = array_merge($links, $pluginLinks);

        return $links;
    }

    add_filter('plugin_action_links_' . plugin_basename(__FILE__), 'razorpay_woo_plugin_links');

    add_action( 'woocommerce_before_single_product', 'trigger_affordability_widget', 10 );

    add_action( 'woocommerce_after_add_to_cart_button', 'trigger_rtb_widget', 10 );

    function trigger_affordability_widget()
    {
        if (empty(get_option('rzp_afd_enable')) === false and
            get_option('rzp_afd_enable') === 'yes')
        {
            if (empty(get_option('rzp_afd_feature_checked')) === true or
                get_option('rzp_afd_feature_checked') === 'no')
            {
                try
                {
                    $keyId    = get_option('woocommerce_razorpay_settings')['key_id'];
                    $api      = new Api($keyId, get_option('woocommerce_razorpay_settings')['key_secret']);
                    $modeCode = (strpos($keyId, 'rzp_test_') === 0) ? 2 : 1;

                    $widgetSetResp = $api->request->request('GET', 'app/merchant/api/verify/3/' . $modeCode);
                    $widgetResp    = $api->request->request('GET', 'app/merchant/api/verify/4/' . $modeCode);

                    $afdEnabled = (isset($widgetSetResp['enabled']) and $widgetSetResp['enabled'] === true) or
                                  (isset($widgetResp['enabled'])    and $widgetResp['enabled'] === true);

                    update_option('rzp_afd_enable', $afdEnabled ? 'yes' : 'no');

                    update_option('rzp_afd_feature_checked', 'yes');
                }
                catch(\Exception $e)
                {
                    rzpLogError($e->getMessage());
                    return;
                }
            }

            if (empty(get_option('rzp_afd_enable')) === false and
                get_option('rzp_afd_enable') === 'yes')
            {
                add_action ('woocommerce_before_add_to_cart_form', 'addAffordabilityWidgetHTML');
            }
        }
    }

    function trigger_rtb_widget()
    {
        if (empty(get_option('rzp_rtb_feature_checked')) === true or
            get_option('rzp_rtb_feature_checked') === 'no')
        {
            try
            {
                $api = new Api(get_option('woocommerce_razorpay_settings')['key_id'], get_option('woocommerce_razorpay_settings')['key_secret']);

                update_option('rzp_rtb_enable', 'no');

                $rtbActivationStatus = $api->request->request('GET', 'rtb?key_id=' . get_option('woocommerce_razorpay_settings')['key_id']);

                if (isset($rtbActivationStatus['widget_enabled']) and
                    $rtbActivationStatus['widget_enabled'] === true)
                {
                    update_option('rzp_rtb_enable', 'yes');
                }

                update_option('rzp_rtb_feature_checked', 'yes');
            }
            catch(\Exception $e)
            {
                rzpLogError($e->getMessage());
                return;
            }
        }

        if (empty(get_option('woocommerce_razorpay_settings')) === false and
            isset(get_option('woocommerce_razorpay_settings')['enable_rtb_widget']) === true and
            get_option('woocommerce_razorpay_settings')['enable_rtb_widget'] === 'yes' and
            empty(get_option('rzp_rtb_enable')) === false and
            get_option('rzp_rtb_enable') === 'yes')
        {
            $key_id = get_option('woocommerce_razorpay_settings')['key_id'];
            echo '<script async src="https://cdn.razorpay.com/widgets/trusted-badge.js" type="text/javascript"></script>

            <div style="padding-top: 60px; word-break: keep-all; " id="app">
                <razorpay-trusted-business key="' . $key_id . '">
                </razorpay-trusted-business>
            </div>';

        }
    }

    /**
     * Add Cron schedules/intervals
     **/
    function rzpWooCronSchedules($schedules)
    {
        if (isset($schedules['rzp_webhook_cron_interval']) === false)
        {
            $schedules['rzp_webhook_cron_interval'] = array(
                'interval'  => 5 * 60,
                'display'   => __('Every 5 minutes'));
        }

        return $schedules;
    }

    add_filter('cron_schedules', 'rzpWooCronSchedules');

    /**
     * Create cron with 5 min interval
     **/
    try
    {
        if (!wp_next_scheduled('rzp_webhook_exec_cron'))
        {
            wp_schedule_event(time(), 'rzp_webhook_cron_interval', 'rzp_webhook_exec_cron');
            rzpLogInfo("rzp_webhook_exec_cron cron created");
        }
    }
    catch (Exception $e)
    {
        $rzp = new WC_Razorpay();
        $key_id = $rzp->getSetting('key_id');
        $trackObject = $rzp->newTrackPluginInstrumentation($key_id, '');

        $properties = [
            'error' => 'webhook cron creation failed' . $e->getMessage()
        ];

        $trackObject->rzpTrackDataLake('razorpay.webhook.cron.creation.failed', $properties);
    }

    /**
     * Webhook Cron to execute events
     **/
    function execRzpWooWebhookEvents()
    {
        if (file_exists( ABSPATH . WPINC . '/certificates/ca-bundle.crt')) {
            require_once ABSPATH . WPINC . '/Requests/src/Autoload.php';
            WpOrg\Requests\Autoload::register();
            WpOrg\Requests\Requests::set_certificate_path( ABSPATH . WPINC . '/certificates/ca-bundle.crt' );
        }

        global $wpdb;
        rzpLogInfo("Running webhook cron.");

        WC_Razorpay::deleteExpiredLocks();

        try
        {
            $rzpOrderProcessedByWebhook = 2;
            $integration = "woocommerce";
            $tableName = $wpdb->prefix . "rzp_webhook_requests";

            $ordersData = $wpdb->get_results("SELECT order_id, rzp_order_id, rzp_webhook_data FROM $tableName WHERE integration='" . $integration . "' AND rzp_webhook_notified_at < " . (string)(time() - 300) ." AND rzp_update_order_cron_status=0;");
            $rzpWebhookObj = new RZP_Webhook();

            foreach ($ordersData as $row)
            {
                rzpLogInfo("Webhook cron executing woocommerce order:" . $row->order_id);
                $events = json_decode($row->rzp_webhook_data);
                foreach ($events as $event)
                {
                    $event = (array) $event;
                    switch ($event['event'])
                    {
                        case 'payment.authorized':
                            try
                            {
                                $rzpWebhookObj->paymentAuthorized($event);

                                $wpdb->update(
                                    $tableName,
                                    array(
                                        'rzp_update_order_cron_status'  => $rzpOrderProcessedByWebhook
                                    ),
                                    array(
                                        'integration'   => $integration,
                                        'order_id'      => $row->order_id,
                                        'rzp_order_id'  => $row->rzp_order_id
                                    )
                                );
                                break;
                            }
                            catch (Exception $e)
                            {
                                rzpLogError("paymentAuthorized event failed for orderID: " . $row->order_id);
                            }
                        default:
                            break;
                    }
                }
            }
        }
        catch (Exception $e)
        {
            rzpLogError("Webhook cron execution failed: " . $e->getMessage());

            $rzp = new WC_Razorpay();
            $trackObject = $rzp->newTrackPluginInstrumentation();
            $properties = [
                'error' => $e->getMessage()
            ];
            $trackObject->rzpTrackDataLake('razorpay.webhook.cron.execution.failed', $properties);
        }
        rzpLogInfo("Webhook cron execution completed.");
    }

    add_action('rzp_webhook_exec_cron', 'execRzpWooWebhookEvents');

    $rzpWebhookSetup = get_option('rzp_webhook_setup');

    if (($rzpWebhookSetup === 'yes') === false)
    {
        try
        {
            // create table to save triggered webhook events
            global $wpdb;
            $tableName = $wpdb->prefix . 'rzp_webhook_requests';

            $sql = "CREATE TABLE IF NOT EXISTS $tableName (
                `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
                `integration` varchar(25) NOT NULL,
                `order_id` int(11) NOT NULL,
                `rzp_order_id` varchar(25) NOT NULL,
                `rzp_webhook_data` text,
                `rzp_webhook_notified_at` int(11),
                `rzp_update_order_cron_status` int(11) DEFAULT 0,
                PRIMARY KEY (`id`)) " . $wpdb->get_charset_collate() . ";";

            dbDelta($sql);

            if ($wpdb->get_var("SHOW TABLES LIKE '$tableName'" ) === $tableName)
            {
                update_option('rzp_webhook_setup', 'yes');
                rzpLogInfo("Webhook table Created.");
            }
        }
        catch (Exception $e)
        {
            rzpLogInfo("Webhook table creation failed: ". $e->getMessage());
            delete_option('rzp_webhook_setup');
            
            $rzp = new WC_Razorpay();
            $key_id = $rzp->getSetting('key_id');
            $trackObject = $rzp->newTrackPluginInstrumentation($key_id, '');
            $properties = [
                'error' => 'webhook cron table setup failed' . $e->getMessage()
            ];

            $trackObject->rzpTrackDataLake('razorpay.webhook.cron.table.setup.failed', $properties);
        }
    }
}

// This is set to a priority of 10
function razorpay_webhook_init()
{
    $rzpWebhook = new RZP_Webhook();

    $rzpWebhook->process();
}

define('RZP_PATH', plugin_dir_path( __FILE__ ));
define('RZP_CHECKOUTJS_URL', 'https://checkout.razorpay.com/v1/magic-checkout.js');
define('BTN_CHECKOUTJS_URL', 'https://cdn.razorpay.com/static/wooc/magic-rzp.js');
define('RZP_1CC_CSS_SCRIPT', 'RZP_1CC_CSS_SCRIPT');


function enqueueScriptsFor1cc()
{
    $siteurl = get_option('siteurl');
    $pluginData = get_plugin_data( __FILE__ );

    $domain = parse_url($siteurl, PHP_URL_HOST);
    $domain_ip = gethostbyname($domain);

    //Consider https if site url is not localhost server.
    if (filter_var($domain_ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE))
    {
        $siteurl = str_replace('http://', 'https://', $siteurl);
    }

    wp_register_script( '1cc_razorpay_config', '' );
    wp_enqueue_script( '1cc_razorpay_config' );
    wp_add_inline_script(
        "1cc_razorpay_config",
        '!function(){var o=document.querySelector("meta[name=rzp_merchant_key]");o&&(window.Razorpay||(window.Razorpay={}),"object"==typeof window.Razorpay&&(window.Razorpay.config||(window.Razorpay.config={}),window.Razorpay.config.integration="magic-wooc",window.Razorpay.config.merchant_key=o.getAttribute("value")))}();',
    );
    wp_register_script('1cc_razorpay_checkout', RZP_CHECKOUTJS_URL, null, null);
    wp_enqueue_script('1cc_razorpay_checkout');

    wp_register_script('btn_1cc_checkout', BTN_CHECKOUTJS_URL, null, null);
    wp_localize_script('btn_1cc_checkout', 'rzp1ccCheckoutData', array(
      'nonce' => wp_create_nonce("wp_rest"),
      'siteurl' => $siteurl,
      'blogname' => get_bloginfo('name'),
      'cookies' => $_COOKIE,
      'requestData' => $_REQUEST,
      'version' => $pluginData['Version'],
    ) );
    wp_enqueue_script('btn_1cc_checkout');
}

// Enqueue scripts for cart block 1CC 
function enqueueCartBlockScriptsFor1cc()
{
    if (is_cart() && has_block('woocommerce/cart')) {
        // Enqueue cart block specific script
        wp_register_script('cart_block_1cc', plugin_dir_url(__FILE__) . 'public/js/cart-block-1cc.js', array('jquery'), null, true);
        wp_enqueue_script('cart_block_1cc');
    }
}

//To add 1CC button on cart page.
add_action( 'woocommerce_proceed_to_checkout', 'addCheckoutButton');

if(isRazorpayPluginEnabled() && is1ccEnabled()) {
   add_action('wp_head', 'injectMerchantKeyMeta', 1);
   add_action('wp_head', 'addRzpSpinner');
   add_action('wp_enqueue_scripts', 'enqueueScriptsFor1ccConditionally');
   // Add support for cart blocks
   add_action( 'wp_footer', 'addCartBlockSupport');
}

function enqueueScriptsFor1ccConditionally()
{
    if (class_exists('WooCommerce'))
    {
        enqueueScriptsFor1cc();
    }
    // loading file as it contains spinner css
    wp_enqueue_style(RZP_1CC_CSS_SCRIPT, plugin_dir_url(__FILE__)  . 'public/css/1cc-product-checkout.css', [], null);
}

function addCheckoutButton()
{
  if (isRazorpayPluginEnabled() && is1ccEnabled() )
  {
    if (isTestModeEnabled()) {
      $current_user = wp_get_current_user();
      if ($current_user->has_cap( 'administrator' ) || preg_match( '/@razorpay.com$/i', $current_user->user_email )) {
        $tempTest = RZP_PATH . 'templates/rzp-cart-checkout-btn.php';
        load_template( $tempTest, false, array() );
      }
    } else {
      $tempTest = RZP_PATH . 'templates/rzp-cart-checkout-btn.php';
      load_template( $tempTest, false, array() );
    }
  }
  else
  {
    return;
  }
}

// Adds Magic Checkout button on WooCommerce Cart Block pages
function addCartBlockSupport()
{
    if (is_cart() && has_block('woocommerce/cart')) 
    {
        if (isTestModeEnabled()) {
            $current_user = wp_get_current_user();
            if (!($current_user->has_cap('administrator') || preg_match('/@razorpay.com$/i', $current_user->user_email))) {
                return;
            }
        }
        // Enqueue cart block specific scripts
        enqueueCartBlockScriptsFor1cc();
       ?>
       <style type="text/css">
       /* Hide default cart block buttons when Razorpay 1CC is active */
       .wp-block-woocommerce-cart .wc-block-cart__submit-button:not(#btn-1cc),
       .wp-block-woocommerce-cart .wc-block-components-checkout-button:not(#btn-1cc),
       .wc-block-cart .wc-block-cart__submit-button:not(#btn-1cc),
       .wc-block-cart .wc-block-components-checkout-button:not(#btn-1cc) {
           display: none !important;
       }
       </style>
       <?php
    } 
}

//To add 1CC Mini cart checkout button
if(isRazorpayPluginEnabled() && is1ccEnabled() && isMiniCartCheckoutEnabled())
{

    add_action( 'woocommerce_widget_shopping_cart_buttons', function()
    {
        // Removing Buttons
        remove_action( 'woocommerce_widget_shopping_cart_buttons', 'woocommerce_widget_shopping_cart_proceed_to_checkout', 20 );

        add_action( 'woocommerce_widget_shopping_cart_buttons', 'addMiniCheckoutButton', 20 );

    }, 1 );
}

function addMiniCheckoutButton()
{
    if (isTestModeEnabled()) {
      $current_user = wp_get_current_user();
      if ($current_user->has_cap( 'administrator' ) || preg_match( '/@razorpay.com$/i', $current_user->user_email )) {
        $tempTest = RZP_PATH . 'templates/rzp-mini-checkout-btn.php';
        load_template( $tempTest, false, array() );
      }
    } else {
      $tempTest = RZP_PATH . 'templates/rzp-mini-checkout-btn.php';
      load_template( $tempTest, false, array() );
    }

}

//To add 1CC button on product page.
if(isRazorpayPluginEnabled() && is1ccEnabled() && isPdpCheckoutEnabled())
{
    add_action( 'woocommerce_after_add_to_cart_button', 'addPdpCheckoutButton');
}

function injectMerchantKeyMeta(){
  echo "<meta name='rzp_merchant_key' value=" . get_option('woocommerce_razorpay_settings')['key_id'] . ">";
}

function addRzpSpinner()
{
    if (isTestModeEnabled()) {
      $current_user = wp_get_current_user();
      if ($current_user->has_cap( 'administrator' ) || preg_match( '/@razorpay.com$/i', $current_user->user_email )) {
        $tempTest = RZP_PATH . 'templates/rzp-spinner.php';
        load_template( $tempTest, false, array() );
      }
    } else {
      $tempTest = RZP_PATH . 'templates/rzp-spinner.php';
      load_template( $tempTest, false, array() );
    }
}

function addPdpCheckoutButton()
{
    // Runs only on the main single product page (not loops, quick view, or upsells)
    if ( ! is_product() || ! did_action( 'woocommerce_before_single_product' ) ) {
        return;
    }

    if (isTestModeEnabled()) {
      $current_user = wp_get_current_user();
      if ($current_user->has_cap( 'administrator' ) || preg_match( '/@razorpay.com$/i', $current_user->user_email )) {
        $tempTest = RZP_PATH . 'templates/rzp-pdp-checkout-btn.php';
        load_template( $tempTest, false, array() );
      }
    } else {
      $tempTest = RZP_PATH . 'templates/rzp-pdp-checkout-btn.php';
      load_template( $tempTest, false, array() );
    }
}

// for admin panel custom alerts
function addAdminSettingsAlertScript()
{
    if (isRazorpayPluginEnabled()) {
        wp_enqueue_script('rzpAdminSettingsScript',  plugin_dir_url(__FILE__) .'public/js/admin-rzp-settings.js');
    }
}

add_action('admin_enqueue_scripts', 'addAdminSettingsAlertScript');

function disable_coupon_field_on_cart($enabled)
{
    if (isTestModeEnabled()) {
        $current_user = wp_get_current_user();
        if ($current_user->has_cap( 'administrator' ) || preg_match( '/@razorpay.com$/i', $current_user->user_email )) {
            if (is_cart()) {
                $enabled = false;
            }
        }
    } else {
        if (is_cart()) {
            $enabled = false;
        }
    }
    return $enabled;
}

if(is1ccEnabled())
{
    add_filter('woocommerce_coupons_enabled', 'disable_coupon_field_on_cart');
    add_filter('woocommerce_order_needs_shipping_address', '__return_true');
}

//Changes Recovery link URL to Magic cart URL to avoid redirection to checkout page
function cartbounty_alter_automation_button( $button ){
    return str_replace("cartbounty=","cartbounty=magic_",$button);
}

if(is_plugin_active('woo-save-abandoned-carts/cartbounty-abandoned-carts.php')){
    add_filter( 'cartbounty_automation_button_html', 'cartbounty_alter_automation_button' );
}
