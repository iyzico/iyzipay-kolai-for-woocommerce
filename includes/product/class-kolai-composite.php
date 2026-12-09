<?php
/**
 * Composite - WooCommerce Composite Products support shared by the product
 * feed and order creation.
 *
 * A composite product's own price is only its base price; the components the
 * shopper picks are priced on top of it ("Priced Individually"). The storefront
 * shows base + selected options, so the feed must report the same total, and an
 * order must contain the same component lines (that is what reduces the
 * components' stock).
 *
 * Kolai sells the DEFAULT configuration unless the caller sends a
 * `configuration` map ({componentId: productId}) for a line. Both the feed price
 * and the order lines are built from resolve_configuration(), so the advertised
 * price and the order total always describe the same configuration.
 *
 * Every Composite Products call is guarded with method_exists(): when the API
 * this relies on is missing, the product is reported as not purchasable rather
 * than at a wrong (base-only) price.
 *
 * @package    Kolai
 * @subpackage Kolai/includes/product
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Composite helper class
 */
class Kolai_Composite {

    /**
     * Upper bound on options reported per component (a component can be built
     * from a whole category).
     */
    const MAX_OPTIONS_PER_COMPONENT = 100;

    /**
     * Whether the product is a Composite Products product whose components this
     * class can read.
     *
     * @param WC_Product $product
     * @return bool
     */
    public static function is_composite($product) {
        return is_object($product)
            && $product->is_type('composite')
            && method_exists($product, 'get_components');
    }

    /**
     * Resolve the configuration to sell.
     *
     * @param WC_Product $product   Composite product.
     * @param array      $selection Optional {componentId: productId} overrides.
     *                              A productId of 0 / null deselects an optional
     *                              component. Components not listed keep their
     *                              default option.
     * @return array<string,array{component:object,component_id:string,product:WC_Product|null,quantity:int,priced_individually:bool}>
     *         Keyed by component id. `product` is null for an optional component
     *         that is left empty.
     * @throws Kolai_Invalid_Product_List_Exception When the selection is invalid
     *         or a required component has no usable option.
     */
    public static function resolve_configuration($product, $selection = array()) {
        if (!self::is_composite($product)) {
            throw new Kolai_Invalid_Product_List_Exception('Composite product API not available');
        }
        if (!is_array($selection)) {
            throw new Kolai_Invalid_Product_List_Exception('configuration must be an object of componentId: productId');
        }

        $components = (array) $product->get_components();

        foreach (array_keys($selection) as $component_id) {
            if (!isset($components[(string) $component_id])) {
                throw new Kolai_Invalid_Product_List_Exception('Unknown componentId: ' . sanitize_text_field((string) $component_id));
            }
        }

        $lines = array();
        foreach ($components as $component_id => $component) {
            $component_id = (string) $component_id;
            $optional     = self::component_is_optional($component);
            $options      = self::component_option_ids($component);

            if (array_key_exists($component_id, $selection)) {
                $product_id = (int) $selection[$component_id];
                if ($product_id > 0 && !in_array($product_id, $options, true)) {
                    throw new Kolai_Invalid_Product_List_Exception('Product ' . $product_id . ' is not an option of component ' . $component_id);
                }
            } else {
                $product_id = self::component_default_option($component);
            }

            if ($product_id <= 0) {
                if (!$optional) {
                    throw new Kolai_Invalid_Product_List_Exception('Component ' . $component_id . ' requires a selection');
                }
                $lines[$component_id] = array(
                    'component'           => $component,
                    'component_id'        => $component_id,
                    'product'             => null,
                    'quantity'            => 0,
                    'priced_individually' => self::component_is_priced_individually($component),
                );
                continue;
            }

            $child = wc_get_product($product_id);
            if (!$child || !$child->is_purchasable()) {
                throw new Kolai_Invalid_Product_List_Exception('Component ' . $component_id . ' option ' . $product_id . ' is not purchasable');
            }
            if ($child->is_type('variable')) {
                // A variable option needs a variation choice the API cannot carry.
                throw new Kolai_Invalid_Product_List_Exception('Component ' . $component_id . ' option ' . $product_id . ' is a variable product and cannot be ordered through Kolai');
            }

            $lines[$component_id] = array(
                'component'           => $component,
                'component_id'        => $component_id,
                'product'             => $child,
                'quantity'            => self::component_quantity($component),
                'priced_individually' => self::component_is_priced_individually($component),
            );
        }

        return $lines;
    }

