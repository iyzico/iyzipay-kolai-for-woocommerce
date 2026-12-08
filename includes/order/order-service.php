<?php
/**
 * Order Service - Business logic for orders
 *
 * @package    Kolai
 * @subpackage Kolai/includes/order
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Order Service class
 */
class Kolai_Order_Service {

    /**
     * Payment method set on every order created through Kolai.
     */
    const PAYMENT_METHOD = 'kolai-app';

    /**
     * Named lock prefix for serializing PATCH /orders/{id} per order.
     */
    const UPDATE_LOCK_PREFIX = 'kolai_order_update_';

    /**
     * Seconds a PATCH waits for a concurrent update of the same order.
     */
    const UPDATE_LOCK_WAIT = 10;

    /**
     * Check if WooCommerce is active
     *
     * @return bool
     */
    private function is_woocommerce_active() {
        return class_exists('WooCommerce');
    }

    /**
     * Create order from external request.
     *
     * @param array $payload
     * @return array
     */
    public function create_order($payload) {
        if (!$this->is_woocommerce_active()) {
            throw new Kolai_WooCommerce_Inactive_Exception();
        }

        if (!is_array($payload)) {
            Kolai_Logger::warning('order', 'Order payload is not an array');
            throw new Kolai_Invalid_Order_Request_Exception('Invalid request body');
        }

        $buyer = isset($payload['buyer']) ? $payload['buyer'] : null;
        $billing = isset($payload['billingAddress']) ? $payload['billingAddress'] : null;
        $shipping = isset($payload['shippingAddress']) ? $payload['shippingAddress'] : null;
        $products = isset($payload['products']) ? $payload['products'] : null;
        $shipment_option_id = isset($payload['shipmentOptionId']) ? $payload['shipmentOptionId'] : null;
        $discount_amount = isset($payload['discountAmount']) ? $payload['discountAmount'] : null;

        Kolai_Logger::debug('order', 'create_order parsing payload', array(
            'product_count'        => is_array($products) ? count($products) : 0,
            'has_billing'          => is_array($billing),
            'has_shipping'         => is_array($shipping),
            'shipment_option_id'   => $shipment_option_id,
            'has_discount'         => $discount_amount !== null,
        ));

        $this->validate_buyer($buyer);
        $this->validate_billing_invoice($billing);
        Kolai_Address::validate_address($billing);
        Kolai_Address::validate_address($shipping);
        $items = $this->validate_products($products);

        Kolai_Logger::debug('order', 'create_order validation passed', array(
            'item_count' => count($items),
        ));

        if (empty($shipment_option_id)) {
            throw new Kolai_Invalid_Shipment_Option_Exception('shipmentOptionId is required');
        }

        $order = wc_create_order();
        if (is_wp_error($order)) {
            Kolai_Logger::error('order', 'wc_create_order failed', array(
                'error' => $order->get_error_message(),
            ));
            throw new Kolai_Internal_Error_Exception('Order creation failed');
        }

        Kolai_Logger::info('order', 'Order shell created', array('order_id' => $order->get_id()));

        // Everything below mutates the freshly-created order shell. If any step
        // fails (invalid shipment option, discount over total, …) delete the
        // shell so a failed request never leaves an orphan order behind.
        try {
            $customer_id = $this->resolve_customer_id($buyer['email']);
            if ($customer_id) {
                $order->set_customer_id($customer_id);
            }

            $order->set_address(Kolai_Address::build_order_address($billing, $buyer, true), 'billing');
            $order->set_address(Kolai_Address::build_order_address($shipping, $buyer, false), 'shipping');

            // Address mapping diagnostic: caller sends cityId (-> state) and
            // districtId (-> city). Recurring "city empty" / "wrong state"
            // complaints trace to the caller omitting districtId or sending a
            // cityId whose plate code doesn't match the address. Log the mapped
            // il/ilce (no street/name/phone PII) so we can see what arrived.
            Kolai_Logger::info('order', 'Address mapped', array(
                'order_id'            => $order->get_id(),
                'billing_cityId'      => isset($billing['cityId']) ? sanitize_text_field($billing['cityId']) : null,
                'billing_state'       => $order->get_billing_state(),
                'billing_district'    => $billing['town'] ?? $billing['district'] ?? $billing['districtId'] ?? null,
                'billing_city'        => $order->get_billing_city(),
                'shipping_cityId'     => isset($shipping['cityId']) ? sanitize_text_field($shipping['cityId']) : null,
                'shipping_state'      => $order->get_shipping_state(),
                'shipping_district'   => $shipping['town'] ?? $shipping['district'] ?? $shipping['districtId'] ?? null,
                'shipping_city'       => $order->get_shipping_city(),
            ));

            $this->apply_billing_invoice_meta($order, $billing);

            foreach ($items as $item) {
                $this->add_order_line($order, $item);
            }

            // Pass the real quantities (and variation ids) so the shipping rate is
            // calculated against the actual package, not one unit per product.
            $shipping_service = new Kolai_Shipping_Service();
            $rate = $shipping_service->get_rate_by_id($this->extract_shipping_lines($items), $shipping, $shipment_option_id);

            $shipping_item = new WC_Order_Item_Shipping();
            $shipping_item->set_shipping_rate($rate);
            $order->add_item($shipping_item);

            $order->set_currency(get_woocommerce_currency());
            $order->set_payment_method(self::PAYMENT_METHOD);
            $order->set_payment_method_title('Kolai App');

            $order->calculate_totals();

            if (!is_null($discount_amount)) {
                $this->apply_discount($order, $discount_amount);
            }

            $order->set_status('pending');
            $order->save();
        } catch (Throwable $e) {
            $this->delete_order_shell($order);
            throw $e;
        }

        Kolai_Logger::info('order', 'Order saved', array(
            'order_id' => $order->get_id(),
            'total'    => (float) $order->get_total(),
            'status'   => $order->get_status(),
        ));

        $hold_minutes = (int) get_option('woocommerce_hold_stock_minutes', 60);
        if ($hold_minutes < 1) {
            $hold_minutes = 60;
        }
        $order_expire_at = gmdate('c', time() + ($hold_minutes * 60));

        return array(
            'orderId' => $order->get_id(),
            'orderNumber' => $order->get_order_number(),
            'status' => $order->get_status(),
            'total' => (float) $order->get_total(),
            'currency' => $order->get_currency(),
            'paymentMethod' => $order->get_payment_method(),
            'orderExpireAt' => $order_expire_at,
        );
    }

