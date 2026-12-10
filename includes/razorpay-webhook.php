<?php

require_once __DIR__ . '/../woo-razorpay.php';
require_once __DIR__ . '/../razorpay-sdk/Razorpay.php';
require_once ABSPATH . '/wp-admin/includes/upgrade.php';

use Razorpay\Api\Api;
use Razorpay\Api\Errors;
use Automattic\WooCommerce\Utilities\OrderUtil;

class RZP_Webhook
{
    /**
     * Instance of the razorpay payments class
     * @var WC_Razorpay
     */
    protected $razorpay;

    /**
     * API client instance to communicate with Razorpay API
     * @var Razorpay\Api\Api
     */
    protected $api;

    /**
     * Event constants
     */
    const PAYMENT_AUTHORIZED       = 'payment.authorized';
    const PAYMENT_FAILED           = 'payment.failed';
    const PAYMENT_PENDING          = 'payment.pending';
    const SUBSCRIPTION_CANCELLED   = 'subscription.cancelled';
    const REFUNDED_CREATED         = 'refund.created';
    const VIRTUAL_ACCOUNT_CREDITED = 'virtual_account.credited';
    const SUBSCRIPTION_PAUSED      = 'subscription.paused';
    const SUBSCRIPTION_RESUMED     = 'subscription.resumed';
    const SUBSCRIPTION_CHARGED     = 'subscription.charged';

    /**
     * Meta key on a WC_Order_Refund naming the Razorpay refund it was created from
     */
    const RZP_REFUND_ID_META       = '_rzp_refund_id';

    protected $eventsArray = [
        self::PAYMENT_AUTHORIZED,
        self::VIRTUAL_ACCOUNT_CREDITED,
        self::REFUNDED_CREATED,
        self::PAYMENT_FAILED,
        self::PAYMENT_PENDING,
        self::SUBSCRIPTION_CANCELLED,
        self::SUBSCRIPTION_PAUSED,
        self::SUBSCRIPTION_RESUMED,
        self::SUBSCRIPTION_CHARGED,
    ];

    protected $subscriptionEvents = [
        self::SUBSCRIPTION_CANCELLED,
        self::SUBSCRIPTION_PAUSED,
        self::SUBSCRIPTION_RESUMED,
        self::SUBSCRIPTION_CHARGED,
    ];

    public function __construct()
    {
        $this->razorpay = new WC_Razorpay(false);

        $this->api = $this->razorpay->getRazorpayApiInstance();
    }

