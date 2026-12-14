<?php

class Util
{
    // wrapper for wp has_action() - for easy coding
    static public function has_action($action, $obj, $function )
    {
        $registered = has_action( $action,
            array(
                $obj,
                $function
            ));
        if ($registered)
        {
            return true;
        }
        else
        {
            return false;
        }
    }

    /**
     * Calls a 1cc REST handler with a JSON body, debug mode on, and returns what it wrote to the WooCommerce
     * log and what it sent out over HTTP (the Razorpay data lake), without sending anything.
     */
    static public function logAndSentOf(callable $handler, array $body)
    {
        update_option('woocommerce_razorpay_settings', array('enable_1cc_debug_mode' => 'yes'));
        $logged      = array();
        $sent        = array();
        $captureLog  = function ($message) use (&$logged) {
            $logged[] = $message;
            return null;
        };
        $captureSent = function ($preempt, $args) use (&$sent) {
            $sent[] = isset($args['body']) ? $args['body'] : '';
            return array('headers' => array(), 'body' => '', 'response' => array('code' => 200, 'message' => 'OK'));
        };
        add_filter('woocommerce_logger_log_message', $captureLog);
        add_filter('pre_http_request', $captureSent, 10, 2);

        $request = new WP_REST_Request('POST', '/1cc/v1/test');
        $request->set_header('Content-Type', 'application/json');
        $request->set_body(json_encode($body));
        $handler($request);

        remove_filter('woocommerce_logger_log_message', $captureLog);
        remove_filter('pre_http_request', $captureSent, 10);

        return array('log' => implode("\n", $logged), 'sent' => implode("\n", $sent));
    }
}