    /**
     * Price and tax breakdown of a resolved configuration, in the same shape as
     * Kolai_Product_Service::calculate_tax_fields().
     *
     * @param WC_Product $product Composite product.
     * @param array      $lines   From resolve_configuration().
     * @return array{included_tax:bool, price:float, sale_price:float|null, tax_price:float, tax_percentage:float, price_excl:float}
     */
    public static function price_fields($product, $lines) {
        // Priced line by line, the way WooCommerce totals the order these lines
        // become: each line's net total is rounded, then its tax is computed on
        // that rounded net and rounded. Summing unrounded gross prices and
        // rounding once (as before) can drift a cent from the order and the
        // storefront cart (seen on a live site: 48,499.00 advertised, 48,498.99
        // ordered and charged by the store).
        $excl    = 0.0;
        $tax     = 0.0;
        $on_sale = $product->is_on_sale();

        $base = self::base_price($product);
        if ($base > 0) {
            $line  = self::price_line($product, (float) wc_get_price_excluding_tax($product, array('price' => $base)), 1);
            $excl += $line['excl'];
            $tax  += $line['tax'];
        }

        foreach ($lines as $line_data) {
            if (!$line_data['product'] || !$line_data['priced_individually']) {
                continue;
            }
            $child     = $line_data['product'];
            $unit_excl = (float) wc_get_price_excluding_tax($child, array('price' => self::option_unit_price($line_data['component'], $child)));
            $line      = self::price_line($child, $unit_excl, $line_data['quantity']);
            $excl     += $line['excl'];
            $tax      += $line['tax'];
            if ($child->is_on_sale()) {
                $on_sale = true;
            }
        }

        $excl      = round($excl, 2);
        $tax_price = round($tax, 2);
        $incl      = round($excl + $tax_price, 2);

        return array(
            'included_tax'   => $tax_price > 0,
            'price'          => $incl,
            'sale_price'     => $on_sale ? $incl : null,
            'tax_price'      => $tax_price,
            'tax_percentage' => $excl > 0 ? round(($tax_price / $excl) * 100, 2) : 0.0,
            'price_excl'     => $excl,
        );
    }

    /**
     * One order line as WooCommerce totals it: net total rounded to the store's
     * decimals, tax computed on that net with the base tax rates and rounded.
     *
     * @param WC_Product $product   Product of the line (for its tax class).
     * @param float      $unit_excl Unrounded net unit price.
     * @param int        $quantity
     * @return array{excl: float, tax: float}
     */
    private static function price_line($product, $unit_excl, $quantity) {
        $decimals = function_exists('wc_get_price_decimals') ? wc_get_price_decimals() : 2;
        $excl     = round($unit_excl * $quantity, $decimals);
        $tax      = 0.0;
        if ($excl > 0 && wc_tax_enabled() && $product->is_taxable()) {
            $rates = WC_Tax::get_base_tax_rates($product->get_tax_class());
            $tax   = round(array_sum(WC_Tax::calc_tax($excl, $rates, false)), $decimals);
        }
        return array('excl' => $excl, 'tax' => $tax);
    }