    /**
     * Add a product line to the order.
     *
     * Plain add_product() only writes the container line for a WooCommerce
     * Product Bundles product, so its bundled items (e.g. free gift items the
     * storefront cart adds automatically) never reach the order. Route bundles
     * through Product Bundles' own API so the children are added with their
     * default configuration and bundle pricing, exactly like the cart does.
     *
     * Composite Products products are routed through Composite Products' own
     * order API for the same reason: add_product() would write only the
     * container at its base price (0 TL when every component is priced
     * individually) and no component lines, so the components' stock would
     * never be reduced. See add_composite_line().
     *
     * @param WC_Order $order
     * @param array    $item Validated item from validate_products().
     * @return void
     */
    private function add_order_line($order, $item) {
        $product  = $item['product'];
        $quantity = $item['quantity'];

        if (!empty($item['composite_lines'])) {
            $this->add_composite_line($order, $product, $quantity, $item['composite_lines']);
            return;
        }

        if (!$product->is_type('bundle')) {
            $order->add_product($product, $quantity);
            return;
        }

        $bundle_order = $this->get_bundle_order_handler();
        if (!$bundle_order) {
            // A bundle product without a usable Product Bundles API would lose its
            // bundled items silently; make that visible in the logs.
            Kolai_Logger::warning('order', 'Product Bundles order API not available; adding bundle container only', array(
                'order_id'   => $order->get_id(),
                'product_id' => $product->get_id(),
            ));
            $order->add_product($product, $quantity);
            return;
        }

        $result = $bundle_order->add_bundle_to_order($product, $order, $quantity, array('silent' => true));

        if (is_wp_error($result) || !$result) {
            $message = is_wp_error($result) ? $result->get_error_message() : 'unknown error';
            Kolai_Logger::error('order', 'Failed to add bundle to order', array(
                'order_id'   => $order->get_id(),
                'product_id' => $product->get_id(),
                'quantity'   => $quantity,
                'error'      => $message,
            ));
            throw new Kolai_Invalid_Product_List_Exception('Bundle product could not be added: ' . wp_strip_all_tags($message));
        }

        Kolai_Logger::info('order', 'Bundle added to order with bundled items', array(
            'order_id'           => $order->get_id(),
            'product_id'         => $product->get_id(),
            'quantity'           => $quantity,
            'container_item_id'  => (int) $result,
        ));
    }

