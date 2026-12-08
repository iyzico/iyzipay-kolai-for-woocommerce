<?php
/**
 * Product Mapper - Maps product data to API response format
 *
 * @package    Kolai
 * @subpackage Kolai/includes/product
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Product Mapper class
 */
class Kolai_Product_Mapper {
    
    /**
     * Map raw product data to API response format matching Java DTO structure
     *
     * @param array $product_data Raw product data
     * @return array Mapped product data
     */
    public static function map_to_response($product_data) {
        if (empty($product_data)) {
            return null;
        }
        
        $mapped = array();
        
        // Basic Product Data
        if (isset($product_data['id'])) $mapped['id'] = (string) $product_data['id'];
        if (isset($product_data['name'])) $mapped['title'] = $product_data['name'];
        if (isset($product_data['description'])) $mapped['description'] = $product_data['description'];
        if (isset($product_data['permalink'])) $mapped['link'] = $product_data['permalink'];
        
        // Image Links
        if (isset($product_data['image']) && isset($product_data['image']['url'])) {
            $mapped['imageLink'] = $product_data['image']['url'];
        }
        
        // Additional Image Links (from gallery)
        if (isset($product_data['gallery']) && is_array($product_data['gallery']) && !empty($product_data['gallery'])) {
            $mapped['additionalImageLinks'] = array();
            foreach ($product_data['gallery'] as $gallery_item) {
                if (isset($gallery_item['url'])) {
                    $mapped['additionalImageLinks'][] = $gallery_item['url'];
                }
            }
        }
        
        // Stock (boolean only)
        if (isset($product_data['in_stock'])) {
            $mapped['inStock'] = (bool) $product_data['in_stock'];
        }
        
        // Currency
        $mapped['currency'] = get_woocommerce_currency();

        // Price (as string with currency format)
        if (isset($product_data['price'])) {
            $mapped['price'] = (string) number_format(floatval($product_data['price']), 2, '.', '');
        }
        
        // Sale Price (as string)
        if (isset($product_data['sale_price']) && $product_data['sale_price']) {
            $mapped['salePrice'] = (string) number_format(floatval($product_data['sale_price']), 2, '.', '');
        }

        // Tax breakdown. price/salePrice above are already tax-inclusive when
        // the product is taxable; these fields describe the tax component.
        $mapped['includedTax'] = isset($product_data['included_tax']) ? (bool) $product_data['included_tax'] : false;
        if (isset($product_data['tax_price'])) {
            $mapped['taxPrice'] = (string) number_format(floatval($product_data['tax_price']), 2, '.', '');
        }
        if (isset($product_data['tax_percentage'])) {
            $mapped['taxPercentage'] = floatval($product_data['tax_percentage']);
        }

        // Sale Price Effective Date (combine from and to dates)
        if (isset($product_data['date_on_sale_from']) && isset($product_data['date_on_sale_to']) 
            && $product_data['date_on_sale_from'] && $product_data['date_on_sale_to']) {
            $mapped['salePriceEffectiveDate'] = $product_data['date_on_sale_from'] . '/' . $product_data['date_on_sale_to'];
        }
        
        // Rating
        if (isset($product_data['average_rating'])) {
            $mapped['averageRating'] = round(floatval($product_data['average_rating']), 2);
        }
        if (isset($product_data['review_count'])) {
            $mapped['reviewCount'] = (int) $product_data['review_count'];
        }

        // Product Category
        if (isset($product_data['type'])) $mapped['productType'] = $product_data['type'];
        
        // Product Identifiers
        if (isset($product_data['sku']) && $product_data['sku']) {
            $mapped['gtin'] = $product_data['sku'];
            $mapped['mpn'] = $product_data['sku'];
        }
        
        if (isset($product_data['parent_id']) && $product_data['parent_id']) {
            $mapped['itemGroupId'] = (string) $product_data['parent_id'];
        }
        
        // Detailed Product Description
        if (isset($product_data['type']) && $product_data['type'] === 'bundle') {
            $mapped['isBundle'] = 'yes';
        }
        
        // Dimensions
        if (isset($product_data['dimensions']['length']) && $product_data['dimensions']['length']) {
            $mapped['productLength'] = (string) $product_data['dimensions']['length'];
        }
        
        if (isset($product_data['dimensions']['width']) && $product_data['dimensions']['width']) {
            $mapped['productWidth'] = (string) $product_data['dimensions']['width'];
        }
        
        if (isset($product_data['dimensions']['height']) && $product_data['dimensions']['height']) {
            $mapped['productHeight'] = (string) $product_data['dimensions']['height'];
        }
        
        if (isset($product_data['weight']) && $product_data['weight']) {
            $mapped['productWeight'] = (string) $product_data['weight'];
        }
        
        // Additional fields for compatibility - WooCommerce default structure
        if (isset($product_data['variations']) && is_array($product_data['variations'])) {
            // The service appends a truncation sentinel when a variable product has
            // more variations than the safety cap. Surface it as explicit top-level
            // metadata so the consumer can detect incomplete data, instead of
            // silently mapping it to an empty variation.
            $variations = array();
            foreach ($product_data['variations'] as $variation) {
                if (is_array($variation) && !empty($variation['_truncated'])) {
                    $mapped['variationsTruncated'] = true;
                    if (isset($variation['_max'])) {
                        $mapped['variationsMax'] = (int) $variation['_max'];
                    }
                    continue;
                }
                $variations[] = $variation;
            }
            $mapped['variations'] = self::map_variations($variations);
        }
        if (isset($product_data['attributes'])) $mapped['attributes'] = $product_data['attributes'];

        // Products inside a Product Bundles product, reported like regular products.
        if (isset($product_data['bundled_items']) && is_array($product_data['bundled_items'])) {
            $mapped['bundledItems'] = self::map_bundled_items($product_data['bundled_items']);
        }

        // Components of a Composite Products product. `price` above is the
        // default configuration; each option's priceDelta is what choosing it
        // (via POST /orders `configuration`) adds to or removes from that price.
        if (isset($product_data['components']) && is_array($product_data['components'])) {
            $mapped['components'] = self::map_components($product_data['components']);
        }
        
        return $mapped;
    }