    /**
     * Process a Razorpay Webhook. We exit in the following cases:
     * - Successful processed
     * - Exception while fetching the payment
     *
     * It passes on the webhook in the following cases:
     * - invoice_id set in payment.authorized
     * - order refunded
     * - Invalid JSON
     * - Signature mismatch
     * - Secret isn't setup
     * - Event not recognized
     *
     * @return void|WP_Error
     * @throws Exception
     */
    public function process()
    {
        $post = file_get_contents('php://input');

        $data = json_decode($post, true);

        if (json_last_error() !== 0) {
            return;
        }

        // Skip the webhook if not the valid data and event
        if ($this->shouldConsumeWebhook($data) === false) {

            rzpLogDebug("Invalid webhook trigger: " . json_encode($data));
            return;
        }

        if (empty($data['event']) === false) {

            $orderId = $data['payload']['payment']['entity']['notes']['woocommerce_order_id'];
            $razorpayOrderId = $data['payload']['payment']['entity']['order_id'];

            if (in_array($data['event'], $this->subscriptionEvents) === true)
            {
                $orderId = $data['payload']['subscription']['entity']['notes']['woocommerce_order_id'];
                $razorpayOrderId = ($data['event'] == self::SUBSCRIPTION_CHARGED) ? $razorpayOrderId : "No payment id in subscription event";
            }

            if (isset($_SERVER['HTTP_X_RAZORPAY_SIGNATURE']) === true) {
                
                $razorpayWebhookSecret = (empty($this->razorpay->getSetting('webhook_secret')) === false) ? $this->razorpay->getSetting('webhook_secret') : get_option('webhook_secret');
                
                //
                // If the webhook secret isn't set on wordpress, return
                //
                if (empty($razorpayWebhookSecret) === true) {
                    $razorpayWebhookSecret = get_option('rzp_webhook_secret');
                    if (empty($razorpayWebhookSecret) === false) {
                        $this->razorpay->update_option('webhook_secret', $razorpayWebhookSecret);
                    } else {
                        rzpLogInfo("Woocommerce orderId: $orderId webhook process exited due to secret not available");

                        return;
                    }
                }

                try
                {
                    $this->api->utility->verifyWebhookSignature($post,
                        $_SERVER['HTTP_X_RAZORPAY_SIGNATURE'],
                        $razorpayWebhookSecret);
                } catch (Errors\SignatureVerificationError $e) {
                    $log = array(
                        'message' => $e->getMessage(),
                        'data'    => $data,
                        'event'   => 'razorpay.wc.signature.verify_failed',
                    );

                    rzpLogError(json_encode($log));

                    $trackObject = $this->razorpay->newTrackPluginInstrumentation();
                    $properties = [
                        'error' => $e->getMessage(),
                        'log'   => $log
                    ];
                    $trackObject->rzpTrackDataLake('razorpay.webhook.signature.verification.failed', $properties);

                    return;
                }

                rzpLogInfo("Woocommerce orderId: $orderId webhook process intitiated for event: ". $data['event']);

                switch ($data['event']) {
                    case self::PAYMENT_AUTHORIZED:
                        $webhookFilteredData = [
                            'invoice_id'                => $data['payload']['payment']['entity']['invoice_id'],
                            'woocommerce_order_id'      => $data['payload']['payment']['entity']['notes']['woocommerce_order_id'],
                            'razorpay_payment_id'       => $data['payload']['payment']['entity']['id'],
                            'event'                     => $data['event']
                        ];
                        $this->saveWebhookEvent($webhookFilteredData, $data['payload']['payment']['entity']['order_id']);
                        return;

                    case self::VIRTUAL_ACCOUNT_CREDITED:
                        return $this->virtualAccountCredited($data);

                    case self::PAYMENT_FAILED:
                        return $this->paymentFailed($data);

                    case self::PAYMENT_PENDING:
                        return $this->paymentPending($data);

                    case self::SUBSCRIPTION_CANCELLED:
                        return $this->subscriptionCancelled($data);

                    case self::REFUNDED_CREATED:
                        return $this->refundedCreated($data);

                    case self::SUBSCRIPTION_PAUSED:
                        return $this->subscriptionPaused($data);

                    case self::SUBSCRIPTION_RESUMED:
                        return $this->subscriptionResumed($data);

                    case self::SUBSCRIPTION_CHARGED:
                        return $this->subscriptionCharged($data);

                    default:
                        return;
                }
            }
        }
    }

    /**
     * saves triggered webhook event in rzp_webhook_data table
     * @param array $data Webook event Data
     */
    protected function saveWebhookEvent($data, $rzpOrderId)
    {
        global $wpdb;

        try
        {
            $tableName = $wpdb->prefix . 'rzp_webhook_requests';

            $integration = "woocommerce";

            $webhookEvents = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT rzp_webhook_data FROM $tableName WHERE order_id = %d AND rzp_order_id = %s",
                    $data['woocommerce_order_id'],
                    $rzpOrderId
                )
            );

            $rzpWebhookData = (array) json_decode($webhookEvents['rzp_webhook_data']);

            $rzpWebhookData[] = $data;