    /**
     * Add a Composite Products product with its component lines.
     *
     * The configuration is the one validate_products() resolved: the default
     * components, or the caller's `configuration` overrides. The product feed
     * prices the default configuration the same way, so a request without
     * `configuration` produces the total the feed advertised.
     *
     * Unlike bundles there is no container-only fallback: that line would carry
     * the base price (often 0) and leave the components out, which is exactly
     * the wrong order this method exists to prevent. The request fails instead.
     *
     * @param WC_Order   $order
     * @param WC_Product $product  Composite product.
     * @param int        $quantity
     * @param array      $lines    From Kolai_Composite::resolve_configuration().
     * @return void
     */
    private function add_composite_line($order, $product, $quantity, $lines) {
        $handler = $this->get_composite_order_handler();
        if (!$handler) {
            Kolai_Logger::error('order', 'Composite Products order API not available; composite rejected', array(
                'order_id'   => $order->get_id(),
                'product_id' => $product->get_id(),
            ));
            throw new Kolai_Invalid_Product_List_Exception('Composite product could not be added: Composite Products order API not available');
        }

        $configuration = Kolai_Composite::to_cp_configuration($lines);
        $items_before  = array_keys($order->get_items('line_item'));

        // Price the configuration before Composite Products touches it: after
        // add_composite_to_order() the component option prices read back as the
        // plain product prices (seen on a live site), not the composite prices
        // the product endpoint advertises and the storefront cart charges.
        $units    = Kolai_Composite::unit_prices_excl($product, $lines);
        $expected = round(Kolai_Composite::price_fields($product, $lines)['price_excl'] * $quantity, 2);
        $result = $handler->add_composite_to_order($product, $order, $quantity, array(
            'configuration' => $configuration,
            'silent'        => true,
        ));

        if (is_wp_error($result) || !$result) {
            $message = is_wp_error($result) ? $result->get_error_message() : 'unknown error';
            Kolai_Logger::error('order', 'Failed to add composite to order', array(
                'order_id'      => $order->get_id(),
                'product_id'    => $product->get_id(),
                'quantity'      => $quantity,
                'configuration' => $configuration,
                'error'         => $message,
            ));
            throw new Kolai_Invalid_Product_List_Exception('Composite product could not be added: ' . wp_strip_all_tags($message));
        }

        // Composite Products prices the added lines from each product's price as
        // read in this REST request, which can differ from what the storefront
        // cart charges for the same composite (seen on a live site: four options
        // 12,954.05 TL above the cart). Reprice every added line to the price the
        // product endpoint advertised, which is the storefront's. calculate_totals()
        // in create_order() then recomputes the line taxes from these totals.
        foreach ($order->get_items('line_item') as $item_id => $item) {
            if (in_array($item_id, $items_before, true)) {
                continue;
            }
            $item_product_id = (int) $item->get_product_id();
            if ($item_product_id === (int) $product->get_id()) {
                $unit = $units['container'];
            } elseif (array_key_exists($item_product_id, $units['options'])) {
                $unit = $units['options'][$item_product_id];
            } else {
                continue; // Unknown line: left as is, the check below catches it.
            }
            $line_total = round($unit * $item->get_quantity(), wc_get_price_decimals());
            $item->set_subtotal($line_total);
            $item->set_total($line_total);
            $item->save();
        }

        // Safety net: the lines must now cost what the product endpoint
        // advertised for this configuration. If they do not, fail the request so
        // the order shell is deleted, rather than charging a different total.
        $added    = 0.0;
        $details  = array();
        foreach ($order->get_items('line_item') as $item_id => $item) {
            if (in_array($item_id, $items_before, true)) {
                continue;
            }
            $added    += (float) $item->get_total();
            $details[] = array(
                'product_id' => $item->get_product_id(),
                'name'       => $item->get_name(),
                'quantity'   => $item->get_quantity(),
                'total'      => (float) $item->get_total(),
            );
        }
        $added     = round($added, 2);
        $tolerance = 0.01 * max(1, count($details));
        if (abs($added - $expected) > $tolerance) {
            Kolai_Logger::error('order', 'Composite order lines do not match the product price; composite rejected', array(
                'order_id'       => $order->get_id(),
                'product_id'     => $product->get_id(),
                'quantity'       => $quantity,
                'expected_excl'  => $expected,
                'added_excl'     => $added,
                'configuration'  => $configuration,
                'lines'          => $details,
            ));
            throw new Kolai_Internal_Error_Exception('Composite order total does not match the product price');
        }

        Kolai_Logger::info('order', 'Composite added to order with component lines', array(
            'order_id'          => $order->get_id(),
            'product_id'        => $product->get_id(),
            'quantity'          => $quantity,
            'configuration'     => $configuration,
            'container_item_id' => (int) $result,
            'unit_prices_excl'  => $units,
            'expected_excl'     => $expected,
            'added_excl'        => $added,
        ));
    }

