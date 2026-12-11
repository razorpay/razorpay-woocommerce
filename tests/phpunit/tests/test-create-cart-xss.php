<?php

require_once PLUGIN_DIR . '/includes/api/cart.php';

/**
 * CVE-2026-130016: fieldObj / variations from the public create-cart route
 * must be sanitized before they become cart variation data (order line-item meta).
 */
class Test_Create_Cart_Xss extends WP_UnitTestCase
{
    private function createCart(array $extra)
    {
        $product = new WC_Product_Simple();
        $product->set_name('Test Saree');
        $product->set_regular_price('1000');
        $product->save();

        $request = new WP_REST_Request('POST', '/1cc/v1/cart/create-cart');
        $request->set_body_params(array_merge([
            'pdpCheckout' => 1,
            'productId'   => $product->get_id(),
            'quantity'    => 1,
        ], $extra));

        createCartData($request);

        return array_values(WC()->cart->get_cart())[0]['variation'] ?? [];
    }

    public function testFieldObjIsSanitized()
    {
        $payload = '<div><a href="&lt;img src=x onerror=&quot;alert(1)&quot;&gt;">x</a></div>';

        $variation = $this->createCart(['fieldObj' => [
            'Gift Message'                 => 'hello',
            'rzp_h1'                       => $payload,
            '<img src=x onerror=alert(1)>' => 'dropped-key',
            'nested'                       => ['a' => 'b'],
        ]]);

        $this->assertSame('hello', $variation['Gift Message']);
        $this->assertSame('x', $variation['rzp_h1']);
        $this->assertArrayNotHasKey('nested', $variation);
        $this->assertNotContains('dropped-key', $variation);
        $this->assertSame(['Gift Message', 'rzp_h1'], array_keys($variation));
        foreach ($variation as $key => $value) {
            $this->assertStringNotContainsString('<', $key);
            $this->assertStringNotContainsString('<', (string) $value);
        }
    }

    public function testVariationsAreSanitized()
    {
        $variation = $this->createCart([
            'variations' => json_encode(['attribute_pa_color' => '<script>alert(1)</script>red']),
        ]);

        foreach ($variation as $value) {
            $this->assertStringNotContainsString('<', (string) $value);
        }
    }
}