            $wpdb->update(
                $tableName,
                array(
                    'rzp_webhook_data'          => json_encode($rzpWebhookData),
                    'rzp_webhook_notified_at'   => time()
                ),
                array(
                    'integration'   => $integration,
                    'order_id'      => $data['woocommerce_order_id'],
                    'rzp_order_id'  => $rzpOrderId
                )
            );
            rzpLogInfo("webhook event saved for order:" . $data['woocommerce_order_id']);
        }
        catch (Exception $e)
        {
            rzpLogError("Insert webhook event failed. " . $e->getMessage());

            $trackObject = $this->razorpay->newTrackPluginInstrumentation();
            $properties = [
                'error' => $e->getMessage()
            ];
            $trackObject->rzpTrackDataLake('razorpay.webhook.save.event.failed', $properties);
        }
    }

    /**
     * Does nothing for the main payments flow currently
     * @param array $data Webook Data
     */
    protected function paymentFailed(array $data)
    {
        return;
    }

    /**
     * Does nothing for the main payments flow currently
     * @param array $data Webook Data
     */
    protected function subscriptionCancelled(array $data)
    {
        return;
    }

    /**
     * Does nothing for the main payments flow currently
     * @param array $data Webook Data
     */
    protected function subscriptionPaused(array $data)
    {
        return;
    }

    /**
     * Does nothing for the main payments flow currently
     * @param array $data Webook Data
     */
    protected function subscriptionResumed(array $data)
    {
        return;
    }

    /**
     * Handling next subscription charged webhook
     * @param array $data Webook Data
     */
    protected function subscriptionCharged(array $data)
    {
        return;
    }

    /**
     * Handling the payment authorized webhook
     *
     * @param array $data Webook Data
     */
    public function paymentAuthorized(array $data)
    {
        // We don't process subscription/invoice payments here
        if (isset($data['invoice_id']) === true) {
            rzpLogInfo("We don't process subscription/invoice payments here");
            return;
        }

        if (empty($data['woocommerce_order_id'])) {
            rzpLogInfo("woocommerce_order_id not found in data:" . json_encode($data));
            return;
        }

        $orderId = $data['woocommerce_order_id'];

        rzpLogInfo("Woocommerce orderId: $orderId, webhook process initiated for payment authorized event by cron");


        $order = $this->checkIsObject($orderId);
        if ($order === false)
        {
            return;
        }

        $orderStatus = $order->get_status();
        rzpLogInfo("Woocommerce orderId: $orderId order status: $orderStatus");

        // If it is already marked as paid, ignore the event
        if ($orderStatus != 'draft' and
            ($order->needs_payment() === false and
                ($orderStatus === 'cancelled') === false)) {
            rzpLogInfo("Woocommerce orderId: $orderId webhook process exited with need payment status :" . $order->needs_payment());

            return;
        }

        if ($orderStatus == 'checkout-draft' || $orderStatus == 'draft') {
            updateOrderStatus($orderId, 'wc-pending');
        }

        $razorpayPaymentId = $data['razorpay_payment_id'];

        $payment = $this->getPaymentEntity($razorpayPaymentId, $data);

        if ($payment === false)
        {
            return;
        }

        $amount = $this->getOrderAmountAsInteger($order);

        if ($this->isPaidAmountSufficient($payment, $order, $amount) === false)
        {
            rzpLogError("Woocommerce orderId: $orderId webhook ignored, payment $razorpayPaymentId does not cover the order total");

            return;
        }

        $success      = false;
        $errorMessage = 'The payment has failed.';

        if ($payment['status'] === 'captured') {
            $success = true;
        } else if (($payment['status'] === 'authorized') and
            ($this->razorpay->getSetting('payment_action') === WC_Razorpay::CAPTURE)) {
            //
            // If the payment is only authorized, we capture it
            // If the merchant has enabled auto capture
            //
            try
            {
                $payment->capture(array('amount' => $amount));

                $success = true;
            } catch (Exception $e) {
                //
                // Capture will fail if the payment is already captured
                //
                $log = array(
                    'message'    => $e->getMessage(),
                    'payment_id' => $razorpayPaymentId,
                    'event'      => $data['event'],
                );

                rzpLogError(json_encode($log));

                //
                // We re-fetch the payment entity and check if the payment is captured now
                //
                $payment = $this->getPaymentEntity($razorpayPaymentId, $data);

                if ($payment === false)
                {
                    return;
                }

                if ($payment['status'] === 'captured') {
                    $success = true;
                }
            }
        }

        $finalised = $this->razorpay->updateOrder($order, $success, $errorMessage, $razorpayPaymentId, null, true);

        if ($finalised === false)
        {
            // Another run holds this order. Throwing keeps the queue row open, so the cron
            // retries on its next run instead of marking an order processed that it did not finalise.
            throw new Exception("Woocommerce orderId: $orderId is under process by another run");
        }

        rzpLogInfo("Woocommerce orderId: $orderId webhook process finished the updateOrder function");
    }

    /**
     * Handling the payment pending webhook to handle COD orders
     *
     * @param array $data Webook Data
     */
    protected function paymentPending(array $data)
    {
        // We don't process subscription/invoice payments here
        if (isset($data['payload']['payment']['entity']['invoice_id']) === true) {
            return;
        }

        if (isset($data['payload']['payment']['entity']['method']) != 'cod') {
            return;
        }

        //
        // Order entity should be sent as part of the webhook payload
        //
        $orderId = $data['payload']['payment']['entity']['notes']['woocommerce_order_id'];

        rzpLogInfo("Woocommerce orderId: $orderId webhook process intitiated for COD method payment pending event");

        if (!empty($orderId)) {
            $order = $this->checkIsObject($orderId);

            if ($order === false)
            {
                return;
            }
        }

        $orderStatus = $order->get_status();
        rzpLogInfo("Woocommerce orderId: $orderId order status: $orderStatus");

        // If it is already marked as paid, ignore the event
        if ($orderStatus != 'draft' && $order->needs_payment() === false) {
            rzpLogInfo("Woocommerce orderId: $orderId webhook process exited with need payment status :" . $order->needs_payment());

            return;
        }

        if ($orderStatus == 'checkout-draft' || $orderStatus == 'draft') {
            updateOrderStatus($orderId, 'wc-pending');
        }

        $razorpayPaymentId = $data['payload']['payment']['entity']['id'];

        $payment = $this->getPaymentEntity($razorpayPaymentId, $data);

        if ($payment === false)
        {
            return;
        }

        if ($this->isPaymentForOrder($payment, $order) === false)
        {
            rzpLogError("Woocommerce orderId: $orderId payment pending webhook ignored, payment $razorpayPaymentId is not for this order");

            return;
        }

        $success      = false;
        $errorMessage = 'The payment has failed.';

        if ($payment['status'] === 'pending' && $data['payload']['payment']['entity']['method'] == 'cod' && !empty($razorpayPaymentId)) {
            $success = true;

            if ($this->razorpay->updateOrder($order, $success, $errorMessage, $razorpayPaymentId, null, true) === false)
            {
                $this->askForRedelivery($orderId);
            }
            else
            {
                rzpLogInfo("Woocommerce orderId: $orderId webhook process finished the update order function for COD");
            }
        }

        // Graceful exit since payment is now processed.
        exit;
    }

    /**
     * Handling the virtual account credited webhook
     *
     * @param array $data Webook Data
     */
    protected function virtualAccountCredited(array $data)
    {
        // We don't process subscription/invoice payments here
        if (isset($data['payload']['payment']['entity']['invoice_id']) === true) {
            return;
        }

        //
        // Order entity should be sent as part of the webhook payload
        //
        $orderId = $data['payload']['payment']['entity']['notes']['woocommerce_order_id'];

        if (!empty($orderId)) {
            $order = $this->checkIsObject($orderId);

            if ($order === false)
            {
                return;
            }
        }
        // If it is already marked as paid, ignore the event
        if ($order->needs_payment() === false) {
            return;
        }

        $razorpayPaymentId = $data['payload']['payment']['entity']['id'];
        $virtualAccountId  = $data['payload']['virtual_account']['entity']['id'];
        $amountPaid        = (int) $data['payload']['virtual_account']['entity']['amount_paid'];

        $payment = $this->getPaymentEntity($razorpayPaymentId, $data);

        if ($payment === false)
        {
            return;
        }

        // This handler also finds the order through the buyer-settable notes. A virtual account
        // payment does not always carry an order_id, so a payment without one is still accepted
        // (the amount paid must equal the order total below); one that names a different Razorpay
        // order is not this order's payment and is ignored.
        if (empty($payment['order_id']) === false and
            $this->isPaymentForOrder($payment, $order) === false)
        {
            rzpLogError("Woocommerce orderId: $orderId virtual account credited webhook ignored, payment $razorpayPaymentId is not for this order");

            return;
        }

        $amount = $this->getOrderAmountAsInteger($order);

        $success      = false;
        $errorMessage = 'The payment has failed.';

        if ($payment['status'] === 'captured' and $amountPaid === $amount) {
            $success = true;
        } else if (($payment['status'] === 'authorized') and $amountPaid === $amount and
            ($this->razorpay->getSetting('payment_action') === WC_Razorpay::CAPTURE)) {
            //
            // If the payment is only authorized, we capture it
            // If the merchant has enabled auto capture
            //
            try
            {
                $payment->capture(array('amount' => $amount));

                $success = true;
            } catch (Exception $e) {
                //
                // Capture will fail if the payment is already captured
                //
                $log = array(
                    'message'    => $e->getMessage(),
                    'payment_id' => $razorpayPaymentId,
                    'event'      => $data['event'],
                );

                error_log(json_encode($log));

                //
                // We re-fetch the payment entity and check if the payment is captured now
                //
                $payment = $this->getPaymentEntity($razorpayPaymentId, $data);

                if ($payment === false)
                {
                    return;
                }

                if ($payment['status'] === 'captured') {
                    $success = true;
                }
            }
        }

        if ($this->razorpay->updateOrder($order, $success, $errorMessage, $razorpayPaymentId, $virtualAccountId, true) === false)
        {
            $this->askForRedelivery($orderId);
        }

        // Graceful exit since payment is now processed.
        exit;
    }

    /**
     * The order id in the payment notes can be changed by the buyer's browser at checkout, so a handler that
     * finds the order through the notes checks here that the payment really is for that order: it was made on
     * the Razorpay order stored on the WooCommerce order, or the order was completed with this payment.
     *
     * @param array|ArrayAccess $payment Payment entity fetched from Razorpay
     * @param WC_Order          $order
     * @return bool
     */
    protected function isPaymentForOrder($payment, $order)
    {
        $paymentId      = isset($payment['id']) ? $payment['id'] : '';
        $paymentOrderId = isset($payment['order_id']) ? $payment['order_id'] : '';

        if (empty($paymentId) === false and $order->get_transaction_id() === $paymentId)
        {
            return true;
        }

        // Same keys as WC_Razorpay::getOrderSessionKey()
        $sessionKey = ($order->get_meta('is_magic_checkout_order') === 'yes')
            ? WC_Razorpay::RAZORPAY_ORDER_ID_1CC . $order->get_id()
            : WC_Razorpay::RAZORPAY_ORDER_ID . $order->get_id();

        $storedRazorpayOrderId = $order->get_meta($sessionKey);

        return (empty($storedRazorpayOrderId) === false and $storedRazorpayOrderId === $paymentOrderId);
    }

    /**
     * True when the payment covers the order total, so an order is never completed for less than
     * it is worth.
     *
     * Magic Checkout orders are exempt: their WooCommerce total is written from the Razorpay order
     * (shipping, COD fee, promotions) by update1ccOrderWC() while the order is being finalised, so
     * at this point the stored total is not yet the amount the shopper agreed to pay and comparing
     * the two would reject genuine payments. Those orders are bound to their own Razorpay order by
     * isPaymentForOrder() instead.
     *
     * A payment that does not report an amount is accepted, so a missing field cannot strand an order.
     *
     * @param array|ArrayAccess $payment
     * @param WC_Order          $order
     * @param int               $orderAmount Order total in the smallest currency unit
     * @return bool
     */
    protected function isPaidAmountSufficient($payment, $order, $orderAmount)
    {
        if ($order->get_meta('is_magic_checkout_order') === 'yes')
        {
            return true;
        }

        if (isset($payment['amount']) === false or is_numeric($payment['amount']) === false)
        {
            return true;
        }

        return ((int) $payment['amount'] >= (int) $orderAmount);
    }

    /**
     * True when a refund for this Razorpay refund id is already recorded on the order, so a
     * redelivered refund.created does not add a second entry for one Razorpay refund.
     *
     * @param WC_Order $order
     * @param string   $razorpayRefundId
     * @return bool
     */
    protected function isRefundAlreadyRecorded($order, $razorpayRefundId)
    {
        if (empty($razorpayRefundId) === true)
        {
            return false;
        }

        foreach ($order->get_refunds() as $refund)
        {
            if ($refund->get_meta(self::RZP_REFUND_ID_META) === $razorpayRefundId)
            {
                return true;
            }
        }

        return false;
    }

    /**
     * Another run holds the order, and this event is not queued for the cron. A non-2xx answer makes Razorpay
     * deliver the webhook again, so the order is still completed if the run that holds it died. Only sets the
     * response status: the caller ends the request.
     */
    protected function askForRedelivery($orderId)
    {
        rzpLogInfo("Woocommerce orderId: $orderId is under process by another run, asking Razorpay to redeliver the webhook");

        status_header(503);
        header('Retry-After: 60');
    }

    protected function getPaymentEntity($razorpayPaymentId, $data)
    {
        try
        {
            $payment = $this->api->payment->fetch($razorpayPaymentId);
        } catch (Exception $e) {
            $log = array(
                'message'    => $e->getMessage(),
                'payment_id' => $razorpayPaymentId,
                'event'      => $data['event'],
            );

            rzpLogError(json_encode($log));

            return false;
        }

        return $payment;
    }

    /**
     * Returns boolean false incase not proper webhook data
     */
    protected function shouldConsumeWebhook($data)
    {
        if ((isset($data['event']) === true) and
            (in_array($data['event'], $this->eventsArray) === true) and
            (isset($data['payload']['payment']['entity']['notes']['woocommerce_order_id']) === true or isset($data['payload']['subscription']['entity']['notes']['woocommerce_order_id']) === true)) {
            return true;
        }

        return false;
    }

    /**
     * Returns the order amount, rounded as integer
     * @param WC_Order $order WooCommerce Order instance
     * @return int Order Amount
     */
    public function getOrderAmountAsInteger($order)
    {
        if (version_compare(WOOCOMMERCE_VERSION, '3.0.0', '>=')) {
            return (int) round($order->get_total() * 100);
        }

        return (int) round($order->order_total * 100);
    }

    /**
     * Process Order Refund through Webhook
     * @param array $data
     * @return void|WP_Error
     * @throws Exception
     */
    public function refundedCreated(array $data)
    {
        // We don't process subscription/invoice payments here
        if (isset($data['payload']['payment']['entity']['invoice_id']) === true) {
            return;
        }

        //Avoid to recreate refund, If already refund saved and initiated from woocommerce website.
        if (isset($data['payload']['refund']['entity']['notes']['refund_from_website']) === true) {
            return;
        }

        $razorpayPaymentId = $data['payload']['refund']['entity']['payment_id'];

        $refundId = $data['payload']['refund']['entity']['id'];

        $payment = $this->getPaymentEntity($razorpayPaymentId, $data);

        if ($payment === false)
        {
            return;
        }

        //
        // Order entity should be sent as part of the webhook payload
        //
        $orderId = $payment['notes']['woocommerce_order_id'];

        if (!empty($orderId)) {
            $order = $this->checkIsObject($orderId);

            if ($order === false)
            {
                return;
            }
        }

        // If it is already marked as unpaid, ignore the event
        if ($order->needs_payment() === true) {
            return;
        }

        if ($this->isPaymentForOrder($payment, $order) === false)
        {
            rzpLogError("Woocommerce orderId: $orderId refund webhook ignored, payment $razorpayPaymentId is not for this order");

            return;
        }

        // If it's something else such as a WC_Order_Refund, we don't want that.
        if (!is_a($order, 'WC_Order')) {
            $log = array(
                'Error' => 'Provided ID is not a WC Order',
            );

            error_log(json_encode($log));
        }

        if ('refunded' == $order->get_status()) {
            $log = array(
                'Error' => 'Order has been already refunded for Order Id -' . $orderId,
            );

            error_log(json_encode($log));
        }

        // Razorpay redelivers a webhook until it is acknowledged, so the same refund.created can
        // arrive more than once. Without this the order collects a second refund entry for one
        // Razorpay refund, and its refunded total no longer matches what was actually refunded.
        if ($this->isRefundAlreadyRecorded($order, $refundId))
        {
            rzpLogInfo("Woocommerce orderId: $orderId refund $refundId is already recorded, ignoring the event");

            exit();
        }

        $refundAmount = round(($data['payload']['refund']['entity']['amount'] / 100), 2);

        $refundReason = $data['payload']['refund']['entity']['notes']['comment'];

        try
        {
            $refund = wc_create_refund(array(
                'amount'         => $refundAmount,
                'reason'         => $refundReason,
                'order_id'       => $orderId,
                'line_items'     => array(),
                'refund_payment' => false,
            ));

            // Marks which Razorpay refund this entry came from, so a redelivery is recognised above
            if (is_a($refund, 'WC_Order_Refund'))
            {
                $refund->update_meta_data(self::RZP_REFUND_ID_META, $refundId);
                $refund->save();
            }

            $order->add_order_note(__('Refund Id: ' . $refundId, 'woocommerce'));

        } catch (Exception $e) {
            //
            // Capture will fail if the payment is already captured
            //
            $log = array(
                'message'    => $e->getMessage(),
                'payment_id' => $razorpayPaymentId,
                'event'      => $data['event'],
            );

            error_log(json_encode($log));

        }

        // Graceful exit since payment is now refunded.
        exit();
    }

    public function checkIsObject($orderId)
    {
        $order = wc_get_order($orderId);
        if (is_object($order)) {
            return wc_get_order($orderId);
        } else {
            rzpLogInfo("Woocommerce order Object does not exist");
            return false;
        }
    }
}