    /**
     * Resolve Composite Products' order handler (WC_CP_Order).
     *
     * Same lookup as get_bundle_order_handler(): WC_CP()->order may sit behind
     * a magic getter, so read it directly and fall back to the singleton.
     *
     * @return object|null Handler with add_composite_to_order(), or null.
     */
    private function get_composite_order_handler() {
        $handler = null;

        if (function_exists('WC_CP')) {
            $cp = WC_CP();
            if (is_object($cp) && (property_exists($cp, 'order') || method_exists($cp, '__get'))) {
                $handler = $cp->order;
            }
        }

        if (!is_object($handler) && class_exists('WC_CP_Order') && is_callable(array('WC_CP_Order', 'instance'))) {
            $handler = WC_CP_Order::instance();
        }

        return (is_object($handler) && is_callable(array($handler, 'add_composite_to_order'))) ? $handler : null;
    }

    /**
     * Resolve Product Bundles' order handler (WC_PB_Order).
     *
     * WC_PB()->order may be exposed through a magic getter, where isset()
     * reports false even though the handler exists, so read it directly and
     * fall back to the class singleton.
     *
     * @return object|null Handler with add_bundle_to_order(), or null.
     */
    private function get_bundle_order_handler() {
        $handler = null;

        if (function_exists('WC_PB')) {
            $pb = WC_PB();
            if (is_object($pb) && (property_exists($pb, 'order') || method_exists($pb, '__get'))) {
                $handler = $pb->order;
            }
        }

        if (!is_object($handler) && class_exists('WC_PB_Order') && is_callable(array('WC_PB_Order', 'instance'))) {
            $handler = WC_PB_Order::instance();
        }

        return (is_object($handler) && is_callable(array($handler, 'add_bundle_to_order'))) ? $handler : null;
    }

    /**
     * Force-delete a partially-built order shell after a creation failure.
     *
     * @param WC_Order $order
     * @return void
     */
    private function delete_order_shell($order) {
        try {
            $order->delete(true);
            Kolai_Logger::info('order', 'Deleted orphan order shell after creation failure', array(
                'order_id' => $order->get_id(),
            ));
        } catch (Throwable $inner) {
            Kolai_Logger::error('order', 'Failed to delete orphan order shell', array(
                'order_id' => $order->get_id(),
                'error'    => $inner->getMessage(),
            ));
        }
    }

    /**
     * Get order status types as key-value (status slug => label).
     *
     * @return array<string, string>
     */
    public function get_order_types() {
        if (!$this->is_woocommerce_active()) {
            return array();
        }
        $statuses = wc_get_order_statuses();
        $result = array();
        foreach ($statuses as $key => $label) {
            $slug = strpos($key, 'wc-') === 0 ? substr($key, 3) : $key;
            $result[ $slug ] = $label;
        }
        return $result;
    }

    /**
     * Get order by ID.
     *
     * @param int $order_id
     * @return array
     */
    public function get_order_by_id($order_id) {
        if (!$this->is_woocommerce_active()) {
            throw new Kolai_WooCommerce_Inactive_Exception();
        }
        $order = wc_get_order($order_id);
        if (!$order || !$order->get_id()) {
            throw new Kolai_Not_Found_Exception('Order not found');
        }
        return $this->format_order_response($order);
    }

    /**
     * Update order status.
     *
     * @param int   $order_id
     * @param array $payload Must contain orderStatus (valid WooCommerce status slug).
     * @return array
     */
    public function update_order_status($order_id, $payload) {
        if (!$this->is_woocommerce_active()) {
            throw new Kolai_WooCommerce_Inactive_Exception();
        }
        $this->get_kolai_order($order_id);

        $new_status = isset($payload['orderStatus']) ? trim((string) $payload['orderStatus']) : '';
        if ($new_status === '') {
            throw new Kolai_Invalid_Order_Request_Exception('orderStatus is required');
        }
        $valid_slugs = array_keys($this->get_order_types());
        if (!in_array($new_status, $valid_slugs, true)) {
            throw new Kolai_Invalid_Order_Request_Exception('Invalid orderStatus: ' . $new_status);
        }

        // Serialize updates per order: two concurrent PATCHes would otherwise both
        // see the order as unpaid, so payment_complete() (stock reduction and the
        // woocommerce_payment_complete action) could run twice.
        $lock_name = self::UPDATE_LOCK_PREFIX . (int) $order_id;
        $lock = Kolai_Lock::acquire($lock_name, self::UPDATE_LOCK_WAIT);
        if ($lock === false) {
            Kolai_Logger::warning('order', 'Order update lock timed out', array(
                'order_id' => (int) $order_id,
                'wait'     => self::UPDATE_LOCK_WAIT,
            ));
            throw new Kolai_Service_Unavailable_Exception('Order is being updated, please retry');
        }

        try {
            // Reload under the lock so a concurrent update that just finished is seen.
            $order = $this->get_kolai_order($order_id);
            return $this->apply_status_update($order, $new_status, $payload);
        } finally {
            Kolai_Lock::release($lock_name, $lock);
        }
    }