    /**
     * Map bundled items array to camelCase format
     *
     * @param array $bundled_items Array of bundled item data
     * @return array Array of mapped bundled items
     */
    private static function map_bundled_items($bundled_items) {
        $mapped_items = array();

        foreach ($bundled_items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $mapped = array();
            if (isset($item['id'])) $mapped['id'] = (string) $item['id'];
            if (isset($item['name'])) $mapped['title'] = $item['name'];
            if (!empty($item['sku'])) $mapped['sku'] = $item['sku'];
            if (isset($item['permalink'])) $mapped['link'] = $item['permalink'];
            if (isset($item['image']['url'])) $mapped['imageLink'] = $item['image']['url'];
            if (isset($item['quantity'])) $mapped['quantity'] = (int) $item['quantity'];
            if (isset($item['price'])) {
                $mapped['price'] = (string) number_format(floatval($item['price']), 2, '.', '');
            }
            if (isset($item['priced_individually'])) $mapped['pricedIndividually'] = (bool) $item['priced_individually'];
            if (isset($item['in_stock'])) $mapped['inStock'] = (bool) $item['in_stock'];

            $mapped_items[] = $mapped;
        }

        return $mapped_items;
    }
    
    /**
     * Map composite components to camelCase format.
     *
     * @param array $components Array of component data
     * @return array Array of mapped components
     */
    private static function map_components($components) {
        $mapped_components = array();

        foreach ($components as $component) {
            if (!is_array($component)) {
                continue;
            }

            $options = array();
            foreach ((array) ($component['options'] ?? array()) as $option) {
                $mapped_option = array(
                    'id'         => (string) $option['id'],
                    'title'      => $option['name'],
                    'price'      => (string) number_format(floatval($option['price']), 2, '.', ''),
                    'priceDelta' => (string) number_format(floatval($option['price_delta']), 2, '.', ''),
                    'inStock'    => (bool) $option['in_stock'],
                    'isDefault'  => (bool) $option['is_default'],
                );
                if (!empty($option['sku'])) $mapped_option['sku'] = $option['sku'];
                if (isset($option['image']['url'])) $mapped_option['imageLink'] = $option['image']['url'];
                $options[] = $mapped_option;
            }

            $mapped = array(
                'id'                 => (string) $component['id'],
                'title'              => $component['title'],
                'optional'           => (bool) $component['optional'],
                'quantity'           => (int) $component['quantity'],
                'pricedIndividually' => (bool) $component['priced_individually'],
                'defaultOptionId'    => $component['default_option_id'] ? (string) $component['default_option_id'] : null,
                'options'            => $options,
            );
            if (!empty($component['options_truncated'])) {
                $mapped['optionsTruncated'] = true;
            }

            $mapped_components[] = $mapped;
        }

        return $mapped_components;
    }

    /**
     * Map variations array to camelCase format
     *
     * @param array $variations Array of variation data
     * @return array Array of mapped variations
     */
    private static function map_variations($variations) {
        $mapped_variations = array();
        
        foreach ($variations as $variation) {
            $mapped = array();
            
            // Basic fields
            if (isset($variation['id'])) $mapped['id'] = intval($variation['id']);
            if (isset($variation['sku'])) $mapped['sku'] = $variation['sku'];
            if (isset($variation['description'])) $mapped['description'] = $variation['description'];
            
            // Prices (as string)
            if (isset($variation['price'])) {
                $mapped['price'] = (string) number_format(floatval($variation['price']), 2, '.', '');
            }
            if (isset($variation['sale_price']) && $variation['sale_price']) {
                $mapped['salePrice'] = (string) number_format(floatval($variation['sale_price']), 2, '.', '');
            }

            // Tax breakdown (price/salePrice already tax-inclusive when taxable).
            $mapped['includedTax'] = isset($variation['included_tax']) ? (bool) $variation['included_tax'] : false;
            if (isset($variation['tax_price'])) {
                $mapped['taxPrice'] = (string) number_format(floatval($variation['tax_price']), 2, '.', '');
            }
            if (isset($variation['tax_percentage'])) {
                $mapped['taxPercentage'] = floatval($variation['tax_percentage']);
            }

            // Stock information
            if (isset($variation['in_stock'])) $mapped['inStock'] = (bool) $variation['in_stock'];
            
            // Attributes and Image
            if (isset($variation['attributes'])) $mapped['attributes'] = $variation['attributes'];
            if (isset($variation['image'])) $mapped['image'] = $variation['image'];
            
            $mapped_variations[] = $mapped;
        }
        
        return $mapped_variations;
    }
    
    /**
     * Map multiple products to API response format
     *
     * @param array $products_array Array of product data
     * @return array Array of mapped products
     */
    public static function map_multiple($products_array) {
        $mapped = array();
        foreach ($products_array as $product) {
            $mapped[] = self::map_to_response($product);
        }
        return $mapped;
    }
}