    /**
     * Tax-exclusive unit prices the feed uses, per product in the order:
     * 'container' for the composite's own line, then product id => unit price
     * for each selected option (0 when not priced individually). price_fields()
     * sums exactly these.
     *
     * @param WC_Product $product Composite product.
     * @param array      $lines   From resolve_configuration().
     * @return array{container: float, options: array<int, float>}
     */
    public static function unit_prices_excl($product, $lines) {
        $base    = self::base_price($product);
        $options = array();
        foreach ($lines as $line) {
            if (!$line['product']) {
                continue;
            }
            $options[$line['product']->get_id()] = $line['priced_individually']
                ? (float) wc_get_price_excluding_tax($line['product'], array('price' => self::option_unit_price($line['component'], $line['product'])))
                : 0.0;
        }
        return array(
            'container' => $base > 0 ? (float) wc_get_price_excluding_tax($product, array('price' => $base)) : 0.0,
            'options'   => $options,
        );
    }

    /**
     * Whether every product in the configuration can be sold in this quantity.
     *
     * @param WC_Product $product  Composite product.
     * @param array      $lines    From resolve_configuration().
     * @param int        $quantity Number of composites.
     * @return bool
     */
    public static function is_in_stock($product, $lines, $quantity = 1) {
        if (!self::stock_allows($product, $quantity)) {
            return false;
        }
        foreach ($lines as $line) {
            if ($line['product'] && !self::stock_allows($line['product'], $line['quantity'] * $quantity)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Components and their options for the feed (default first-class, then
     * alternatives with their price difference to the default).
     *
     * @param WC_Product $product Composite product.
     * @param array      $lines   Default configuration from resolve_configuration().
     * @param callable   $image   fn(WC_Product): array|null, the service's image formatter.
     * @return array<int,array<string,mixed>>
     */
    public static function describe_components($product, $lines, $image) {
        $out = array();

        foreach ((array) $product->get_components() as $component_id => $component) {
            $component_id = (string) $component_id;
            $line         = isset($lines[$component_id]) ? $lines[$component_id] : null;
            $quantity     = self::component_quantity($component);
            $priced       = self::component_is_priced_individually($component);
            $default_id   = ($line && $line['product']) ? $line['product']->get_id() : 0;

            $default_total = 0.0;
            if ($line && $line['product'] && $priced) {
                $default_total = $quantity * self::option_unit_price_incl($component, $line['product']);
            }

            $option_ids = self::component_option_ids($component);
            $truncated  = count($option_ids) > self::MAX_OPTIONS_PER_COMPONENT;
            if ($truncated) {
                // Keep the default inside the reported window.
                $option_ids = array_slice($option_ids, 0, self::MAX_OPTIONS_PER_COMPONENT);
                if ($default_id && !in_array($default_id, $option_ids, true)) {
                    $option_ids[] = $default_id;
                }
            }

            $options = array();
            foreach ($option_ids as $option_id) {
                $child = wc_get_product($option_id);
                if (!$child || !$child->is_purchasable() || $child->is_type('variable')) {
                    continue;
                }
                $unit  = $priced ? self::option_unit_price_incl($component, $child) : 0.0;
                $options[] = array(
                    'id'          => $child->get_id(),
                    'name'        => $child->get_name(),
                    'sku'         => $child->get_sku(),
                    'image'       => call_user_func($image, $child),
                    'price'       => round($unit, 2),
                    'price_delta' => round(($quantity * $unit) - $default_total, 2),
                    'in_stock'    => self::stock_allows($child, $quantity),
                    'is_default'  => $child->get_id() === $default_id,
                );
            }

            $out[] = array(
                'id'                  => $component_id,
                // Composite Products stores titles HTML-escaped ("KABLO &amp; GÜÇ").
                'title'               => method_exists($component, 'get_title') ? html_entity_decode((string) $component->get_title(), ENT_QUOTES, 'UTF-8') : '',
                'optional'            => self::component_is_optional($component),
                'quantity'            => $quantity,
                'priced_individually' => $priced,
                'default_option_id'   => $default_id ?: null,
                'options'             => $options,
                'options_truncated'   => $truncated,
            );
        }

        return $out;
    }

    /**
     * Configuration array in the format Composite Products' order API expects.
     *
     * `discount` is passed explicitly, the way the storefront's posted
     * configuration carries it, so a component discount is applied the same
     * way as in option_unit_price().     *
     * @param array $lines From resolve_configuration().
     * @return array
     */
    public static function to_cp_configuration($lines) {
        $configuration = array();
        foreach ($lines as $component_id => $line) {
            if (!$line['product']) {
                $configuration[$component_id] = array(
                    'product_id'        => '',
                    'quantity'          => 0,
                    'optional_selected' => 'no',
                );
                continue;
            }
            $configuration[$component_id] = array(
                'product_id'        => $line['product']->get_id(),
                'quantity'          => $line['quantity'],
                'optional_selected' => 'yes',
                'discount'          => self::component_discount($line['component']),
            );
        }
        return $configuration;
    }

    /* ------------------------------------------------------------------ */

    /**
     * The composite's own (base) price, active/sale-aware.
     *
     * Composite Products keeps the base price apart from `_price`, which it can
     * use as a sortable catalog price; read the base getter when it exists.
     *
     * @param WC_Product $product
     * @return float
     */
    private static function base_price($product) {
        if (method_exists($product, 'get_base_price')) {
            return (float) $product->get_base_price();
        }
        return (float) $product->get_price();
    }

    /**
     * Net unit price of an option inside the composite (component discount
     * applied), before tax.
     *
     * @param object     $component
     * @param WC_Product $child
     * @return float
     */
    private static function option_unit_price($component, $child) {
        // Composite Products' own option price is what the storefront charges
        // for this option inside the composite (checked against the cart on a
        // live site). It can differ from $child->get_price() read in a REST
        // request, so the order lines are repriced to it in the order service.
        if (method_exists($component, 'get_option')) {
            $option = $component->get_option($child->get_id());
            if (is_object($option) && method_exists($option, 'get_price')) {
                return (float) $option->get_price('min');
            }
        }

        $price    = (float) $child->get_price();
        $discount = method_exists($component, 'get_discount') ? (float) $component->get_discount() : 0.0;
        if ($discount > 0) {
            $price = $price * (1 - $discount / 100);
        }
        return $price;
    }

    /**
     * Tax-inclusive unit price of an option inside the composite.
     *
     * @param object     $component
     * @param WC_Product $child
     * @return float
     */
    private static function option_unit_price_incl($component, $child) {
        return (float) wc_get_price_including_tax($child, array('price' => self::option_unit_price($component, $child)));
    }

    /**
     * Component discount (%) as Composite Products stores it; 0 when none.
     *
     * @param object $component
     * @return float|string
     */
    private static function component_discount($component) {
        if (!method_exists($component, 'get_discount')) {
            return '';
        }
        $discount = $component->get_discount();
        return ($discount === '' || $discount === null) ? '' : $discount;
    }

    /**
     * @param object $component
     * @return int[]
     */
    private static function component_option_ids($component) {
        $ids = method_exists($component, 'get_options') ? (array) $component->get_options() : array();
        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * @param object $component
     * @return int
     */
    private static function component_default_option($component) {
        return method_exists($component, 'get_default_option') ? (int) $component->get_default_option() : 0;
    }

    /**
     * @param object $component
     * @return bool
     */
    private static function component_is_optional($component) {
        return method_exists($component, 'is_optional') && (bool) $component->is_optional();
    }

    /**
     * @param object $component
     * @return bool
     */
    private static function component_is_priced_individually($component) {
        return method_exists($component, 'is_priced_individually') ? (bool) $component->is_priced_individually() : true;
    }

    /**
     * @param object $component
     * @return int
     */
    private static function component_quantity($component) {
        $quantity = method_exists($component, 'get_quantity') ? (int) $component->get_quantity('min') : 1;
        return max(1, $quantity);
    }

    /**
     * @param WC_Product $product
     * @param int        $quantity
     * @return bool
     */
    private static function stock_allows($product, $quantity) {
        if ($product->backorders_allowed()) {
            return true;
        }
        if (!$product->is_in_stock()) {
            return false;
        }
        if ($product->managing_stock()) {
            return (int) $product->get_stock_quantity() >= $quantity;
        }
        return true;
    }
}