    /**
     * Load an order that was created through Kolai.
     *
     * Orders placed through any other checkout are reported as not found, so a
     * signed request can never mark a regular store order as paid by Kolai.
     *
     * @param int $order_id
     * @return WC_Order
     * @throws Kolai_Not_Found_Exception
     */
    private function get_kolai_order($order_id) {
        $order = wc_get_order($order_id);
        if (!$order || !$order->get_id()) {
            throw new Kolai_Not_Found_Exception('Order not found');
        }
        if ($order->get_payment_method() !== self::PAYMENT_METHOD) {
            Kolai_Logger::warning('order', 'Update rejected for an order not created by Kolai', array(
                'order_id'       => $order->get_id(),
                'payment_method' => $order->get_payment_method(),
            ));
            throw new Kolai_Not_Found_Exception('Order not found');
        }
        return $order;
    }

    /**
     * Apply the requested status and payment fields to a Kolai order.
     *
     * @param WC_Order $order
     * @param string   $new_status
     * @param array    $payload
     * @return array
     */
    private function apply_status_update($order, $new_status, $payload) {
        $payment_id    = (is_array($payload) && isset($payload['paymentId'])) ? trim((string) $payload['paymentId']) : '';
        $paid_statuses = function_exists('wc_get_is_paid_statuses')
            ? wc_get_is_paid_statuses()
            : array('processing', 'completed');

        // paymentId stays optional on a paid status, as in 1.8.10: when neither
        // the request nor the order carries one, payment_complete() still runs
        // (date paid, stock reduction), just without a transaction id.
        if ($payment_id === '') {
            $payment_id = trim((string) $order->get_meta(Kolai_Meta_Keys::get('payment_id')));
        }
        $is_paid_status = in_array($new_status, $paid_statuses, true);

        // Persist iyzico payment fields first so payment_complete() and any
        // downstream integrations observe them on the order.
        $this->apply_payment_meta($order, $payload);

        // Reconcile the total with the charged paidPrice (installment interest or
        // discount) before payment_complete() so emails/totals reflect it.
        $this->apply_installment_adjustment($order, $payload);

        if ($is_paid_status) {
            // A successful payment must go through WooCommerce's payment-completion
            // lifecycle, not a bare set_status(): payment_complete() records the
            // transaction id and date_paid, reduces stock exactly once, and fires
            // woocommerce_payment_complete for downstream integrations. It is a
            // no-op when the order is already paid, so calling it is idempotent.
            $order->payment_complete($payment_id);

            // payment_complete() picks the status via the
            // woocommerce_payment_complete_order_status filter (default
            // 'processing'); honor an explicitly requested paid status if different.
            if ($order->get_status() !== $new_status) {
                $order->set_status($new_status);
            }
            // Ensure queued meta and any status override persist even when
            // payment_complete() short-circuited on an already-paid order.
            $order->save();
        } else {
            $order->set_status($new_status);
            $order->save();
        }

        return $this->format_order_response($order);
    }

    /**
     * Persist payment fields (paymentId, itemTransactions) as order meta.
     *
     * @param WC_Order $order
     * @param array    $payload
     * @return void
     */
    private function apply_payment_meta($order, $payload) {
        if (!is_array($payload)) {
            return;
        }

        if (isset($payload['paymentId'])) {
            $payment_id = trim((string) $payload['paymentId']);
            if ($payment_id !== '') {
                $order->update_meta_data(Kolai_Meta_Keys::get('payment_id'), sanitize_text_field($payment_id));
            }
        }

        if (isset($payload['itemTransactions']) && is_array($payload['itemTransactions'])) {
            $transactions = array();
            foreach ($payload['itemTransactions'] as $transaction) {
                if (!is_array($transaction)) {
                    continue;
                }
                $transactions[] = array(
                    'itemId'                => isset($transaction['itemId']) ? sanitize_text_field(trim((string) $transaction['itemId'])) : '',
                    'paymentTransactionId'  => isset($transaction['paymentTransactionId']) ? sanitize_text_field(trim((string) $transaction['paymentTransactionId'])) : '',
                    'transactionStatus'     => isset($transaction['transactionStatus']) ? (int) $transaction['transactionStatus'] : null,
                    'price'                 => isset($transaction['price']) ? (float) $transaction['price'] : null,
                    'paidPrice'             => isset($transaction['paidPrice']) ? (float) $transaction['paidPrice'] : null,
                );
            }
            if (!empty($transactions)) {
                $order->update_meta_data(Kolai_Meta_Keys::get('item_transactions'), wp_json_encode($transactions));
            }
        }
    }

    /**
     * Format order for API response.
     *
     * @param WC_Order $order
     * @return array
     */
    private function format_order_response($order) {
        $hold_minutes = (int) get_option('woocommerce_hold_stock_minutes', 60);
        if ($hold_minutes < 1) {
            $hold_minutes = 60;
        }
        $date_created = $order->get_date_created();
        $order_expire_at = $date_created
            ? gmdate('c', $date_created->getTimestamp() + ($hold_minutes * 60))
            : null;
        return array(
            'orderId' => $order->get_id(),
            'orderNumber' => $order->get_order_number(),
            'status' => $order->get_status(),
            'total' => (float) $order->get_total(),
            'currency' => $order->get_currency(),
            'paymentMethod' => $order->get_payment_method(),
            'orderExpireAt' => $order_expire_at,
            'dateCreated' => $date_created ? $date_created->format('c') : null,
            'dateModified' => $order->get_date_modified() ? $order->get_date_modified()->format('c') : null,
        );
    }

    /**
     * Validate buyer info.
     *
     * @param array $buyer
     * @return void
     */
    private function validate_buyer($buyer) {
        if (!is_array($buyer) || empty($buyer['email'])) {
            throw new Kolai_Invalid_Order_Request_Exception('buyer.email is required');
        }
    }

    /**
     * Validate billing invoice fields.
     *
     * @param array $billing
     * @return void
     */
    private function validate_billing_invoice($billing) {
        if (!is_array($billing)) {
            return;
        }

        $invoice_type = isset($billing['invoiceType']) ? strtolower(trim((string) $billing['invoiceType'])) : '';
        if ($invoice_type === '') {
            return;
        }

        if (!in_array($invoice_type, array('personal', 'company'), true)) {
            throw new Kolai_Invalid_Order_Request_Exception('billingAddress.invoiceType must be personal or company');
        }

        $tax_id = isset($billing['taxId']) ? trim((string) $billing['taxId']) : '';
        if ($tax_id !== '') {
            if ($invoice_type === 'company' && !preg_match('/^\d{10}$/', $tax_id)) {
                throw new Kolai_Invalid_Order_Request_Exception('billingAddress.taxId must be 10 digits for company invoice');
            }
            if ($invoice_type === 'personal' && !preg_match('/^\d{11}$/', $tax_id)) {
                throw new Kolai_Invalid_Order_Request_Exception('billingAddress.taxId must be 11 digits for personal invoice');
            }
        }
    }

    /**
     * Persist billing invoice fields as order meta.
     *
     * @param WC_Order $order
     * @param array    $billing
     * @return void
     */
    private function apply_billing_invoice_meta($order, $billing) {
        if (!is_array($billing)) {
            return;
        }

        if (isset($billing['invoiceType'])) {
            $invoice_type = strtolower(trim((string) $billing['invoiceType']));
            if ($invoice_type !== '') {
                $order->update_meta_data(
                    Kolai_Meta_Keys::get('invoice_type'),
                    sanitize_text_field(Kolai_Meta_Keys::invoice_value($invoice_type))
                );
            }
        }

        if (isset($billing['taxId'])) {
            $tax_id = trim((string) $billing['taxId']);
            if ($tax_id !== '') {
                $invoice_type = isset($billing['invoiceType']) ? $billing['invoiceType'] : '';
                $order->update_meta_data(Kolai_Meta_Keys::tax_id_key($invoice_type), sanitize_text_field($tax_id));
            }
        }

        if (isset($billing['taxOffice'])) {
            $tax_office = trim((string) $billing['taxOffice']);
            if ($tax_office !== '') {
                $order->update_meta_data(Kolai_Meta_Keys::get('tax_office'), sanitize_text_field($tax_office));
            }
        }
    }

    /**
     * Validate product items and check stock.
     *
     * @param array $products
     * @return array
     */
    private function validate_products($products) {
        if (!is_array($products) || empty($products)) {
            throw new Kolai_Invalid_Product_List_Exception('Products list is required');
        }

        $items = array();
        foreach ($products as $item) {
            if (!is_array($item) || empty($item['productId'])) {
                throw new Kolai_Invalid_Product_List_Exception('productId is required');
            }

            $quantity = isset($item['quantity']) ? (int) $item['quantity'] : 0;
            if ($quantity < 1) {
                throw new Kolai_Invalid_Product_List_Exception('quantity must be at least 1');
            }

            $product = wc_get_product((int) $item['productId']);
            if (!$product) {
                throw new Kolai_Product_Not_Found_Exception();
            }

            $this->assert_stock($product, $quantity);

            // Composite: resolve the configuration now so an invalid selection or
            // an out-of-stock component fails before the order shell exists.
            $composite_lines = null;
            $selection = isset($item['configuration']) ? $item['configuration'] : null;
            if (Kolai_Composite::is_composite($product)) {
                $composite_lines = Kolai_Composite::resolve_configuration($product, is_array($selection) ? $selection : array());
                if (!Kolai_Composite::is_in_stock($product, $composite_lines, $quantity)) {
                    throw new Kolai_Insufficient_Stock_Exception('A component of the composite product is out of stock');
                }
            } elseif (!empty($selection)) {
                throw new Kolai_Invalid_Product_List_Exception('configuration is only supported for composite products');
            }

            $items[] = array(
                'product' => $product,
                'quantity' => $quantity,
                'composite_lines' => $composite_lines,
            );
        }

        return $items;
    }

    /**
     * Check stock rules.
     *
     * @param WC_Product $product
     * @param int        $quantity
     * @return void
     */
    private function assert_stock($product, $quantity) {
        if (!$product->is_in_stock() && !$product->backorders_allowed()) {
            throw new Kolai_Insufficient_Stock_Exception('Product is out of stock');
        }

        if ($product->managing_stock()) {
            $stock = (int) $product->get_stock_quantity();
            if ($stock < $quantity && !$product->backorders_allowed()) {
                throw new Kolai_Insufficient_Stock_Exception('Insufficient stock quantity');
            }
        }
    }

    /**
     * Resolve customer id by email.
     *
     * @param string $email
     * @return int
     */
    private function resolve_customer_id($email) {
        $user = get_user_by('email', $email);
        return $user ? (int) $user->ID : 0;
    }

    /**
     * Build quantity-aware shipping lines from validated order items so the
     * shipping rate is calculated against the real package (quantities and
     * variations), not one unit per product.
     *
     * @param array $items
     * @return array<int,array{productId:int,variationId:int,quantity:int}>
     */
    private function extract_shipping_lines($items) {
        $lines = array();
        foreach ($items as $item) {
            $product      = $item['product'];
            $product_id   = $product->get_id();
            $variation_id = 0;
            if ($product->is_type('variation')) {
                $variation_id = $product->get_id();
                $product_id   = $product->get_parent_id();
            }
            $lines[] = array(
                'productId'   => $product_id,
                'variationId' => $variation_id,
                'quantity'    => (int) $item['quantity'],
            );
        }
        return $lines;
    }

    /**
     * Apply discount to order (tax included).
     *
     * @param WC_Order $order
     * @param mixed    $discount_amount
     * @return void
     */
    private function apply_discount($order, $discount_amount) {
        if (!is_numeric($discount_amount)) {
            throw new Kolai_Discount_Exceeds_Total_Exception('discountAmount must be numeric');
        }

        $discount = (float) $discount_amount;
        if ($discount <= 0) {
            throw new Kolai_Invalid_Order_Request_Exception('discountAmount must be greater than 0');
        }

        $total_before = (float) $order->get_total();
        if ($discount > $total_before) {
            throw new Kolai_Discount_Exceeds_Total_Exception();
        }

        // discountAmount is a tax-inclusive (gross) reduction, applied as a
        // negative NON-taxable fee: the full gross comes off the order total
        // without splitting out KDV (matches the vade farki treatment).
        $order->add_item($this->build_gross_fee_item(-$discount, 'Discount'));
        $order->calculate_totals(false);

        // Invariant: the order total must drop by exactly the requested discount.
        // Per-rate rounding can introduce sub-cent drift; flag anything larger so
        // a real allocation bug is never silently shipped.
        $total_after = (float) $order->get_total();
        $drift = round(($total_before - $total_after) - $discount, 2);
        if (abs($drift) > 0.01) {
            Kolai_Logger::warning('order', 'Discount invariant drift detected', array(
                'order_id'     => $order->get_id(),
                'total_before' => round($total_before, 2),
                'total_after'  => round($total_after, 2),
                'discount'     => round($discount, 2),
                'drift'        => $drift,
            ));
            // Fail rather than ship an order whose total disagrees with the
            // discount the caller charged.
            throw new Kolai_Internal_Error_Exception('Discount total validation failed');
        }
    }

    /**
     * Build a non-taxable fee item for a signed gross amount.
     *
     * The full gross is added to the order total without splitting out KDV, so
     * get_total() moves by exactly $gross. Positive raises the total (vade
     * farki), negative lowers it (indirim). Caller must add_item() it and
     * calculate_totals(false).
     *
     * @param float  $gross Signed amount.
     * @param string $name  Fee line label.
     * @return WC_Order_Item_Fee
     */
    private function build_gross_fee_item($gross, $name) {
        $fee = new WC_Order_Item_Fee();
        $fee->set_name($name);
        $fee->set_amount(round($gross, 2));
        $fee->set_total(round($gross, 2));
        $fee->set_tax_status('none');
        $fee->set_taxes(array());

        return $fee;
    }

    /**
     * Reconcile the order total with the paid price after an installment payment.
     *
     * The PATCH payload carries the actually-charged `paidPrice` and the
     * `installment` count. The difference between paidPrice and the order's
     * current base total is the installment interest ("vade farki", positive) or,
     * when the buyer paid less, a discount ("indirim", negative). It is recorded
     * as a fee line so get_total() equals paidPrice, plus meta under the
     * configurable installment_count / installment_fee keys.
     *
     * Idempotent: any previously-added installment fee is stripped and the total
     * recomputed before measuring the difference, so repeated PATCHes with the
     * same paidPrice converge instead of stacking fees.
     *
     * @param WC_Order $order
     * @param array    $payload
     * @return void
     */
    private function apply_installment_adjustment($order, $payload) {
        if (!isset($payload['paidPrice']) || !is_numeric($payload['paidPrice'])) {
            return;
        }
        $paid_price = round((float) $payload['paidPrice'], 2);
        if ($paid_price <= 0) {
            return;
        }
        $installment = isset($payload['installment']) ? (int) $payload['installment'] : 1;

        // Strip any prior installment fee and recalc so get_total() reflects the
        // base price (products + shipping + discount) without our adjustment.
        $removed = false;
        foreach ($order->get_items('fee') as $item_id => $fee_item) {
            if ($fee_item->get_meta('_kolai_installment_fee') === 'yes') {
                $order->remove_item($item_id);
                $removed = true;
            }
        }
        if ($removed) {
            $order->calculate_totals(false);
        }

        if ($installment > 1) {
            $order->update_meta_data(Kolai_Meta_Keys::get('installment_count'), $installment);
        }

        $base_total = round((float) $order->get_total(), 2);
        $diff = round($paid_price - $base_total, 2);

        if ($diff === 0.0) {
            $order->delete_meta_data(Kolai_Meta_Keys::get('installment_fee'));
            return;
        }

        // A negative adjustment (indirim) must not drive the total below zero.
        if ($diff < 0 && abs($diff) > $base_total) {
            Kolai_Logger::warning('order', 'Installment adjustment exceeds order total; skipped', array(
                'order_id'   => $order->get_id(),
                'paid_price' => $paid_price,
                'base_total' => $base_total,
                'diff'       => $diff,
            ));
            return;
        }

        if ($diff > 0) {
            $name = ($installment > 1)
                /* translators: %d: installment count */
                ? sprintf(__('%d Taksit icin Vade Farki', 'kolai'), $installment)
                : __('Vade Farki', 'kolai');
        } else {
            $name = __('Indirim', 'kolai');
        }
        // Vade farki is a non-taxable fee: the full gross lands on the order total
        // (matching iyzico paidPrice); its KDV is not tracked in WC tax reports.
        $fee = $this->build_gross_fee_item($diff, $name);
        $fee->add_meta_data('_kolai_installment_fee', 'yes', true);
        $order->add_item($fee);
        $order->calculate_totals(false);

        $order->update_meta_data(Kolai_Meta_Keys::get('installment_fee'), $diff);
    }
}
